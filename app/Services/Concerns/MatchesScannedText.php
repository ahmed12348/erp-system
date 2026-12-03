<?php

namespace App\Services\Concerns;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Supplier;
use App\Support\ArabicText;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * مطابقة اللي الموديل قراه من الورق بالبيانات اللي عندنا.
 *
 * **الموديل بيقرا الورق بس.** هو عمره ما بيشوف جدول الأصناف ولا
 * التجار، وعمره ما بيرجّع `id` — المطابقة بتحصل هنا على السيرفر
 * بمقارنة نص. ده بيمنعه «يخمّن» صنف غلط، وبيخلّي كل بند يرجع ومعاه
 * درجة ثقة الواجهة بتلوّن على أساسها.
 *
 * مشترك بين مسح الفواتير ومسح طلبات التحضير: الاتنين بيقروا نفس خط
 * اليد ونفس أسماء الأصناف، ونسختين من المطابقة كانوا هيفرقوا عن بعض
 * مع أول تصحيح.
 *
 * اللي **مش** هنا: الأسعار. فاتورة الشراء بترجع للتكلفة وفاتورة البيع
 * لشريحة التاجر وطلب التحضير مالوش سعر خالص — فكل خدمة بتبني بنودها
 * بنفسها فوق الأدوات دي.
 */
trait MatchesScannedText
{
    /** الصنف أو الطرف اتطابق بالكود أو بالاسم حرف بحرف */
    public const MATCH_EXACT = 'exact';

    /** اتطابق بعد تطبيع النص — غالبًا صح بس محتاج نظرة */
    public const MATCH_LIKELY = 'likely';

    /** مفيش مطابقة — المستخدم لازم يختار */
    public const MATCH_NONE = 'none';

    /**
     * فهارس الأصناف الشغّالة — بتتبني مرة واحدة بدل ما ندوّر في
     * الجدول كله لكل بند.
     *
     * @return array{bySku: Collection<string, Product>, byName: Collection<string, Product>, byNormalized: Collection<string, Product>}
     */
    protected function productIndexes(): array
    {
        $products = Product::active()->get([
            'id', 'sku', 'name', 'unit', 'purchase_price', 'sale_price', 'wholesale_price',
        ]);

        return [
            'bySku' => $products->keyBy(fn (Product $product): string => mb_strtolower($product->sku)),
            'byName' => $products->keyBy(fn (Product $product): string => $product->name),
            'byNormalized' => $products->keyBy(
                fn (Product $product): string => ArabicText::normalize($product->name)
            ),
        ];
    }

    /**
     * مطابقة صنف بالكود أو بالاسم.
     *
     * @param  array{bySku: Collection<string, Product>, byName: Collection<string, Product>, byNormalized: Collection<string, Product>}  $indexes
     * @return array{0: Product|null, 1: string, 2: string|null}
     */
    protected function matchProduct(?string $code, ?string $name, array $indexes): array
    {
        /*
         * الاسم البديل الأول — المستخدم صحّح الاسم ده بإيده قبل كده،
         * فهو أقوى دليل عندنا، أقوى حتى من الكود المكتوب على الورق.
         */
        foreach ([$name, $code] as $candidate) {
            $learned = $this->aliases->matchProduct($candidate);

            if ($learned !== null) {
                return [$learned, self::MATCH_EXACT, 'alias'];
            }
        }

        // الكود — أدق حاجة على الفاتورة المطبوعة
        if ($code !== null) {
            $product = $indexes['bySku']->get(mb_strtolower($code));

            if ($product !== null) {
                return [$product, self::MATCH_EXACT, 'code'];
            }
        }

        if ($name === null) {
            return [null, self::MATCH_NONE, null];
        }

        $product = $indexes['byName']->get($name);

        if ($product !== null) {
            return [$product, self::MATCH_EXACT, 'name'];
        }

        // ساعات اسم الصنف نفسه بيتكتب في خانة الكود
        $product = $indexes['bySku']->get(mb_strtolower($name));

        if ($product !== null) {
            return [$product, self::MATCH_LIKELY, 'code'];
        }

        $normalized = ArabicText::normalize($name);

        $product = $normalized === '' ? null : $indexes['byNormalized']->get($normalized);

        return $product !== null
            ? [$product, self::MATCH_LIKELY, 'name']
            : [null, self::MATCH_NONE, null];
    }

