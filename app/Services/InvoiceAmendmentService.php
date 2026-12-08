<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\PreparationOrder;
use App\Models\User;
use App\Notifications\Erp\InvoiceAmended;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/**
 * تعديل وإلغاء الفواتير المؤكّدة.
 *
 * الفاتورة المؤكّدة مش صفوف في جدول — دي مستند حصل: خصمت بضاعة من
 * المخزن، ودخلت في متوسط تكلفة الصنف، وحرّكت رصيد التاجر، وممكن
 * تكون اتحصّل عليها فلوس. فتعديلها معناه **عكس كل ده وإعادة تطبيقه
 * في معاملة واحدة** — لو أي خطوة وقعت، الفاتورة بتفضل زي ما كانت
 * بالظبط.
 *
 * **الرقم بيفضل زي ما هو.** الورقة اللي في إيد التاجر بتشاور على
 * رقم، والرقم الجديد بيخلّي المستندين يبانوا فاتورتين.
 *
 * ليه خدمة لوحدها مش جوه `InvoiceService`: البيع والشراء ليهم خدمتين
 * منفصلتين، والتعديل محتاج يمشي على الاتنين ومعاهم إعادة حساب
 * التكلفة. حطّه في أي واحدة منهم كان هيخلّيها تعتمد على التانية.
 *
 * **اللي مابيتعكسش**: الأرصدة والعمولات محسوبة من الفواتير والسندات
 * مش متخزّنة، فتصحيح صفوف الفاتورة بيصحّحها لوحده. اللي محتاج شغل
 * حقيقي هو حركات المخزون ومتوسط التكلفة — دول متخزّنين، والمتوسط
 * تراكمي فلازم يتعاد من التاريخ.
 */
