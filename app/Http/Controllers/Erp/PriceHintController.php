<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\PriceHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «آخر سعر» على سطر الفاتورة.
 *
 * نداء صغير بيتعمل لما المستخدم يختار صنف — مش مصفوفة بتتبعت مع
 * الصفحة. السبب حسابي: عشرين تاجر × خمسميت صنف يبقى عشرة آلاف سطر
 * في كل فتحة لفورم الفاتورة، وأغلبهم عمره ما هيتقرا. والنداء هنا
 * بيقرا سطرين بس.
 *
 * JSON مش Inertia عن قصد: ده مش تنقّل بين صفحات، ده سطر بيتعبّى جنب
 * الخانة من غير ما الصفحة تترسم من أول وجديد.
 */
class PriceHintController extends Controller
{
    public function __construct(private readonly PriceHistoryService $history) {}

    public function __invoke(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:sale,purchase'],
            'customer_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
        ]);

        $hints = $data['type'] === 'purchase'
            ? $this->history->lastPurchase($product, $data['supplier_id'] ?? null)
            : $this->history->lastSale($product, $data['customer_id'] ?? null);

        return response()->json([
            'productId' => $product->id,
            'type' => $data['type'],
            ...$hints,
        ]);
    }
}
