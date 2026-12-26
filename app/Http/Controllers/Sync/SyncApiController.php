<?php

namespace App\Http\Controllers\Sync;

use App\Http\Controllers\Controller;
use App\Models\SyncLog;
use App\Services\Sync\SyncDumpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * نقاط مزامنة البيانات (تعمل على النسخة السحابية/المستهدفة).
 *
 * آمنة زمنياً: كل طلب ينفّذ شوطاً محدود الزمن ثم يعيد التقدم،
 * لتناسب حدود max_execution_time على الاستضافة المجانية.
 * محمية بواسطة EnsureSyncToken (X-Sync-Token).
 *
 * مسار الدفع (من المحلي):
 *   ping → part×N → commit → import-step×N → counts
 * مسار السحب (من المحلي):
 *   export-meta×N → export-part×N (يتجمّع محلياً)
 */
class SyncApiController extends Controller
{
    public function __construct(protected SyncDumpService $dump)
    {
    }

    // ─────────────────────────────────────────────────────────
    // الدفع: استقبال
    // ─────────────────────────────────────────────────────────

    public function ping(): JsonResponse
    {
        return response()->json([
            'ok'               => true,
            'app'              => config('app.name'),
            'instance'         => config('sync.instance_label'),
            'now'              => now()->toIso8601String(),
            'max_part_mb'      => (int) config('sync.part_bytes') / 1024 / 1024,
            'export_budget'    => (int) config('sync.export_time_budget'),
            'import_budget'    => (int) config('sync.import_time_budget'),
        ]);
    }

    /**
     * استقبال جزء واحد من ملف المزامنة (body خام ثنائي).
     */
    public function part(Request $request): JsonResponse
    {
        $request->validate([
            'sync_id'    => ['required', 'regex:/^[a-f0-9]{12}$/'],
            'index'      => ['required', 'integer', 'min:0', 'max:100000'],
            'sha256'     => ['required', 'regex:/^[a-f0-9]{64}$/'],
        ]);

        $payload = $request->getContent();
        if ($payload === '' || strlen($payload) > config('sync.part_bytes') * 2) {
            return response()->json(['message' => 'حجم الجزء غير صالح'], 422);
        }

        $expectedSha = $request->input('sha256');
        if (!hash_equals(hash('sha256', $payload), $expectedSha)) {
            return response()->json(['message' => 'تحقق الجزء فشل (sha256)'], 422);
        }

        $dir = $this->pushSessionDir($request->input('sync_id'));
        if (!is_dir($dir . '/parts')) {
            mkdir($dir . '/parts', 0755, true);
        }

        file_put_contents(
            sprintf('%s/part_%06d.bin', $dir . '/parts', (int) $request->input('index')),
            $payload
        );

        return response()->json([
            'received' => true,
            'index'    => (int) $request->input('index'),
            'bytes'    => strlen($payload),
        ]);
    }

    /**
     * إنهاء الرفع: تحقق من اكتمال الأجزاء ثم افتح جلسة استيراد.
     */
    public function commit(Request $request): JsonResponse
    {
        $request->validate([
            'sync_id'        => ['required', 'regex:/^[a-f0-9]{12}$/'],
            'checksum'       => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'bytes'          => ['required', 'integer', 'min:1'],
            'parts'          => ['required', 'integer', 'min:1'],
            'part_checksums' => ['required', 'array'],
        ]);

        $syncId = $request->input('sync_id');
        $dir = $this->pushSessionDir($syncId);
        $partsDir = $dir . '/parts';

        // تحقق من كل جزء + الحجم الكلي
        $totalBytes = 0;
        foreach ($request->input('part_checksums') as $i => $sha) {
            $path = sprintf('%s/part_%06d.bin', $partsDir, (int) $i);
            if (!file_exists($path)) {
                return response()->json(['message' => "الجزء {$i} غير موجود — أعد رفعه"], 409);
            }
            $actual = hash_file('sha256', $path);
            if (!hash_equals($sha, $actual)) {
                return response()->json(['message' => "تحقق الجزء {$i} فشل — أعد رفعه"], 409);
            }
            $totalBytes += filesize($path);
        }

        if ($totalBytes !== (int) $request->input('bytes')) {
            return response()->json(['message' => 'الحجم الكلي لا يطابق'], 409);
        }

        // سجل المزامنة (الاستيراد يجري عبر import-step)
        SyncLog::where('peer', 'like', "%{$syncId}%")->where('status', 'importing')->delete();
        SyncLog::create([
            'direction'  => 'push_in',
            'instance'   => config('sync.instance_label'),
            'peer'       => $syncId,
            'status'     => 'importing',
            'file_bytes' => $totalBytes,
            'checksum'   => $request->input('checksum'),
            'started_at' => now(),
        ]);

        return response()->json([
            'ok'       => true,
            'bytes'    => $totalBytes,
            'parts'    => count($request->input('part_checksums')),
            'message'  => 'الرفع مكتمل — ابدأ import-step',
        ]);
    }

