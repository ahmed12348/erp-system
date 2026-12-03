<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Product;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * آخر سعر اتعامل بيه على صنف — مع الطرف ده، ومع أي حد.
 *
 * السؤال اللي بيتسأل قبل كل سطر فاتورة: «بعتله الصنف ده بكام المرة
 * اللي فاتت؟». من غير إجابة، اللي بيكتب الفاتورة بيفتح كشف التاجر في
 * تاب تاني ويدوّر بالعين، أو بيسأل بالتليفون، أو بيخمّن — والتخمين
 * بيعمل أسعار مختلفة لنفس التاجر على نفس الصنف في أسبوع واحد.
 *
 * رقمين عن قصد:
 *
 *  - **مع الطرف ده**: ده اللي بيحكم المفاوضة — التاجر بيفتكر آخر سعر
 *    أخده، والفاتورة اللي بسعر أعلى من غير سبب بترجع مشكلة.
 *  - **مع أي حد**: شبكة الأمان لما التاجر جديد، أو عشان يبان إن السعر
 *    اللي اتأخذ كان استثناء.
 *
 * المسودات بره الحساب: الفاتورة اللي لسه ماتأكّدتش مش بيعة حصلت.
 */
class PriceHistoryService
{
    /**
     * آخر سعر بيع للصنف — للتاجر ده ولأي تاجر.
     *
     * @return array{forParty: array<string, mixed>|null, anyone: array<string, mixed>|null}
     */
    public function lastSale(Product $product, ?int $customerId = null): array
    {
        return [
            'forParty' => $customerId === null
                ? null
                : $this->lastLine($product, Invoice::TYPE_SALE, 'customer_id', $customerId),
            'anyone' => $this->lastLine($product, Invoice::TYPE_SALE),
        ];
    }

    /**
     * آخر سعر شراء للصنف — من المورد ده ومن أي مورد.
     *
     * سعر الشراء بيرجع **بعملة الفاتورة** مش بالجنيه: المستخدم بيكتب
     * في خانة السعر بعملة المورد، والرقم اللي بيتحط في الخانة لازم
     * يكون بنفس العملة. الجنيه بيتحسب معاه عشان المقارنة.
     *
     * @return array{forParty: array<string, mixed>|null, anyone: array<string, mixed>|null}
     */
    public function lastPurchase(Product $product, ?int $supplierId = null): array
    {
        return [
            'forParty' => $supplierId === null
                ? null
                : $this->lastLine($product, Invoice::TYPE_PURCHASE, 'supplier_id', $supplierId),
            'anyone' => $this->lastLine($product, Invoice::TYPE_PURCHASE),
        ];
    }

    /**
     * آخر بند على الصنف ده في فاتورة من النوع ده.
     *
     * بيرجع **سعر الوحدة الصافي** بعد خصم البند — ده الرقم اللي
     * اتعامل بيه فعلاً، والسعر المكتوب من غير الخصم بيكذب على اللي
     * بيقارن.
     *
     * @return array<string, mixed>|null
     */
    private function lastLine(
        Product $product,
        string $type,
        ?string $partyColumn = null,
        ?int $partyId = null,
    ): ?array {
        $row = DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoice_items.product_id', $product->id)
            ->where('invoices.type', $type)
            // المسودة مش بيعة حصلت
            ->where('invoices.status', Invoice::STATUS_CONFIRMED)
            ->when(
                $partyColumn !== null,
                fn (Builder $query) => $query->where('invoices.'.$partyColumn, $partyId)
            )
            ->orderByDesc('invoices.date')
            ->orderByDesc('invoices.id')
            ->selectRaw(
                'invoice_items.quantity as quantity,'
                .' invoice_items.unit_price as unit_price,'
                .' invoice_items.discount as discount,'
                .' invoices.number as number,'
                .' invoices.date as date,'
                .' invoices.id as invoice_id,'
                .' invoices.currency as currency,'
                .' invoices.exchange_rate as rate'
            )
            ->first();

        if ($row === null) {
            return null;
        }

        $quantity = (float) $row->quantity;

        // الصافي للوحدة بعد خصم البند — ده الرقم اللي اتعامل بيه فعلاً
        $price = $quantity > 0
            ? round((((float) $row->unit_price * $quantity) - (float) $row->discount) / $quantity, 2)
            : (float) $row->unit_price;

        return [
            'price' => $price,
            'quantity' => $quantity,
            'currency' => $row->currency,
            // بالجنيه كمان عشان المقارنة تبقى على نفس الأساس
            'priceEgp' => round($price * (float) $row->rate, 2),
            'date' => $row->date,
            'number' => $row->number,
            'invoiceId' => (int) $row->invoice_id,
        ];
    }
}
