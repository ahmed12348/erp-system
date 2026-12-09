<?php

namespace App\Models;

use App\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * طلب وارد — صورة طلب وصلت من تاجر، زي ما هي.
 *
 * دي **مش** ورقة محسوبة ولا مستند بيحرّك حاجة: مفيهاش أصناف ولا
 * كميات ولا أسعار، ومابتلمسش مخزن ولا رصيد. هي صندوق وارد: حد رفع
 * صورة واتساب، وحد تاني بيقراها ويكتب منها طلب تحضير.
 *
 * ومفيش ذكاء اصطناعي في الحكاية خالص — الصورة بتتعرض للمستخدم وهو
 * اللي بيكتب. اللي بياخد الوقت مش قراءة الورقة، ده إن الورقة بتضيع
 * في المحادثات، فالقيمة هنا إنها بتبقى في مكان واحد وليها حالة.
 */
class IncomingOrder extends Model
{
    use RecordsActivity;

    /**
     * اسم السجل في سجل النشاط
     *
     * @var string
     */
    protected $activityLog = 'incoming_order';

    /**
     * الحقول اللي بيتسجّل تغيّرها
     *
     * @var array<int, string>
     */
    protected $activityFields = [
        'customer_id', 'status', 'priority', 'note', 'claimed_by', 'preparation_order_id',
    ];

    /** لسه محدش مسكها */
    public const STATUS_NEW = 'new';

    /** حد فتحها عشان يكتب منها — واسمه عليها */
    public const STATUS_IN_PROGRESS = 'in_progress';

    /** اتعمل منها طلب تحضير */
    public const STATUS_DONE = 'done';

    /** اتلغت — مكررة أو مش مفهومة */
    public const STATUS_CANCELLED = 'cancelled';

    /** الأسماء العربية للحالات */
    public const STATUS_LABELS = [
        self::STATUS_NEW => 'جديد',
        self::STATUS_IN_PROGRESS => 'قيد التنفيذ',
        self::STATUS_DONE => 'تم',
        self::STATUS_CANCELLED => 'ملغي',
    ];

    /** عادي */
    public const PRIORITY_NORMAL = 'normal';

    /** مستعجل — بيتعلّم في القايمة */
    public const PRIORITY_URGENT = 'urgent';

    public const PRIORITY_LABELS = [
        self::PRIORITY_NORMAL => 'عادي',
        self::PRIORITY_URGENT => 'مستعجل',
    ];

    /**
     * الحالات اللي لسه مفتوحة — «لسه ما اتعملش».
     *
     * المصدر الوحيد للعدّاد في القائمة الجانبية وأداة المساعد مع بعض،
     * فأي حالة جديدة بتتزوّد هنا بتسري على الاتنين.
     */
    public const PENDING = [self::STATUS_NEW, self::STATUS_IN_PROGRESS];

    protected $fillable = [
        'customer_id', 'user_id', 'note', 'priority', 'status',
        'claimed_by', 'claimed_at', 'preparation_order_id', 'done_at', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'claimed_at' => 'datetime',
            'done_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * اللي رفع الورقة
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * اللي ماسكها دلوقتي
     *
     * @return BelongsTo<User, $this>
     */
    public function claimer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    /** @return BelongsTo<PreparationOrder, $this> */
    public function preparationOrder(): BelongsTo
    {
        return $this->belongsTo(PreparationOrder::class);
    }

    /**
     * الصور وملفات الـ PDF بتاعة الطلب — ورقة واحدة ممكن تبقى كذا صورة.
     *
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * اللي لسه ما اتعملش — جديد أو قيد التنفيذ
     *
     * @param  Builder<IncomingOrder>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereIn('status', self::PENDING);
    }

    /** لسه ينفع يتعمل عليها شغل؟ اللي اتعملت واللي اتلغت اتقفلوا */
    public function isOpen(): bool
    {
        return in_array($this->status, self::PENDING, true);
    }

    public function isUrgent(): bool
    {
        return $this->priority === self::PRIORITY_URGENT;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function priorityLabel(): string
    {
        return self::PRIORITY_LABELS[$this->priority] ?? $this->priority;
    }
}
