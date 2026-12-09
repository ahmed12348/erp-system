<?php

namespace App\Notifications\Erp;

use App\Models\IncomingOrder;
use App\Models\User;
use App\Notifications\Erp\Concerns\RestrictsChannels;
use App\Services\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * طلب وارد جديد اترفع.
 *
 * التنبيه ده **إشعار شغل**، مش تنبيه رقابي: الورقة وصلت ولازم حد
 * يكتبها. فالمستعجل مكتوب في العنوان نفسه — اللي بيفتح الجرس وهو
 * ماسك خمس ورقات محتاج يعرف يبدأ بأنهي واحدة من غير ما يفتحهم.
 *
 * واسم التاجر في النص لما يكون متسجّل: «طلب وارد جديد» لوحدها
 * مابتقولش حاجة، و«طلب وارد من مؤسسة النور» بتخلّي اللي بيحضّر يقرّر
 * من الجرس.
 */
class IncomingOrderReceived extends Notification implements ShouldQueue
{
    use Queueable, RestrictsChannels;

    public function __construct(public readonly IncomingOrder $order) {}

    public function type(): string
    {
        return 'incoming_order';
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
            'incomingOrderId' => $this->order->id,
            'priority' => $this->order->priority,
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
                    $this->order->note ? 'الملاحظة المكتوبة: '.$this->order->note : null,
                ]),
                'actionUrl' => url($this->url()),
                'actionText' => 'افتح الطلب',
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
        return $this->order->isUrgent()
            ? 'طلب وارد مستعجل'
            : 'طلب وارد جديد';
    }

    private function body(): string
    {
        $customer = $this->order->customer?->name;
        $count = $this->order->attachments()->count();

        return sprintf(
            'وصل طلب %s — %s. رفعه: %s.',
            $customer !== null ? 'من '.$customer : 'من غير تاجر محدّد',
            $count === 1 ? 'صورة واحدة' : $count.' صور',
            $this->order->user?->name ?? 'مستخدم',
        );
    }

    private function url(): string
    {
        return '/incoming-orders/'.$this->order->id;
    }
}
