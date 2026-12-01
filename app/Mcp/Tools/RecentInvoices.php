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
#[Title('آخر الفواتير')]
#[Description('آخر الفواتير المعمولة — بيع أو شراء أو مرتجع — بأرقامها وتواريخها وأطرافها وإجمالياتها والمتبقي عليها. ينفع تفلتر بتاجر أو مورد، أو بفترة، أو بحالة الفاتورة. استعملها لأسئلة زي «آخر فاتورة بيع» أو «فواتير الشهر ده».')]
class RecentInvoices extends Tool
{
    use FormatsErpData;

    private const TYPES = [
        Invoice::TYPE_SALE => 'فواتير بيع',
        Invoice::TYPE_PURCHASE => 'فواتير شراء',
        Invoice::TYPE_SALE_RETURN => 'مرتجعات بيع',
        Invoice::TYPE_PURCHASE_RETURN => 'مرتجعات شراء',
    ];

    private const STATUSES = [
        Invoice::STATUS_DRAFT => 'مسودة',
        Invoice::STATUS_CONFIRMED => 'مؤكّدة',
        Invoice::STATUS_CANCELLED => 'ملغية',
    ];

    public function handle(Request $request): Response
    {
        $type = $this->typeOf($request->get('type'));
        $party = trim((string) $request->get('party'));
        $status = (string) $request->get('status');
        $limit = (int) ($request->get('limit') ?: 10);

        $invoices = Invoice::query()
            ->where('type', $type)
            ->with(['customer:id,name', 'supplier:id,name'])
            ->when(filled($party), fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner
                    ->whereHas('customer', fn (Builder $c) => $c->where('name', 'like', '%'.$party.'%'))
                    ->orWhereHas('supplier', fn (Builder $s) => $s->where('name', 'like', '%'.$party.'%'))
            ))
            ->when(
                isset(self::STATUSES[$status]),
                fn (Builder $query) => $query->where('status', $status)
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

        if ($invoices->isEmpty()) {
            return Response::text($this->nothing($type, $party, $status));
        }

        $rows = $invoices->map(fn (Invoice $invoice): array => [
            $invoice->number,
            $invoice->date->toDateString(),
            $invoice->customer?->name ?? $invoice->supplier?->name ?? '—',
            $this->money($invoice->total, $invoice->currency),
            $this->money($invoice->paid, $invoice->currency),
            $this->money($invoice->remaining, $invoice->currency),
            self::STATUSES[$invoice->status] ?? $invoice->status,
        ])->all();

        return Response::text(
            'آخر '.$invoices->count().' من '.self::TYPES[$type]
            .($party !== '' ? " لـ «{$party}»" : '')."\n\n"
            .$this->table(
                ['الرقم', 'التاريخ', 'الطرف', 'الإجمالي', 'المدفوع', 'المتبقي', 'الحالة'],
                $rows
            )
        );
    }

    /**
     * مفيش نتايج — والجملة بتقول ليه بالظبط.
     *
     * «لسه مفيش فواتير بيع» غير «مفيش فواتير بيع لأحمد» غير «مفيش
     * فواتير بيع مؤكّدة». اللي بيقرا الرد بيحوّله لكلام للمستخدم،
     * فالفرق ده هو اللي بيمنعه يقول «مفيش بيانات» وخلاص.
     */
    private function nothing(string $type, string $party, string $status): string
    {
        $label = self::TYPES[$type];

        if ($party !== '') {
            return "مفيش {$label} لـ «{$party}».";
        }

        if (isset(self::STATUSES[$status])) {
            return "مفيش {$label} بحالة «".self::STATUSES[$status].'».';
        }

        return "لسه مفيش {$label} في السيستم.";
    }

    /** النوع المطلوب — والافتراضي البيع، أشهر سؤال في النظام */
    private function typeOf(mixed $type): string
    {
        $value = (string) $type;

        return isset(self::TYPES[$value]) ? $value : Invoice::TYPE_SALE;
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()
                ->description('نوع الفاتورة: sale أو purchase أو sale_return أو purchase_return (الافتراضي sale).')
                ->enum([
                    Invoice::TYPE_SALE,
                    Invoice::TYPE_PURCHASE,
                    Invoice::TYPE_SALE_RETURN,
                    Invoice::TYPE_PURCHASE_RETURN,
                ]),
            'party' => $schema->string()
                ->description('اسم التاجر أو المورد أو جزء منه — للفلترة على طرف واحد.'),
            'from' => $schema->string()
                ->description('تاريخ البداية بصيغة YYYY-MM-DD (اختياري).'),
            'to' => $schema->string()
                ->description('تاريخ النهاية بصيغة YYYY-MM-DD (اختياري).'),
            'status' => $schema->string()
                ->description('حالة الفاتورة: draft أو confirmed أو cancelled (الافتراضي: الكل).')
                ->enum([Invoice::STATUS_DRAFT, Invoice::STATUS_CONFIRMED, Invoice::STATUS_CANCELLED]),
            'limit' => $schema->integer()
                ->description('عدد الفواتير اللي ترجع (الافتراضي 10).')
                ->min(1)
                ->max(50),
        ];
    }
}
