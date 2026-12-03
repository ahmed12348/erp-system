<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockCount;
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
#[Title('أذون المخزن والجرد')]
#[Description('أذون الإضافة والخصم وأوراق الجرد: الرقم، النوع، المخزن، السبب (جرد، تالف، فقد، هدية، رصيد أول المدة)، الحالة (مسودة أو معتمد) وقيمة الإذن. ابعت رقم إذن عشان تجيب بنوده. **الاعتماد هو اللي بيحرّك البضاعة** — الإذن المسودة مالوش أي أثر على أي رصيد. استعملها لأسئلة زي «إيه اللي اتخصم من المخزن» أو «آخر جرد اتعمل إمتى».')]
class StockDocuments extends Tool
{
    use FormatsErpData;

    public function handle(Request $request): Response
    {
        $number = trim((string) $request->get('number'));

        if ($number !== '') {
            return $this->details($number);
        }

        return (string) $request->get('kind') === 'count'
            ? $this->counts($request)
            : $this->adjustments($request);
    }

    /** بنود إذن واحد */
    private function details(string $number): Response
    {
        $adjustment = StockAdjustment::query()
            ->with(['items.product:id,sku,name,unit', 'warehouse:id,name', 'user:id,name', 'approver:id,name'])
            ->where('number', $number)
            ->orWhere('number', 'like', '%'.$number.'%')
            ->first();

        if (! $adjustment) {
            return Response::text("مفيش إذن مخزن برقم «{$number}».");
        }

        $header = [
            $adjustment->typeLabel().' رقم '.$adjustment->number,
            'التاريخ: '.$adjustment->date->toDateString(),
            'المخزن: '.($adjustment->warehouse?->name ?? '—'),
            'السبب: '.$adjustment->reasonLabel(),
            'الحالة: '.($adjustment->isApproved() ? 'معتمد' : 'مسودة — ماحركش بضاعة لسه'),
            'كتبه: '.($adjustment->user?->name ?? '—'),
        ];

        if ($adjustment->isApproved()) {
            $header[] = 'اعتمده: '.($adjustment->approver?->name ?? '—')
                .($adjustment->approved_at ? ' يوم '.$adjustment->approved_at->toDateString() : '');
        }

        $header[] = 'قيمة الإذن: '.$this->money($adjustment->value());

        $rows = $adjustment->items->map(fn (StockAdjustmentItem $item): array => [
            $item->product?->sku ?? '—',
            $item->product?->name ?? '—',
            $this->quantity($item->quantity, $item->product?->unit),
            $this->money($item->unit_cost),
            $this->money((float) $item->quantity * (float) $item->unit_cost),
        ])->all();

        return Response::text(
            implode("\n", $header)."\n\n"
            .$this->table(['الكود', 'الصنف', 'الكمية', 'التكلفة', 'القيمة'], $rows)
            .($adjustment->notes ? "\n\nملاحظات: ".$adjustment->notes : '')
        );
    }

    private function adjustments(Request $request): Response
    {
        $type = (string) $request->get('type');
        $limit = (int) ($request->get('limit') ?: 10);

        $rows = StockAdjustment::query()
            ->with(['warehouse:id,name', 'user:id,name', 'items'])
            ->when(
                isset(StockAdjustment::TYPE_LABELS[$type]),
                fn (Builder $query) => $query->where('type', $type)
            )
            ->when(
                in_array((string) $request->get('status'), ['draft', 'approved'], true),
                fn (Builder $query) => $query->where('status', $request->get('status'))
            )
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

        if ($rows->isEmpty()) {
            return Response::text('لسه مفيش أذون إضافة ولا خصم في السيستم.');
        }

        return Response::text(
            'آخر '.$rows->count()." من أذون المخزن\n\n"
            .$this->table(
                ['الرقم', 'التاريخ', 'النوع', 'المخزن', 'السبب', 'الحالة', 'القيمة'],
                $rows->map(fn (StockAdjustment $adjustment): array => [
                    $adjustment->number,
                    $adjustment->date->toDateString(),
                    $adjustment->typeLabel(),
                    $adjustment->warehouse?->name ?? '—',
                    $adjustment->reasonLabel(),
                    $adjustment->isApproved() ? 'معتمد' : 'مسودة',
                    $this->money($adjustment->value()),
                ])->all(),
            )
            ."\n\nابعت رقم الإذن في نفس الأداة عشان تجيب بنوده."
        );
    }

    private function counts(Request $request): Response
    {
        $limit = (int) ($request->get('limit') ?: 10);

        $rows = StockCount::query()
            ->with(['warehouse:id,name', 'category:id,name', 'user:id,name'])
            ->withCount('items')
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

        if ($rows->isEmpty()) {
            return Response::text('لسه مفيش أوراق جرد في السيستم.');
        }

        return Response::text(
            'آخر '.$rows->count()." من أوراق الجرد\n\n"
            .$this->table(
                ['الرقم', 'التاريخ', 'المخزن', 'التصنيف', 'أصناف', 'الحالة', 'فتحها'],
                $rows->map(fn (StockCount $count): array => [
                    $count->number,
                    $count->date->toDateString(),
                    $count->warehouse?->name ?? '—',
                    $count->category?->name ?? 'كل التصنيفات',
                    (string) $count->items_count,
                    $count->statusLabel(),
                    $count->user?->name ?? '—',
                ])->all(),
            )
            ."\n\nفروق الجرد المعتمد بتطلع كأذون إضافة وخصم — دوّر عليها بسبب «جرد»."
        );
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'number' => $schema->string()
                ->description('رقم الإذن، مثلاً ADD-2026-00003 أو DED-2026-00001 — بيرجّع بنوده. سيبه فاضي عشان تجيب القايمة.'),
            'kind' => $schema->string()
                ->description('نوع المستند: adjustment أذون إضافة وخصم (الافتراضي)، أو count أوراق الجرد.')
                ->enum(['adjustment', 'count']),
            'type' => $schema->string()
                ->description('للأذون: addition إضافة أو deduction خصم (الافتراضي: الاتنين).')
                ->enum([StockAdjustment::TYPE_ADDITION, StockAdjustment::TYPE_DEDUCTION]),
            'status' => $schema->string()
                ->description('للأذون: draft مسودة أو approved معتمد (الافتراضي: الاتنين).')
                ->enum(['draft', 'approved']),
            'from' => $schema->string()
                ->description('تاريخ البداية بصيغة YYYY-MM-DD (اختياري).'),
            'to' => $schema->string()
                ->description('تاريخ النهاية بصيغة YYYY-MM-DD (اختياري).'),
            'limit' => $schema->integer()
                ->description('عدد المستندات اللي ترجع (الافتراضي 10).')
                ->min(1)
                ->max(50),
        ];
    }
}
