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
#[Title('آخر أسعار صنف')]
#[Description('آخر سعر بيع لكل تاجر وآخر سعر شراء من كل مورد على صنف، ومعاه تاريخ ورقم الفاتورة. السعر صافي بعد خصم البند، والفواتير المؤكّدة بس. بيجاوب على «بعنا الصنف ده بكام ولمين؟» و«آخر مرة اشترينا بكام؟». ابحث باسم الصنف أو الكود.')]
class ProductPriceHistory extends Tool
{
    use FormatsErpData;

    public function __construct(private readonly PriceReportService $prices) {}

    public function handle(Request $request): Response
    {
        $term = trim((string) $request->get('product'));

        $rows = $this->prices->lastPrices(
            $term,
            $this->id($request->get('customer_id')),
            $this->id($request->get('supplier_id')),
        )['rows'];

        if ($rows === []) {
            return Response::text(
                "مفيش صنف اسمه أو كوده يشبه «{$term}» اتباع أو اتشرى بفاتورة مؤكّدة."
            );
        }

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
     * صنف واحد وأطرافه.
     *
     * @param  array<string, mixed>  $row
     */
    private function block(array $row): string
    {
        $sales = $this->ofType($row, 'sale');
        $purchases = $this->ofType($row, 'purchase');

        $lines = [$row['sku'].' — '.$row['name']];

        if ($sales !== []) {
            $lines[] = '';
            $lines[] = 'آخر سعر بيع لكل تاجر:';
            $lines[] = $this->table(
                ['التاجر', 'السعر', 'الكمية', 'التاريخ', 'الفاتورة'],
                array_map(fn (array $party): array => [
                    $party['party'],
                    $this->money($party['price'], $party['currency']),
                    $this->quantity($party['quantity'], $row['unit']),
                    $party['date'],
                    $party['number'],
                ], $sales),
            );
        }

        if ($purchases !== []) {
            $lines[] = '';
            $lines[] = 'آخر سعر شراء من كل مورد:';
            /*
             * عمود «بالجنيه» موجود هنا ومش موجود في البيع.
             *
             * الشراء بعملة المورد، و«4.20» من غير عملتها ومن غير
             * مقابلها بالجنيه رقم مالوش معنى جنب سعر بيع بالجنيه على
             * نفس الورقة.
             */
            $lines[] = $this->table(
                ['المورد', 'السعر', 'بالجنيه', 'الكمية', 'التاريخ', 'الفاتورة'],
                array_map(fn (array $party): array => [
                    $party['party'],
                    $this->money($party['price'], $party['currency']),
                    $this->money($party['priceEgp']),
                    $this->quantity($party['quantity'], $row['unit']),
                    $party['date'],
                    $party['number'],
                ], $purchases),
            );
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function ofType(array $row, string $type): array
    {
        return array_values(array_filter(
            $row['parties'],
            fn (array $party): bool => $party['type'] === $type,
        ));
    }

    private function id(mixed $value): ?int
    {
        return filled($value) && (int) $value > 0 ? (int) $value : null;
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
            'customer_id' => $schema->integer()
                ->description('رقم التاجر — بيضيّق النتيجة على بيعه هو بس.'),
            'supplier_id' => $schema->integer()
                ->description('رقم المورد — بيضيّق النتيجة على الشراء منه هو بس.'),
        ];
    }
}
