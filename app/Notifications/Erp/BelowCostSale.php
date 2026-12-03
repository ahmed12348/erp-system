<?php

namespace App\Notifications\Erp;

use App\Models\Invoice;
use App\Models\User;
use App\Notifications\Erp\Concerns\RestrictsChannels;
use App\Services\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * فاتورة بيع فيها بند اتباع تحت متوسط التكلفة.
 *
 * ده مش منع — البيع تحت التكلفة بيحصل عن قصد (تصفية بضاعة راكدة،
 * صنف قرب ينتهي، وعد لتاجر قديم). بس بيحصل بالغلط كمان: سعر قديم
 * فضل في الدماغ بعد ما شحنة غالية وصلت، أو سطر اتكتب غلط.
 *
 * والفرق بين الحالتين إن الأولى **حد قرّرها**. فالتنبيه ده بيوصل
 * للمدير والمحاسب بعد الحفظ، ومعاه الخسارة بالجنيه عشان القرار يتراجع
 * وهو لسه طازة — مش آخر الشهر في تقرير الأرباح.
 */
class BelowCostSale extends Notification implements ShouldQueue
{
    use Queueable, RestrictsChannels;

    /**
     * @param  list<array{name: string, sku: string|null, price: float, cost: float, loss: float}>  $lines
     */
    public function __construct(
        public readonly Invoice $invoice,
        public readonly array $lines,
        public readonly float $loss,
    ) {}

    public function type(): string
    {
        return 'below_cost';
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        if (! $notifiable instanceof User) {
            return $this->restrict(['mail']);
        }

        return $this->restrict(
            app(NotificationPreferences::class)->channelsFor($notifiable, $this->type())
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => $this->type(),
            'title' => $this->title(),
            'body' => $this->body(),
            'invoiceId' => $this->invoice->id,
            'number' => $this->invoice->number,
            'loss' => $this->loss,
            // الجرس بيودّي على الفاتورة نفسها
            'url' => '/sales/'.$this->invoice->id,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->view('mail.notification', [
                'greeting' => $notifiable instanceof User
                    ? 'أهلاً '.$notifiable->name
                    : 'أهلاً',
                'title' => $this->title(),
                'lines' => [
                    $this->body(),
                    // البنود بالتفصيل — «الفاتورة فيها خسارة» لوحدها
                    // مابتقولش أنهي صنف يتراجع
                    ...array_map(
                        fn (array $line): string => sprintf(
                            'صنف «%s»: اتباع بـ %s والتكلفة %s — خسارة %s.',
                            $line['name'],
                            $this->money($line['price']),
                            $this->money($line['cost']),
                            $this->money($line['loss']),
                        ),
                        $this->lines,
                    ),
                ],
                'actionUrl' => url('/sales/'.$this->invoice->id),
                'actionText' => 'افتح الفاتورة',
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toWebPush(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => '/sales/'.$this->invoice->id,
        ];
    }

    private function title(): string
    {
        return 'بيع تحت التكلفة في فاتورة '.$this->invoice->number;
    }

    private function body(): string
    {
        $count = count($this->lines);

        $what = $count === 1
            ? 'بند واحد'
            : ($count === 2 ? 'بندين' : $count.' بنود');

        return 'فاتورة '.$this->invoice->number
            .' فيها '.$what.' اتباعوا تحت متوسط التكلفة — إجمالي الخسارة '
            .$this->money($this->loss).'.';
    }

    private function money(float $value): string
    {
        return number_format($value, 2, '.', ',').' ج.م';
    }
}
