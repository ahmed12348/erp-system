<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\StockMovement;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * تقريرَي الأسعار: «آخر الأسعار» و«مقارنة أسعار الموردين».
 *
 * `PriceHistoryService` بيجاوب على السؤال ده لصنف واحد وهو على سطر
 * فاتورة — «بعتله ده بكام؟». وده بيجاوب عليه **للمخزن كله مرة واحدة**:
 * الصنف، وكل طرف اتعامل عليه، وبكام. نفس القاعدتين بالظبط عشان
 * الرقمين مايفرقوش:
 *
 *  - الفواتير المؤكّدة بس. المسودة مش بيعة حصلت.
 *  - السعر الصافي للوحدة **بعد خصم البند**. السعر المكتوب من غير
 *    الخصم بيكذب على اللي بيقارن.
 *
 * والتقريرين لقطة لحظية مالهاش فترة عن قصد: «آخر سعر في الربع
 * التالت» رقم تاني خالص عن «آخر سعر»، وخلط الاتنين بيخلّي اللي بيفاوض
 * يقول رقم قديم وهو فاكره الحالي.
 *
 * **المقارنة بتتعمل على التكلفة الواصلة بالجنيه** مش على السعر
 * المكتوب: مورد بـ 4 دولار وشحنه غالي بيطلع أغلى من مورد بـ 4.2 من
 * غير مصاريف — والسعر المكتوب لوحده بيقول العكس.
 */
class PriceReportService
{
    /** أكتر من كده في السطر المفتوح بيبقى كشف حساب مش اتجاه سعر */
    private const HISTORY_LIMIT = 12;

    /**
     * آخر سعر بيع لكل تاجر وآخر سعر شراء من كل مورد — صنف ورا صنف.
     *
     * فلتر التاجر بيخلّي التقرير على البيع بتاعه، وفلتر المورد على
     * الشراء منه — وده المقصود منهم: اللي بيفلتر على تاجر مش عايز
     * يشوف مشتريات في نص الورقة.
     *
     * @return array{rows: list<array<string, mixed>>}
     */
    public function lastPrices(
        ?string $search = null,
        ?int $customerId = null,
        ?int $supplierId = null,
    ): array {
        $query = $this->lineQuery($search)
            ->whereIn('invoices.type', [Invoice::TYPE_SALE, Invoice::TYPE_PURCHASE])
            ->when($customerId !== null || $supplierId !== null, fn (Builder $query) => $query
                ->where(fn (Builder $inner) => $inner
                    ->when($customerId !== null, fn (Builder $q) => $q
                        ->orWhere(fn (Builder $sale) => $sale
                            ->where('invoices.type', Invoice::TYPE_SALE)
                            ->where('invoices.customer_id', $customerId)
                        )
                    )
                    ->when($supplierId !== null, fn (Builder $q) => $q
                        ->orWhere(fn (Builder $purchase) => $purchase
                            ->where('invoices.type', Invoice::TYPE_PURCHASE)
                            ->where('invoices.supplier_id', $supplierId)
                        )
                    )
                )
            )
            ->addSelect([
                'invoices.type as type',
                'invoices.customer_id as customer_id',
                'invoices.supplier_id as supplier_id',
                'customers.name as customer_name',
                'suppliers.name as supplier_name',
            ])
            ->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'invoices.supplier_id');

        $products = [];

        foreach ($this->rowsOf($query) as $line) {
            $isPurchase = $line['type'] === Invoice::TYPE_PURCHASE;
            $partyId = (int) ($isPurchase ? $line['supplier_id'] : $line['customer_id']);

            $products[$line['product_id']] ??= $this->productShell($line);

            /*
             * أول سطر بيوصل للطرف ده هو الأحدث — الاستعلام مرتّب
             * تنازلي بالتاريخ. اللي بعده أقدم، فبيتسيب.
             */
            $key = ($isPurchase ? 'p' : 's').':'.$partyId;

            if (isset($products[$line['product_id']]['parties'][$key])) {
                continue;
            }

            $price = $this->netUnitPrice($line);
            $rate = (float) $line['rate'] ?: 1.0;

            $products[$line['product_id']]['parties'][$key] = [
                'type' => $isPurchase ? 'purchase' : 'sale',
                'partyId' => $partyId,
                'party' => ($isPurchase ? $line['supplier_name'] : $line['customer_name']) ?? '—',
                'price' => $price,
                'currency' => $line['currency'],
                'priceEgp' => round($price * $rate, 2),
                'quantity' => (float) $line['quantity'],
                'date' => $this->dateOf($line),
                'number' => $line['number'],
                'invoiceId' => (int) $line['invoice_id'],
                'link' => ($isPurchase ? '/purchases/' : '/sales/').$line['invoice_id'],
            ];
        }

