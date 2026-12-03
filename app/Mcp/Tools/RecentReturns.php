<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\Invoice;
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
#[Title('آخر المرتجعات')]
#[Description('آخر المرتجعات — بيع أو شراء — بأرقامها وتواريخها وأطرافها وقيمتها وسبب الإرجاع والفاتورة الأصلية. ينفع تفلتر بالطرف أو السبب أو الفترة. استعملها لأسئلة زي «إيه المرتجعات الأخيرة» أو «ليه البضاعة بترجع».')]
class RecentReturns extends Tool
{
    use FormatsErpData;

    private const TYPES = [
        Invoice::TYPE_SALE_RETURN => 'مرتجعات بيع',
        Invoice::TYPE_PURCHASE_RETURN => 'مرتجعات شراء',
    ];

    public function handle(Request $request): Response
    {
        $type = (string) $request->get('type');
        $party = trim((string) $request->get('party'));
        $reason = (string) $request->get('reason');
        $limit = (int) ($request->get('limit') ?: 10);

        $returns = Invoice::query()
            ->whereIn('type', isset(self::TYPES[$type]) ? [$type] : Invoice::RETURN_TYPES)
            ->where('status', Invoice::STATUS_CONFIRMED)
            ->with(['customer:id,name', 'supplier:id,name', 'originalInvoice:id,number'])
            ->when(filled($party), fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner
                    ->whereHas('customer', fn (Builder $c) => $c->where('name', 'like', '%'.$party.'%'))
                    ->orWhereHas('supplier', fn (Builder $s) => $s->where('name', 'like', '%'.$party.'%'))
            ))
            ->when(
                isset(Invoice::RETURN_REASONS[$reason]),
                fn (Builder $query) => $query->where('return_reason', $reason)
            )
            ->when(filled($request->get('from')), fn (Builder $query) => $query->where(
                'date', '>=', Carbon::parse((string) $request->get('from'))->toDateString()
            ))
            // «أقل من بكرة» عشان اليوم الأخير يدخل على MySQL و SQLite
            ->when(filled($request->get('to')), fn (Builder $query) => $query->where(
                'date', '<', Carbon::parse((string) $request->get('to'))->addDay()->toDateString()
            ))
            ->latest('date')
            ->latest('id')
            ->limit($limit)
            ->get();

        if ($returns->isEmpty()) {
            return Response::text($party !== ''
                ? "مفيش مرتجعات لـ «{$party}»."
                : 'لسه مفيش مرتجعات في السيستم.');
        }

        $rows = $returns->map(fn (Invoice $return): array => [
            $return->number,
            $return->date->toDateString(),
            $return->type === Invoice::TYPE_SALE_RETURN ? 'مرتجع بيع' : 'مرتجع شراء',
            $return->customer?->name ?? $return->supplier?->name ?? '—',
            $this->money($return->total, $return->currency),
            $return->returnReasonLabel() ?? '—',
            // المرتجع اليتيم مالوش فاتورة أصلية — وده بيتقال صراحةً
            $return->originalInvoice?->number ?? ($return->is_orphan_return ? 'من غير فاتورة' : '—'),
        ])->all();

        return Response::text(
            'آخر '.$returns->count().' مرتجع'.($party !== '' ? " لـ «{$party}»" : '')."\n\n"
            .$this->table(
                ['الرقم', 'التاريخ', 'النوع', 'الطرف', 'القيمة', 'السبب', 'الفاتورة الأصلية'],
                $rows
            )
            ."\n\nلتفاصيل مرتجع بعينه (البنود والرد النقدي) استعمل أداة تفاصيل الفاتورة برقمه."
        );
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()
                ->description('نوع المرتجع: sale_return مرتجع بيع أو purchase_return مرتجع شراء (الافتراضي: الاتنين).')
                ->enum([Invoice::TYPE_SALE_RETURN, Invoice::TYPE_PURCHASE_RETURN]),
            'party' => $schema->string()
                ->description('اسم التاجر أو المورد أو جزء منه.'),
            'reason' => $schema->string()
                ->description('سبب الإرجاع: damaged تالف، wrong_item صنف غلط، excess زيادة، expired منتهي، customer_refused التاجر رفض، other أخرى.')
                ->enum(array_keys(Invoice::RETURN_REASONS)),
            'from' => $schema->string()
                ->description('تاريخ البداية بصيغة YYYY-MM-DD (اختياري).'),
            'to' => $schema->string()
                ->description('تاريخ النهاية بصيغة YYYY-MM-DD (اختياري).'),
            'limit' => $schema->integer()
                ->description('عدد المرتجعات اللي ترجع (الافتراضي 10).')
                ->min(1)
                ->max(50),
        ];
    }
}
