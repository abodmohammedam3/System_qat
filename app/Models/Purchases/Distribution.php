<?php

namespace App\Models\Purchases;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

class Distribution extends Model
{
    protected $table = 'distributions';
    protected $guarded = ['id'];

    protected $casts = [
        'distribution_date' => 'date',
        'invoiced_at'       => 'datetime',
    ];

    public const STATUS_DRAFT     = 'draft';
    public const STATUS_INVOICED  = 'invoiced';
    /* إلغاء الحجز: لا حركة مخزون ولا قيد — يُحرّر الكمية فقط */
    public const STATUS_CANCELLED = 'cancelled';

    /** @return HasMany<DistributionDetail, $this> */
    public function details(): HasMany
    {
        return $this->hasMany(DistributionDetail::class, 'distribution_id');
    }

    /** سجل تتبع التوزيع (Audit Log) @return HasMany<DistributionLog, $this> */
    public function logs(): HasMany
    {
        return $this->hasMany(DistributionLog::class, 'distribution_id')->latest('id');
    }

    /**
     * تسجيل فعالية على التوزيع (Audit Log).
     *
     * @param  string                $action      created | updated | issued | partially_issued | deleted
     * @param  string|null           $description وصف عربي
     * @param  array<string, mixed>  $meta        بيانات إضافية (رقم الفاتورة، لقطة الصفوف...)
     */
    public function log(string $action, ?string $description = null, array $meta = []): DistributionLog
    {
        /** @var DistributionLog $entry */
        $entry = DistributionLog::query()->create([
            'distribution_id' => $this->getKey(),
            'action'          => $action,
            'description'     => $description,
            'user_id'         => Auth::id(),
            'meta'            => $meta ?: null,
        ]);

        return $entry;
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isInvoiced(): bool
    {
        return $this->status === self::STATUS_INVOICED;
    }

    /**
     * ✅ توليد رقم توزيع تسلسلي (رقم فقط) مع قفل الصف لمنع التكرار.
     * يجب أن يُستدعى داخل DB::transaction.
     */
    public static function nextCode(): string
    {
        $last = static::query()
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('code');

        $seq = 1;
        if ($last !== null) {
            $trimmed = trim((string) $last);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $seq = (int) $trimmed + 1;
            } elseif (preg_match('/(\d+)$/', $trimmed, $m)) {
                $seq = (int) $m[1] + 1;
            }
        }

        return (string) $seq;
    }
}
