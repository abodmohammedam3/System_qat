<?php

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;

class Unit extends Model
{
    /** أنواع الوحدات المسموحة (unit_type) */
    public const TYPE_WEIGHT       = 'weight';
    public const TYPE_COUNTING     = 'counting';
    public const TYPE_UNCLASSIFIED = 'unclassified';

    public const TYPES = [
        self::TYPE_WEIGHT,
        self::TYPE_COUNTING,
        self::TYPE_UNCLASSIFIED,
    ];

    protected $table = 'units';
    protected $primaryKey = 'UnitID';
    public $incrementing = true;
    protected $keyType = 'int';
    public $timestamps = false;

    protected $fillable = [
        'UnitName',
        'is_active',
        'conversion_factor',
        'unit_type',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'conversion_factor' => 'decimal:4',
        'unit_type'         => 'string',
    ];

    /** معامل التحويل الافتراضي عند غيابه = 1 (الوحدة تعادل نفسها) */
    public function factor(): float
    {
        return (float) ($this->conversion_factor ?? 1) > 0
            ? (float) ($this->conversion_factor ?? 1)
            : 1.0;
    }

    // =========================================================
    // نوع الوحدة — المرجع في كل تحويلات التوزيع (بدل التعرف الاسمي)
    // =========================================================

    public function isWeight(): bool
    {
        return $this->unit_type === self::TYPE_WEIGHT;
    }

    public function isCounting(): bool
    {
        return $this->unit_type === self::TYPE_COUNTING;
    }

    public function isUnclassified(): bool
    {
        return ! $this->isWeight() && ! $this->isCounting();
    }

    /** التسمية العربية للعرض في الشاشات والتقارير */
    public function typeLabel(): string
    {
        return match ($this->unit_type) {
            self::TYPE_WEIGHT   => 'وزن',
            self::TYPE_COUNTING => 'عدّ',
            default             => 'غير مصنفة',
        };
    }
}
