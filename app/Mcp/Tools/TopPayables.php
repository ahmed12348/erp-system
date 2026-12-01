<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Services\SupplierService;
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
#[Title('المستحق للموردين')]
#[Description('الموردين اللي علينا ليهم فلوس، مرتّبين من الأكبر، كل واحد بعملته ومعاه المقابل بالجنيه، والإجمالي. استعملها لأسئلة زي «إحنا علينا كام للموردين» أو «مين أكتر مورد علينا».')]
class TopPayables extends Tool
{
    use FormatsErpData;

    public function __construct(private readonly SupplierService $suppliers) {}

    public function handle(Request $request): Response
    {
        $limit = (int) ($request->get('limit') ?: 10);

        $payables = array_values(array_filter(
            $this->suppliers->payables(),
            fn (array $row): bool => $row['balance'] > 0,
        ));

        if ($payables === []) {
            return Response::text('مفيش مستحقات على الشركة لأي مورد — كله متسدّد.');
        }

        $total = $this->suppliers->totalPayableEgp();
        $shown = array_slice($payables, 0, $limit);

        $rows = array_map(fn (array $row): array => [
            $row['name'],
            $row['country'] ?? '—',
            $this->money($row['balance'], $row['currency']),
            $this->money($row['balanceEgp']),
            (string) $row['invoiceCount'],
        ], $shown);

        return Response::text(
            'إجمالي المستحق لكل الموردين: '.$this->money($total)
            .' (محوّل للجنيه بآخر سعر صرف لكل مورد)'."\n"
            .'عدد الموردين اللي عليهم رصيد: '.count($payables)."\n\n"
            .$this->table(
                ['المورد', 'البلد', 'المستحق بعملته', 'المقابل بالجنيه', 'فواتير'],
                $rows
            )
        );
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()
                ->description('عدد الموردين اللي يرجعوا (الافتراضي 10).')
                ->min(1)
                ->max(50),
        ];
    }
}
