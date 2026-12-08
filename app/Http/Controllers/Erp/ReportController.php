<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Supplier;
use App\Services\ExpenseService;
use App\Services\ExportBuilder;
use App\Services\PriceReportService;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly ExpenseService $expenses,
        private readonly PriceReportService $prices,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $this->params($request);

        return Inertia::render('reports/Index', [
            'report' => $filters['report'],
            'filters' => $filters,
            'data' => $this->build($filters),
            'reports' => $this->reportOptions(),
            'parties' => $this->partyOptions($filters['report']),
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'التقارير', 'href' => route('reports.index')],
            ],
        ]);
    }

    /** نسخة للطباعة / الحفظ PDF */
    public function print(Request $request): Response
    {
        $filters = $this->params($request);

        return Inertia::render('print/Report', [
            'company' => CompanyProfile::current()->present(),
            'report' => $filters['report'],
            'filters' => $filters,
            'data' => $this->build($filters),
            'printedAt' => now()->toDateString(),
        ]);
    }

    /**
     * فلاتر التقرير بعد التحقق منها — بيقراها التحميل كمان.
     *
     * @return array{report: string, from: string, to: string, groupBy: string, search: string|null, customerId: int|null, supplierId: int|null}
     */
    public function filtersFor(Request $request): array
    {
        return $this->params($request);
    }

    /**
     * @return array{report: string, from: string, to: string, groupBy: string, search: string|null, customerId: int|null, supplierId: int|null}
     */
    private function params(Request $request): array
    {
        $report = $request->query('report', 'period');

        if (! array_key_exists($report, ExportBuilder::REPORT_TITLES)) {
            $report = 'period';
        }

        $search = $request->query('search');

        return [
            'report' => $report,
            'from' => $request->query('from', Carbon::today()->subDays(89)->toDateString()),
            'to' => $request->query('to', Carbon::today()->toDateString()),
            'groupBy' => $request->query('groupBy') === 'month' ? 'month' : 'day',
            'search' => filled($search) ? trim((string) $search) : null,
            // فلاتر الأطراف — تقارير الأسعار بس هي اللي بتقراها
            'customerId' => $this->id($request->query('customerId')),
            'supplierId' => $this->id($request->query('supplierId')),
        ];
    }

    /** رقم الطرف من الرابط — الفاضي والصفر والنص بيبقوا «مفيش فلتر» */
    private function id(mixed $value): ?int
    {
        return filled($value) && ctype_digit((string) $value) && (int) $value > 0
            ? (int) $value
            : null;
    }

    /**
     * قوايم التجار والموردين للمنتقيات.
     *
     * بتتبعت لتقارير الأسعار بس: التقارير التانية مالهاش فلتر طرف،
     * وتحميل كل التجار والموردين مع كل تقرير بيكبّر الصفحة من غير
     * داعي.
     *
     * @return array{customers: array<int, array{value: int, label: string}>, suppliers: array<int, array{value: int, label: string}>}|null
     */
    private function partyOptions(string $report): ?array
    {
        if (! in_array($report, ExportBuilder::PRODUCT_SEARCH_REPORTS, true)) {
            return null;
        }

        return [
            'customers' => Customer::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Customer $customer): array => [
                    'value' => $customer->id,
                    'label' => $customer->name,
                ])->values()->all(),
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Supplier $supplier): array => [
                    'value' => $supplier->id,
                    'label' => $supplier->name,
                ])->values()->all(),
        ];
    }

    /**
     * بيانات التقرير.
     *
     * مشتركة بين الشاشة وصفحة الطباعة والتحميل — نفس الخدمة ونفس
     * الفلاتر، فالتلاتة بيقولوا نفس الأرقام.
     *
     * @param  array{report: string, from: string, to: string, groupBy: string, search: string|null, customerId: int|null, supplierId: int|null}  $filters
     * @return array<string, mixed>
     */
    public function build(array $filters): array
    {
        ['report' => $report, 'from' => $from, 'to' => $to, 'search' => $search] = $filters;

        return match ($report) {
            /*
             * تقارير الأسعار لقطة لحظية، فالبحث فيها بالصنف مش برقم
             * الفاتورة — سطورها أصناف، واللي بيدوّر بيكتب «ماسورة».
             */
            'last_prices' => $this->prices->lastPrices(
                $search,
                $filters['customerId'],
                $filters['supplierId'],
            ),
            'supplier_prices' => $this->prices->supplierComparison(
                $search,
                $filters['supplierId'],
            ),
            'product' => ['rows' => $this->reports->salesByProduct($from, $to, 100, $search)],
            'customer' => ['rows' => $this->reports->salesByCustomer($from, $to, $search)],
            'inventory' => $this->reports->inventoryValuation($search),
            // المصروفات مالهاش علاقة برقم فاتورة — الفترة هي الفلتر الوحيد
            'expenses' => $this->expenses->byCategory($from, $to),
            'sale_invoices' => $this->reports->invoiceRows(Invoice::TYPE_SALE, $from, $to, $search),
            'purchase_invoices' => $this->reports->invoiceRows(Invoice::TYPE_PURCHASE, $from, $to, $search),
            default => $this->reports->salesByPeriod($from, $to, $filters['groupBy'], $search),
        };
    }

    /**
     * قايمة التقارير للمنتقي — من مصدر واحد مع التحميل.
     *
     * @return array<int, array{value: string, label: string, snapshot: bool}>
     */
    private function reportOptions(): array
    {
        return array_map(
            fn (string $value, string $label): array => [
                'value' => $value,
                'label' => $label,
                // تقييم المخزون مالوش فترة، فخانات التاريخ بتختفي معاه
                'snapshot' => in_array($value, ExportBuilder::SNAPSHOT_REPORTS, true),
            ],
            array_keys(ExportBuilder::REPORT_TITLES),
            array_values(ExportBuilder::REPORT_TITLES),
        );
    }
}
