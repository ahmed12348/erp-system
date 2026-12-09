<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Cache;

/**
 * قراءة وكتابة الإعدادات اللي المدير بيظبّطها من الشاشة.
 *
 * **`.env` هو الافتراضي، والشاشة بتعلو عليه.** المفتاح اللي محدش
 * لمسه مالوش سطر في الجدول، والقراءة بترجع اللي في `config` — فنظام
 * لسه متنصّب بيمشي صح من غير ما حد يفتح الإعدادات، والسيرفر اللي
 * عايز يقفل حاجة من غير deploy بيقفلها من `.env`.
 *
 * القراءة مكاشة: المفتاح ده بيتقرا مع **كل صفحة** بتتفتح في النظام
 * (بيخفي أزرار)، واستعلام لكل صفحة عشان قيمة بتتغيّر مرة في السنة
 * مالوش لازمة. الكتابة بتفضّي الكاش على طول.
 */
class AppSettingService
{
    private const CACHE_PREFIX = 'app-setting:';

    /** عمر الكاش — القيمة بتتغيّر نادر، والكتابة بتفضّيه فورًا */
    private const TTL_MINUTES = 60;

    public function bool(string $key, bool $default): bool
    {
        $value = $this->get($key);

        return $value === null ? $default : (bool) $value;
    }

    public function get(string $key): mixed
    {
        /*
         * القيمة بتتلفّ في مصفوفة قبل ما تتكاش.
         *
         * `Cache::remember` مابيكاشش الـ null — بيعتبره «مش موجود»
         * ويعيد النداء كل مرة. والمفتاح اللي محدش لمسه (وده الحال
         * الافتراضي) قيمته null بالظبط، يعني استعلام مع كل صفحة
         * بتتفتح في النظام. اللفّة بتخلّي «مفيش سطر» حاجة بتتكاش
         * زي أي قيمة تانية.
         */
        /** @var array{value: mixed} $cached */
        $cached = Cache::remember(
            self::CACHE_PREFIX.$key,
            now()->addMinutes(self::TTL_MINUTES),
            fn (): array => ['value' => AppSetting::query()->where('key', $key)->first()?->value],
        );

        return $cached['value'];
    }

    public function put(string $key, mixed $value): void
    {
        AppSetting::updateOrCreate(['key' => $key], ['value' => $value]);

        Cache::forget(self::CACHE_PREFIX.$key);
    }
}
