<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * واجهة مركزية لإعدادات النظام العامة (جدول settings).
 * آمنة عند عدم وجود الجدول بعد (ترجع القيمة الافتراضية).
 */
class SystemSetting
{
    /** @var array<string, mixed> */
    private static array $cache = [];

    public static function clearCache(): void
    {
        self::$cache = [];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }

        try {
            if (!Schema::hasTable('settings')) {
                return $default;
            }
            $row = DB::table('settings')->where('key', $key)->first(['value', 'type']);
            if (!$row) {
                return $default;
            }
            $val = self::cast($row->value, (string) ($row->type ?? 'string'));
            self::$cache[$key] = $val;
            return $val;
        } catch (\Throwable) {
            return $default;
        }
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key, $default);
        if (is_bool($value)) {
            return $value;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public static function set(
        string $key,
        mixed $value,
        ?string $type = null,
        ?string $description = null,
        ?int $userId = null
    ): void {
        if (!Schema::hasTable('settings')) {
            return;
        }

        $resolvedType = $type ?? (is_bool($value) ? 'boolean' : (is_int($value) ? 'integer' : (is_float($value) ? 'float' : 'string')));
        $stored = $resolvedType === 'boolean'
            ? (filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0')
            : ($resolvedType === 'json' ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string) $value);

        $exists = DB::table('settings')->where('key', $key)->exists();
        $payload = [
            'value'      => $stored,
            'type'       => $resolvedType,
            'updated_by' => $userId,
            'updated_at' => now(),
        ];
        if ($description !== null) {
            $payload['description'] = $description;
        }

        if ($exists) {
            DB::table('settings')->where('key', $key)->update($payload);
        } else {
            DB::table('settings')->insert(array_merge($payload, [
                'key'        => $key,
                'created_at' => now(),
            ]));
        }

        unset(self::$cache[$key]);
    }

    private static function cast(mixed $value, string $type): mixed
    {
        return match ($type) {
            'boolean' => in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true),
            'integer' => (int) $value,
            'float'   => (float) $value,
            'json'    => is_string($value) ? json_decode($value, true) : $value,
            default   => $value,
        };
    }
}

