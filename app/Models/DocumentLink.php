<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * رابط قصير لمستند — `/i/{token}`.
 *
 * بيعيش أسبوع زي الرابط الموقّع اللي بيوّدي عليه بالظبط، فمفيش باب
 * خلفي: انتهاء أي واحد فيهم بيقفل الطريق.
 */
class DocumentLink extends Model
{
    protected $fillable = ['token', 'document_type', 'document_id', 'expires_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function document(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * رابط المستند ده — بيتعاد استعماله طول ما هو صالح.
     *
     * من غير إعادة الاستعمال، كل فتحة لصفحة الفاتورة كانت هتعمل صف
     * جديد — والتاجر اللي معاه الرابط القديم كان هيفضل شايفه شغّال
     * بس الجدول هيمتلي بآلاف الصفوف الميتة.
     */
    public static function for(Model $document, int $days = 7): self
    {
        $existing = self::query()
            ->where('document_type', $document->getMorphClass())
            ->where('document_id', $document->getKey())
            ->where('expires_at', '>', now()->addDay())
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return self::create([
            // ١٠ حروف = ٦٢^١٠ احتمال. التخمين مش طريق.
            'token' => self::freshToken(),
            'document_type' => $document->getMorphClass(),
            'document_id' => $document->getKey(),
            'expires_at' => now()->addDays($days),
        ]);
    }

    /** @param Builder<self> $query */
    public function scopeAlive(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }

    private static function freshToken(): string
    {
        do {
            $token = Str::lower(Str::random(10));
        } while (self::where('token', $token)->exists());

        return $token;
    }
}