class InvoiceAmendmentService
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PurchaseService $purchases,
        private readonly CostingService $costing,
    ) {}

    /**
     * سبب المنع بالعربي — أو `null` لو الفاتورة تتعدّل.
     *
     * بتتنادى من الواجهة كمان عشان الزرار يتخفي ومعاه السبب، بدل ما
     * المستخدم يدوس ويلاقي رسالة رفض.
     */
    public function blockReason(Invoice $invoice): ?string
    {
        if ($invoice->isDraft()) {
            return 'دي مسودة — عدّلها من شاشة المسودات.';
        }

        if ($invoice->isCancelled()) {
            return 'الفاتورة دي ملغاة، فمفيش حاجة تتعدّل فيها.';
        }

        if ($invoice->isReturn()) {
            return 'المرتجع ما بيتعدّلش. امسحه واعمل واحد جديد لو فيه غلط.';
        }

        /*
         * اتبعتت للمنظومة: الرقم ده عند مصلحة الضرائب خلاص.
         *
         * تعديله عندنا بيخلّي النسختين مختلفتين، والتصحيح الرسمي
         * بيبقى إشعار خصم — يعني مرتجع.
         */
        if ($invoice->isSentToEta()) {
            return 'الفاتورة دي اتبعتت لمنظومة الفاتورة الإلكترونية، فما ينفعش تتعدّل. '
                .'اعمل مرتجع بالفرق بدل التعديل.';
        }

        if ($invoice->returns()->exists()) {
            return 'الفاتورة دي عليها مرتجع، وتعديلها بيخلّي المرتجع يشاور على أرقام اتغيّرت. '
                .'اعمل مرتجع تاني بالفرق بدل التعديل.';
        }

        if ($this->orderChangedSince($invoice)) {
            return 'طلب التحضير اللي الفاتورة دي اتعملت منه اتغيّر بعدها، '
                .'فالتعديل ممكن يخلّي الاتنين مش متطابقين. اعمل مرتجع بالفرق بدل التعديل.';
        }

        return null;
    }

    public function isEditable(Invoice $invoice): bool
    {
        return $this->blockReason($invoice) === null;
    }

    /**
     * بيرمي رسالة الرفض لو الفاتورة مش قابلة للتعديل.
     */
    public function assertEditable(Invoice $invoice): void
    {
        $reason = $this->blockReason($invoice);

        if ($reason !== null) {
            throw ValidationException::withMessages(['invoice' => $reason]);
        }
    }

    /**
     * تعديل فاتورة بيع مؤكّدة.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateSale(Invoice $invoice, array $data, User $user, string $reason): Invoice
    {
        return $this->amend(
            $invoice,
            $user,
            $reason,
            function () use ($invoice, $data, $user): void {
                $this->invoices->rewriteSale($invoice, $data, $user);
            },
        );
    }

    /**
     * تعديل فاتورة شراء مؤكّدة.
     *
     * @param  array<string, mixed>  $data
     */
    public function updatePurchase(Invoice $invoice, array $data, User $user, string $reason): Invoice
    {
        return $this->amend(
            $invoice,
            $user,
            $reason,
            function () use ($invoice, $data, $user): void {
                $this->purchases->rewritePurchase($invoice, $data, $user);
            },
        );
    }

    /**
     * إلغاء فاتورة مؤكّدة.
     *
     * بيعكس كل الآثار وبيسيب الفاتورة في مكانها بحالة «ملغاة» —
     * **الرقم بيفضل محجوز**. مسحها كان هيسيب فجوة في الترقيم، وفجوة
     * في ترقيم الفواتير سؤال من المحاسب القانوني مالوش إجابة.
     *
     * السندات ما بتتمسحش: دي فلوس دخلت الخزينة فعلاً. الفاتورة
     * بتخرج من الرصيد، والسند بيفضل — فالتاجر بيبقى عنده رصيد دائن
     * لحد ما يتصرّف فيه.
     */
    public function cancel(Invoice $invoice, User $user, string $reason): Invoice
    {
        $this->assertEditable($invoice);

        $before = $this->snapshot($invoice);

        DB::transaction(function () use ($invoice, $reason, $user) {
            $products = $this->productIdsOn($invoice);

            $invoice->movements()->delete();
            $invoice->forceFill(['status' => Invoice::STATUS_CANCELLED])->save();

            $this->costing->replay($products);

            $invoice->recordActivity('cancelled', [
                'number' => $invoice->number,
                'reason' => $reason,
                'user' => $user->name,
            ]);
        });

        $invoice->refresh();

        DB::afterCommit(fn () => $this->notify($invoice, $reason, $before, 'cancelled'));

        return $invoice;
    }

    /**
     * سجل تعديلات الفاتورة — الأحدث الأول.
     *
     * بيتقرا من سجل النشاط، مش من جدول خاص: الحدث متسجّل هناك أصلاً
     * بصاحبه وميعاده، وجدول تاني كان هيبقى نسخة تانية من نفس
     * المعلومة تفرق معاها.
     *
     * @return list<array<string, mixed>>
     */
    public function history(Invoice $invoice): array
    {
        $entries = [];

        $activities = Activity::query()
            ->where('subject_type', $invoice->getMorphClass())
            ->where('subject_id', $invoice->getKey())
            ->whereIn('event', ['amended', 'cancelled'])
            ->latest('id')
            ->get();

        foreach ($activities as $activity) {
            /** @var Collection<string, mixed> $properties */
            $properties = $activity->properties;

            $entries[] = [
                'event' => $activity->event,
                'reason' => $properties['reason'] ?? null,
                'user' => $properties['user'] ?? null,
                'at' => $activity->created_at?->toDateTimeString(),
                'from' => $properties['from'] ?? null,
                'to' => $properties['to'] ?? null,
            ];
        }

        return $entries;
    }

    /** عدد مرات التعديل — بيتعرض على الفاتورة كـ «اتعدلت N مرات» */
    public function amendmentCount(Invoice $invoice): int
    {
        return Activity::query()
            ->where('subject_type', $invoice->getMorphClass())
            ->where('subject_id', $invoice->getKey())
            ->where('event', 'amended')
            ->count();
    }

    /**
     * الهيكل المشترك للتعديل: افحص، اعكس، طبّق، أعد حساب التكلفة، سجّل.
     *
     * @param  callable(): void  $rewrite
     */
    private function amend(Invoice $invoice, User $user, string $reason, callable $rewrite): Invoice
    {
        $this->assertEditable($invoice);
        $this->assertReason($reason);

        $before = $this->snapshot($invoice);

        DB::transaction(function () use ($invoice, $rewrite, $reason, $user, $before) {
            // الأصناف القديمة والجديدة الاتنين محتاجين إعادة حساب
            $products = $this->productIdsOn($invoice);

            /*
             * الحركات القديمة بتتشال **قبل** فحص الرصيد.
             *
             * ده اللي بيخلّي الفحص «كأن الكميات القديمة رجعت الأول»:
             * فاتورة صفّرت المخزن بتقدر تتعدّل لنفس الكمية، لأن
             * المتاح وقت الفحص بقى شامل بضاعتها. ولو الفحص رفض،
             * المعاملة بترجع كل حاجة زي ما كانت.
             */
            $invoice->movements()->delete();
            $invoice->items()->delete();

            $rewrite();

            $invoice->refresh();

            $products = array_values(array_unique([
                ...$products,
                ...$this->productIdsOn($invoice),
            ]));

            $this->costing->replay($products);

            $invoice->recordActivity('amended', [
                'number' => $invoice->number,
                'reason' => $reason,
                'user' => $user->name,
                'from' => $before,
                'to' => $this->snapshot($invoice),
            ]);
        });

        $invoice->refresh();

        DB::afterCommit(fn () => $this->notify($invoice, $reason, $before, 'amended'));

        return $invoice;
    }

    private function assertReason(string $reason): void
    {
        if (mb_strlen(trim($reason)) < 3) {
            throw ValidationException::withMessages([
                'reason' => 'اكتب سبب التعديل — بيتسجّل على الفاتورة وبيتشاف في السجل.',
            ]);
        }
    }

    /**
     * أرقام الأصناف اللي على الفاتورة دلوقتي.
     *
     * @return list<int>
     */
    private function productIdsOn(Invoice $invoice): array
    {
        $ids = [];

        foreach ($invoice->items()->pluck('product_id') as $id) {
            $ids[(int) $id] = true;
        }

        return array_keys($ids);
    }

    /**
     * لقطة من أرقام الفاتورة — بتتسجّل قبل وبعد.
     *
     * «الفاتورة اتعدلت» لوحدها مابتقولش حاجة. الإجمالي قبل وبعد
     * وعدد البنود هما اللي بيخلّوا السطر يتقرا من غير ما حد يفتح
     * نسختين ويقارن.
     *
     * الإجمالي وعدد البنود بس — دول اللي بيتعرضوا في السجل وفي
     * التنبيه. أي حاجة تانية هنا بتتخزّن في كل تعديل ومحدش بيقراها.
     *
     * @return array{total: float, items: int}
     */
    private function snapshot(Invoice $invoice): array
    {
        return [
            'total' => (float) $invoice->total,
            'items' => $invoice->items()->count(),
        ];
    }

    /**
     * طلب التحضير اتغيّر بعد ما الفاتورة اتعملت؟
     *
     * الطلب بيتقفل على «اتحوّل» وقت الفاتورة. لو اتمس بعد كده، يبقى
     * فيه حد غيّر فيه حاجة — والتعديل ساعتها بيخلّي الورقتين مش
     * متطابقتين من غير ما حد ياخد باله.
     */
    private function orderChangedSince(Invoice $invoice): bool
    {
        $order = PreparationOrder::query()
            ->where('invoice_id', $invoice->id)
            ->latest('updated_at')
            ->first(['updated_at']);

        if ($order === null || $invoice->created_at === null) {
            return false;
        }

        // هامش ثانية: الحفظ نفسه بيكتب الاتنين في نفس اللحظة تقريبًا
        return $order->updated_at?->gt($invoice->created_at->addSecond()) === true;
    }

    /**
     * تنبيه المدير — تعديل أو إلغاء فاتورة مؤكّدة حاجة بتتراجع.
     *
     * @param  array<string, mixed>  $before
     */
    private function notify(Invoice $invoice, string $reason, array $before, string $event): void
    {
        $preferences = app(NotificationPreferences::class);
        $recipients = $preferences->recipientsFor('invoice_amended');

        if ($recipients->isEmpty()) {
            return;
        }

        $notification = new InvoiceAmended($invoice, $event, $reason, $before, $this->snapshot($invoice));

        // الجرس فورًا، والباقي في الطابور — زي باقي التنبيهات
        Notification::sendNow($recipients, $notification->only(['database']));

        $external = $preferences->externalChannels();

        if ($external !== []) {
            Notification::send($recipients, $notification->only($external));
        }
    }
}
