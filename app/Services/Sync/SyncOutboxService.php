<?php

namespace App\Services\Sync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * خدمة صندوق الصادر (Outbox) لتتبع المحذوفات أثناء المزامنة التفاضلية.
 */
class SyncOutboxService
{
    public function recordDeletion(string $table, string|int $recordPk, ?array $payload = null): int
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            throw new RuntimeException("اسم جدول غير صالح: {$table}");
        }

        if (!Schema::hasTable('sync_outbox')) {
            return 0;
        }

        return (int) DB::table('sync_outbox')->insertGetId([
            'table_name'     => $table,
            'record_pk'      => (string) $recordPk,
            'operation'      => 'delete',
            'payload'        => $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            'instance_label' => config('sync.instance_label', 'local'),
            'synced_at'      => null,
            'created_at'     => now(),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function pendingDeletes(?string $table = null, int $limit = 500): array
    {
        if (!Schema::hasTable('sync_outbox')) {
            return [];
        }

        $q = DB::table('sync_outbox')
            ->where('operation', 'delete')
            ->whereNull('synced_at')
            ->orderBy('id')
            ->limit(max(1, min($limit, 5000)));

        if ($table !== null && $table !== '') {
            $q->where('table_name', $table);
        }

        return $q->get()->map(fn ($r) => (array) $r)->all();
    }

    /**
     * تطبيق قائمة حذف واردة من outbox الطرف الآخر داخل معاملة.
     *
     * @param  array<int, array{table_name:string, record_pk:string|int, pk_column?:string}> $entries
     */
    public function applyDeletes(array $entries, bool $dryRun = false): int
    {
        if (empty($entries)) {
            return 0;
        }

        $affected = 0;
        $run = function () use ($entries, $dryRun, &$affected) {
            foreach ($entries as $entry) {
                $table = (string) ($entry['table_name'] ?? '');
                $pkVal = $entry['record_pk'] ?? null;
                if ($table === '' || $pkVal === null || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                    continue;
                }
                if (!Schema::hasTable($table)) {
                    continue;
                }

                $pkCol = (string) ($entry['pk_column'] ?? $this->detectPrimaryKey($table) ?? '');
                if ($pkCol === '' || !preg_match('/^[A-Za-z0-9_]+$/', $pkCol)) {
                    continue;
                }

                if ($dryRun) {
                    $affected += (int) DB::table($table)->where($pkCol, $pkVal)->count();
                } else {
                    $affected += (int) DB::table($table)->where($pkCol, $pkVal)->delete();
                }
            }
        };

        if ($dryRun) {
            $run();
        } else {
            DB::transaction($run);
        }

        return $affected;
    }

    /**
     * @param  array<int, int> $ids
     */
    public function markSynced(array $ids): int
    {
        if (empty($ids) || !Schema::hasTable('sync_outbox')) {
            return 0;
        }

        return (int) DB::table('sync_outbox')
            ->whereIn('id', array_map('intval', $ids))
            ->update(['synced_at' => now()]);
    }

    private function detectPrimaryKey(string $table): ?string
    {
        $rows = DB::select("SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'");
        if (count($rows) !== 1) {
            return null;
        }
        return $rows[0]->Column_name ?? null;
    }
}

