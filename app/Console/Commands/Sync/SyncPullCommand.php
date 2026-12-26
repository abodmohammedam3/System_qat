<?php

namespace App\Console\Commands\Sync;

use App\Models\SyncLog;
use App\Services\Sync\SyncDumpService;
use Illuminate\Console\Command;

/**
 * php artisan sync:pull --host=https://client.infinityfreeapp.com --token=...
 *
 * يسحب بيانات النسخة السحابية إلى النسخة المحلية (استبدال كامل للبيانات).
 * يُستخدم إذا صارت السحابة مصدر الحقيقة (عمل من مكان آخر ثم العودة).
 */
class SyncPullCommand extends Command
{
    protected $signature   = 'sync:pull
                            {--host= : رابط النسخة السحابية (بدون /sync)}
                            {--token= : قيمة SYNC_TOKEN للنسخة السحابية}
                            {--dry-run : محاكاة وفحص البيانات المرحلية دون استبدال البيانات الحالية}
                            {--preflight : فحص تطابق المخطط فقط دون تنزيل أو كتابة}
                            {--force : لا تطلب تأكيداً}';

    protected $description = 'سحب بيانات النسخة السحابية إلى النسخة المحلية (استبدال كامل)';

    public function handle(SyncDumpService $dump): int
    {
        $host  = rtrim($this->option('host') ?: config('sync.push_host', ''), '/');
        $token = $this->option('token') ?: config('sync.token');

        if ($host === '' || !$token) {
            $this->error('حدد --host و --token');
            return self::FAILURE;
        }

        if ($this->option('preflight')) {
            $this->info('تشغيل الفحص المسبق (preflight) للمخطط فقط...');
            $remoteCounts = $this->httpJson('GET', "{$host}/sync/counts", $token)['counts'] ?? [];
            $tables = array_map(fn ($name) => ['name' => $name], array_keys($remoteCounts));
            $check = $dump->preflight($tables);
            if ($check['ok']) {
                $this->info('✔ الفحص المسبق ناجح: كل الجداول موجودة ومتوافقة (' . count($check['tables']) . ' جدول).');
                return self::SUCCESS;
            }
            foreach ($check['errors'] as $err) {
                $this->error('  - ' . $err);
            }
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if (!$dryRun && !$this->option('force') && !$this->confirm('سيتم استبدال كل البيانات المحلية (عدا الجداول النظامية) ببيانات السحابة. متابعة؟')) {
            return self::FAILURE;
        }

        $session = bin2hex(random_bytes(6));
        $workDir = rtrim(config('sync.disk'), '/') . '/local-pull-' . $session;
        if (!is_dir($workDir)) {
            mkdir($workDir, 0755, true);
        }

        $log = SyncLog::create([
            'direction' => 'pull', 'instance' => config('sync.instance_label'),
            'peer' => $host . ' (' . $session . ')', 'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            // 1) توليد ملف التصدير على السحابة (استئنافي)
            $this->info('1/4 توليد ملف التصدير على السحابة (خطوات متكررة)...');
            do {
                $meta = $this->httpJson('GET', "{$host}/sync/export/{$session}/meta", $token);
                $this->line(sprintf('   %s — الصفوف: %s — الحجم: %s',
                    $meta['done'] ? 'جاهز' : 'قيد التوليد...',
                    number_format($meta['total_rows'] ?? 0), $this->humanBytes($meta['bytes'] ?? 0)));
            } while (!$meta['done']);

            // 2) تنزيل الأجزاء والتحقق
            $this->info('2/4 تنزيل الأجزاء وتجميعها...');
            $target = $workDir . '/sync.qsync';
            $fp = fopen($target, 'wb');
            $bar = $this->output->createProgressBar($meta['parts']);
            $bar->start();
            for ($i = 0; $i < $meta['parts']; $i++) {
                $this->httpDownload("{$host}/sync/export/{$session}/part/{$i}", $token, $fp);
                $bar->advance();
            }
            fclose($fp);
            $bar->finish();
            $this->newLine();

            $checksum = hash_file('sha256', $target);
            if ($checksum !== $meta['checksum']) {
                throw new \RuntimeException('تحقق sha256 للملف المُجمَّع فشل — أعد المحاولة');
            }
            $this->info('   تحقق sha256: مطابق');

            // 3) الاستيراد المحلي (جدول/جدول، بلا حدود زمن CLI)
            $this->info('3/4 استيراد محلي...');
            // تنظيم الملف المُجمَّع (ترويسة + ملفات جداول) ثم الاستيراد المتدرّج
            $organizeState = [];
            do {
                $organizeState = $dump->organizeSingleFile($workDir, $target, 0, $organizeState, (int) config('sync.part_bytes'));
            } while (!$organizeState['done']);

            $state = ['tables' => $organizeState['tables']];
            try {
                $summary = $dump->importAll($workDir, $state);
                foreach ($summary as $table => $rows) {
                    $this->line(sprintf('   %-35s %s صف', $table, number_format($rows)));
                }
                if ($dryRun) {
                    $report = $dump->validateStagingDryRun($organizeState['tables'], $organizeState['counts'] ?? []);
                    $dump->dropStaging($organizeState['tables']);
                    $dump->cleanupSession($workDir);
                    $this->httpJson('DELETE', "{$host}/sync/export/{$session}", $token);
                    $log->update([
                        'status' => $report['ok'] ? 'completed' : 'failed',
                        'message' => $report['ok'] ? 'dry-run OK' : implode(' | ', $report['errors']),
                        'table_counts' => $report['counts'],
                        'finished_at' => now(),
                    ]);
                    if ($report['ok']) {
                        $this->info('✔ المحاكاة (dry-run) نجحت دون تعديل أي بيانات حقيقية.');
                        return self::SUCCESS;
                    }
                    foreach ($report['errors'] as $err) {
                        $this->error('  - ' . $err);
                    }
                    return self::FAILURE;
                }

                // النشر الذرّي: بعد استيراد كل الجداول المرحلية والتحقق منها
                $dump->publishImport($organizeState['tables'], $organizeState['counts'] ?? []);
            } catch (\Throwable $e) {
                $dump->dropStaging($organizeState['tables']);
                throw $e;
            }

            // 4) تحقق
            $this->info('4/4 تحقق العدّ مقابل السحابة...');
            $remoteCounts = $this->httpJson('GET', "{$host}/sync/counts", $token)['counts'];
            $localCounts = $dump->localCounts(array_keys($remoteCounts));
            $diff = [];
            foreach ($remoteCounts as $table => $count) {
                if (($localCounts[$table] ?? -1) !== $count) {
                    $diff[$table] = ['remote' => $count, 'local' => $localCounts[$table] ?? null];
                }
            }

            $log->update([
                'status' => empty($diff) ? 'completed' : 'completed_with_diff',
                'file_bytes' => filesize($target),
                'checksum' => $checksum,
                'total_rows' => (int) ($meta['total_rows'] ?? 0),
                'table_counts' => $localCounts,
                'verified_diff' => $diff ?: null,
                'finished_at' => now(),
            ]);

            $dump->cleanupSession($workDir);
            $this->httpJson('DELETE', "{$host}/sync/export/{$session}", $token);

            if (empty($diff)) {
                $this->info('✔ السحب اكتمل: العدّ مطابق 100% بين النسختين');
                return self::SUCCESS;
            }
            foreach ($diff as $table => $d) {
                $this->line("  {$table}: سحابي={$d['remote']} محلي={$d['local']}");
            }
            return self::FAILURE;
        } catch (\Throwable $e) {
            $log->update(['status' => 'failed', 'message' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()]);
            $this->error('فشل السحب: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    protected function httpDownload(string $url, string $token, $fp): void
    {
        /*
         * ملاحظة إصلاح (اكتُشفت بالاختبار الفعلي لمجمّع 14 جزءاً):
         * CURLOPT_FILE مع مجرى PHP في بناء PHP الثابت يكتب كل جزء عند الموضع 0
         * (المؤشر لا يتقدم) فتتداخل الأجزاء ويفشل sha256 للملف المُجمَّع.
         * الحل: استلام البايتات صراحةً (4MB لكل جزء) ثم fwrite بموضع متقدم.
         */
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['X-Sync-Token: ' . $token, 'Expect:'],
            CURLOPT_TIMEOUT        => 0,
            CURLOPT_CONNECTTIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new \RuntimeException("خطأ شبكة: {$err}");
        }
        if ($status >= 400) {
            throw new \RuntimeException("HTTP {$status} عند تنزيل جزء");
        }
        $raw = (string) $raw;
        $written = fwrite($fp, $raw);
        if ($written === false || $written !== strlen($raw)) {
            throw new \RuntimeException('فشل كتابة جزء مُنزَّل على القرص');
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
                if ($status >= 400) {
                    throw new \RuntimeException("HTTP {$status}: " . mb_substr($raw, 0, 300));
                }
                return json_decode($raw, true) ?? [];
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
