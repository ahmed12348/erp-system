<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ClipboardList, UserRound, X } from '@lucide/vue';
import OrderImagesPanel from '@/components/OrderImagesPanel.vue';
import PageHeader from '@/components/PageHeader.vue';
import SectionCard from '@/components/SectionCard.vue';
import { Button } from '@/components/ui/button';
import type { BreadcrumbItem } from '@/types';

type Order = {
    id: number;
    customer: string | null;
    customerId: number | null;
    note: string | null;
    status: string;
    statusLabel: string;
    priority: string;
    priorityLabel: string;
    isUrgent: boolean;
    isOpen: boolean;
    uploadedBy: string | null;
    uploadedAt: string | null;
    claimedBy: string | null;
    imageCount: number;
    preparationOrder: { id: number; number: string } | null;
};

const props = defineProps<{
    order: Order;
    images: { previewUrl: string; name: string; isPdf: boolean }[];
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const STATUS_TONE: Record<string, string> = {
    new: 'bg-status-warning/10 text-status-warning',
    in_progress: 'bg-primary/10 text-primary',
    done: 'bg-status-good/10 text-status-good',
    cancelled: 'bg-muted text-muted-foreground',
};

function cancel() {
    if (!confirm('تلغي الطلب الوارد ده؟')) {
        return;
    }

    router.post(
        `/incoming-orders/${props.order.id}/cancel`,
        {},
        {
            preserveScroll: true,
        },
    );
}

function moment(value: string | null): string {
    if (!value) {
        return '—';
    }

    return new Date(value.replace(' ', 'T')).toLocaleString('ar-EG', {
        day: 'numeric',
        month: 'short',
        hour: 'numeric',
        minute: '2-digit',
    });
}
</script>

<template>
    <Head :title="`طلب وارد #${order.id}`" />

    <div class="flex flex-1 flex-col gap-5 p-4 md:p-6">
        <PageHeader
            :title="`طلب وارد #${order.id}`"
            :description="order.customer ?? 'من غير تاجر محدّد'"
        >
            <template #actions>
                <!--
                    «اعمل طلب تحضير» هو الفعل الوحيد اللي الشاشة دي
                    موجودة عشانه، فهو الزرار الأساسي. وبيختفي لما
                    الورقة تبقى خلصت أو اتلغت.
                -->
                <Button
                    v-if="order.isOpen"
                    as-child
                    data-test="make-preparation-order"
                >
                    <Link
                        :href="`/preparation-orders/create?incoming_order=${order.id}`"
                    >
                        <ClipboardList class="size-4" />
                        اعمل طلب تحضير
                    </Link>
                </Button>
                <Button
                    v-if="order.isOpen"
                    type="button"
                    variant="outline"
                    data-test="cancel-incoming"
                    @click="cancel"
                >
                    <X class="size-4" />
                    إلغاء
                </Button>
                <Button
                    v-if="order.preparationOrder"
                    as-child
                    variant="outline"
                >
                    <Link
                        :href="`/preparation-orders/${order.preparationOrder.id}`"
                    >
                        {{ order.preparationOrder.number }}
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <div class="grid gap-5 lg:grid-cols-3">
            <div class="space-y-5 lg:col-span-2">
                <OrderImagesPanel :images="props.images" />
            </div>

            <div class="space-y-5">
                <SectionCard title="البيانات">
                    <dl class="space-y-3 text-sm">
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-muted-foreground">الحالة</dt>
                            <dd>
                                <span
                                    class="rounded-md px-2 py-0.5 text-xs font-medium"
                                    :class="STATUS_TONE[order.status]"
                                    data-test="incoming-status"
                                >
                                    {{ order.statusLabel }}
                                </span>
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-muted-foreground">الأولوية</dt>
                            <dd
                                :class="
                                    order.isUrgent
                                        ? 'text-status-danger font-medium'
                                        : ''
                                "
                            >
                                {{ order.priorityLabel }}
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-muted-foreground">التاجر</dt>
                            <dd>{{ order.customer ?? 'لسه مش معروف' }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-muted-foreground">رفعه</dt>
                            <dd>{{ order.uploadedBy ?? '—' }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-muted-foreground">وصل</dt>
                            <dd class="text-muted-foreground">
                                {{ moment(order.uploadedAt) }}
                            </dd>
                        </div>
                    </dl>
                </SectionCard>

                <!--
                    اسم اللي ماسك الورقة — ده كل الهدف من حالة «قيد
                    التنفيذ». من غيره الاتنين اللي فاتحين القايمة الصبح
                    بيكتبوا نفس الطلب.
                -->
                <SectionCard v-if="order.claimedBy" title="ماسك الطلب">
                    <p class="flex items-center gap-2 text-sm">
                        <UserRound class="size-4 text-muted-foreground" />
                        <span data-test="claimed-by">{{
                            order.claimedBy
                        }}</span>
                    </p>
                    <p class="mt-2 text-xs text-muted-foreground">
                        فتحها عشان يكتب منها طلب تحضير. لو هتشتغل عليها انت
                        كمان، اتفقوا الأول عشان ما تتكتبش مرتين.
                    </p>
                </SectionCard>

                <SectionCard v-if="order.note" title="الملاحظة">
                    <p class="text-sm whitespace-pre-line">{{ order.note }}</p>
                </SectionCard>
            </div>
        </div>
    </div>
</template>
