<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Services\TreasuryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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
#[Title('ملخّص الخزينة')]
#[Description('حركة الخزينة في فترة: الداخل (تحصيلات من التجار) والخارج (مدفوعات للموردين + المصروفات) والصافي، ومفصّلة على طريقة الدفع — نقدي وبنكي وشيكات. استعملها لأسئلة زي «الخزينة عاملة إيه الشهر ده» أو «دخل كام نقدي». كل الأرقام بالجنيه بعد تحويل العملات بسعر صرف كل سند.')]
class TreasurySummary extends Tool
{
    use FormatsErpData;

    public function __construct(private readonly TreasuryService $treasury) {}

    public function handle(Request $request): Response
    {
        [$from, $to] = $this->range($request->get('from'), $request->get('to'));

        $filters = ['from' => $from, 'to' => $to];
        $totals = $this->treasury->totals($filters);
        $byMethod = $this->treasury->byMethod($filters);

        if ($byMethod->isEmpty()) {
            return Response::text("مفيش حركة خزينة بين {$from} و{$to}.");
        }

        $rows = $byMethod->map(fn (array $row): array => [
            $row['label'],
            $this->money($row['in']),
            $this->money($row['out']),
            $this->money($row['in'] - $row['out']),
            (string) $row['count'],
        ])->all();

        return Response::text(
            "حركة الخزينة من {$from} لـ {$to}\n\n"
            .'الداخل: '.$this->money($totals['in'])
            .' · الخارج: '.$this->money($totals['out'])
            .' · الصافي: '.$this->money($totals['net'])."\n\n"
            .$this->table(['الطريقة', 'داخل', 'خارج', 'الصافي', 'عدد السندات'], $rows)
            ."\n\nالخارج شامل مدفوعات الموردين والمصروفات مع بعض."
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