    /**
     * خطوة استيراد واحدة: تنظيم (إن لزم) + استيراد جدول/شوط محدود الزمن.
     * كرّر الاستدعاء حتى done=true.
     */
    public function importStep(Request $request): JsonResponse
    {
        $request->validate(['sync_id' => ['required', 'regex:/^[a-f0-9]{12}$/']]);

        $syncId = $request->input('sync_id');
        $dir = $this->pushSessionDir($syncId);

        if (!is_dir($dir . '/parts')) {
            return response()->json(['message' => 'لا توجد جلسة رفع بهذا المعرّف'], 404);
        }

        // قفل استيراد واحد في كل مرة (يمنع تداخل الدفعات على الجداول المرحلية/الحقيقية)
        $lockPath = rtrim(config('sync.disk'), '/') . '/import.lock';
        if (!is_dir(dirname($lockPath))) {
            @mkdir(dirname($lockPath), 0755, true);
        }
        $lockHandle = fopen($lockPath, 'c');
        if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
            if ($lockHandle) {
                fclose($lockHandle);
            }
            return response()->json(['message' => 'يوجد استيراد مزامنة جارٍ بالفعل — أعد المحاولة بعد انتهائه'], 409);
        }

        try {
            return $this->runImportStep($syncId, $dir);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    protected function runImportStep(string $syncId, string $dir): JsonResponse
    {
        $budget = (int) config('sync.import_time_budget', 20);

        // المرحلة 1: تنظيم الأجزاء إلى ملفات جداول (استئنافي + حذف الأجزاء المستهلكة)
        $organizeState = $this->readState($dir, 'organize');
        $organizeState = $this->dump->organizeParts($dir, $budget, $organizeState, true);
        $this->writeState($dir, 'organize', $organizeState);

        if (!$organizeState['done']) {
            return response()->json([
                'done'     => false,
                'phase'    => 'organizing',
                'progress' => ['part' => $organizeState['next_part'], 'leftover_bytes' => strlen($organizeState['leftover'])],
            ]);
        }

        if (empty($organizeState['tables'])) {
            return response()->json(['message' => 'ملف المزامنة لا يحتوي ترويسة جداول صالحة'], 422);
        }

        $tables = $organizeState['tables'];

        // المرحلة 2: استيراد جدول/شوط إلى الجداول المرحلية (لا تُمس البيانات الحقيقية)
        $importState = $this->readState($dir, 'import');
        $importState['tables'] = $tables;

        try {
            $result = $this->dump->importNextTable($dir, $budget, $importState);
            $this->writeState($dir, 'import', $importState);

            $doneTables = count($importState['tables_done'] ?? []);
            $allTables = count($importState['tables'] ?? []);

            if (!$result['done']) {
                return response()->json([
                    'done'     => false,
                    'phase'    => 'importing',
                    'table'    => $result['table'],
                    'rows'     => $result['rows'],
                    'progress' => ['tables_done' => $doneTables, 'tables_total' => $allTables, 'staged' => true],
                ]);
            }

            // المرحلة 3: تحقق ونشر ذرّي داخل معاملة واحدة
            $counts = $this->dump->publishImport($tables, $organizeState['counts'] ?? []);
            $expected = $organizeState['counts'] ?? [];
            $diff = [];
            foreach ($counts as $table => $count) {
                $want = (int) ($expected[$table] ?? -1);
                if ($want !== -1 && $count !== $want) {
                    $diff[$table] = ['expected' => $want, 'actual' => $count];
                }
            }

            $status = empty($diff) ? 'completed' : 'completed_with_diff';
            SyncLog::where('peer', $syncId)->where('status', 'importing')->update([
                'status'        => $status,
                'total_rows'    => array_sum($counts),
                'table_counts'  => $counts,
                'verified_diff' => $diff ?: null,
                'finished_at'   => now(),
            ]);

            $this->dump->cleanupSession($dir);
            @unlink($this->statePath($dir, 'organize'));
            @unlink($this->statePath($dir, 'import'));

            return response()->json([
                'done'      => true,
                'tables'    => $allTables,
                'counts'    => $counts,
                'diff'      => $diff,
                'footer_rows' => $organizeState['total_rows'],
                'message'   => empty($diff)
                    ? 'الاستيراد مكتمل والتحقق مطابق 100%'
                    : 'الاستيراد اكتمل لكن هناك فروق عدّ — راجع diff',
            ]);
        } catch (\Throwable $e) {
            // أي فشل: البيانات الحقيقية لم تُمس — ننظف المرحلي ونوقف الاستيراد ونبلغ السبب
            $this->dump->dropStaging($tables);
            @unlink($this->statePath($dir, 'import'));

            SyncLog::where('peer', $syncId)->where('status', 'importing')->update([
                'status'        => 'failed',
                'verified_diff' => ['error' => $e->getMessage()],
                'finished_at'   => now(),
            ]);

            return response()->json([
                'done'    => false,
                'error'   => $e->getMessage(),
                'message' => 'فشل الاستيراد ولم تُمس بيانات النسخة الحالية: ' . $e->getMessage(),
            ], 422);
        }
    }

    /**
     * عدّ صفوف الجداول المزامَنة (للتحقق بعد الدفع).
     */
    public function counts(): JsonResponse
    {
        $tables = $this->dump->syncableTables();
        return response()->json(['counts' => $this->dump->localCounts(array_keys($tables))]);
    }

    // ─────────────────────────────────────────────────────────
    // السحب: توليد وتنزيل نسخة من هذه النسخة
    // ─────────────────────────────────────────────────────────

    /**
     * ابدأ/واصل توليد ملف تصدير (استئنافي بالزمن). كرّر حتى done=true.
     */
    public function exportMeta(Request $request, string $session): JsonResponse
    {
        if (!preg_match('/^[a-f0-9]{12}$/', $session)) {
            return response()->json(['message' => 'معرّف جلسة غير صالح'], 422);
        }

        $dir = $this->exportSessionDir($session);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $stateFile = $dir . '/export.state.json';
        $state = file_exists($stateFile) ? json_decode(file_get_contents($stateFile), true) : [];

        $budget = (int) config('sync.export_time_budget', 20);
        $state = $this->dump->exportToFile($dir . '/export.qsync', $budget, $state);
        file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE));

