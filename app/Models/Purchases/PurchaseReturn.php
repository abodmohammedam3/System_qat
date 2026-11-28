<?php

namespace App\Models\Purchases;

use Illuminate\Database\Eloquent\Model;
use App\Models\Accounting\CharAccount;
use App\Models\Accounting\Coin;
use App\Models\Accounting\JournalEntry;
use App\Models\Inventory\Stock;

/**
 * رأس مرتجع الشراء
 * -----------------------------------------------------
 * مستند مستقل مرتبط بالفاتورة الأصلية عبر:
 *   original_purchase_invoice_id
 *
 * ولا يُعدَّل أي شيء على الفاتورة الأصلية.
 */
class PurchaseReturn extends Model
{
    protected $table = 'purchase_returns';
    protected $primaryKey = 'purchase_return_id';
    public $incrementing = true;
    protected $keyType = 'int';

    public $timestamps = false;

    protected $fillable = [
        'return_number',
        'return_date',
        'original_purchase_invoice_id',
        'account_id',
        'payment_account_id',
        'coin_id',
        'warehouse_id',
        'exchange_rate',
        'payment_method',
        'items_total',
        'discount_total',
        'statement',
        'reference',
        'entryID',
        'created_by',
        'updated_by',
        'is_posted',
        'posted_at',
        'posted_by',
    ];

    protected $casts = [
        'return_date'     => 'date',
        'exchange_rate'   => 'decimal:6',
        'items_total'     => 'decimal:6',
        'discount_total'  => 'decimal:6',
        'payment_method'  => 'integer',
        'entryID'         => 'integer',
        'created_by'      => 'integer',
        'updated_by'      => 'integer',
        'is_posted'       => 'boolean',
        'posted_at'       => 'datetime',
        'posted_by'       => 'integer',
    ];

    // ============================================
    // ثوابت طريقة الدفع (مطابقة للفواتير)
    // ============================================
    const PAYMENT_CREDIT = 1;
    const PAYMENT_CASH   = 2;
    const PAYMENT_BANK   = 3;

    // ============================================
    // ثوابت نوع المستند للقيود المحاسبية
    // ============================================
    const DOC_TYPE_PURCHASE_RETURN_CREDIT = 'purchase_return_credit';
    const DOC_TYPE_PURCHASE_RETURN_CASH   = 'purchase_return_cash';
    const DOC_TYPE_PURCHASE_RETURN_BANK   = 'purchase_return_bank';

    // ============================================
    // العلاقات
    // ============================================

    public function originalInvoice()
    {
        return $this->belongsTo(
            PurchaseInvoice::class,
            'original_purchase_invoice_id',
            'purchase_invoice_id'
        );
    }

    public function supplierAccount()
    {
        return $this->belongsTo(
            CharAccount::class,
            'account_id',
            'accountID'
        );
    }

    public function paymentAccount()
    {
        return $this->belongsTo(
            CharAccount::class,
            'payment_account_id',
            'accountID'
        );
    }

    public function coin()
    {
        return $this->belongsTo(Coin::class, 'coin_id', 'coinsID');
    }

    public function warehouse()
    {
        return $this->belongsTo(Stock::class, 'warehouse_id', 'StockID');
    }

    public function details()
    {
        return $this->hasMany(
            PurchaseReturnDetail::class,
            'purchase_return_id',
            'purchase_return_id'
        );
    }

    public function entry()
    {
        return $this->belongsTo(
            JournalEntry::class,
            'entryID',
            'entryID'
        );
    }

    // ============================================
    // Accessors
    // ============================================

    public function getTotalInReturnCurrencyAttribute(): float
    {
        /* ✅ نفس صيغة الفواتير: max(0, net) لمنع إجمالي سالب */
        return max(0, (float) $this->items_total - (float) $this->discount_total);
    }

    public function getTotalInLocalCurrencyAttribute(): float
    {
        return $this->total_in_return_currency
            * (float) ($this->exchange_rate ?: 1);
    }

    public function getJournalDocTypeAttribute(): string
    {
        return match ((int) $this->payment_method) {
            self::PAYMENT_CREDIT => self::DOC_TYPE_PURCHASE_RETURN_CREDIT,
            self::PAYMENT_CASH   => self::DOC_TYPE_PURCHASE_RETURN_CASH,
            self::PAYMENT_BANK   => self::DOC_TYPE_PURCHASE_RETURN_BANK,
            default              => 'purchase_return',
        };
    }

    public function getJournalDocTypeLabelAttribute(): string
    {
        return match ((int) $this->payment_method) {
            self::PAYMENT_CREDIT => 'مرتجع شراء أجل',
            self::PAYMENT_CASH   => 'مرتجع شراء نقدي',
            self::PAYMENT_BANK   => 'مرتجع شراء بنك',
            default              => 'مرتجع شراء',
        };
    }

    /**
     * عائلة أنواع القيود الخاصة بمرتجعات الشراء — تُمرر لـ
     * JournalEntryService::deleteByDocNumber حتى لا يمسح بالرقم
     * التسلسلي قيود مستند آخر بنفس الرقم (كل التسلسلات تبدأ من 1)
     */
    public static function journalDocTypeLabels(): array
    {
        return ['مرتجع شراء أجل', 'مرتجع شراء نقدي', 'مرتجع شراء بنك', 'مرتجع شراء'];
    }

    public static function paymentMethodLabels(): array
    {
        return [
            self::PAYMENT_CREDIT => 'أجل',
            self::PAYMENT_CASH   => 'نقدي',
            self::PAYMENT_BANK   => 'بنك / محفظة / صراف',
        ];
    }

    public function isPosted(): bool
    {
        return (bool) $this->is_posted;
    }

    public function isDraft(): bool
    {
        return ! $this->isPosted();
    }
}