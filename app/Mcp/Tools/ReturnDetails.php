<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\PaymentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[Title('تفاصيل مرتجع')]
#[Description('تفاصيل مرتجع كامل: الطرف، التاريخ، سبب الإرجاع، البنود المرتجعة بكمياتها وأسعارها، القيمة والضريبة، الفاتورة الأصلية، والرد النقدي لو حصل. بتشتغل برقم المرتجع، ولو مابعتّش رقم بترجّع آخر مرتجع.')]
class ReturnDetails extends Tool
{
    use FormatsErpData;

    public function handle(Request $request): Response
    {
        $number = trim((string) $request->get('number'));
        $type = (string) $request->get('type');

        $return = $this->find($number, $type);

        if (! $return) {
            return $number === ''
                ? Response::text('لسه مفيش مرتجعات في السيستم.')
                : Response::text("مفيش مرتجع برقم «{$number}».");
        }

        $isSale = $return->type === Invoice::TYPE_SALE_RETURN;
        $currency = $return->currency;

        $header = [
            ($isSale ? 'مرتجع بيع' : 'مرتجع شراء').' رقم '.$return->number,
            'التاريخ: '.$return->date->toDateString(),
            'الطرف: '.($return->customer?->name ?? $return->supplier?->name ?? '—'),
            'سبب الإرجاع: '.($return->returnReasonLabel() ?? '—'),
            'المخزن: '.($return->warehouse?->name ?? '—'),
            'الفاتورة الأصلية: '.($return->originalInvoice?->number
                ?? ($return->is_orphan_return ? 'مفيش — ده مرتجع اتسجّل من غير فاتورة' : '—')),
            'سجّله: '.($return->user?->name ?? '—'),
        ];

        $rows = $return->items->map(fn (InvoiceItem $item): array => [
            $item->product?->sku ?? '—',
            $item->product?->name ?? '—',
            $this->quantity($item->quantity, $item->product?->unit),
            $this->money($item->unit_price, $currency),
            $this->money($item->total, $currency),
        ])->all();

        $totals = [
            'الصافي: '.$this->money($return->subtotal, $currency),
            'الضريبة: '.$this->money($return->tax, $currency),
            'إجمالي المرتجع: '.$this->money($return->total, $currency),
        ];

        return Response::text(
            implode("\n", $header)."\n\n"
            .$this->table(['الكود', 'الصنف', 'الكمية', 'السعر', 'الإجمالي'], $rows)."\n\n"
            .implode(' · ', $totals)."\n\n"
            .$this->refundLine($return, $isSale)."\n"
            .$this->stockLine($isSale)
        );
    }

    /**
     * الرد النقدي — اختياري، وده أول سؤال بييجي ورا المرتجع.
     *
     * المرتجع من غير رد نقدي بيقلّل رصيد الطرف وبس، والفرق ده بيتقال
     * صراحةً عشان اللي بيقرا مايفتكرش إن فيه فلوس اتحركت.
     */
    private function refundLine(Invoice $return, bool $isSale): string
    {
        $refund = $return->payments->first();

        if ($refund === null) {
            return 'الرد النقدي: مفيش — المرتجع قلّل رصيد الطرف من غير ما فلوس تتحرّك.';
        }

        return 'الرد النقدي: '.$this->money($refund->amount, $refund->currency)
            .' ('.(PaymentService::METHOD_LABELS[$refund->method] ?? $refund->method).')'
            .' يوم '.$refund->date->toDateString()
            .' — سند رقم '.$refund->id
            .($isSale ? ' (فلوس خرجت من الخزينة)' : ' (فلوس دخلت الخزينة)');
    }

    private function stockLine(bool $isSale): string
    {
        return 'أثر المخزون: '.($isSale
            ? 'البضاعة رجعت للمخزن بالتكلفة اللي خرجت بيها.'
            : 'البضاعة خرجت من المخزن بتكلفة شرائها.');
    }

    private function find(string $number, ?string $type): ?Invoice
    {
        $types = in_array($type, Invoice::RETURN_TYPES, true)
            ? [$type]
            : Invoice::RETURN_TYPES;

        $query = Invoice::query()
            ->whereIn('type', $types)
            ->with([
                'items.product:id,sku,name,unit',
                'customer:id,name', 'supplier:id,name',
                'warehouse:id,name', 'user:id,name',
                'originalInvoice:id,number', 'payments',
            ]);

        if ($number !== '') {
            return $query
                ->where(fn (Builder $inner) => $inner
                    ->where('number', $number)
                    ->orWhere('number', 'like', '%'.$number.'%'))
                ->first();
        }

        return $query->latest('date')->latest('id')->first();
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'number' => $schema->string()
                ->description('رقم المرتجع، مثلاً SR-2026-00004. سيبه فاضي عشان تجيب آخر مرتجع.'),
            'type' => $schema->string()
                ->description('النوع لما مابتبعتش رقم: sale_return أو purchase_return (الافتراضي: الاتنين).')
                ->enum([Invoice::TYPE_SALE_RETURN, Invoice::TYPE_PURCHASE_RETURN]),
        ];
    }
}
