<?php

namespace App\Services;

use App\Ai\PreparationOrderSchema;
use App\Exceptions\AiUnavailableException;
use App\Models\Customer;
use App\Services\Concerns\MatchesScannedText;
use App\Support\ArabicText;
use Illuminate\Http\UploadedFile;

/**
 * «مسح طلب» — بيقرا صورة ورقة طلب ويرجّع بيانات جاهزة لمسودة.
 *
 * نفس حكاية مسح الفواتير بالظبط: الموديل بيقرا الورق، والمطابقة بتحصل
 * على السيرفر بمقارنة نص (`MatchesScannedText`)، وكل بند بيرجع ومعاه
 * درجة ثقة الواجهة بتلوّن على أساسها.
 *
 * **ولا سطر هنا بيطلّع سعر.** الورقة دي بتروح للمخزن، والسعر بيدخل
 * الصورة في خطوة واحدة بس — تحويل الطلب لفاتورة بيع. حتى لو الورق
 * مكتوب عليه أسعار، الـ schema نفسها مابتطلبهاش.
 */
class PreparationOrderScanService
{
    use MatchesScannedText;

    public function __construct(
        private readonly AiService $ai,
        private readonly AliasService $aliases,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws AiUnavailableException
     */
    public function scan(UploadedFile $file): array
    {
        return $this->build($this->ai->extract(
            PreparationOrderSchema::prompt(),
            $file,
            PreparationOrderSchema::make(),
        ));
    }

    /**
     * بيبني نتيجة المسح من قراءة الموديل.
     *
     * منفصلة عن `scan()` عشان الاختبار يقدر يدّي قراءة جاهزة من غير
     * ما يمرّ على المزوّد.
     *
     * @param  array<string, mixed>  $extracted
     * @return array<string, mixed>
     */
    public function build(array $extracted): array
    {
        $extracted = $this->realignParty($extracted);

        $party = $this->matchParty(Customer::active()->get(), $extracted);
        $items = $this->matchItems($extracted['items'] ?? []);

        return [
            'form' => [
                'customer_id' => $party['model']?->id,
                'date' => $this->date($extracted['date'] ?? null),
                'notes' => $this->notes($extracted),
                'items' => array_map(fn (array $item): array => $item['form'], $items),
            ],
            'review' => [
                'party' => $party['review'],
                'fields' => $this->uncertainFields($extracted, ['date']),
                'items' => array_map(fn (array $item): array => $item['review'], $items),
            ],
            // القراءة الخام بتتحفظ — نفس سبب الفواتير: نقدر نعيد البناء
            'extracted' => $extracted,
        ];
    }

    /**
     * بيصلّح اسم التاجر لما الموديل ياخده من سطر صنف.
     *
     * على الورقة المكتوبة بخط اليد اسم التاجر بيتكتب في **أول** سطر
     * والباقي كله أصناف. الموديل ساعات بيقرا السطور كلها كأصناف وبعدين
     * يختار واحد منهم ويحطّه كاسم تاجر.
     *
     * العلامة إن ده حصل: اسم التاجر موجود برضه في قايمة الأصناف.
     * نفس التصحيح اللي في `InvoiceScanService` بالظبط — ورقة الطلب
     * وفاتورة البيع بيتكتبوا على نفس الدفتر.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function realignParty(array $data): array
    {
        $items = array_values(array_filter(
            $data['items'] ?? [],
            fn ($row): bool => is_array($row),
        ));

        if (count($items) < 2) {
            return $data;
        }

        $party = ArabicText::normalize($this->text($data['party_name'] ?? null));

        if ($party === '') {
            return $data;
        }

        $names = array_map(
            fn (array $row): string => ArabicText::normalize($this->text($row['name'] ?? null)),
            $items,
        );

        // اسم التاجر مش مكرر في السطور — يبقى القراءة مظبوطة
        if (! in_array($party, $names, true)) {
            return $data;
        }

        $first = array_shift($items);
        $firstName = $this->text($first['name'] ?? null);

        if ($firstName === null) {
            return $data;
        }

        $data['party_name'] = $firstName;
        $data['items'] = $items;

        return $data;
    }

    /**
     * مطابقة البنود — بالكود الأول وبعدين بالاسم، من غير أي سعر.
     *
     * @param  array<int, mixed>  $rows
     * @return array<int, array{form: array<string, mixed>, review: array<string, mixed>}>
     */
    private function matchItems(array $rows): array
    {
        $indexes = $this->productIndexes();
        $items = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $code = $this->text($row['code'] ?? null);
            $name = $this->text($row['name'] ?? null);

            // بند من غير اسم ولا كود مالوش لازمة
            if ($code === null && $name === null) {
                continue;
            }

            [$product, $confidence, $via] = $this->matchProduct($code, $name, $indexes);

            // الكمية بترجع كنص فيه أرقام هندية ووحدة («٣ ك»)
            $quantity = $this->positive($row['quantity'] ?? null) ?? 1;

            $items[] = [
                'form' => [
                    'product_id' => $product?->id,
                    'quantity' => $quantity,
                ],
                'review' => [
                    'confidence' => $confidence,
                    'extracted' => ['code' => $code, 'name' => $name],
                    'matched' => $product?->name,
                    'matchedSku' => $product?->sku,
                    'unit' => $product?->unit,
                    'via' => $via,
                    // الكمية اللي ما اتقرتش من الورق بتاخد 1 — تتراجع
                    'quantityFromDefault' => $this->positive($row['quantity'] ?? null) === null,
                ],
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function notes(array $data): ?string
    {
        $notes = $this->text($data['notes'] ?? null);

        return $notes === null ? null : mb_substr($notes, 0, 1000);
    }
}
