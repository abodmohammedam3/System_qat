<?php

namespace App\Services\Sync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * محرك تصدير/استيراد البيانات PHP-native للمزامنة بين النسخة المحلية
 * والنسخة السحابية (InfinityFree) — بلا mysqldump ولا mysql binary.
 *
 * صيغة ملف المزامنة (.qsync): JSON Lines بترميز UTF-8:
 *   السطر 1: {"qsync":1,"created_at":...,"tables":[{name,columns,pk}...]}
 *   ثم أسطر دفعات: {"table":"x","columns":[...],"rows":[[...],[...]]}
 *   السطر الأخير: {"footer":true,"counts":{table:rows},"total_rows":N}
 *
 * آمن الذاكرة: قراءة/كتابة متدفقة (سطر بسطر) — يعمل مع ملايين الصفوف.
 * آمن زمن التنفيذ: التصدير والاستيراد مُدرَجان بخطوات قابلة للاستئناف
 * (state خارجي يمرره المتحكم/الأمر) لتناسب حدود الاستضافة المجانية.
 */
class SyncDumpService
{
    public const FORMAT_VERSION = 1;
    public const STAGE_PREFIX = '__sync_stage_';

    // ─────────────────────────────────────────────────────────
    // الجداول المرحلية (الاستيراد الآمن: لا يُمس البيانات الحالية حتى النشر)
    // ─────────────────────────────────────────────────────────

