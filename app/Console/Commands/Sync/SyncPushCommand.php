<?php

namespace App\Console\Commands\Sync;

use App\Models\SyncLog;
use App\Services\Sync\SyncDumpService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * php artisan sync:push --host=https://client.infinityfreeapp.com --token=...
 *
 * يدفع بيانات النسخة المحلية إلى النسخة السحابية (استبدال كامل للبيانات):
 *   تصدير PHP-native → تقسيم لأجزاء → رفع → استيراد متدرّج → تحقق عدّ.
 * مصدر الحقيقة بعد الدفع = البيانات المحلية (الكلمود الاستضافت مجانية
 * لا تسمح باتصال MySQL مباشر، فالنقل كله عبر نقاط HTTP في التطبيق نفسه).
 */
class SyncPushCommand extends Command
{
    protected $signature   = 'sync:push
                            {--host= : رابط النسخة السحابية (بدون /sync)}
                            {--token= : قيمة SYNC_TOKEN للنسخة السحابية}
                            {--only= : قائمة جداول مفصولة بفواصل (اختياري — للدفع الجزئي)}
                            {--force : لا تطلب تأكيداً}';

    protected $description = 'دفع بيانات النسخة المحلية إلى النسخة السحابية (استبدال كامل)';

    public function handle(SyncDumpService $dump): int
    {
        $host  = rtrim($this->option('host') ?: config('sync.push_host', ''), '/');
        $token = $this->option('token') ?: config('sync.token');
        $only  = $this->option('only') ? array_map('trim', explode(',', $this->option('only'))) : null;

        if ($host === '' || !$token) {
            $this->error('حدد --host و --token (أو اضبط SYNC_HOST في .env)');
            return self::FAILURE;
        }

        $tables = $dump->syncableTables($only);
        $this->info('الجداول المزامَنة: ' . count($tables));

        $counts = $dump->localCounts(array_keys($tables));
        $totalRows = array_sum($counts);
        $this->info('إجمالي الصفوف المراد دفعها: ' . number_format($totalRows));
        foreach ($counts as $table => $count) {
            if ($count > 0) {
                $this->line(sprintf('  %-35s %s', $table, number_format($count)));
            }
        }

        if (!$this->option('force') && !$this->confirm('سيتم استبدال كل بيانات النسخة السحابية بهذه البيانات. متابعة؟')) {
            return self::FAILURE;
        }

        $syncId = bin2hex(random_bytes(6));
        $workDir = rtrim(config('sync.disk'), '/') . '/local-push-' . $syncId;
        if (!is_dir($workDir)) {
            mkdir($workDir, 0755, true);
        }

        $log = SyncLog::create([
            'direction' => 'push', 'instance' => config('sync.instance_label'),
            'peer' => $host . ' (' . $syncId . ')', 'status' => 'running',
            'total_rows' => $totalRows, 'table_counts' => $counts, 'started_at' => now(),
        ]);

        try {
            // 1) التصدير
            $this->info('1/5 تصدير البيانات (PHP-native)...');
            $t0 = microtime(true);
            $state = [];
            $dump->exportToFile($workDir . '/sync.qsync', 0, $state, $only);
            $file = $workDir . '/sync.qsync';
            $bytes = filesize($file);
            $this->info(sprintf('   حجم الملف: %s | الصفوف: %s | الزمن: %.1fs',
                $this->humanBytes($bytes), number_format($state['total_rows']), microtime(true) - $t0));

            // 2) حساب أجزاء الرفع (تدفقياً من الملف نفسه — بلا نسخة ثانية على القرص)
            $this->info('2/5 تجهيز الأجزاء (بلا نسخة إضافية على القرص)...');
            $partBytes = (int) config('sync.part_bytes');
            $fileSize = filesize($file);
            $partsCount = (int) max(1, ceil($fileSize / $partBytes));
            $checksum = hash_file('sha256', $file);
            $partChecksums = [];
            $fp = fopen($file, 'rb');
            while (($data = fread($fp, $partBytes)) !== false && $data !== '') {
                $partChecksums[] = hash('sha256', $data);
            }
            fclose($fp);
            $this->info("   عدد الأجزاء: {$partsCount}");

            // 3) الاتصال والرفع (مقاطع تُقرأ من الملف مباشرة)
            $this->info('3/5 رفع الأجزاء إلى السحابة...');
            $ping = $this->httpJson('GET', "{$host}/sync/ping", $token);
            if (empty($ping['ok'])) {
                throw new \RuntimeException('فشل الاتصال بالنسخة السحابية (تحقق من الرابط وSYNC_ENABLE وSYNC_TOKEN)');
            }
            $bar = $this->output->createProgressBar($partsCount);
            $bar->start();
            $fp = fopen($file, 'rb');
            for ($i = 0; $i < $partsCount; $i++) {
                fseek($fp, $i * $partBytes);
                $data = fread($fp, $partBytes);
                $this->httpJson('POST', "{$host}/sync/part?sync_id={$syncId}&index={$i}&sha256={$partChecksums[$i]}",
                    $token, $data, 'application/octet-stream');
                $bar->advance();
            }
            fclose($fp);
            $bar->finish();
            $this->newLine();
            // الملف المحلي لم يعد ضرورياً — حذفه فوراً لتوفير القرص
            @unlink($file);

            // 4) إنهاء الرفع + الاستيراد المتدرّج
            $this->info('4/5 إنهاء الرفع واستيراد متدرّج على السحابة...');
            $this->httpJson('POST', "{$host}/sync/commit", $token, json_encode([
                'sync_id'        => $syncId,
                'checksum'       => $checksum,
                'bytes'          => $fileSize,
                'parts'          => $partsCount,
                'part_checksums' => $partChecksums,
            ], JSON_UNESCAPED_UNICODE), 'application/json');

            $step = 0;
            $importT0 = microtime(true);
            do {
                $step++;
                $result = $this->httpJson('POST', "{$host}/sync/import-step", $token,
                    json_encode(['sync_id' => $syncId]), 'application/json');
                if ($result['done']) {
                    break;
                }
                $this->line(sprintf('   [%d/%d] %s — %s صف في %.1fs',
                    $result['progress']['tables_done'] ?? 0, $result['progress']['tables_total'] ?? 0,
                    $result['table'] ?? '(تنظيم)', number_format($result['rows'] ?? 0),
                    microtime(true) - $importT0));
                $importT0 = microtime(true);
            } while (true);

            // 5) تحقق العدّ (للجداول المضغوطة فقط)
            $this->info('5/5 تحقق العدّ...');
            $remoteCounts = $this->httpJson('GET', "{$host}/sync/counts", $token)['counts'];
            $diff = [];
            foreach ($counts as $table => $count) {
                if (($remoteCounts[$table] ?? -1) !== $count) {
                    $diff[$table] = ['local' => $count, 'remote' => $remoteCounts[$table] ?? null];
                }
            }

            $log->update([
                'status' => empty($diff) ? 'completed' : 'completed_with_diff',
                'file_bytes' => $fileSize,
                'checksum' => $checksum,
                'verified_diff' => $diff ?: null,
                'finished_at' => now(),
            ]);

            $dump->cleanupSession($workDir);

            if (empty($diff)) {
                $this->info('✔ المزامنة اكتملت: العدّ مطابق 100% بين النسختين');
            } else {
                $this->warn('⚠ اكتملت مع فروق عدّ:');
                foreach ($diff as $table => $d) {
                    $this->line("  {$table}: محلي={$d['local']} سحابي={$d['remote']}");
                }
                return self::FAILURE;
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $log->update(['status' => 'failed', 'message' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()]);
            $this->error('فشل الدفع: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    protected function httpJson(string $method, string $url, string $token, ?string $body = null, string $contentType = 'application/json', int $retries = 3): array
    {
        for ($attempt = 1; $attempt <= $retries; $attempt++) {
            try {
                $ch = curl_init($url);
                $headers = ['X-Sync-Token: ' . $token, 'Accept: application/json'];
                $opts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CUSTOMREQUEST  => $method,
                    CURLOPT_HTTPHEADER     => $headers,
                    CURLOPT_TIMEOUT        => 0,
                    CURLOPT_CONNECTTIMEOUT => 20,
                ];
                if ($body !== null) {
                    $opts[CURLOPT_POSTFIELDS] = $body;
                    $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: ' . $contentType;
                    $opts[CURLOPT_HTTPHEADER][] = 'Expect:';
                }
                curl_setopt_array($ch, $opts);
                $raw = curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $err = curl_error($ch);
                curl_close($ch);

                if ($raw === false) {
                    throw new \RuntimeException("خطأ شبكة: {$err}");
                }
                $decoded = json_decode($raw, true);
                if ($status >= 400) {
                    throw new \RuntimeException("HTTP {$status}: " . mb_substr($raw, 0, 300));
                }
                return $decoded ?? [];
            } catch (\Throwable $e) {
                if ($attempt >= $retries) {
                    throw $e;
                }
                sleep(2 * $attempt);
            }
        }
        throw new \RuntimeException('unreachable');
    }

    protected function humanBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $v = $bytes;
        while ($v >= 1024 && $i < count($units) - 1) {
            $v /= 1024;
            $i++;
        }
        return sprintf('%.1f%s', $v, $units[$i]);
    }
}
