<?php

namespace App\Ai\Agents;

use App\Enums\ErpRole;
use App\Mcp\Tools\CheapestSupplier;
use App\Mcp\Tools\ForecastNeeds;
use App\Mcp\Tools\InvoiceLookup;
use App\Mcp\Tools\LowStockProducts;
use App\Mcp\Tools\PartyInfo;
use App\Mcp\Tools\ProductPriceHistory;
use App\Mcp\Tools\PurchasesSummary;
use App\Mcp\Tools\RecentInvoices;
use App\Mcp\Tools\RecentReturns;
use App\Mcp\Tools\SlowMovingProducts;
use App\Mcp\Tools\StockLookup;
use App\Mcp\Tools\TopPayables;

/**
 * وكيل المشتريات — نشتري إيه وبكام.
 *
 * أدواته متداخلة مع المخازن عن قصد: قرار الشراء بيتبني على النواقص
 * والتوقّع، بس السؤال هنا شكله تاني — «أطلب إيه من مين» مش «عندي إيه».
 */
class PurchasingAgent extends Agent
{
    public function key(): string
    {
        return 'purchasing';
    }

    public function label(): string
    {
        return 'المشتريات';
    }

    public function description(): string
    {
        return 'نطلب إيه، فواتير الموردين، والمستحق عليهم';
    }

    public function instructions(): string
    {
        return <<<'TXT'
            تخصصك الشراء: نطلب إيه، وإيه اللي اشتريناه قبل كده وبكام.

            لما توصّي بطلبية، ابدأ بالناقص الفعلي من أداة التوقّع، وحذّر لو
            الأداة قالت إن التاريخ قصير.

            ماتوصّيش بشراء صنف الأداة قالت إنه راكد — ده بيزوّد الفلوس
            النايمة بدل ما يقلّلها.

            فواتير الشراء بعملة المورد ومعاها سعر صرف. لما تقول رقم، قول
            بعملته زي ما الأداة رجّعته، وماتحوّلش بنفسك.

            رصيد المورد الموجب يعني إحنا اللي عليه فلوس — عكس التاجر
            بالظبط.
            TXT;
    }

    public function brief(): string
    {
        return 'الشراء — ماتوصّيش بشراء صنف الأداة قالت إنه راكد، وفواتير '
            .'الشراء بعملة المورد فقول الرقم بعملته وماتحوّلش، ورصيد '
            .'المورد الموجب يعني إحنا اللي عليه.';
    }

    public function starters(): array
    {
        return [
            'أطلب إيه الشهر الجاي؟',
            'إحنا علينا كام للموردين؟',
            'مشترياتنا الشهر ده كام؟',
            'إيه الأصناف اللي تحت حد الطلب؟',
            'إيه البضاعة الراكدة اللي ماتتطلبش تاني؟',
            'وريني تفاصيل فاتورة شراء',
        ];
    }

    public function toolClasses(): array
    {
        return [
            ForecastNeeds::class,
            LowStockProducts::class,
            SlowMovingProducts::class,
            StockLookup::class,
            InvoiceLookup::class,
            RecentInvoices::class,
            PurchasesSummary::class,
            // `PartyInfo` بدل `SupplierBalance` — نفس الرصيد وزيادة
            // التليفون والبلد والعملة وآخر فاتورة وآخر دفعة
            PartyInfo::class,
            TopPayables::class,
            RecentReturns::class,
            /*
             * المقارنة بالتكلفة الواصلة — دي اللي بترد على «أرخص مورد
             * للماسورة مين؟». السعر المكتوب لوحده بيقول إجابة غلط لما
             * شحن مورد يكون أغلى من التاني.
             */
            CheapestSupplier::class,
            ProductPriceHistory::class,
        ];
    }

    public function roles(): array
    {
        return [ErpRole::Admin, ErpRole::Accountant];
    }
}
