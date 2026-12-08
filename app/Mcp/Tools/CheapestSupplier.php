<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Services\PriceReportService;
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
#[Title('أرخص مورد لصنف')]
#[Description('مقارنة أسعار الموردين على صنف: آخر سعر من كل مورد بعملته، سعر الصرف، والتكلفة الواصلة بالجنيه (شاملة الشحن والجمارك والتخليص) ومتوسطها. المقارنة بالتكلفة الواصلة مش بالسعر المكتوب، والأرخص بيتصدّر. ابحث باسم الصنف أو الكود.')]
class CheapestSupplier extends Tool
{
    use FormatsErpData;

    public function __construct(private readonly PriceReportService $prices) {}

    public function handle(Request $request): Response
    {
        $term = trim((string) $request->get('product'));

        $rows = $this->prices->supplierComparison($term)['rows'];

        if ($rows === []) {
            return Response::text(
                "مفيش صنف اسمه أو كوده يشبه «{$term}» اتشري بفاتورة مؤكّدة، "
                .'فمفيش أسعار موردين أقارنها.'
            );
        }

        // صنفين تلاتة كفاية — المقارنة بتتقرا، والعشرين سطر مابتتقراش
        $blocks = array_map(
            fn (array $row): string => $this->block($row),
            array_slice($rows, 0, 3),
        );

        $output = implode("\n\n", $blocks);

        if (count($rows) > 3) {
            $output .= "\n\n(في ".(count($rows) - 3).' أصناف تانية مطابقة — ضيّق البحث لو مش دول.)';
        }

        return Response::text($output);
    }

    /**
     * صنف واحد وموردينه.
     *
     * @param  array<string, mixed>  $row
     */
    private function block(array $row): string
    {
        $suppliers = $row['suppliers'];
        $cheapest = $suppliers[0];

        $lines = [
            $row['sku'].' — '.$row['name'],
            'الأرخص: '.$cheapest['name'].' بتكلفة واصلة '
                .$this->money($cheapest['landed']).' للـ'.($row['unit'] ?? 'وحدة')
                .' (سعره '.$this->money($cheapest['lastPrice'], $cheapest['currency'])
                .' × سعر صرف '.$this->quantity($cheapest['rate']).')',
        ];

        if ($row['spread'] > 0) {
            $lines[] = 'الفرق بين الأرخص والأغلى: '.$this->money($row['spread']).' للوحدة';
        }

        $lines[] = '';
        $lines[] = $this->table(
            ['المورد', 'آخر سعر', 'سعر الصرف', 'التكلفة الواصلة', 'متوسط الواصل', 'آخر فاتورة'],
            array_values(array_map(fn (array $supplier): array => [
                $supplier['name'].($supplier['cheapest'] ? ' ✔' : ''),
                $this->money($supplier['lastPrice'], $supplier['currency']),
                $this->quantity($supplier['rate']),
                $this->money($supplier['landed']).($supplier['estimated'] ? ' (تقديري)' : ''),
                $this->money($supplier['averageLanded']),
                $supplier['date'].' · '.$supplier['number'],
            ], $suppliers)),
        );

        /*
         * التحذير بيتكتب صريح.
         *
         * الرقم التقديري مالوش مصاريف وصول متسجّلة، فهو **أقل من
         * الحقيقة** — ولو عدّى من غير ما حد ياخد باله، المقارنة
         * بتورّي مورد أرخص وهو مش أرخص.
         */
        if ($row['estimated']) {
            $lines[] = '';
            $lines[] = '⚠ الأرقام المعلّمة «تقديري» محسوبة بالسعر × سعر الصرف من غير '
                .'مصاريف الوصول، لأن الشراء ده مالوش حركة مخزون بتكلفة متسجّلة — '
                .'التكلفة الحقيقية أعلى، فماتبنيش عليها قرار من غير ما تراجع الفاتورة.';
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product' => $schema->string()
                ->description('اسم الصنف أو جزء منه، أو الكود (SKU).')
                ->required(),
        ];
    }
}
