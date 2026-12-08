<?php

namespace App\Models;

use App\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * التواريخ المحوّلة — `casts()` بيرجّعها `Carbon` بس المحلّل مابيقراش
 * المصفوفة دي، فكان بيحسب `date` نص وبيشتكي من كل `->toDateString()`.
 *
 * @property Carbon $date
 * @property Carbon|null $due_date
 * @property Carbon|null $scanned_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Invoice extends Model
{
    use RecordsActivity;

    /** اسم السجل في سجل النشاط */
    protected $activityLog = 'invoice';

    /** الحقول اللي بيتسجّل تغيّرها — مش كل الأعمدة */
    protected $activityFields = ['number', 'type', 'status', 'date', 'customer_id', 'supplier_id', 'warehouse_id', 'total', 'paid', 'discount', 'currency', 'notes'];

    public const TYPE_SALE = 'sale';

    public const TYPE_PURCHASE = 'purchase';

    public const TYPE_SALE_RETURN = 'sale_return';

    public const TYPE_PURCHASE_RETURN = 'purchase_return';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_CANCELLED = 'cancelled';

    /** حالات منظومة الفاتورة الإلكترونية (ETA) — null يعني الفاتورة لسه مااتبعتتش */
    public const ETA_PENDING = 'pending';

    public const ETA_SENT = 'sent';

    public const ETA_SUBMITTED = 'submitted';

    public const ETA_VALID = 'valid';

    public const ETA_REJECTED = 'rejected';

    protected $fillable = [
        'type', 'number', 'original_invoice_id', 'customer_id', 'supplier_id',
        'warehouse_id', 'user_id', 'sales_rep_id',
        'date', 'due_date', 'currency', 'exchange_rate', 'subtotal', 'discount',
        'tax', 'shipping_cost', 'customs_cost', 'clearance_cost',
        'total', 'paid', 'status', 'eta_status', 'eta_uuid', 'notes',
        'return_reason', 'is_orphan_return',
        'scan_payload', 'scanned_at',
    ];

    /**
     * أسعار صرف تقريبية بتتقترح في الفورم، والمستخدم يقدر يعدّلها.
     *
     * قاعدة هنا عشان الماسح والفورم يتكلموا بنفس الأرقام: لما الورق
     * مكتوب عليه دولار، الماسح بيحط سعر الصرف اللي الفورم كان هيحطه
     * لو المستخدم بدّل العملة بإيده.
     */
    public const SUGGESTED_RATES = ['EGP' => 1, 'USD' => 49.4, 'EUR' => 53.8, 'TRY' => 1.46];

    /** أنواع المرتجعات */
    public const RETURN_TYPES = [self::TYPE_SALE_RETURN, self::TYPE_PURCHASE_RETURN];

    /** أسباب المرتجع المتاحة */
    public const RETURN_REASONS = [
        'damaged' => 'بضاعة تالفة',
        'wrong_item' => 'صنف غلط',
        'excess' => 'زيادة عن الطلب',
        'expired' => 'منتهي الصلاحية',
        'customer_refused' => 'التاجر رفض الاستلام',
        'other' => 'أخرى',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'due_date' => 'date',
            'exchange_rate' => 'decimal:4',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax' => 'decimal:2',
            'shipping_cost' => 'decimal:2',
            'customs_cost' => 'decimal:2',
            'clearance_cost' => 'decimal:2',
            'total' => 'decimal:2',
            'paid' => 'decimal:2',
            'scan_payload' => 'array',
            'scanned_at' => 'datetime',
            'is_orphan_return' => 'boolean',
        ];
    }

    protected $appends = ['remaining'];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * المندوب — بتتورّث من التاجر وقت إنشاء الفاتورة.
     *
     * @return BelongsTo<SalesRep, $this>
     */
    public function salesRep(): BelongsTo
    {
        return $this->belongsTo(SalesRep::class);
    }

    /**
     * الفاتورة الأصلية — للمرتجعات.
     *
     * @return BelongsTo<self, $this>
     */
    public function originalInvoice(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_invoice_id');
    }

    /**
     * المرتجعات اللي اتعملت على الفاتورة دي.
     *
     * @return HasMany<self, $this>
     */
    public function returns(): HasMany
    {
        return $this->hasMany(self::class, 'original_invoice_id');
    }

    public function isReturn(): bool
    {
        return in_array($this->type, self::RETURN_TYPES, true);
    }

    public function returnReasonLabel(): ?string
    {
        return $this->return_reason
            ? (self::RETURN_REASONS[$this->return_reason] ?? $this->return_reason)
            : null;
    }

    /** @return HasMany<InvoiceItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /** @return MorphMany<StockMovement, $this> */
    public function movements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'reference');
    }

    public function getRemainingAttribute(): float
    {
        return (float) $this->total - (float) $this->paid;
    }

    public function scopeSales($query)
    {
        return $query->where('type', self::TYPE_SALE);
    }

    public function scopePurchases($query)
    {
        return $query->where('type', self::TYPE_PURCHASE);
    }

    public function scopeConfirmed($query)
    {
        return $query->where('status', self::STATUS_CONFIRMED);
    }

    /**
     * المسودات — فواتير اتمسحت من صورة ولسه ما اتأكّدتش.
     *
     * مابتدخلش في أي رصيد ولا تقرير: كل الاستعلامات دي بتفلتر على
     * `confirmed` أصلاً.
     */
    public function scopeDrafts($query)
    {
        return $query->where('status', self::STATUS_DRAFT);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /**
     * الحالات اللي الفاتورة فيها لسه ماوصلتش للمنظومة.
     *
     * `EtaService` بيستعملها عشان يعرف الفاتورة تتبعت ولا لأ، وتعديل
     * الفاتورة بيستعملها عشان يعرف لو خلاص فاتت — نفس التعريف في
     * مكان واحد، وإلا الاتنين بيفرقوا وفاتورة متبعوتة تتعدّل.
     */
    public const ETA_UNSENT = [null, self::ETA_PENDING, self::ETA_REJECTED];

    /** الفاتورة اتبعتت لمنظومة الفاتورة الإلكترونية؟ */
    public function isSentToEta(): bool
    {
        return ! in_array($this->eta_status, self::ETA_UNSENT, true);
    }
}
