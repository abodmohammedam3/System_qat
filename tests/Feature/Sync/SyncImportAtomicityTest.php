<?php

namespace Tests\Feature\Sync;

use App\Services\Sync\SyncDumpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * المرحلة 4 — جسر البيانات:
 * الاستيراد إلى جداول مرحلية ثم نشر ذرّي داخل معاملة واحدة،
 * مع رفض الملفات التالفة/المختلفة المخطط/المخالفة للقيود قبل لمس البيانات الحقيقية.
 */
class SyncImportAtomicityTest extends TestCase
{
    use RefreshDatabase;

    protected SyncDumpService $dump;
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dump = app(SyncDumpService::class);
        $this->root = sys_get_temp_dir() . '/qat-sync-atomic-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
        parent::tearDown();
    }

    // ──────────────────────────────────────────────
    // أدوات مساعدة
    // ──────────────────────────────────────────────

    protected function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    protected function seedCoin(int $id, string $name, string $code): void
    {
        DB::table('coins')->insert([
            'coinsID'          => $id,
            'coinsName'        => $name,
            'coinsCode'        => $code,
            'coinsExchangeRate'=> 1,
            'coinsSystem'      => 0,
            'is_active'        => 1,
        ]);
    }

    protected function coinTemplate(int $id, string $name, string $code): array
    {
        $this->seedCoin($id, $name, $code);
        $row = (array) DB::table('coins')->where('coinsID', $id)->first();
        DB::table('coins')->where('coinsID', $id)->delete();
        return $row;
    }

    protected function entryTemplate(): array
    {
        DB::table('journal_entries')->insert([
            'entryNo' => 9001, 'entryDate' => '2026-01-01', 'description2' => 'قيد قالب', 'totalAmount' => 0,
        ]);
        $row = (array) DB::table('journal_entries')->where('entryNo', 9001)->first();
        DB::table('journal_entries')->where('entryNo', 9001)->delete();
        return $row;
    }

    protected function ensureAccount(): int
    {
        if (!DB::table('characcount')->where('accountID', 1)->exists()) {
            DB::table('characcount')->insert([
                'accountID' => 1, 'accCode' => '1000', 'accName' => 'حساب اختبار', 'accLevel' => 1, 'nature' => 1,
            ]);
        }
        return 1;
    }

    protected function lineTemplate(): array
    {
        $this->ensureAccount();
        $entryId = DB::table('journal_entries')->insertGetId([
            'entryNo' => 9002, 'entryDate' => '2026-01-01', 'description2' => 'قيد قالب', 'totalAmount' => 0,
        ]);
        DB::table('journal_entry_lines')->insert([
            'entryID' => $entryId, 'accountID' => 1, 'localDebit' => 0, 'localCredit' => 0,
        ]);
        $row = (array) DB::table('journal_entry_lines')->where('entryID', $entryId)->first();
        DB::table('journal_entry_lines')->where('entryID', $entryId)->delete();
        DB::table('journal_entries')->where('entryID', $entryId)->delete();
        return $row;
    }

    /**
     * يبني جلسة استيراد (header.json + ملفات جداول) من صفوف جاهزة.
     *
     * @param array<int,string> $tableNames
     * @param array<string,array<int,array<string,mixed>>> $rowsByTable
     */
    protected function buildSession(string $dir, array $tableNames, array $rowsByTable): array
    {
        $all = $this->dump->syncableTables();
        $metas = [];
        foreach ($tableNames as $name) {
            $metas[] = $all[$name];
        }

        mkdir($dir . '/tables', 0755, true);
        file_put_contents($dir . '/header.json', json_encode([
            'qsync' => 1, 'created_at' => now()->toIso8601String(), 'tables' => $metas,
        ], JSON_UNESCAPED_UNICODE));

        $counts = [];
        foreach ($metas as $meta) {
            $name = $meta['name'];
            $rows = $rowsByTable[$name] ?? [];
            $counts[$name] = count($rows);
            if (empty($rows)) {
                continue;
            }
            $values = array_map(
                fn (array $row) => array_map(fn ($c) => $row[$c] ?? null, $meta['columns']),
                $rows
            );
            $line = json_encode(['table' => $name, 'columns' => $meta['columns'], 'rows' => $values], JSON_UNESCAPED_UNICODE);
            file_put_contents($dir . '/tables/' . $name . '.jsonl', $line . "\n");
        }

        return $metas;
    }

    protected function importAllIntoStage(string $dir): array
    {
        $state = ['tables' => null];
        do {
            $result = $this->dump->importNextTable($dir, 0, $state);
        } while (!$result['done']);
        return $state;
    }

    protected function stageExists(string $table): bool
    {
        return DB::selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$this->dump->stageTable($table)]
        )->c > 0;
    }

    // ──────────────────────────────────────────────
    // الاختبارات
    // ──────────────────────────────────────────────

    public function test_import_stages_data_and_publish_swaps_atomically(): void
    {
        $this->seedCoin(1, 'قديم', 'OLD');

        $template = $this->coinTemplate(2, 'جديد', 'NEW');
        $dir = $this->root . '/ok';
        $metas = $this->buildSession($dir, ['coins'], ['coins' => [$template]]);

        $this->importAllIntoStage($dir);

        // قبل النشر: البيانات الحقيقية كما هي والمرحلية تحمل الجديد
        $this->assertSame('OLD', DB::table('coins')->where('coinsID', 1)->value('coinsCode'));
        $this->assertNull(DB::table('coins')->where('coinsID', 2)->first());
        $this->assertTrue($this->stageExists('coins'));

        $published = $this->dump->publishImport($metas, ['coins' => 1]);

        $this->assertSame(['coins' => 1], $published);
        $this->assertNull(DB::table('coins')->where('coinsID', 1)->first());
        $this->assertSame('NEW', DB::table('coins')->where('coinsID', 2)->value('coinsCode'));
        $this->assertFalse($this->stageExists('coins'));
    }

    public function test_duplicate_primary_key_aborts_import_and_target_stays_intact(): void
    {
        $this->seedCoin(1, 'قديم', 'OLD');
        $template = $this->coinTemplate(2, 'جديد', 'NEW');

        $dir = $this->root . '/dup';
        $this->buildSession($dir, ['coins'], ['coins' => [$template, $template]]);

        try {
            $this->importAllIntoStage($dir);
            $this->fail('يجب أن يفشل الاستيراد عند وجود مفاتيح مكررة');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('فشل إدراج صفوف', $e->getMessage());
        }

        // البيانات الحقيقية لم تُمس
        $this->assertSame('OLD', DB::table('coins')->where('coinsID', 1)->value('coinsCode'));
        $this->assertSame(1, DB::table('coins')->count());

        // بعد التنظيف لا تبقى جداول مرحلية
        $this->dump->dropStaging([['name' => 'coins']]);
        $this->assertFalse($this->stageExists('coins'));
    }

    public function test_schema_mismatch_is_rejected_before_any_write(): void
    {
        $this->seedCoin(1, 'قديم', 'OLD');
        $template = $this->coinTemplate(2, 'جديد', 'NEW');

        $dir = $this->root . '/schema';
        $metas = $this->buildSession($dir, ['coins'], ['coins' => [$template]]);
        // نضيف عموداً وهمياً إلى ترويسة المصدر (اختلاف مخطط)
        $metas[0]['columns'][] = 'ghost_column';
        file_put_contents($dir . '/header.json', json_encode([
            'qsync' => 1, 'created_at' => now()->toIso8601String(), 'tables' => $metas,
        ], JSON_UNESCAPED_UNICODE));

        try {
            $this->importAllIntoStage($dir);
            $this->fail('يجب رفض اختلاف المخطط');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('اختلاف مخطط الجدول', $e->getMessage());
        }

        $this->assertSame('OLD', DB::table('coins')->where('coinsID', 1)->value('coinsCode'));
        $this->assertFalse($this->stageExists('coins'));
    }

    public function test_publish_rejects_count_mismatch_and_keeps_original_data(): void
    {
        $this->seedCoin(1, 'قديم', 'OLD');
        $template = $this->coinTemplate(2, 'جديد', 'NEW');

        $dir = $this->root . '/count';
        $metas = $this->buildSession($dir, ['coins'], ['coins' => [$template]]);
        $this->importAllIntoStage($dir);

        try {
            $this->dump->publishImport($metas, ['coins' => 5]);
            $this->fail('يجب رفض فرق العدّ');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('فرق عدّ', $e->getMessage());
        }

        $this->assertSame('OLD', DB::table('coins')->where('coinsID', 1)->value('coinsCode'));
        $this->assertNull(DB::table('coins')->where('coinsID', 2)->first());
        $this->dump->dropStaging($metas);
    }

    public function test_publish_rejects_broken_foreign_keys(): void
    {
        $coin = $this->coinTemplate(7, 'ريال', 'YER');
        $entry = $this->entryTemplate();
        $entry['entryID'] = 500;
        $entry['entryNo'] = 500;

        $line = $this->lineTemplate();
        $line['entryID'] = 999;       // قيد غير موجود
        $line['accountID'] = 1;
        $line['coinsID'] = 7;
        $line['localDebit'] = 10;
        $line['localCredit'] = 0;

        $originalLine = $this->lineTemplate();
        $originalEntry = $this->entryTemplate();
        DB::table('journal_entries')->insert($originalEntry);
        DB::table('journal_entry_lines')->insert([
            'entryID' => $originalEntry['entryID'], 'accountID' => 1,
            'localDebit' => 5, 'localCredit' => 5,
        ]);

        $dir = $this->root . '/fk';
        $metas = $this->buildSession($dir, ['coins', 'journal_entries', 'journal_entry_lines'], [
            'coins' => [$coin],
            'journal_entries' => [$entry],
            'journal_entry_lines' => [$line],
        ]);
        $this->importAllIntoStage($dir);

        try {
            $this->dump->publishImport($metas, ['coins' => 1, 'journal_entries' => 1, 'journal_entry_lines' => 1]);
            $this->fail('يجب رفض المراجع المكسورة');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('مراجع مكسورة', $e->getMessage());
        }

        // البيانات الأصلية للقيود باقية
        $this->assertNotNull(DB::table('journal_entries')->where('entryID', $originalEntry['entryID'])->first());
        $this->assertNull(DB::table('journal_entries')->where('entryID', 500)->first());
        $this->dump->dropStaging($metas);
    }

    public function test_publish_rejects_unbalanced_journal_entries(): void
    {
        $entry = $this->entryTemplate();
        $entry['entryID'] = 600;
        $entry['entryNo'] = 600;

        $baseLine = $this->lineTemplate();
        $debitLine = array_merge($baseLine, ['entryID' => 600, 'accountID' => 1, 'coinsID' => null, 'localDebit' => 100, 'localCredit' => 0]);
        $creditLine = array_merge($baseLine, ['entryID' => 600, 'accountID' => 1, 'coinsID' => null, 'localDebit' => 0, 'localCredit' => 60]);
        $creditLine['entryLineID'] = $baseLine['entryLineID'] + 1000;

        $origEntry = $this->entryTemplate();
        DB::table('journal_entries')->insert($origEntry);
        DB::table('journal_entry_lines')->insert([
            'entryID' => $origEntry['entryID'], 'accountID' => 1, 'localDebit' => 0, 'localCredit' => 0,
        ]);

        $dir = $this->root . '/balance';
        $metas = $this->buildSession($dir, ['journal_entries', 'journal_entry_lines'], [
            'journal_entries' => [$entry],
            'journal_entry_lines' => [$debitLine, $creditLine],
        ]);
        $this->importAllIntoStage($dir);

        try {
            $this->dump->publishImport($metas, ['journal_entries' => 1, 'journal_entry_lines' => 2]);
            $this->fail('يجب رفض القيود غير المتوازنة');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('قيود غير متوازنة', $e->getMessage());
        }

        $this->assertNotNull(DB::table('journal_entries')->where('entryID', $origEntry['entryID'])->first());
        $this->assertNull(DB::table('journal_entries')->where('entryID', 600)->first());
        $this->assertSame(1, DB::table('journal_entry_lines')->count());
        $this->dump->dropStaging($metas);
    }

    public function test_import_step_endpoint_publishes_atomically(): void
    {
        config([
            'sync.enable' => true,
            'sync.token' => 'test-token',
            'sync.disk' => $this->root . '/disk',
        ]);
        @mkdir(config('sync.disk'), 0755, true);

        $this->seedCoin(1, 'قديم', 'OLD');
        $template = $this->coinTemplate(2, 'جديد', 'NEW');

        // ملف تصدير صغير من صف واحد: ترويسة + شوط + تذييل
        $all = $this->dump->syncableTables(['coins']);
        $meta = $all['coins'];
        $rowValues = array_map(fn ($c) => $template[$c] ?? null, $meta['columns']);
        $file = json_encode(['qsync' => 1, 'created_at' => now()->toIso8601String(), 'tables' => [$meta]], JSON_UNESCAPED_UNICODE) . "\n"
            . json_encode(['table' => 'coins', 'columns' => $meta['columns'], 'rows' => [$rowValues]], JSON_UNESCAPED_UNICODE) . "\n"
            . json_encode(['footer' => true, 'counts' => ['coins' => 1], 'total_rows' => 1], JSON_UNESCAPED_UNICODE) . "\n";

        $syncId = substr(bin2hex(random_bytes(8)), 0, 12);
        mkdir(config('sync.disk') . '/push-' . $syncId . '/parts', 0755, true);
        file_put_contents(config('sync.disk') . '/push-' . $syncId . '/parts/part_000000.bin', $file);

        $response = $this->withHeaders(['X-Sync-Token' => 'test-token'])
            ->postJson('/sync/import-step', ['sync_id' => $syncId]);

        $response->assertOk();
        $data = $response->json();
        // الجداول المرحلية فارغة والجداول الحقيقية لم تُمس قبل اكتمال كل الجداول
        $this->assertFalse($data['done'] ?? false);
        $this->assertSame('OLD', DB::table('coins')->where('coinsID', 1)->value('coinsCode'));

        // في جلسة الاختبار كل الجداول فارغة باستثناء coins: نكمل الاستدعاءات حتى النشر
        $guard = 0;
        while (!($response->json('done') ?? false) && $guard++ < 500) {
            $response = $this->withHeaders(['X-Sync-Token' => 'test-token'])
                ->postJson('/sync/import-step', ['sync_id' => $syncId]);
        }

        $response->assertOk();
        $this->assertTrue($response->json('done'));
        $this->assertSame('NEW', DB::table('coins')->where('coinsID', 2)->value('coinsCode'));
        $this->assertNull(DB::table('coins')->where('coinsID', 1)->first());
    }
}
