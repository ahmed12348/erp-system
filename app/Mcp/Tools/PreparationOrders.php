<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\PreparationOrder;
use App\Models\PreparationOrderItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[Title('طلبات التحضير')]
#[Description('طلبات التحضير اللي رايحة للمخزن: الرقم، التاجر، المخزن، الحالة (مفتوح، تم التحضير، اتحوّل لفاتورة، ملغي)، وعدد الأصناف. ابعت رقم طلب عشان تجيب بنوده بكمياتها المطلوبة والمحضّرة. الطلب المفتوح أو المحضّر **بيحجز** الكميات فبتتخصم من المتاح للبيع من غير ما تتحرّك من المخزن. مفيش أسعار على طلب التحضير أصلاً.')]
class PreparationOrders extends Tool
{
    use FormatsErpData;

    public function handle(Request $request): Response
    {
        $number = trim((string) $request->get('number'));

        if ($number !== '') {
            return $this->details($number);
        }

        return $this->listing($request);
    }

    /** بنود طلب واحد — «الطلب ده فيه إيه» */
    private function details(string $number): Response
    {
        $order = PreparationOrder::query()
            ->with(['items.product:id,sku,name,unit', 'customer:id,name,phone', 'warehouse:id,name', 'user:id,name', 'invoice:id,number'])
            ->where('number', $number)
            ->orWhere('number', 'like', '%'.$number.'%')
            ->first();

        if (! $order) {
            return Response::text("مفيش طلب تحضير برقم «{$number}».");
        }

        $header = [
            'طلب تحضير رقم '.$order->number,
            'التاريخ: '.$order->date->toDateString(),
            'التاجر: '.($order->customer?->name ?? '—'),
            'تليفون التاجر: '.($order->customer?->phone ?? 'مش مسجّل'),
            'المخزن: '.($order->warehouse?->name ?? '—'),
            'الحالة: '.$order->statusLabel(),
            'فتحه: '.($order->user?->name ?? '—'),
        ];

        if ($order->invoice !== null) {
            $header[] = 'اتحوّل لفاتورة: '.$order->invoice->number;
        }

        if ($order->isEditable()) {
            $header[] = 'الكميات دي **محجوزة** دلوقتي — متخصومة من المتاح للبيع ولسه على الرف.';
        }

        $rows = $order->items->map(fn (PreparationOrderItem $item): array => [
            $item->product?->sku ?? '—',
            $item->product?->name ?? '—',
            $this->quantity($item->quantity, $item->product?->unit),
            $item->prepared_quantity !== null
                ? $this->quantity($item->prepared_quantity, $item->product?->unit)
                : 'لسه ماتحضّرش',
        ])->all();

        return Response::text(
            implode("\n", $header)."\n\n"
            .$this->table(['الكود', 'الصنف', 'المطلوب', 'المحضّر'], $rows)
            .($order->notes ? "\n\nملاحظات: ".$order->notes : '')
        );
    }

    /** قايمة الطلبات */
    private function listing(Request $request): Response
    {
        $status = (string) $request->get('status');
        $customer = trim((string) $request->get('customer'));
        $limit = (int) ($request->get('limit') ?: 10);

        $orders = PreparationOrder::query()
            ->with(['customer:id,name', 'warehouse:id,name'])
            ->withCount('items')
            ->when(
                isset(PreparationOrder::STATUS_LABELS[$status]),
                fn (Builder $query) => $query->where('status', $status)
            )
            // «المفتوحة» في كلام الناس = اللي لسه حاجزة، مفتوح أو محضّر
            ->when(
                $status === 'reserving',
                fn (Builder $query) => $query->whereIn('status', PreparationOrder::RESERVING)
            )
            ->when(filled($customer), fn (Builder $query) => $query->whereHas(
                'customer',
                fn (Builder $c) => $c->where('name', 'like', '%'.$customer.'%')
            ))
            ->when(filled($request->get('from')), fn (Builder $query) => $query->where(
                'date', '>=', Carbon::parse((string) $request->get('from'))->toDateString()
            ))
            ->when(filled($request->get('to')), fn (Builder $query) => $query->where(
                'date', '<', Carbon::parse((string) $request->get('to'))->addDay()->toDateString()
            ))
            ->latest('date')
            ->latest('id')
            ->limit($limit)
            ->get();

        if ($orders->isEmpty()) {
            return Response::text($customer !== ''
                ? "مفيش طلبات تحضير لـ «{$customer}»."
                : 'لسه مفيش طلبات تحضير في السيستم.');
        }

        $rows = $orders->map(fn (PreparationOrder $order): array => [
            $order->number,
            $order->date->toDateString(),
            $order->customer?->name ?? '—',
            $order->warehouse?->name ?? '—',
            (string) $order->items_count,
            $order->statusLabel(),
        ])->all();

        return Response::text(
            'آخر '.$orders->count().' طلب تحضير'.($customer !== '' ? " لـ «{$customer}»" : '')."\n\n"
            .$this->table(['الرقم', 'التاريخ', 'التاجر', 'المخزن', 'أصناف', 'الحالة'], $rows)
            ."\n\nابعت رقم الطلب في نفس الأداة عشان تجيب بنوده."
        );
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'number' => $schema->string()
                ->description('رقم طلب التحضير، مثلاً PR-2026-00012 — بيرجّع بنود الطلب. سيبه فاضي عشان تجيب قايمة الطلبات.'),
            'status' => $schema->string()
                ->description('الحالة: open مفتوح، prepared اتحضّر، converted اتحوّل لفاتورة، cancelled ملغي، أو reserving لكل اللي لسه حاجز كميات.')
                ->enum(['open', 'prepared', 'converted', 'cancelled', 'reserving']),
            'customer' => $schema->string()
                ->description('اسم التاجر أو جزء منه.'),
            'from' => $schema->string()
                ->description('تاريخ البداية بصيغة YYYY-MM-DD (اختياري).'),
            'to' => $schema->string()
                ->description('تاريخ النهاية بصيغة YYYY-MM-DD (اختياري).'),
            'limit' => $schema->integer()
                ->description('عدد الطلبات اللي ترجع (الافتراضي 10).')
                ->min(1)
                ->max(50),
        ];
    }
}