        return ['rows' => $this->shapeLastPrices($products)];
    }

    /**
     * كل مورد اتشرى منه الصنف — بآخر سعر، ومتوسطه، وتاريخه.
     *
     * @return array{rows: list<array<string, mixed>>}
     */
    public function supplierComparison(?string $search = null, ?int $supplierId = null): array
    {
        $lines = $this->rowsOf(
            $this->lineQuery($search)
                ->where('invoices.type', Invoice::TYPE_PURCHASE)
                ->when($supplierId !== null, fn (Builder $query) => $query
                    ->where('invoices.supplier_id', $supplierId)
                )
                ->addSelect([
                    'invoices.supplier_id as supplier_id',
                    'suppliers.name as supplier_name',
                ])
                ->join('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
        );

        $landed = $this->landedCosts(array_column($lines, 'invoice_id'));
        $products = [];

        foreach ($lines as $line) {
            $supplier = (int) $line['supplier_id'];

            $products[$line['product_id']] ??= $this->productShell($line);
            $products[$line['product_id']]['suppliers'][$supplier] ??= [
                'id' => $supplier,
                'name' => $line['supplier_name'] ?? '—',
                'currency' => $line['currency'],
                'purchases' => [],
            ];

            $products[$line['product_id']]['suppliers'][$supplier]['purchases'][] =
                $this->purchaseLine($line, $landed);
        }

        return ['rows' => $this->shapeComparison($products)];
    }

    /**
     * سطور الاستعلام كمصفوفات.
     *
     * `DB::table()->get()` بترجّع `stdClass`، والتحويل لمصفوفة مرة
     * واحدة هنا بيخلّي باقي الكلاس يشتغل على نوع معروف بدل ما كل
     * دالة تستقبل كائن مفيهوش خانات معرّفة.
     *
     * @return list<array<string, mixed>>
     */
    private function rowsOf(Builder $query): array
    {
        $rows = [];

        foreach ($query->get() as $row) {
            $rows[] = (array) $row;
        }

        return $rows;
    }

    /**
     * بنود الفواتير المؤكّدة — الأحدث الأول.
     *
     * الترتيب هو اللي بيخلّي «آخر سعر» مجرد أول سطر بيوصل لكل طرف،
     * من غير استعلام لكل صنف على حدة.
     */
    private function lineQuery(?string $search): Builder
    {
        return DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->join('products', 'products.id', '=', 'invoice_items.product_id')
            ->where('invoices.status', Invoice::STATUS_CONFIRMED)
            ->when(filled($search), fn (Builder $query) => $query
                ->where(fn (Builder $inner) => $inner
                    ->where('products.name', 'like', '%'.trim((string) $search).'%')
                    ->orWhere('products.sku', 'like', '%'.trim((string) $search).'%')
                )
            )
            ->orderByDesc('invoices.date')
            ->orderByDesc('invoices.id')
            ->select([
                'products.id as product_id',
                'products.sku as sku',
                'products.name as name',
                'products.unit as unit',
                'invoice_items.quantity as quantity',
                'invoice_items.unit_price as unit_price',
                'invoice_items.discount as discount',
                'invoices.id as invoice_id',
                'invoices.number as number',
                'invoices.date as date',
                'invoices.currency as currency',
                'invoices.exchange_rate as rate',
            ]);
    }

    /**
     * التكلفة الواصلة للوحدة بالجنيه، زي ما اتسجّلت على حركة المخزون.
     *
     * الرقم ده هو (السعر × سعر الصرف) + نصيب البند من الشحن والجمارك
     * والتخليص — `PurchaseService` بيحسبه وقت الشراء و`CostingService`
     * بيكتبه على الحركة. إعادة حسابه هنا كانت هتدوبلك التوزيع وتفرق
     * معاه أول ما حد يعدّل قاعدة.
     *
     * @param  array<int, int|string>  $invoiceIds
     * @return array<string, float>
     */
    private function landedCosts(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $costs = [];

        $movements = StockMovement::query()
            ->where('reference_type', Invoice::class)
            ->whereIn('reference_id', array_unique($invoiceIds))
            ->whereNotNull('unit_cost')
            ->orderBy('id')
            ->get(['reference_id', 'product_id', 'unit_cost']);

        foreach ($movements as $movement) {
            // أول حركة للبند هي الاستلام — أي حركة بعدها تسوية مش شراء
            $costs[$movement->reference_id.':'.$movement->product_id] ??= (float) $movement->unit_cost;
        }

        return $costs;
    }

    /**
     * سطر شراء واحد في تاريخ المورد.
     *
     * **التقديري**: مفيش حركة مخزون بتكلفة للبند ده — بضاعة اتسجّلت
     * قبل ما خانات المصاريف تبقى موجودة، أو اتظبطت من برّه فاتورة
     * شراء. ساعتها بنحسبها بالسعر × سعر الصرف، والرقم ناقص المصاريف
     * فبيتعلّم عشان محدش يقارن بيه وهو فاكره كامل.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, float>  $landed
     * @return array<string, mixed>
     */
    private function purchaseLine(array $line, array $landed): array
    {
        $price = $this->netUnitPrice($line);
        $rate = (float) $line['rate'] ?: 1.0;
        $recorded = $landed[$line['invoice_id'].':'.$line['product_id']] ?? null;

        return [
            'date' => $this->dateOf($line),
            'number' => $line['number'],
            'invoiceId' => (int) $line['invoice_id'],
            'link' => '/purchases/'.$line['invoice_id'],
            'price' => $price,
            'currency' => $line['currency'],
            'rate' => $rate,
            'quantity' => (float) $line['quantity'],
            'landed' => round($recorded ?? ($price * $rate), 2),
            'estimated' => $recorded === null,
        ];
    }

    /**
     * سعر الوحدة الصافي بعد خصم البند.
     *
     * نفس قاعدة `PriceHistoryService` بالحرف: ده الرقم اللي اتعامل
     * بيه فعلاً، واللي التاجر فاكره.
     *
     * @param  array<string, mixed>  $line
     */
    private function netUnitPrice(array $line): float
    {
        $quantity = (float) $line['quantity'];

        if ($quantity <= 0) {
            return round((float) $line['unit_price'], 2);
        }

        return round(
            (((float) $line['unit_price'] * $quantity) - (float) $line['discount']) / $quantity,
            2,
        );
    }

    /**
     * التاريخ بييجي نص من SQLite وكائن من MySQL.
     *
     * @param  array<string, mixed>  $line
     */
    private function dateOf(array $line): string
    {
        return substr((string) $line['date'], 0, 10);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function productShell(array $line): array
    {
        return [
            'id' => (int) $line['product_id'],
            'sku' => $line['sku'],
            'name' => $line['name'],
            'unit' => $line['unit'],
            'parties' => [],
            'suppliers' => [],
        ];
    }

    /**
     * ترتيب سطور «آخر الأسعار»: البيع فوق الشراء، والأحدث الأول.
     *
     * والصنف بياخد معاه آخر سعر بيع وآخر سعر شراء في ترويسته — ده
     * اللي بيتقرا من بعيد قبل ما حد يفتح التفاصيل.
     *
     * @param  array<int, array<string, mixed>>  $products
     * @return list<array<string, mixed>>
     */
    private function shapeLastPrices(array $products): array
    {
        $rows = [];

        foreach ($products as $product) {
            $parties = array_values($product['parties']);

            usort($parties, function (array $a, array $b): int {
                return [$a['type'], $b['date']] <=> [$b['type'], $a['date']];
            });

            $sales = array_values(array_filter($parties, fn (array $p): bool => $p['type'] === 'sale'));
            $purchases = array_values(array_filter($parties, fn (array $p): bool => $p['type'] === 'purchase'));

            unset($product['suppliers']);

            $rows[] = [
                ...$product,
                'parties' => $parties,
                'traders' => count($sales),
                'suppliersCount' => count($purchases),
                // أعلى سعر بيع وأقل سعر شراء بالجنيه — الترويسة
                'lastSale' => $sales === [] ? null : $sales[0]['priceEgp'],
                'lastPurchase' => $purchases === [] ? null : $purchases[0]['priceEgp'],
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $rows;
    }

    /**
     * ترتيب سطور المقارنة: الأرخص واصل بالجنيه بيتصدّر.
     *
     * @param  array<int, array<string, mixed>>  $products
     * @return list<array<string, mixed>>
     */
    private function shapeComparison(array $products): array
    {
        $rows = [];

        foreach ($products as $product) {
            $suppliers = [];

            foreach ($product['suppliers'] as $supplier) {
                $suppliers[] = $this->summariseSupplier($supplier);
            }

            usort($suppliers, fn (array $a, array $b): int => $a['landed'] <=> $b['landed']);

            // الأرخص واحد بس — التساوي بياخده أول واحد في الترتيب
            foreach ($suppliers as $index => $supplier) {
                $suppliers[$index]['cheapest'] = $index === 0;
            }

            unset($product['parties'], $product['suppliers']);

            $rows[] = [
                ...$product,
                'suppliers' => $suppliers,
                'cheapestName' => $suppliers[0]['name'],
                'cheapestLanded' => $suppliers[0]['landed'],
                /*
                 * فرق الأرخص عن الأغلى — الرقم اللي بيقول هل المقارنة
                 * دي تستاهل مكالمة أصلاً. موردين بفرق 2% مش نفس
                 * موردين بفرق 40%.
                 */
                'spread' => count($suppliers) > 1
                    ? round(end($suppliers)['landed'] - $suppliers[0]['landed'], 2)
                    : 0.0,
                // أي رقم ناقص في المقارنة بيعلّم الصنف كله
                'estimated' => array_sum(array_column($suppliers, 'estimated')) > 0,
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $rows;
    }

    /**
     * آخر سعر ومتوسطه لمورد على صنف.
     *
     * **المتوسط مرجّح بالكمية** مش متوسط حسابي للفواتير: شحنة 10 متر
     * غالية وشحنة 100 متر رخيصة مش نُصّين. المرجّح بيوصف الفلوس اللي
     * اتدفعت فعلاً — نفس مبدأ متوسط التكلفة في `CostingService`.
     *
     * @param  array<string, mixed>  $supplier
     * @return array<string, mixed>
     */
    private function summariseSupplier(array $supplier): array
    {
        $purchases = $supplier['purchases'];
        $latest = $purchases[0];

        $units = 0.0;
        $landedValue = 0.0;
        $priceValue = 0.0;

        foreach ($purchases as $purchase) {
            $quantity = $purchase['quantity'] > 0 ? $purchase['quantity'] : 1.0;

            $units += $quantity;
            $landedValue += $purchase['landed'] * $quantity;
            $priceValue += $purchase['price'] * $quantity;
        }

        return [
            'id' => $supplier['id'],
            'name' => $supplier['name'],
            'currency' => $latest['currency'],
            'lastPrice' => $latest['price'],
            'rate' => $latest['rate'],
            'landed' => $latest['landed'],
            'date' => $latest['date'],
            'number' => $latest['number'],
            'link' => $latest['link'],
            'averageLanded' => $units > 0 ? round($landedValue / $units, 2) : 0.0,
            'averagePrice' => $units > 0 ? round($priceValue / $units, 2) : 0.0,
            'orders' => count($purchases),
            'quantity' => round($units, 3),
            // رقم واحد ناقص بيخلّي المتوسط كله ناقص
            'estimated' => array_sum(array_column($purchases, 'estimated')) > 0,
            'cheapest' => false,
            'purchases' => array_slice($purchases, 0, self::HISTORY_LIMIT),
        ];
    }
}