        $response = ['done' => (bool) $state['done'], 'bytes' => (int) $state['bytes'], 'total_rows' => (int) $state['total_rows']];

        if ($state['done']) {
            $path = $dir . '/export.qsync';
            $response['checksum'] = hash_file('sha256', $path);
            $response['part_bytes'] = (int) config('sync.part_bytes');
            $response['parts'] = (int) ceil(filesize($path) / config('sync.part_bytes'));
        }

        return response()->json($response);
    }

    /**
     * تنزيل جزء بايت من ملف التصدير الجاهز.
     */
    public function exportPart(Request $request, string $session, int $index): \Symfony\Component\HttpFoundation\Response|JsonResponse
    {
        if (!preg_match('/^[a-f0-9]{12}$/', $session)) {
            return response()->json(['message' => 'معرّف جلسة غير صالح'], 422);
        }

        $path = $this->exportSessionDir($session) . '/export.qsync';
        if (!file_exists($path)) {
            return response()->json(['message' => 'لا يوجد ملف تصدير لهذه الجلسة'], 404);
        }

        $partBytes = (int) config('sync.part_bytes');
        $total = filesize($path);
        $parts = (int) ceil($total / $partBytes);
        if ($index < 0 || $index >= $parts) {
            return response()->json(['message' => 'رقم الجزء خارج المدى'], 422);
        }

        $offset = $index * $partBytes;
        $length = min($partBytes, $total - $offset);

        // إرسال مقطع بايتات دقيق (بلا قراءة كامل الملف في الذاكرة)
        return response()->streamDownload(function () use ($path, $offset, $length) {
            $fp = fopen($path, 'rb');
            fseek($fp, $offset);
            echo fread($fp, $length);
            fclose($fp);
        }, "export_part_{$index}.bin", [
            'Content-Type' => 'application/octet-stream',
            'X-Part-Bytes' => (string) $length,
        ]);
    }

    /**
     * حذف جلسة تصدير بعد اكتمال السحب (تنظيف القرص).
     */
    public function exportCleanup(Request $request, string $session): JsonResponse
    {
        if (!preg_match('/^[a-f0-9]{12}$/', $session)) {
            return response()->json(['message' => 'معرّف جلسة غير صالح'], 422);
        }
        $this->dump->cleanupSession($this->exportSessionDir($session));
        return response()->json(['ok' => true]);
    }

    // ─────────────────────────────────────────────────────────
    // أدوات
    // ─────────────────────────────────────────────────────────

    protected function pushSessionDir(string $syncId): string
    {
        return rtrim(config('sync.disk'), '/') . '/push-' . $syncId;
    }

    protected function exportSessionDir(string $session): string
    {
        return rtrim(config('sync.disk'), '/') . '/export-' . $session;
    }

    protected function cacheKey(string $syncId, string $phase): string
    {
        return 'sync.import.' . $syncId . '.' . $phase;
    }

    // حالة الخطوات في ملف داخل مجلد الجلسة مع قفل (لا تعتمد على الكاش القابل للضياع)
    protected function statePath(string $dir, string $phase): string
    {
        return $dir . '/state_' . $phase . '.json';
    }

    protected function readState(string $dir, string $phase): array
    {
        $path = $this->statePath($dir, $phase);
        if (!file_exists($path)) {
            return [];
        }
        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return [];
        }
        try {
            flock($fp, LOCK_SH);
            $raw = stream_get_contents($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        $decoded = json_decode($raw ?: '', true);
        return is_array($decoded) ? $decoded : [];
    }

    protected function writeState(string $dir, string $phase, array $state): void
    {
        $path = $this->statePath($dir, $phase);
        $raw = json_encode($state, JSON_UNESCAPED_UNICODE);
        $fp = @fopen($path, 'wb');
        if (!$fp) {
            throw new \RuntimeException('تعذر حفظ حالة الاستيراد على القرص');
        }
        try {
            flock($fp, LOCK_EX);
            fwrite($fp, $raw);
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
