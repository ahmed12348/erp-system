<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Product;
use App\Notifications\Erp\BelowCostSale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * البيع تحت التكلفة — الكشف والتنبيه.
 *
 * **تحذير مش منع.** البيع تحت التكلفة بيحصل عن قصد: تصفية بضاعة
 * راكدة، صنف قرب ينتهي، وعد لتاجر قديم. اللي بيفرّق إن حد قرّرها —
 * فالفورم بيسأل قبل الحفظ، والنظام بيسجّل وبينبّه بعده.
 *
 * المقارنة بـ **متوسط التكلفة المرجّح** مش بآخر سعر شراء: شحنة واحدة
 * غالية كانت هتخلّي نص الفواتير تطلع «تحت التكلفة» والبضاعة اللي
 * اتباعت معظمها من شحنة أرخص — وتحذير بيرن كل يوم محدش بيبصّله.
 *
 * والسعر اللي بيتقارن هو **الصافي بعد خصم البند**: البند اللي سعره
 * فوق التكلفة وخصمه بينزّله تحتها لسه بيع بالخسارة.
 */
class BelowCostService
{
    /**
     * بنود الفاتورة اللي اتباعت تحت متوسط تكلفتها.
     *
     * الصنف اللي متوسطه صفر بيتخطى: ده صنف لسه ماوصلتش له تكلفة
     * (اتسجّل بالإيد ومادخلش بفاتورة شراء)، وأي سعر هيبان فوق الصفر
     * فالتحذير مالوش معنى.
     *
     * @param  list<array{product: Product, quantity: float, total: float}>  $lines
     * @return list<array{name: string, sku: string|null, price: float, cost: float, loss: float}>
     */
    public function linesBelowCost(array $lines): array
    {
        $flagged = [];

        foreach ($lines as $line) {
            $product = $line['product'];
            $cost = (float) $product->average_cost;
            $quantity = (float) $line['quantity'];

            if ($cost <= 0 || $quantity <= 0) {
                continue;
            }

            // الصافي للوحدة بعد خصم البند
            $price = round((float) $line['total'] / $quantity, 2);

            // هامش قرش: التقريب مايعملش تحذير على بيعة بسعر التكلفة بالظبط
            if ($price + 0.005 >= $cost) {
                continue;
            }

            $flagged[] = [
                'name' => $product->name,
                'sku' => $product->sku,
                'price' => $price,
                'cost' => round($cost, 2),
                'loss' => round(($cost - $price) * $quantity, 2),
            ];
        }

        return $flagged;
    }

    /**
     * بيسجّل البيع تحت التكلفة في سجل النشاط وبيبعت التنبيه.
     *
     * السجل جوه المعاملة عشان يقع معاها لو الفاتورة وقعت، والتنبيه
     * بعد ما تخلص: فاتورة اتلغت مالهاش تنبيه يروح لحد.
     *
     * @param  list<array{name: string, sku: string|null, price: float, cost: float, loss: float}>  $lines
     */
    public function record(Invoice $invoice, array $lines): void
    {
        if ($lines === []) {
            return;
        }

        $loss = round(array_sum(array_column($lines, 'loss')), 2);

        $invoice->recordActivity('below_cost', [
            'number' => $invoice->number,
            'loss' => $loss,
            // الأصناف بالاسم عشان السجل يتقرا من غير ما حد يفتح الفاتورة
            'items' => array_map(
                fn (array $line): array => [
                    'name' => $line['name'],
                    'price' => $line['price'],
                    'cost' => $line['cost'],
                ],
                $lines,
            ),
        ]);

        DB::afterCommit(fn () => $this->notify($invoice, $lines, $loss));
    }

    /**
     * @param  list<array{name: string, sku: string|null, price: float, cost: float, loss: float}>  $lines
     */
    private function notify(Invoice $invoice, array $lines, float $loss): void
    {
        $preferences = app(NotificationPreferences::class);
        $recipients = $preferences->recipientsFor('below_cost');

        if ($recipients->isEmpty()) {
            return;
        }

        $notification = new BelowCostSale($invoice, $lines, $loss);

        // الجرس فورًا، والباقي في الطابور — زي تنبيهات المخزون بالظبط
        Notification::sendNow($recipients, $notification->only(['database']));

        $external = $preferences->externalChannels();

        if ($external !== []) {
            Notification::send($recipients, $notification->only($external));
        }
    }
}