    /**
     * مطابقة المورد أو التاجر.
     *
     * مفيش عمود كود للموردين ولا التجار في النظام، فالمطابقة بالاسم
     * أساسًا: حرف بحرف الأول، وبعدين بعد تطبيع النص (همزات وتاء مربوطة
     * وتشكيل)، وبعدين بالتليفون لو الورق كاتبه — التليفون دليل قوي
     * لما الاسم مكتوب بشكل مختلف.
     *
     * @param  EloquentCollection<int, Supplier|Customer>  $candidates
     * @param  array<string, mixed>  $data
     * @return array{model: Supplier|Customer|null, review: array<string, mixed>}
     */
    protected function matchParty(EloquentCollection $candidates, array $data): array
    {
        $name = $this->text($data['party_name'] ?? null);
        $phone = ArabicText::digits($this->text($data['party_phone'] ?? null));

        $match = null;
        $confidence = self::MATCH_NONE;
        $via = null;

        /*
         * الاسم البديل الأول — ده اسم المستخدم صحّحه بإيده قبل كده،
         * فهو أقوى من أي مقارنة نص.
         */
        if ($candidates->first() instanceof Customer) {
            $learned = $this->aliases->matchCustomer($name);

            if ($learned !== null && $candidates->contains('id', $learned->id)) {
                $match = $learned;
                $confidence = self::MATCH_EXACT;
                $via = 'alias';
            }
        }

        if ($match === null && $name !== null) {
            $exact = $candidates->first(fn ($party): bool => $party->name === $name);

            if ($exact !== null) {
                $match = $exact;
                $confidence = self::MATCH_EXACT;
            }
        }

        if ($match === null && $name !== null) {
            $normalized = ArabicText::normalize($name);

            $likely = $normalized === '' ? null : $candidates->first(
                fn ($party): bool => ArabicText::normalize($party->name) === $normalized
            );

            if ($likely !== null) {
                $match = $likely;
                $confidence = self::MATCH_LIKELY;
            }
        }

        if ($match === null && $phone !== '') {
            $byPhone = $candidates->first(
                fn ($party): bool => $party->phone !== null
                    && ArabicText::digits($party->phone) === $phone
            );

            if ($byPhone !== null) {
                $match = $byPhone;
                $confidence = self::MATCH_LIKELY;
            }
        }

        return [
            'model' => $match,
            'review' => [
                'confidence' => $confidence,
                'extracted' => $name,
                'matched' => $match?->name,
                'via' => $via,
            ],
        ];
    }

    /**
     * الحقول اللي الموديل مالقاهاش على الورق — الواجهة بتلوّنها أصفر.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $keys
     * @return array<int, string>
     */
    protected function uncertainFields(array $data, array $keys): array
    {
        return array_values(array_filter(
            $keys,
            fn (string $key): bool => blank($data[$key] ?? null),
        ));
    }

    /** تاريخ صالح ومش في المستقبل، وإلا null والفورم بيسيب بتاعه */
    protected function date(mixed $value): ?string
    {
        $text = $this->text($value);

        if ($text === null) {
            return null;
        }

        try {
            $date = Carbon::parse($text);
        } catch (\Throwable) {
            return null;
        }

        // الفورم بيرفض تاريخ في المستقبل، فما ينفعش نملاه بواحد
        return $date->isFuture() ? null : $date->toDateString();
    }

    /**
     * مبلغ موجب أو صفر — السالب على الورق غلط قراءة.
     *
     * بيعدّي على `ArabicText::number()` لأن الموديل بيرجّع الخانات
     * بنصّها زي ما هي على الورق («٤٠ ج»، «٦٠ الجوز»)، مش أرقام نضيفة.
     */
    protected function amount(mixed $value): ?float
    {
        $amount = ArabicText::number($value);

        if ($amount === null) {
            return null;
        }

        return $amount >= 0 ? round($amount, 2) : null;
    }

    protected function positive(mixed $value): ?float
    {
        $amount = $this->amount($value);

        return $amount !== null && $amount > 0 ? $amount : null;
    }

    protected function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        // الموديل ساعات بيكتب "null" أو "غير محدد" بدل ما يسيبها فاضية
        return in_array(mb_strtolower($trimmed), ['', 'null', 'n/a', 'غير محدد', '-'], true)
            ? null
            : $trimmed;
    }
}
