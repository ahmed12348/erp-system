<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Services\ReportService;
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
#[Title('ملخّص المشتريات')]
#[Description('إجمالي المشتريات في فترة، مقسّمة باليوم أو بالشهر: عدد الفواتير، الصافي، الضريبة، الإجمالي، والمدفوع — بالجنيه، ومعاها تقسيم بعملة كل مورد. الفترة الافتراضية آخر 30 يوم.')]
class PurchasesSummary extends Tool
{
    use FormatsErpData;

    public function __construct(private readonly ReportService $reports) {}

    public function handle(Request $request): Response
    {
        [$from, $to] = $this->range($request->get('from'), $request->get('to'));
        $groupBy = $request->get('group_by') === 'day' ? 'day' : 'month';

        $report = $this->reports->purchasesByPeriod($from, $to, $groupBy);
        $totals = $report['totals'];

        if ($report['rows'] === []) {
            return Response::text("لسه مفيش فواتير شراء مؤكّدة من {$from} إلى {$to}.");
        }

        $rows = array_map(fn (array $row): array => [
            $row['period'],
            (string) $row['count'],
            $this->money($row['net']),
            $this->money($row['tax']),
            $this->money($row['total']),
            $this->money($row['paid']),
        ], array_slice($report['rows'], 0, 60));

        $output = "المشتريات من {$from} إلى {$to} (كل الأرقام بالجنيه)\n"
            .'عدد الفواتير: '.(int) $totals['count']
            .' · الصافي: '.$this->money($totals['net'])
            .' · الضريبة: '.$this->money($totals['tax'])
            .' · الإجمالي: '.$this->money($totals['total'])
            .' · المدفوع: '.$this->money($totals['paid'])
            .' · المتبقي: '.$this->money($totals['total'] - $totals['paid'])."\n\n"
            .$this->table(
                [$groupBy === 'day' ? 'اليوم' : 'الشهر', 'فواتير', 'الصافي', 'الضريبة', 'الإجمالي', 'المدفوع'],
                $rows
            );

        /*
         * التقسيم بالعملة بيتعرض لما يكون في أكتر من واحدة بس.
         *
         * كله بالجنيه؟ يبقى الجدول اللي فوق هو نفسه، وتكراره بيزوّد
         * الرد من غير ما يضيف معلومة.
         */
        if (count($report['byCurrency']) > 1) {
            $output .= "\n\nالتقسيم بالعملة:\n".$this->table(
                ['العملة', 'فواتير', 'الإجمالي بعملته', 'المقابل بالجنيه'],
                array_map(fn (array $row): array => [
                    $row['currency'],
                    (string) $row['count'],
                    $this->money($row['total'], $row['currency']),
                    $this->money($row['totalEgp']),
                ], $report['byCurrency']),
            );
        }

        return Response::text($output);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()
                ->description('تاريخ البداية بصيغة YYYY-MM-DD (الافتراضي: من 30 يوم).'),
            'to' => $schema->string()
                ->description('تاريخ النهاية بصيغة YYYY-MM-DD (الافتراضي: النهارده).'),
            'group_by' => $schema->string()
                ->description('التقسيم: day أو month (الافتراضي month).')
                ->enum(['day', 'month']),
        ];
    }
}
