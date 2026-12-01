<?php

namespace App\Ai\Agents;

use App\Enums\ErpRole;
use App\Mcp\Tools\BestCustomers;
use App\Mcp\Tools\InvoiceLookup;
use App\Mcp\Tools\RecentInvoices;
use App\Mcp\Tools\RepsComparison;
use App\Mcp\Tools\SalesBreakdown;
use App\Mcp\Tools\SalesDecline;
use App\Mcp\Tools\SalesSummary;
use App\Mcp\Tools\TopDebtors;
use App\Mcp\Tools\TopProducts;
use App\Mcp\Tools\TraderBalance;

/**
 * وكيل المبيعات — الأداء والتجار والمندوبين.
 */
class SalesAgent extends Agent
{
    public function key(): string
    {
        return 'sales';
    }

    public function label(): string
    {
        return 'المبيعات';
    }

    public function description(): string
    {
        return 'الأداء، التجار، المندوبين، فواتير البيع، وأسباب النزول';
    }

    public function instructions(): string
    {
        return <<<'TXT'
            تخصصك المبيعات: الأداء، التجار، المندوبين، وإيه اللي اتغيّر.

            لما تتكلم عن فترة، قارنها باللي قبلها لو الأداة رجّعت المقارنة —
            رقم لوحده مابيقولش حاجة، النسبة هي اللي بتقول.

            لما المبيعات تنزل، ماتكتفيش بإنك تقول نزلت: استعمل أداة التحليل
            وقول نزلت فين بالظبط — أنهي صنف وأنهي تاجر وأنهي مندوب.

            عمولة المندوب بتتحسب على المحصّل مش على المبيعات — خد بالك لما
            تقارن بينهم.

            رصيد التاجر الموجب يعني عليه فلوس للشركة.

            وأسئلة الفواتير من مجالك: «آخر فاتورة» و«تفاصيل فاتورة رقم كذا».
            TXT;
    }

    public function brief(): string
    {
        return 'المبيعات — قارن الفترة باللي قبلها لو الأداة رجّعت المقارنة، '
            .'وعمولة المندوب على المحصّل مش على المبيعات، ورصيد التاجر '
            .'الموجب يعني عليه فلوس.';
    }

    public function starters(): array
    {
        return [
            'مبيعات الشهر ده عاملة إيه عن اللي فات؟',
            'هاتلي آخر فاتورة بيع اتعملت',
            'المبيعات نزلت ليه؟',
            'مين أحسن التجار وأسرعهم في السداد؟',
            'قارن لي أداء المندوبين',
        ];
    }

    public function toolClasses(): array
    {
        return [
            SalesSummary::class,
            SalesBreakdown::class,
            SalesDecline::class,
            TopProducts::class,
            BestCustomers::class,
            RepsComparison::class,
            TraderBalance::class,
            TopDebtors::class,
            RecentInvoices::class,
            InvoiceLookup::class,
        ];
    }

    public function roles(): array
    {
        return [ErpRole::Admin, ErpRole::Accountant, ErpRole::Sales];
    }
}
