<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\IncomingOrder;
use App\Models\PreparationOrder;
use App\Models\User;
use App\Notifications\Erp\IncomingOrderReceived;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * صندوق الطلبات الواردة — رفع، مسك، تحويل لطلب تحضير، إلغاء.
 *
 * مفيش حسابات هنا: ولا مخزون ولا رصيد ولا سعر. كل اللي بيحصل إن ورقة
 * بتتخزّن وبتتنقل بين أربع حالات. القيمة في الحالة نفسها — «مين ماسك
 * دي؟» هو السؤال اللي الصندوق ده اتعمل عشانه.
 */
class IncomingOrderService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, IncomingOrder>
     */
    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        return $this->query($filters)->paginate($perPage)->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<IncomingOrder>
     */
    public function query(array $filters = []): Builder
    {
        return IncomingOrder::query()
            ->with(['customer:id,name', 'user:id,name', 'claimer:id,name', 'preparationOrder:id,number'])
            ->withCount('attachments')
            ->when(
                isset(IncomingOrder::STATUS_LABELS[$filters['status'] ?? '']),
                fn (Builder $query) => $query->where('status', $filters['status'])
            )
            // «لسه ما اتعملش» — جديد وقيد التنفيذ مع بعض
            ->when(
                ($filters['status'] ?? '') === 'pending',
                fn (Builder $query) => $query->pending()
            )
            ->when(
                filled($filters['customer_id'] ?? null),
                fn (Builder $query) => $query->where('customer_id', $filters['customer_id'])
            )
            ->when(
                ($filters['priority'] ?? '') === IncomingOrder::PRIORITY_URGENT,
                fn (Builder $query) => $query->where('priority', IncomingOrder::PRIORITY_URGENT)
            )
            ->when(filled($filters['search'] ?? null), fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner
                    ->where('note', 'like', '%'.$filters['search'].'%')
                    ->orWhereHas('customer', fn (Builder $c) => $c->where('name', 'like', '%'.$filters['search'].'%'))
            ))
            /*
             * المستعجل فوق — وده السبب الوحيد اللي خلّى الأولوية موجودة
             * أصلاً. وبعده الأحدث، لأن الورقة اللي وصلت الصبح أهم من
             * اللي وصلت امبارح.
             */
            ->orderByRaw('case when priority = ? then 0 else 1 end', [IncomingOrder::PRIORITY_URGENT])
            ->latest('id');
    }

    /**
     * ورقة جديدة في الصندوق.
     *
     * الملفات بتترفع جوه نفس المعاملة: ورقة من غير صورة مالهاش معنى،
     * ولو الرفع وقع في نصّه الأنضف إن السطر ما يتسجّلش أصلاً بدل ما
     * يفضل في القايمة وحد يفتحه ويلاقي مفيش حاجة.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $files
     */
    public function create(array $data, array $files, User $user): IncomingOrder
    {
        $order = DB::transaction(function () use ($data, $files, $user) {
            $order = IncomingOrder::create([
                'customer_id' => $data['customer_id'] ?? null,
                'user_id' => $user->id,
                'note' => $data['note'] ?? null,
                'priority' => ($data['priority'] ?? null) === IncomingOrder::PRIORITY_URGENT
                    ? IncomingOrder::PRIORITY_URGENT
                    : IncomingOrder::PRIORITY_NORMAL,
                'status' => IncomingOrder::STATUS_NEW,
            ]);

            $attachments = app(AttachmentService::class);

            foreach ($files as $file) {
                $attachments->store($order, $file, $user);
            }

            return $order;
        });

        $this->notify($order->fresh(['customer', 'user']) ?? $order);

        return $order;
    }

    /**
     * حد فتحها عشان يشتغل عليها.
     *
     * بتتنادى من شاشة العرض نفسها — مفيش زرار «امسك دي». اللي بيفتح
     * الورقة عشان يكتب منها هو اللي بيمسكها، وإجباره يدوس زرار كمان
     * معناه إن نصّهم مش هيدوسوه والحالة تفضل بتقول كلام مش حقيقي.
     *
     * **واللي ماسكها مابتتسحبش منه**: التاني بيفتح ويلاقي الاسم قدامه.
     * ومحدش بيمسك ورقة اتعملت أو اتلغت.
     */
    public function claim(IncomingOrder $order, User $user): IncomingOrder
    {
        if ($order->status !== IncomingOrder::STATUS_NEW) {
            return $order;
        }

        $order->forceFill([
            'status' => IncomingOrder::STATUS_IN_PROGRESS,
            'claimed_by' => $user->id,
            'claimed_at' => now(),
        ])->save();

        return $order;
    }

    /**
     * اتعمل منها طلب تحضير — الورقة خلصت.
     *
     * بتتنادى من حفظ طلب التحضير نفسه جوه معاملته، فالورقة مابتتقفلش
     * غير لما الطلب يبقى اتسجّل فعلاً.
     */
    public function linkPreparationOrder(IncomingOrder $order, PreparationOrder $preparationOrder): IncomingOrder
    {
        $order->forceFill([
            'status' => IncomingOrder::STATUS_DONE,
            'preparation_order_id' => $preparationOrder->id,
            'done_at' => now(),
        ])->save();

        return $order;
    }

    /** اتلغت — مكررة أو مش مفهومة */
    public function cancel(IncomingOrder $order, User $user): IncomingOrder
    {
        $order->forceFill([
            'status' => IncomingOrder::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'claimed_by' => $order->claimed_by ?? $user->id,
        ])->save();

        return $order;
    }

    /** عدّاد «الجديد» في القائمة الجانبية */
    public function newCount(): int
    {
        return IncomingOrder::query()
            ->where('status', IncomingOrder::STATUS_NEW)
            ->count();
    }

    /**
     * شكل الورقة في القايمة وفي شاشتها.
     *
     * @return array<string, mixed>
     */
    public function present(IncomingOrder $order): array
    {
        return [
            'id' => $order->id,
            'customer' => $order->customer?->name,
            'customerId' => $order->customer_id,
            'note' => $order->note,
            'status' => $order->status,
            'statusLabel' => $order->statusLabel(),
            'priority' => $order->priority,
            'priorityLabel' => $order->priorityLabel(),
            'isUrgent' => $order->isUrgent(),
            'isOpen' => $order->isOpen(),
            'uploadedBy' => $order->user?->name,
            'uploadedAt' => $order->created_at?->toDateTimeString(),
            'claimedBy' => $order->claimer?->name,
            'imageCount' => $order->attachments_count ?? $order->attachments()->count(),
            'preparationOrder' => $order->preparationOrder !== null
                ? ['id' => $order->preparationOrder->id, 'number' => $order->preparationOrder->number]
                : null,
        ];
    }

    /**
     * الصور بالشكل اللي اللوحة بتعرضه.
     *
     * @return array<int, array<string, mixed>>
     */
    public function images(IncomingOrder $order): array
    {
        $attachments = app(AttachmentService::class);

        return $order->attachments
            ->map(fn (Attachment $attachment) => $attachments->present($attachment))
            ->values()
            ->all();
    }

    /**
     * تنبيه اللي بيحضّروا الطلبات.
     *
     * الجرس فورًا والباقي في الطابور — زي باقي التنبيهات في النظام.
     */
    private function notify(IncomingOrder $order): void
    {
        $preferences = app(NotificationPreferences::class);
        $recipients = $preferences->recipientsFor('incoming_order');

        if ($recipients->isEmpty()) {
            return;
        }

        $notification = new IncomingOrderReceived($order);

        Notification::sendNow($recipients, $notification->only(['database']));

        $external = $preferences->externalChannels();

        if ($external !== []) {
            Notification::send($recipients, $notification->only($external));
        }
    }
}
