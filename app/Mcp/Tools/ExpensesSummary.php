<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\Expense;
use App\Services\ExpenseService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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
#[Title('المصروفات')]
#[Description('مصروفات فترة: الإجمالي، والتفصيل على بنود المصروفات (إيجار، مرتبات، نقل، كهربا…)، وآخر المصروفات المسجّلة بأرقامها وتواريخها. استعملها لأسئلة زي «صرفنا كام الشهر ده» أو «أكبر بند مصروفات».')]
class ExpensesSummary extends Tool
{
    use FormatsErpData;

    public function __construct(private readonly ExpenseService $expenses) {}

    public function handle(Request $request): Response
    {
        [$from, $to] = $this->range($request->get('from'), $request->get('to'));

        $report = $this->expenses->byCategory($from, $to);

        if ($report['total'] <= 0) {
            return Response::text("مفيش مصروفات مسجّلة بين {$from} و{$to}.");
        }

        $rows = [];

        foreach ($report['rows'] as $group) {
            if ($group['total'] <= 0) {
                continue;
            }

            $rows[] = [$group['name'], $this->money($group['total'])];

            // البنود تحت المجموعة — «الإجمالي 40 ألف» لوحده مابيقولش فين راحوا
            foreach ($group['children'] as $child) {
                if ($child['total'] > 0) {
                    $rows[] = ['— '.$child['name'], $this->money($child['total'])];
                }
            }
        }

        return Response::text(
            "مصروفات من {$from} لـ {$to}\n\n"
            .'الإجمالي: '.$this->money($report['total'])."\n\n"
            .$this->table(['البند', 'المبلغ'], $rows)."\n\n"
            .$this->latest($from, $to)
        );
    }

    /** آخر المصروفات بأرقامها — السؤال اللي بييجي ورا الإجمالي */
    private function latest(string $from, string $to): string
    {
        $rows = Expense::query()
            ->with('category:id,name')
            ->where('date', '>=', Carbon::parse($from)->toDateString())
            ->where('date', '<', Carbon::parse($to)->addDay()->toDateString())
            ->latest('date')
            ->latest('id')
            ->limit(10)
            ->get();

        if ($rows->isEmpty()) {
            return '';
        }

        return "آخر المصروفات المسجّلة:\n".$this->table(
            ['الرقم', 'التاريخ', 'البند', 'المبلغ', 'اتدفع لمين'],
            $rows->map(fn (Expense $expense): array => [
                $expense->number,
                $expense->date->toDateString(),
                $expense->category?->name ?? '—',
                $this->money($expense->amount),
                $expense->paid_to ?? $expense->notes ?? '—',
            ])->all(),
        );
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()
                ->description('تاريخ البداية بصيغة YYYY-MM-DD (الافتراضي: آخر 30 يوم).'),
            'to' => $schema->string()
                ->description('تاريخ النهاية بصيغة YYYY-MM-DD (الافتراضي: النهارده).'),
        ];
    }
}
