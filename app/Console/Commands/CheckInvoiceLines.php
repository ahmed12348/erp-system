<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * بنود الفواتير اللي مابتحقّقش: كمية × سعر − خصم = الإجمالي.
 *
 * دي كانت بتحصل لما نفس الصنف يتكتب في سطرين بسعرين مختلفين: النظام
 * كان بيجمّعهم في سطر واحد بإجمالي السطرين وسعر أول سطر، فالبند كان
 * بيقول «٣ × ٣٣ = ٥٣٦». السبب اتصلّح في `InvoiceService`، والأمر ده
 * للفواتير اللي اتكتبت قبل الإصلاح.
 *
 * **الإصلاح بيغيّر السعر مش الإجمالي.** الإجمالي هو اللي الفلوس
 * اتحسبت عليه — إجمالي الفاتورة ورصيد التاجر وحركة الخزنة كلها مبنية
 * عليه. لو غيّرناه، الفاتورة هتتعارض مع كشف الحساب واللي اتدفع فعلاً.
 * السعر هو الرقم الغلط، فهو اللي بيتصلّح:
 *
 *     السعر = (الإجمالي + الخصم) ÷ الكمية
 */
class CheckInvoiceLines extends Command
{
    protected $signature = 'erp:check-invoice-lines
                            {--fix : صلّح سعر الوحدة في البنود المكسورة}';

    protected $description = 'بيدوّر على بنود الفواتير اللي كمية × سعر − خصم ≠ الإجمالي';

    public function handle(): int
    {
        $broken = $this->broken();

        if ($broken->isEmpty()) {
            $this->components->info('كل البنود متسقة.');

            return self::SUCCESS;
        }

        $this->components->warn($broken->count().' بند مكسور في '.$broken->pluck('invoice_id')->unique()->count().' فاتورة:');

        $this->table(
            ['الفاتورة', 'الصنف', 'الكمية', 'السعر', 'الخصم', 'الإجمالي', 'المفروض', 'السعر الصحيح'],
            $broken->map(fn (InvoiceItem $item): array => [
                $item->invoice?->number ?? '—',
                $item->product?->sku ?? '—',
                $this->number((float) $item->quantity),
                $this->number((float) $item->unit_price),
                $this->number((float) $item->discount),
                $this->number((float) $item->total),
                $this->number($item->expectedTotal()),
                $this->number($this->correctPrice($item)),
            ])->all(),
        );

        if (! $this->option('fix')) {
            $this->components->info('شغّله بـ --fix عشان يصلّح السعر. الإجمالي مابيتغيّرش.');

            return self::FAILURE;
        }

        $fixed = $this->fix($broken);

        $this->components->info("اتصلّح {$fixed} بند. إجماليات الفواتير زي ما هي.");

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, InvoiceItem>
     */
    private function broken(): Collection
    {
        /*
         * الفلترة في PHP مش في SQL: المقارنة بهامش قرش على أعمدة
         * decimal بتختلف بين MySQL و SQLite، والجداول هنا بالآلاف مش
         * بالملايين — قراءتها كلها أرخص من استعلام بيتصرّف مختلف على
         * كل قاعدة.
         */
        return InvoiceItem::query()
            ->with(['invoice:id,number', 'product:id,sku'])
            ->get()
            ->reject(fn (InvoiceItem $item): bool => $item->isConsistent())
            ->values();
    }

    /** السعر اللي بيخلّي البند متسق من غير ما الإجمالي يتغيّر */
    private function correctPrice(InvoiceItem $item): float
    {
        $quantity = (float) $item->quantity;

        if ($quantity <= 0) {
            return (float) $item->unit_price;
        }

        return round(((float) $item->total + (float) $item->discount) / $quantity, 2);
    }

    /**
     * @param  Collection<int, InvoiceItem>  $broken
     */
    private function fix(Collection $broken): int
    {
        return DB::transaction(function () use ($broken): int {
            $fixed = 0;

            foreach ($broken as $item) {
                $price = $this->correctPrice($item);

                if ($price === (float) $item->unit_price) {
                    // كمية صفر — مفيش سعر بيخلّيه متسق
                    continue;
                }

                $item->forceFill(['unit_price' => $price])->save();
                $fixed++;
            }

            return $fixed;
        });
    }

    private function number(float $value): string
    {
        return number_format($value, 2);
    }

    /** بيستعمله `erp:install-features` وأي حد عايز يعرف فيه مشاكل ولا لأ */
    public static function hasBrokenLines(): bool
    {
        return Invoice::query()
            ->whereHas('items')
            ->with('items')
            ->get()
            ->flatMap->items
            ->contains(fn (InvoiceItem $item): bool => ! $item->isConsistent());
    }
}
