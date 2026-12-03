<?php

namespace App\Models;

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

    protected $fillable = [
        'user_id', 'channel', 'question', 'fingerprint', 'domains', 'reply',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function channelLabel(): string
    {
        return self::CHANNEL_LABELS[$this->channel] ?? $this->channel;
    }
}
