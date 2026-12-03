<?php

namespace App\Models;

use App\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * طلب تحضير — ورقة بتروح للمخزن يجهّز عليها بضاعة تاجر.
 *
 * مفيش أسعار هنا خالص، لا في الجدول ولا في الورقة: الورقة دي بتروح
 * لعامل المخزن، ومحدش في المخزن محتاج يعرف التاجر بيشتري بكام.
 *
 * الطلب المفتوح أو المحضّر **بيحجز** الكميات: المتاح في كل النظام
 * (منتقي الأصناف، شاشة المخزون، فاتورة البيع) = الرصيد ناقص المحجوز.
 * الإلغاء أو التحويل لفاتورة بيفكّ الحجز.
 */
class PreparationOrder extends Model
{
    use RecordsActivity;

    /**
     * اسم السجل في سجل النشاط
     *
     * @var string
     */
    protected $activityLog = 'preparation_order';

    /**
     * الحقول اللي بيتسجّل تغيّرها — مش كل الأعمدة
     *
     * @var array<int, string>
     */
    protected $activityFields = ['number', 'status', 'customer_id', 'warehouse_id', 'date', 'invoice_id', 'notes'];

    /**
     * اتمسح من صورة ولسه ما اتأكّدش — **مش بيحجز**.
     *
     * زي الفاتورة المسودة بالظبط: موجود في القايمة بعلامة «مسودة»
     * وبره كل حساب. التأكيد هو اللي بيحوّله لـ `open` ويحجز.
     */
    public const STATUS_DRAFT = 'draft';

    /** اتفتح لسه — الكميات محجوزة */
    public const STATUS_OPEN = 'open';

    /** المخزن جهّزه — الكميات لسه محجوزة */
    public const STATUS_PREPARED = 'prepared';

    /** اتحوّل لفاتورة بيع — الحجز اتفكّ والبضاعة اتخصمت فعلاً */
    public const STATUS_CONVERTED = 'converted';

    /** اتلغى — الحجز اتفكّ من غير أي حركة مخزون */
    public const STATUS_CANCELLED = 'cancelled';

    /**
     * الحالات اللي بتحجز كميات.
     *
     * المصدر الوحيد للحقيقة دي — `InventoryService` بيقرا منها، فأي
     * حالة جديدة بتتزوّد هنا بتسري على حساب المتاح في النظام كله.
     *
     * **`draft` مش منهم عن قصد**: المسودة قراءة صورة لسه ما اتراجعتش،
     * والحجز بيمنع بيع حقيقي. ورقة اتمسحت غلط كانت هتقفل بضاعة على
     * تاجر محدش طلبها.
     */
    public const RESERVING = [self::STATUS_OPEN, self::STATUS_PREPARED];

    /** الأسماء العربية للحالات */
    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'مسودة',
        self::STATUS_OPEN => 'مفتوح',
        self::STATUS_PREPARED => 'تم التحضير',
        self::STATUS_CONVERTED => 'تم التحويل لفاتورة',
        self::STATUS_CANCELLED => 'ملغي',
    ];

    protected $fillable = [
        'number', 'customer_id', 'warehouse_id', 'user_id', 'date',
        'status', 'invoice_id', 'prepared_at', 'cancelled_at', 'notes',
        'scan_payload', 'scanned_at',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'prepared_at' => 'datetime',
            'cancelled_at' => 'datetime',
            // نتيجة المسح — القراءة الخام والمطابقة، عشان الواجهة تلوّن
            'scan_payload' => 'array',
            'scanned_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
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

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return HasMany<PreparationOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PreparationOrderItem::class);
    }

    /**
     * المرفقات — صورة الطلب الممسوح.
     *
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /** الطلبات اللي لسه حاجزة كميات */
    public function scopeReserving(Builder $query): void
    {
        $query->whereIn('status', self::RESERVING);
    }

    /** ينفع يتعدّل؟ المحوّل والملغي اتقفلوا */
    public function isEditable(): bool
    {
        return in_array($this->status, self::RESERVING, true);
    }

    /**
     * مسودة ممسوحة لسه ما اتأكّدتش.
     *
     * مش `isEditable()`: المسودة بتتعدّل من شاشتها هي، لكن التحضير
     * والإلغاء مالهمش معنى عليها — مفيش حجز يتفك ولا بضاعة تتجهّز.
     */
    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /** المسودات — بره حساب المتاح وبره أي تقرير */
    public function scopeDrafts(Builder $query): void
    {
        $query->where('status', self::STATUS_DRAFT);
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }
}
