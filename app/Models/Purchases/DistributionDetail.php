<?php

namespace App\Models\Purchases;

use App\Models\Customer;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementDetail;
use App\Models\Inventory\Type;
use App\Models\Inventory\Unit;
use App\Models\Sales\SalesInvoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DistributionDetail extends Model
{
    protected $table = 'distribution_details';
    protected $guarded = ['id'];

    protected $casts = [
        'quantity'      => 'decimal:6',
        'quantity_base' => 'decimal:6',
        'unit_weight'   => 'decimal:4',
        'unit_cost'     => 'decimal:6',
        'sale_price'    => 'decimal:6',
        'total'         => 'decimal:6',
        'invoiced_at'   => 'datetime',
    ];

    /** @return BelongsTo<Distribution, $this> */
    public function distribution(): BelongsTo
    {
        return $this->belongsTo(Distribution::class, 'distribution_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'CustomersID');
    }

    /** نوع الصنف المختار في نافذة التوزيع (من شاشة الأنواع) @return BelongsTo<Type, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(Type::class, 'type_id', 'id');
    }

    /** وحدة التوزيع (افتراضي: حبة) من شاشة الوحدات @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id', 'UnitID');
    }

    /** @return BelongsTo<PurchaseInvoice, $this> */
    public function purchaseInvoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class, 'purchase_invoice_id', 'purchase_invoice_id');
    }

    /** @return BelongsTo<InventoryMovement, $this> */
    public function movement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'movement_id', 'movement_id');
    }

    /** @return BelongsTo<InventoryMovementDetail, $this> */
    public function movementDetail(): BelongsTo
    {
        return $this->belongsTo(InventoryMovementDetail::class, 'movement_detail_id', 'movement_detail_id');
    }

    /** فاتورة البيع الناتجة عن هذا الصف (بعد الإصدار) @return BelongsTo<SalesInvoice, $this> */
    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id', 'sales_invoice_id');
    }

    public function isInvoiced(): bool
    {
        return $this->sales_invoice_id !== null || $this->invoiced_at !== null;
    }

    /** @param Builder<static> $query @return Builder<static> */
    public function scopeUninvoiced(Builder $query): Builder
    {
        return $query->whereNull('sales_invoice_id')->whereNull('invoiced_at');
    }
}
