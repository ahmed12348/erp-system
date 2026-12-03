<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * سؤال اتسأل للمساعد وما لقاش أداة تجاوبه.
 *
 * مش سجل أعطال — ده سجل طلبات. كل سطر هنا معناه حد كان محتاج حاجة
 * النظام مابيعملهاش لسه.
 *
 * **مافيهوش `RecordsActivity` عن قصد**: السطر بيتكتب من جوه رد
 * المساعد، ولو كل سؤال مش متاح دخل سجل النشاط كمان كان هيغرقه بحاجة
 * مالهاش علاقة بـ«مين عدّل إيه».
 */
class UnansweredQuestion extends Model
{
    /** جه من لوحة «اسأل السيستم» */
    public const CHANNEL_CHAT = 'chat';

    /** جه من رسالة واتساب */
    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const CHANNEL_LABELS = [
        self::CHANNEL_CHAT => 'الشات',
        self::CHANNEL_WHATSAPP => 'واتساب',
    ];

    /** الاحتفاظ بسنة — بعدها السجل بيتقلّم */
    public const RETENTION_MONTHS = 12;

    protected $fillable = [
        'user_id', 'channel', 'question', 'fingerprint', 'domains', 'reply',
        'handled_at', 'handled_by',
    ];

    protected function casts(): array
    {
        return ['handled_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * مين علّم المجموعة دي «تم التعامل معاه».
     *
     * @return BelongsTo<User, $this>
     */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /**
     * السطور اللي لسه ما اتعاملش معاها — دي اللي الصفحة بتعرضها.
     *
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('handled_at');
    }

    /** @param  Builder<self>  $query */
    public function scopeHandled(Builder $query): void
    {
        $query->whereNotNull('handled_at');
    }

    public function channelLabel(): string
    {
        return self::CHANNEL_LABELS[$this->channel] ?? $this->channel;
    }
}
