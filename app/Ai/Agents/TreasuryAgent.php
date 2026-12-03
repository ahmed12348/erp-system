<?php

namespace App\Ai\Agents;

use App\Enums\ErpRole;
use App\Mcp\Tools\ExpensesSummary;
use App\Mcp\Tools\PartyInfo;
use App\Mcp\Tools\PaymentDetails;
use App\Mcp\Tools\RecentPayments;
use App\Mcp\Tools\TopDebtors;
use App\Mcp\Tools\TopPayables;
use App\Mcp\Tools\TreasurySummary;

/**
 * وكيل الخزينة — الفلوس اللي بتتحرّك.
 *
 * المجال ده اتعمل لأنه كان ناقص: «هات آخر عملية دفع» مكانش ليها مجال،
 * فالموجّه كان بيوديها على الإدارة، والموديل بيلاقي قدامه سجل النشاط
 * بس — فبيرد «أضاف سند رقم 2» من غير مبلغ ولا طرف ولا طريقة دفع.
 * سجل النشاط بيقول **مين سجّل** السند؛ السند نفسه حاجة تانية.
 *
 * متاح للأدوار التلاتة زي شاشة الخزينة بالظبط: النظام كله قراءة
 * مفتوحة، والمحادثة مالهاش تبقى أضيق من القوايم.
 */
class TreasuryAgent extends Agent
{
    public function key(): string
    {
        return 'treasury';
    }

    public function label(): string
    {
        return 'الخزينة';
    }

    public function description(): string
    {
        return 'الدفعات والتحصيلات والسندات، حركة الخزينة، والمصروفات';
    }

    public function instructions(): string
    {
        return <<<'TXT'
            تخصصك فلوس الخزينة: مين دفع ومين حصّل وبكام وإمتى وإزاي.

            لما تتكلم عن سند، قول **المبلغ والطرف وطريقة الدفع والتاريخ**
            مع بعض — السند من غير الأربعة دول مش معلومة، ده مجرد سطر.

            التحصيل فلوس داخلة من تاجر، والدفع فلوس خارجة لمورد، والمصروف
            فلوس خارجة من غير طرف. فرّق بينهم بوضوح.

            لو السند بعملة غير الجنيه، قول المبلغ بعملته والمقابل بالجنيه
            زي ما الأداة رجّعت الاتنين.
            TXT;
    }

    public function brief(): string
    {
        return 'الخزينة — السند لازم يتقال بمبلغه وطرفه وطريقته وتاريخه، '
            .'والتحصيل داخل والدفع خارج، وسجل النشاط مش بديل عن أدوات '
            .'السندات.';
    }

    public function starters(): array
    {
        return [
            'هات آخر عملية دفع',
            'الخزينة عاملة إيه الشهر ده؟',
            'صرفنا كام الشهر ده وعلى إيه؟',
            'مين حصّلنا منه الأسبوع ده؟',
        ];
    }

    public function toolClasses(): array
    {
        return [
            RecentPayments::class,
            PaymentDetails::class,
            TreasurySummary::class,
            ExpensesSummary::class,
            // كارت الطرف — «ورقمه إيه؟» بييجي ورا سؤال السند على طول
            PartyInfo::class,
            TopDebtors::class,
            TopPayables::class,
        ];
    }

    public function roles(): array
    {
        return [ErpRole::Admin, ErpRole::Accountant, ErpRole::Sales];
    }
}
