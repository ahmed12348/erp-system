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
 * فاتورة مؤكّدة اتعدّلت أو اتلغت.
 *
 * ده مش إشعار بحركة عادية — ده **تنبيه على حاجة بتتراجع**. الفاتورة
 * المؤكّدة المفروض تبقى نهائية، وتعديلها بيغيّر أرقام حد ممكن يكون
 * شافها أو طبعها أو بنى عليها. فالمدير لازم يعرف إنها حصلت، ومين
 * عملها، وإيه السبب — وهو لسه فاكر الفاتورة، مش في مراجعة آخر السنة.
 *
 * الإجمالي قبل وبعد في نص الرسالة عن قصد: «الفاتورة اتعدلت» لوحدها
 * بتخلّي المدير يفتح ويقارن، والرقمين بيخلّوه يقرّر من غير ما يفتح.
 */
class InvoiceAmended extends Notification implements ShouldQueue
{
    use Queueable, RestrictsChannels;

    /**
     * @param  string  $event  `amended` أو `cancelled`
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function __construct(
        public readonly Invoice $invoice,
        public readonly string $event,
        public readonly string $reason,
        public readonly array $before,
        public readonly array $after,
    ) {}

    public function type(): string
    {
        return 'invoice_amended';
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
            'event' => $this->event,
            'reason' => $this->reason,
            'url' => $this->url(),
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
                'lines' => array_filter([
                    $this->body(),
                    'السبب المكتوب: '.$this->reason,
                    $this->event === 'amended'
                        ? sprintf(
                            'الإجمالي كان %s وبقى %s، وعدد البنود من %d لـ %d.',
                            $this->money($this->before['total'] ?? 0),
                            $this->money($this->after['total'] ?? 0),
                            (int) ($this->before['items'] ?? 0),
                            (int) ($this->after['items'] ?? 0),
                        )
                        : null,
                ]),
                'actionUrl' => url($this->url()),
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
            'url' => $this->url(),
        ];
    }

    private function title(): string
    {
        return $this->event === 'cancelled'
            ? 'اتلغت فاتورة '.$this->invoice->number
            : 'اتعدّلت فاتورة '.$this->invoice->number;
    }

    private function body(): string
    {
        $who = $this->after['user'] ?? null;

        return $this->event === 'cancelled'
            ? sprintf(
                'الفاتورة %s اتلغت، ورجعت بضاعتها للمخزن. رقمها محجوز زي ما هو.%s',
                $this->invoice->number,
                $who ? ' اللي عملها: '.$who.'.' : '',
            )
            : sprintf(
                'الفاتورة %s اتعدّلت بعد ما كانت مؤكّدة — الإجمالي من %s لـ %s.',
                $this->invoice->number,
                $this->money($this->before['total'] ?? 0),
                $this->money($this->after['total'] ?? 0),
            );
    }

    private function url(): string
    {
        return ($this->invoice->type === Invoice::TYPE_PURCHASE ? '/purchases/' : '/sales/')
            .$this->invoice->id;
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', ',').' ج.م';
    }
}
