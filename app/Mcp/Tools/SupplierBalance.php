<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\Supplier;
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
#[Title('رصيد مورد')]
#[Description('حساب مورد معيّن بعملته: إجمالي المشتريات منه، المرتجعات، المدفوع له، والمستحق عليه. ابحث بالاسم أو جزء منه.')]
class SupplierBalance extends Tool
{
    use FormatsErpData;

    public function __construct(private readonly SupplierService $suppliers) {}

    public function handle(Request $request): Response
    {
        $term = trim((string) $request->get('name'));

        $matches = Supplier::query()
            ->where('name', 'like', '%'.$term.'%')
            ->orWhere('phone', 'like', '%'.$term.'%')
            ->orderBy('name')
            ->limit(10)
            ->get();

        if ($matches->isEmpty()) {
            return Response::text("مفيش مورد اسمه يشبه «{$term}».");
        }

        // أكتر من نتيجة: نرجّع القايمة عشان المستخدم يحدّد
        if ($matches->count() > 1) {
            return Response::text(
                "في أكتر من مورد بيطابقوا «{$term}»:\n\n"
                .$this->table(
                    ['المورد', 'البلد', 'المستحق عليه'],
                    $matches->map(fn (Supplier $supplier): array => [
                        $supplier->name,
                        $supplier->country ?? '—',
                        $this->money(
                            $this->suppliers->summary($supplier)['balance'],
                            $supplier->currency,
                        ),
                    ])->all()
                )
            );
        }

        $supplier = $matches->first();
        $summary = $this->suppliers->summary($supplier);
        $currency = $supplier->currency;

        return Response::text(implode("\n", [
            'المورد: '.$supplier->name,
            'البلد: '.($supplier->country ?? '—'),
            'التليفون: '.($supplier->phone ?? '—'),
            'العملة: '.$currency,
            'إجمالي المشتريات: '.$this->money($summary['purchases'], $currency),
            'المرتجعات: '.$this->money($summary['returns'], $currency),
            'المدفوع له: '.$this->money($summary['paid'], $currency),
            // الموجب هنا عكس التاجر بالظبط: إحنا اللي علينا
            'المستحق عليه (إحنا عليه): '.$this->money($summary['balance'], $currency),
            'عدد فواتير الشراء: '.$summary['invoiceCount'],
        ]));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()
                ->description('اسم المورد أو جزء منه، أو رقم تليفونه.')
                ->required(),
        ];
    }
}