    public function stageTable(string $table): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            throw new RuntimeException("اسم جدول غير صالح: {$table}");
        }
        return self::STAGE_PREFIX . $table;
    }

    /**
     * يتحقق من تطابق أعمدة المصدر مع أعمدة الجدول الهدف ثم ينشئ جداول مرحلية فارغة.
     * يُرفض الاستيراد قبل أي كتابة عند اختلاف المخطط (إصدار/هجرة مختلفة).
     */
    public function prepareStaging(array $tables, ?array $onlyTables = null): void
    {
        $only = $onlyTables === null ? null : array_map('strval', $onlyTables);

        // تحقق المخطط أولاً لكل الجداول قبل إنشاء أي جدول مرحلي
        foreach ($tables as $meta) {
            $table = $meta['name'];
            if ($only !== null && !in_array($table, $only, true)) {
                continue;
            }
            $this->assertSchemaMatches($meta);
        }

        foreach ($tables as $meta) {
            $table = $meta['name'];
            if ($only !== null && !in_array($table, $only, true)) {
                continue;
            }
            $stage = $this->stageTable($table);
            DB::statement("DROP TABLE IF EXISTS `{$stage}`");
            DB::statement("CREATE TABLE `{$stage}` LIKE `{$table}`");
        }
    }

    protected function assertSchemaMatches(array $meta): void
    {
        $table = $meta['name'];
        $source = array_values((array) ($meta['columns'] ?? []));
        $target = $this->tableMeta($table)['columns'];

        $missingInTarget = array_values(array_diff($source, $target));
        $extraInTarget = array_values(array_diff($target, $source));

        if ($missingInTarget || $extraInTarget) {
            $parts = [];
            if ($missingInTarget) {
                $parts[] = 'غير موجودة في الهدف: ' . implode(',', $missingInTarget);
            }
            if ($extraInTarget) {
                $parts[] = 'زائدة في الهدف: ' . implode(',', $extraInTarget);
            }
            throw new RuntimeException(
                "اختلاف مخطط الجدول «{$table}» بين المصدر والهدف — أعمدة " . implode(' | ', $parts)
            );
        }
    }

    public function dropStaging(array $tables): void
    {
        foreach ($tables as $meta) {
            $table = is_array($meta) ? ($meta['name'] ?? null) : $meta;
            if (!$table || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                continue;
            }
            try {
                DB::statement('DROP TABLE IF EXISTS `' . $this->stageTable($table) . '`');
            } catch (\Throwable $e) {
                // تجاهل فشل التنظيف — لا يُفشل العملية
            }
        }
    }

    // ─────────────────────────────────────────────────────────
    // اكتشاف الجداول
    // ─────────────────────────────────────────────────────────

    /**
     * الجداول المزامَنة (كل الجداول الأساسية عدا المستثناة).
     *
     * @return array<string, array{name:string, columns:string[], pk:?string}>
     */
    public function syncableTables(?array $only = null): array
    {
        $excluded = (array) config('sync.excluded_tables', []);

        $tables = [];
        foreach (DB::select('SHOW FULL TABLES') as $row) {
            $values = array_values((array) $row);
            $name = $values[0] ?? null;
            $type = $values[1] ?? null;
            if (!$name || $type !== 'BASE TABLE' || in_array($name, $excluded, true)) {
                continue;
            }
            if ($only !== null && !in_array($name, $only, true)) {
                continue;
            }
            if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                continue; // دفاع صارم ضد أسماء غير متوقعة
            }
            $tables[$name] = $this->tableMeta($name);
        }

        ksort($tables);
        return $tables;
    }

    protected function tableMeta(string $table): array
    {
        $columns = [];
        foreach (DB::select("SHOW COLUMNS FROM `{$table}`") as $col) {
            $columns[] = $col->Field;
        }

        // PK مفرد بلا بادئة → يصلح للتقطيع؛ غير ذلك (مركّب/نصي) → بلا تقطيع
        $pk = null;
        $pkParts = [];
        foreach (DB::select("SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'") as $key) {
            $pkParts[(int) $key->Seq_in_index] = $key->Column_name . ((int) $key->Sub_part ? '#' : '');
        }
        ksort($pkParts);
        if (count($pkParts) === 1) {
            $candidate = reset($pkParts);
            if (!str_contains($candidate, '#')) {
                $pk = $candidate;
            }
        }

        return ['name' => $table, 'columns' => $columns, 'pk' => $pk];
    }

    // ─────────────────────────────────────────────────────────
    // التصدير (قابل للاستئناف عبر state)
    // ─────────────────────────────────────────────────────────

    /**
     * صدّر البيانات إلى ملف .qsync.
     *
     * $state (تمرير بالمرجع) يحمل {i, pk_offset, bytes, counts, total_rows, done}
     * للسماح بالاستئناف عبر عدة طلبات قصيرة على الاستضافة.
     */
    public function exportToFile(string $path, int $timeBudgetSeconds, array &$state, ?array $only = null): array
    {
        $state = $state ?: [
            'i' => 0, 'pk_offset' => null, 'bytes' => 0,
            'counts' => [], 'total_rows' => 0, 'done' => false,
        ];

        $startedAt = microtime(true);
        $overBudget = fn () => $timeBudgetSeconds > 0
            && (microtime(true) - $startedAt) >= $timeBudgetSeconds;

        $tables = $this->syncableTables($only);
        $tableNames = array_keys($tables);
        $rowsPerLine = max(100, (int) config('sync.rows_per_line', 500));

        $isNew = ((int) $state['i']) === 0 && ((int) $state['bytes']) === 0;

        if ($isNew) {
            $fp = fopen($path, 'wb');
            $header = json_encode([
                'qsync'      => self::FORMAT_VERSION,
                'created_at' => now()->toIso8601String(),
                'tables'     => array_values($tables),
            ], JSON_UNESCAPED_UNICODE);
            fwrite($fp, $header . "\n");
            $state['bytes'] = strlen($header) + 1;
        } else {
            // اقتطاع أي سطر ناقص كُتب قبل انقطاع سابق ثم الإلحاق
            $fp = fopen($path, 'r+b');
            ftruncate($fp, (int) $state['bytes']);
            fseek($fp, (int) $state['bytes']);
        }

        $i = (int) $state['i'];
        while ($i < count($tableNames) && !$overBudget()) {
            $meta = $tables[$tableNames[$i]];
            $table = $meta['name'];
            $tableCount = 0;
            $finished = false;

            $writeChunk = function (array $rows) use ($fp, $table, $meta, &$tableCount, &$state) {
                $line = json_encode(
                    ['table' => $table, 'columns' => $meta['columns'], 'rows' => $rows],
                    JSON_UNESCAPED_UNICODE
                ) . "\n";
                fwrite($fp, $line);
                $state['bytes'] += strlen($line);
                $tableCount += count($rows);
            };

            if ($meta['pk']) {
                $pkCol = $meta['pk'];
                $raw = $state['pk_offset'];
                $offset = ($raw !== null && $raw !== '') ? (float) $raw : 0.0;

                while (!$overBudget()) {
                    $batch = DB::table($table)
                        ->where($pkCol, '>', $offset)
                        ->orderBy($pkCol)
                        ->limit($rowsPerLine)
                        ->get()
                        ->all();

                    if (empty($batch)) {
                        $finished = true;
                        break;
                    }

                    $rows = [];
                    foreach ($batch as $row) {
                        $rows[] = array_values((array) $row);
                        $offset = $row->{$pkCol};
                    }
                    $writeChunk($rows);
                    $state['pk_offset'] = (string) $offset;

                    if (count($batch) < $rowsPerLine) {
                        $finished = true;
                        break;
                    }
                }
            } else {
                // لا PK مفرد — جدول صغير: تصدير كامل في سطر واحد
                $all = DB::table($table)->get()->all();
                $rows = array_map(fn ($row) => array_values((array) $row), $all);
                if (!empty($rows)) {
                    $writeChunk($rows);
                }
                $finished = true;
            }

            if ($finished) {
                $state['counts'][$table] = $tableCount;
                $state['total_rows'] += $tableCount;
                $i++;
                $state['i'] = $i;
                $state['pk_offset'] = null;
            } else {
                break; // استئناف لاحقاً من نفس الجدول بعد آخر pk
            }
        }

        $state['done'] = $i >= count($tableNames);

        if ($state['done']) {
            $footer = json_encode([
                'footer'     => true,
                'counts'     => $state['counts'],
                'total_rows' => $state['total_rows'],
            ], JSON_UNESCAPED_UNICODE) . "\n";
            fwrite($fp, $footer);
            $state['bytes'] += strlen($footer);
        }

        fclose($fp);
        return $state;
    }

    public function fileChecksum(string $path): string
    {
        return hash_file('sha256', $path);
    }

    // ─────────────────────────────────────────────────────────
    // التقسيم إلى أجزاء للرفع HTTP
    // ─────────────────────────────────────────────────────────

    /**
     * قسّم الملف إلى أجزاء ثابتة البايت.
     *
     * @return array{parts:int, bytes:int, checksum:string, part_checksums:string[]}
     */
    public function splitIntoParts(string $path, string $partsDir, int $partBytes): array
    {
        if (!is_dir($partsDir)) {
            mkdir($partsDir, 0755, true);
        }

        $total = filesize($path);
        $n = (int) ceil($total / $partBytes);
        $partChecksums = [];

        $fp = fopen($path, 'rb');
        for ($i = 0; $i < $n; $i++) {
            $data = fread($fp, $partBytes);
            file_put_contents(sprintf('%s/part_%06d.bin', $partsDir, $i), $data);
            $partChecksums[] = hash('sha256', $data);
        }
        fclose($fp);

        return [
            'parts'          => $n,
            'bytes'          => $total,
            'checksum'       => hash_file('sha256', $path),
            'part_checksums' => $partChecksums,
        ];
    }

    // ─────────────────────────────────────────────────────────
    // التنظيم على السحابة: أجزاء → ملفات جداول
    // ─────────────────────────────────────────────────────────

    /**
     * اقرأ الأجزاء المرفوعة بالترتيب ووزّع أسطرها على ملفات الجداول.
     * يحمل الكسر الجزئي للسطر بين الأجزاء (أي تقسيم بالبايت مقبول).
     *
     * $deleteParts: احذف ملف الجزء بعد معالجته كاملة (توفير القرص على
     * الاستضافة المجانية — الملف استُهلك ولا حاجة له بعد استخراج أسطره).
     *
     * $state: {next_part:int, leftover:string, tables:?array, counts:array, total_rows:int, done:bool}
     */
    public function organizeParts(string $sessionDir, int $timeBudgetSeconds, array &$state, bool $deleteParts = false): array
    {
        $state = $state ?: [
            'next_part' => 0, 'leftover' => '', 'tables' => null,
            'counts' => [], 'total_rows' => 0, 'done' => false,
        ];

        $partsDir = $sessionDir . '/parts';
        $tablesDir = $sessionDir . '/tables';
        if (!is_dir($tablesDir)) {
            mkdir($tablesDir, 0755, true);
        }

        if ($state['tables'] === null) {
            $headerFile = $sessionDir . '/header.json';
            $firstPart = sprintf('%s/part_%06d.bin', $partsDir, 0);
            if (!file_exists($headerFile)) {
                if (!file_exists($firstPart)) {
                    return $state; // لم يصل الجزء الأول بعد
                }
                $firstLine = strtok(file_get_contents($firstPart), "\n");
                if ($firstLine === false) {
                    return $state;
                }
                file_put_contents($headerFile, $firstLine . "\n");
            }
            $state['tables'] = json_decode(file_get_contents($headerFile), true)['tables'] ?? [];
        }

        $totalParts = $this->countParts($partsDir);
        $startedAt = microtime(true);
        $overBudget = fn () => $timeBudgetSeconds > 0
            && (microtime(true) - $startedAt) >= $timeBudgetSeconds;

        while ($state['next_part'] < $totalParts && !$overBudget()) {
            $partPath = sprintf('%s/part_%06d.bin', $partsDir, (int) $state['next_part']);
            $content = $state['leftover'] . (file_get_contents($partPath) ?: '');
            if ($deleteParts) {
                @unlink($partPath);
            }
            $state['leftover'] = '';
            $state['next_part'] = (int) $state['next_part'] + 1;

            $lines = explode("\n", $content);
            $state['leftover'] = array_pop($lines);

            foreach ($lines as $line) {
                if ($line === '') {
                    continue;
                }
                $decoded = json_decode($line, true);
                if ($decoded === null) {
                    continue;
                }
                if (!empty($decoded['footer'])) {
                    $state['counts'] = $decoded['counts'] ?? [];
                    $state['total_rows'] = (int) ($decoded['total_rows'] ?? 0);
                    continue;
                }
                if (isset($decoded['table']) && is_string($decoded['table'])
                    && preg_match('/^[A-Za-z0-9_]+$/', $decoded['table'])) {
                    file_put_contents(
                        $tablesDir . '/' . $decoded['table'] . '.jsonl',
                        $line . "\n",
                        FILE_APPEND
                    );
                }
            }
        }

        if ($state['next_part'] >= $totalParts && $state['leftover'] === '') {
            $state['done'] = true;
        }

        return $state;
    }

    /**
     * تنظيم ملف واحد كامل (بدلاً من مجلد أجزاء) — يستخدمه السحب المحلي.
     * نفس منطق توزيع الأسطر مع كسر السطر بين المقاطع.
     */
    public function organizeSingleFile(string $sessionDir, string $filePath, int $timeBudgetSeconds, array &$state, int $chunkBytes = 4194304): array
    {
        $state = $state ?: [
            'next_part' => 0, 'leftover' => '', 'tables' => null,
            'counts' => [], 'total_rows' => 0, 'done' => false,
        ];

        if ($state['tables'] === null) {
            // الترويسة = أول سطر في الملف
            $fp = fopen($filePath, 'rb');
            $firstLine = fgets($fp);
            fclose($fp);
            file_put_contents($sessionDir . '/header.json', $firstLine);
            $state['tables'] = json_decode($firstLine, true)['tables'] ?? [];
        }

        $tablesDir = $sessionDir . '/tables';
        if (!is_dir($tablesDir)) {
            mkdir($tablesDir, 0755, true);
        }

        $size = filesize($filePath);
        $totalChunks = (int) max(1, ceil($size / $chunkBytes));
        $startedAt = microtime(true);
        $overBudget = fn () => $timeBudgetSeconds > 0
            && (microtime(true) - $startedAt) >= $timeBudgetSeconds;

        while ($state['next_part'] < $totalChunks && !$overBudget()) {
            $fp = fopen($filePath, 'rb');
            fseek($fp, (int) $state['next_part'] * $chunkBytes);
            $content = $state['leftover'] . (fread($fp, $chunkBytes) ?: '');
            fclose($fp);
            $state['leftover'] = '';
            $state['next_part'] = (int) $state['next_part'] + 1;

            $lines = explode("\n", $content);
            $state['leftover'] = array_pop($lines);

            foreach ($lines as $line) {
                if ($line === '') {
                    continue;
                }
                $decoded = json_decode($line, true);
                if ($decoded === null) {
                    continue;
                }
                if (!empty($decoded['footer'])) {
                    $state['counts'] = $decoded['counts'] ?? [];
                    $state['total_rows'] = (int) ($decoded['total_rows'] ?? 0);
                    continue;
                }
                if (isset($decoded['table']) && is_string($decoded['table'])
                    && preg_match('/^[A-Za-z0-9_]+$/', $decoded['table'])) {
                    file_put_contents(
                        $tablesDir . '/' . $decoded['table'] . '.jsonl',
                        $line . "\n",
                        FILE_APPEND
                    );
                }
            }
        }

        if ($state['next_part'] >= $totalChunks && $state['leftover'] === '') {
            $state['done'] = true;
        }

        return $state;
    }

    protected function countParts(string $partsDir): int
    {
        $n = 0;
        foreach (glob($partsDir . '/part_*.bin') ?: [] as $file) {
            $n++;
        }
        return $n;
    }

    // ─────────────────────────────────────────────────────────
    // الاستيراد (خطوة لكل جدول — قابل للاستئناف)
    // ─────────────────────────────────────────────────────────

    /**
     * استورد الجدول التالي من ملفات الجداول المنظمة (TRUNCATE + إدراج).
     *
     * $state: {tables:?array, tables_done:string[], pk_offsets:array, rows_imported:array}
     * @return array{done:bool, table:?string, rows:int}
     */
    public function importNextTable(string $sessionDir, int $timeBudgetSeconds, array &$state): array
    {
        // تهيئة المفاتيح الناقصة (الحالة قد تأتي من ملف ناقص بعد إعادة تشغيل)
        $state['tables']        = $state['tables'] ?? null;
        $state['tables_done']   = $state['tables_done'] ?? [];
        $state['pk_offsets']    = $state['pk_offsets'] ?? [];
        $state['rows_imported'] = $state['rows_imported'] ?? [];
        $state['staged']        = $state['staged'] ?? false;

        if ($state['tables'] === null) {
            $state['tables'] = json_decode(file_get_contents($sessionDir . '/header.json'), true)['tables'] ?? [];
        }

        if (!$state['staged']) {
            $this->prepareStaging($state['tables']);
            $state['staged'] = true;
        }

        $pending = array_values(array_filter(
            $state['tables'],
            fn ($t) => !in_array($t['name'], $state['tables_done'], true)
        ));

        if (empty($pending)) {
            return ['done' => true, 'table' => null, 'rows' => 0];
        }

        $meta = $pending[0];
        $tableFile = $sessionDir . '/tables/' . $meta['name'] . '.jsonl';

        if (!file_exists($tableFile)) {
            // جدول بلا أسطر (فارغ في المصدر) — تفريغ المرحلي فقط واعتبره منتهياً
            $this->safeClear($this->stageTable($meta['name']));
            $state['tables_done'][] = $meta['name'];
            $state['rows_imported'][$meta['name']] = 0;
            return ['done' => false, 'table' => $meta['name'], 'rows' => 0];
        }

        $rows = $this->importTableStreaming($meta, $tableFile, $timeBudgetSeconds, $state);

        if ($rows['done']) {
            $state['tables_done'][] = $meta['name'];
        }

        return ['done' => false, 'table' => $meta['name'], 'rows' => $rows['rows']];
    }

    /**
     * استيراد كامل محلي (CLI بلا حدود زمن) — يستدعي الخطوات حتى الانتهاء.
     */
    public function importAll(string $sessionDir, array &$state): array
    {
        $summary = [];
        $state = $state ?: ['tables' => null, 'tables_done' => [], 'pk_offsets' => [], 'rows_imported' => []];
        do {
            $result = $this->importNextTable($sessionDir, 0, $state);
            if ($result['table'] !== null) {
                $summary[$result['table']] = ($summary[$result['table']] ?? 0) + $result['rows'];
            }
        } while (!$result['done']);

        return $summary;
    }

    /**
     * استيراد جدول واحد متدفق إلى الجدول المرحلي (لا يُمس الجدول الحقيقي).
     *
     * الاستئناف داخل الجدول عبر pk_offsets[table] = آخر PK مكتمل الكتابة.
     */
    protected function importTableStreaming(array $meta, string $tableFile, int $timeBudgetSeconds, array &$state): array
    {
        $table = $meta['name'];
        $stage = $this->stageTable($table);
        $columns = $meta['columns'];
        $pk = $meta['pk'] ?? null;
        $startedAt = microtime(true);
        $overBudget = fn () => $timeBudgetSeconds > 0
            && (microtime(true) - $startedAt) >= $timeBudgetSeconds;

        $pkOffsets = &$state['pk_offsets'];
        $rowsImported = &$state['rows_imported'];

        $isFirstChunk = !array_key_exists($table, $pkOffsets);
        $inserted = 0;

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            if ($isFirstChunk) {
                $this->safeClear($stage);
                $pkOffsets[$table] = null;
                $rowsImported[$table] = 0;
            }

            $fp = fopen($tableFile, 'rb');
            $buffer = [];

            while (($line = fgets($fp)) !== false) {
                $line = rtrim($line, "\n");
                if ($line === '') {
                    continue;
                }

                $chunk = json_decode($line, true);
                if ($chunk === null || ($chunk['table'] ?? null) !== $table) {
                    continue;
                }

                // استئناف: تجاوز الدفعات المكتملة سابقاً (آخر pk)
                if ($pk !== null && $pkOffsets[$table] !== null) {
                    $pkIndex = array_search($pk, $chunk['columns'] ?? $columns, true);
                    $firstRowPk = $chunk['rows'][0][$pkIndex] ?? null;
                    if ($firstRowPk !== null && is_numeric($firstRowPk)
                        && (float) $firstRowPk <= (float) $pkOffsets[$table]) {
                        continue;
                    }
                }

                foreach ($chunk['rows'] as $rowValues) {
                    $buffer[] = array_combine($columns, $rowValues);
                }

                if (count($buffer) >= 500) {
                    $inserted += $this->insertBatch($table, $buffer, $columns, $pk, $pkOffsets, $rowsImported);
                    $buffer = [];
                    if ($overBudget()) {
                        break; // استئناف من آخر pk في الخطوة التالية
                    }
                }
            }
            fclose($fp);

            if (!empty($buffer)) {
                $inserted += $this->insertBatch($table, $buffer, $columns, $pk, $pkOffsets, $rowsImported);
            }

            $done = true;
            if ($pk !== null && $pkOffsets[$table] !== null) {
                $done = !$this->tableFileHasRowsAfter($tableFile, $pk, (float) $pkOffsets[$table]);
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        return ['done' => $done, 'rows' => $inserted];
    }

    protected function insertBatch(string $table, array $buffer, array $columns, ?string $pk, array &$pkOffsets, array &$rowsImported): int
    {
        $stage = $this->stageTable($table);
        $wanted = count($buffer);
        $inserted = DB::table($stage)->insertOrIgnore($buffer);

        // insertOrIgnore يُخفي الصفوف المرفوضة — نتحقق من العدد الفعلي ونوقف الاستيراد عند النقص
        if ((int) $inserted !== $wanted) {
            throw new RuntimeException(
                "فشل إدراج صفوف الجدول «{$table}»: أُدرج {$inserted} من {$wanted} " .
                '(مفاتيح مكررة أو قيم غير صالحة)'
            );
        }

        $rowsImported[$table] = ($rowsImported[$table] ?? 0) + (int) $inserted;
        if ($pk !== null) {
            $lastRow = end($buffer);
            $pkOffsets[$table] = (string) $lastRow[$pk];
        }
        return (int) $inserted;
    }

    protected function tableFileHasRowsAfter(string $tableFile, string $pk, float $after): bool
    {
        $fp = fopen($tableFile, 'rb');
        try {
            while (($line = fgets($fp)) !== false) {
                $chunk = json_decode(rtrim($line, "\n"), true);
                if ($chunk === null) {
                    continue;
                }
                $pkIndex = array_search($pk, $chunk['columns'] ?? [], true);
                if ($pkIndex === false) {
                    continue;
                }
                $chunkRows = $chunk['rows'] ?? [];
                $lastRow = $chunkRows === [] ? false : end($chunkRows);
                if ($lastRow !== false && isset($lastRow[$pkIndex])
                    && is_numeric($lastRow[$pkIndex]) && (float) $lastRow[$pkIndex] > $after) {
                    return true;
                }
            }
            return false;
        } finally {
            fclose($fp);
        }
    }

    // ============================================================
    // النشر الذرّي: بعد استيراد كل الجداول المرحلية والتحقق منها
    // ============================================================

    /**
     * ينشر الجداول المرحلية على الجداول الحقيقية داخل معاملة واحدة.
     * إن فشل أي تحقق أو أي أمر قبل COMMIT تُرجَع البيانات الأصلية كما كانت.
     *
     * @return array<string,int> عدّ الصفوف المنشورة
     */
    public function publishImport(array $tables, array $expectedCounts = []): array
    {
        $names = [];
        foreach ($tables as $meta) {
            $name = is_array($meta) ? ($meta['name'] ?? null) : $meta;
            if (!$name || !preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                throw new RuntimeException('اسم جدول غير صالح في قائمة النشر');
            }
            $names[] = $name;
        }
        if (empty($names)) {
            throw new RuntimeException('لا توجد جداول للنشر');
        }

        // 1) تحقق العدّ والوجود المرحلي قبل لمس البيانات الحقيقية
        $errors = [];
        $stageCounts = [];
        foreach ($names as $table) {
            $stage = $this->stageTable($table);
            try {
                $count = (int) DB::table($stage)->count();
            } catch (\Throwable $e) {
                $errors[] = "الجدول المرحلي للجدول «{$table}» غير موجود";
                continue;
            }
            $stageCounts[$table] = $count;
            if (array_key_exists($table, $expectedCounts) && (int) $expectedCounts[$table] !== $count) {
                $errors[] = "فرق عدّ في الجدول «{$table}»: المصدر " . (int) $expectedCounts[$table] . " والمرحلي {$count}";
            }
        }
        if ($errors) {
            throw new RuntimeException(implode(' | ', $errors));
        }

        // 2) تحقق التكامل المرجعي (FK) في البيانات المرحلية
        $fkErrors = $this->validateStageForeignKeys($names);
        if ($fkErrors) {
            throw new RuntimeException(implode(' | ', $fkErrors));
        }

        // 3) تحقق توازن قيود اليومية في البيانات المرحلية
        $balanceErrors = $this->validateStageJournalBalance($names);
        if ($balanceErrors) {
            throw new RuntimeException(implode(' | ', $balanceErrors));
        }

        // 4) النشر الذرّي: حذف + نسخ من المرحلي في معاملة واحدة
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::beginTransaction();
            try {
                foreach ($names as $table) {
                    DB::statement("DELETE FROM `{$table}`");
                }
                foreach ($names as $table) {
                    $stage = $this->stageTable($table);
                    $cols = $this->tableMeta($table)['columns'];
                    $colSql = implode(',', array_map(fn ($c) => "`{$c}`", $cols));
                    DB::statement("INSERT INTO `{$table}` ({$colSql}) SELECT {$colSql} FROM `{$stage}`");
                }
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // 5) بعد النجاح: ضبط عدّادات PK وحذف الجداول المرحلية
        foreach ($names as $table) {
            $meta = $this->tableMeta($table);
            $this->resetAutoIncrement($table, $meta['pk'] ?? null);
        }
        $this->dropStaging($names);

        return $stageCounts;
    }

    /**
     * فحص المراجع المكسورة بين الجداول المنشورة (يعيد قائمة أخطاء فارغة إن سلمت).
     *
     * @return string[]
     */
    protected function validateStageForeignKeys(array $names): array
    {
        $errors = [];
        $place = implode(',', array_fill(0, count($names), '?'));
        $constraints = DB::select(
            "SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
               AND TABLE_NAME IN ({$place})",
            $names
        );

        foreach ($constraints as $fk) {
            $child = $fk->TABLE_NAME;
            $parent = $fk->REFERENCED_TABLE_NAME;
            if (!in_array($parent, $names, true)) {
                continue; // الجدول الأب غير داخل في هذه الدفعة — يُترك كما هو
            }
            $stageChild = $this->stageTable($child);
            $stageParent = $this->stageTable($parent);
            $col = $fk->COLUMN_NAME;
            $refCol = $fk->REFERENCED_COLUMN_NAME;

            $orphans = (int) DB::table($stageChild . ' as c')
                ->leftJoin($stageParent . ' as p', "p.{$refCol}", '=', "c.{$col}")
                ->whereNotNull("c.{$col}")
                ->whereNull("p.{$refCol}")
                ->count();

            if ($orphans > 0) {
                $errors[] = "مراجع مكسورة في «{$child}.{$col}» تشير إلى «{$parent}.{$refCol}»: {$orphans} صف";
            }
        }

        return $errors;
    }

    /**
     * فحص توازن كل قيد يومية في الجداول المرحلية (مجموع المدين = مجموع الدائن).
     *
     * @return string[]
     */
    protected function validateStageJournalBalance(array $names): array
    {
        foreach (['journal_entries', 'journal_entry_lines'] as $required) {
            if (!in_array($required, $names, true)) {
                return []; // الجدولان غير داخلين في الدفعة — لا فحص
            }
        }

        $stageLines = $this->stageTable('journal_entry_lines');
        $stageEntries = $this->stageTable('journal_entries');
        $lineCols = $this->tableMeta('journal_entry_lines')['columns'];

        if (!in_array('localDebit', $lineCols, true) || !in_array('localCredit', $lineCols, true)) {
            return [];
        }

        $errors = [];

        $orphanLines = (int) DB::table($stageLines . ' as l')
            ->leftJoin($stageEntries . ' as e', 'e.entryID', '=', 'l.entryID')
            ->whereNull('e.entryID')
            ->count();
        if ($orphanLines > 0) {
            $errors[] = "سطور قيود بلا قيد رئيسي في البيانات المرحلية: {$orphanLines} سطر";
        }

        $unbalanced = DB::select(
            "SELECT l.entryID, SUM(l.localDebit) AS d, SUM(l.localCredit) AS c
             FROM `{$stageLines}` l
             GROUP BY l.entryID
             HAVING ABS(COALESCE(SUM(l.localDebit), 0) - COALESCE(SUM(l.localCredit), 0)) > 0.01"
        );

        if (!empty($unbalanced)) {
            $sample = implode(',', array_map(fn ($r) => $r->entryID, array_slice($unbalanced, 0, 5)));
            $errors[] = 'قيود غير متوازنة في البيانات المرحلية: ' . count($unbalanced) . " قيد (مثل: {$sample})";
        }

        return $errors;
    }

    protected function safeClear(string $table): void
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            throw new RuntimeException("اسم جدول غير صالح: {$table}");
        }
        // DELETE وليس TRUNCATE: TRUNCATE يرفض على الجداول المرجَعة بقيود FK
        // حتى مع FOREIGN_KEY_CHECKS=0 (سلوك MySQL/MariaDB الثابت).
        DB::statement("DELETE FROM `{$table}`");
    }

    /**
     * ضبط عدّاد الـ PK بعد الاستيراد (بديل إعادة التهيئة التلقائية في TRUNCATE).
     */
    protected function resetAutoIncrement(string $table, ?string $pk): void
    {
        if ($pk === null) {
            return;
        }
        $max = DB::table($table)->max($pk);
        $next = ((int) ($max ?? 0)) + 1;
        DB::statement("ALTER TABLE `{$table}` AUTO_INCREMENT = {$next}");
    }

    // ─────────────────────────────────────────────────────────
    // تحقق وعدّ
    // ─────────────────────────────────────────────────────────

    /**
     * فحص مسبق (Preflight) قبل أي عملية مزامنة — لا يكتب أي بيانات.
     *
     * @param  array<int, array{name:string, columns?:string[], pk?:?string}> $tables
     * @return array{ok:bool, errors:string[], tables:string[]}
     */
    public function preflight(array $tables): array
    {
        $errors = [];
        $checked = [];

        foreach ($tables as $meta) {
            $table = (string) ($meta['name'] ?? '');
            if ($table === '' || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                $errors[] = "اسم جدول غير صالح: {$table}";
                continue;
            }
            if (!Schema::hasTable($table)) {
                $errors[] = "الجدول «{$table}» غير موجود في قاعدة الهدف.";
                continue;
            }
            try {
                if (!empty($meta['columns'])) {
                    $this->assertSchemaMatches($meta);
                }
                $checked[] = $table;
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }

        return [
            'ok'     => empty($errors),
            'errors' => $errors,
            'tables' => $checked,
        ];
    }

    /**
     * مزامنة تفاضلية (upsert) لدفعة واحدة داخل معاملة.
     * عند dryRun=true يحسب ما سيُدرج/يُحدَّث دون تعديل القاعدة.
     *
     * @param  string[] $columns
     * @param  array<int, array<int, mixed>> $rows
     * @return array{table:string, dry_run:bool, total:int, would_insert:int, would_update:int}
     */
    public function upsertBatch(string $table, array $columns, array $rows, bool $dryRun = false): array
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            throw new RuntimeException("اسم جدول غير صالح: {$table}");
        }
        if (empty($rows)) {
            return ['table' => $table, 'dry_run' => $dryRun, 'total' => 0, 'would_insert' => 0, 'would_update' => 0];
        }

        $meta = $this->tableMeta($table);
        $pk = $meta['pk'] ?? null;
        if ($pk === null || !in_array($pk, $columns, true)) {
            throw new RuntimeException("المزامنة التفاضلية تتطلب مفتاحاً أساسياً مفرداً للجدول «{$table}».");
        }

        $records = [];
        $pkValues = [];
        $pkIndex = array_search($pk, $columns, true);

        foreach ($rows as $row) {
            if (count($row) !== count($columns)) {
                throw new RuntimeException("عدم تطابق عدد الأعمدة مع صف البيانات في الجدول «{$table}».");
            }
            $assoc = array_combine($columns, $row);
            $records[] = $assoc;
            if ($pkIndex !== false && isset($row[$pkIndex])) {
                $pkValues[] = $row[$pkIndex];
            }
        }

        $existingCount = empty($pkValues)
            ? 0
            : (int) DB::table($table)->whereIn($pk, $pkValues)->count();

        $total = count($records);
        $wouldUpdate = min($existingCount, $total);
        $wouldInsert = max(0, $total - $wouldUpdate);

        if (!$dryRun) {
            $updateCols = array_values(array_filter($columns, fn ($c) => $c !== $pk));
            DB::transaction(function () use ($table, $records, $pk, $updateCols) {
                DB::table($table)->upsert($records, [$pk], $updateCols);
            });
        }

        return [
            'table'        => $table,
            'dry_run'      => $dryRun,
            'total'        => $total,
            'would_insert' => $wouldInsert,
            'would_update' => $wouldUpdate,
        ];
    }

    /**
     * التحقق الكامل من الجداول المرحلية في وضع المحاكاة (dry-run) دون النشر.
     *
     * @return array{ok:bool, errors:string[], counts:array<string,int>}
     */
    public function validateStagingDryRun(array $tables, array $expectedCounts = []): array
    {
        $names = array_values(array_filter(array_map(
            fn ($t) => is_array($t) ? ($t['name'] ?? null) : $t,
            $tables
        )));

        $errors = [];
        $stageCounts = [];

        foreach ($names as $table) {
            $stage = $this->stageTable($table);
            $count = (int) DB::table($stage)->count();
            $stageCounts[$table] = $count;
            if (array_key_exists($table, $expectedCounts) && $count !== (int) $expectedCounts[$table]) {
                $errors[] = "عدّ الصفوف غير مطابق للجدول «{$table}»: المتوقع {$expectedCounts[$table]} والفعلي {$count}";
            }
        }

        $errors = array_merge($errors, $this->validateStageForeignKeys($names));
        $errors = array_merge($errors, $this->validateStageJournalBalance($names));

        return [
            'ok'     => empty($errors),
            'errors' => $errors,
            'counts' => $stageCounts,
        ];
    }

    public function localCounts(array $tableNames): array
    {
        $counts = [];
        foreach ($tableNames as $name) {
            $counts[$name] = (int) DB::table($name)->count();
        }
        return $counts;
    }

    public function cleanupSession(string $sessionDir): void
    {
        if (!is_dir($sessionDir)) {
            return;
        }
        $this->rrmdir($sessionDir);
    }

    protected function rrmdir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $item) {
            if (is_dir($item)) {
                $this->rrmdir($item);
            } else {
                @unlink($item);
            }
        }
        @rmdir($dir);
    }
}
