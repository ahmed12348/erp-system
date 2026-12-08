<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Printer, Send, Undo2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import AccountSummary from '@/components/AccountSummary.vue';
import type { Summary } from '@/components/AccountSummary.vue';
import type { AttachmentItem } from '@/components/AttachmentPanel.vue';
import AttachmentPanel from '@/components/AttachmentPanel.vue';
import EtaBadge from '@/components/EtaBadge.vue';
import DownloadMenu from '@/components/DownloadMenu.vue';
import type { AmendmentState } from '@/components/InvoiceAmendments.vue';
import InvoiceAmendments from '@/components/InvoiceAmendments.vue';
import PageHeader from '@/components/PageHeader.vue';
import SectionCard from '@/components/SectionCard.vue';
import ShareOnWhatsApp from '@/components/ShareOnWhatsApp.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    formatDate,
    formatDateShort,
    formatMoney,
    formatQuantity,
} from '@/lib/format';
import type { BreadcrumbItem } from '@/types';

type Invoice = {
    id: number;
    number: string;
    type: string;
    date: string;
    dueDate: string | null;
    status: string;
    currency: string;
    subtotal: number;
    discount: number;
    tax: number;
    total: number;
    paid: number;
    remaining: number;
    notes: string | null;
    etaStatus: string | null;
    etaUuid: string | null;
    createdBy: string | null;
    warehouse: string | null;
    customer: {
        id: number;
        name: string;
        phone: string | null;
        city: string | null;
        address: string | null;
    } | null;
    items: {
        id: number;
        sku: string | null;
        name: string | null;
        unit: string | null;
        quantity: number;
        unitPrice: number;
        discount: number;
        total: number;
    }[];
    payments: {
        id: number;
        date: string;
        amount: number;
        method: string;
        reference: string | null;
    }[];
    attachments: AttachmentItem[];
    returns: {
        id: number;
        number: string;
        date: string;
        total: number;
        reason: string | null;
    }[];
};

const props = defineProps<{
    invoice: Invoice;
    /** رابط موقّع للـ PDF — بيتبعت للتاجر على الواتساب */
    pdfUrl: string;
    /** ملخّص حساب التاجر وقت الفاتورة دي — null لو الإعداد مقفول */
    summary: Summary | null;
    /** نص رسالة الواتساب — مبني على السيرفر عشان يبقى واحد في كل مكان */
    whatsappText: string;
    /** حالة التعديل والإلغاء — المرتجعات مالهاش */
    amendments?: AmendmentState;
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const sending = ref(false);

/** الإرسال متاح لو الفاتورة بيع ولسه مااتبعتتش (أو اترفضت) */
const canSend = computed(
    () =>
        props.invoice.type === 'sale' &&
        [null, 'pending', 'rejected'].includes(props.invoice.etaStatus),
);

/** المرتجع بيتعمل على فاتورة بيع مؤكّدة بس — مش على مرتجع تاني */
const canReturn = computed(
    () => props.invoice.type === 'sale' && props.invoice.status === 'confirmed',
);

function sendToEta() {
    sending.value = true;

    router.post(
        `/sales/${props.invoice.id}/eta`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                sending.value = false;
            },
        },
    );
}

const METHOD_LABELS: Record<string, string> = {
    cash: 'نقدي',
    bank: 'تحويل بنكي',
    check: 'شيك',
};
</script>

<template>
    <Head :title="invoice.number" />

    <div class="flex flex-1 flex-col gap-5 p-4 md:p-6">
        <PageHeader
            :title="invoice.number"
            :description="`${invoice.type === 'sale' ? 'فاتورة بيع' : 'مرتجع مبيعات'} — ${formatDate(invoice.date)}`"
        >
            <template #actions>
                <Button variant="outline" as-child>
                    <a :href="`/sales/${invoice.id}/print`" target="_blank">
                        <Printer class="size-4" />
                        طباعة
                    </a>
                </Button>
                <DownloadMenu :href="`/exports/invoices/${invoice.id}`" />
                <InvoiceAmendments
                    v-if="amendments"
                    resource="sales"
                    :invoice-id="invoice.id"
                    :number="invoice.number"
                    :amendments="amendments"
                />
                <ShareOnWhatsApp
                    :text="whatsappText"
                    :file-url="pdfUrl"
                    :phone="invoice.customer?.phone"
                    :party-name="invoice.customer?.name"
                    :party="
                        invoice.customer
                            ? { type: 'customer', id: invoice.customer.id }
                            : null
                    "
                    :document="{ type: 'invoice', id: invoice.id }"
                />
                <!-- المرتجع بيتعمل من على الفاتورة نفسها -->
                <Button
                    v-if="canReturn"
                    variant="outline"
                    as-child
                    data-test="open-return"
                >
                    <Link :href="`/invoices/${invoice.id}/return`">
                        <Undo2 class="size-4" />
                        مرتجع
                    </Link>
                </Button>
                <Button
                    v-if="canSend"
                    :disabled="sending"
                    data-test="send-eta"
                    @click="sendToEta"
                >
                    <Spinner v-if="sending" />
                    <Send v-else class="size-4" />
                    إرسال للفاتورة الإلكترونية
                </Button>
            </template>
        </PageHeader>

        <div class="grid gap-5 lg:grid-cols-3">
            <SectionCard title="بيانات الفاتورة">
                <dl class="space-y-2.5 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">التاجر</dt>
                        <dd class="font-medium">
                            <Link
                                v-if="invoice.customer"
                                :href="`/customers/${invoice.customer.id}`"
                                class="hover:text-primary hover:underline"
                            >
                                {{ invoice.customer.name }}
                            </Link>
                            <span v-else>—</span>
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">المخزن</dt>
                        <dd class="font-medium">
                            {{ invoice.warehouse ?? '—' }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">التاريخ</dt>
                        <dd class="font-medium tabular-nums">
                            {{ formatDateShort(invoice.date) }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">الاستحقاق</dt>
                        <dd class="font-medium tabular-nums">
                            {{
                                invoice.dueDate
                                    ? formatDateShort(invoice.dueDate)
                                    : '—'
                            }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">أنشأها</dt>
                        <dd class="font-medium">
                            {{ invoice.createdBy ?? '—' }}
                        </dd>
                    </div>
                </dl>
            </SectionCard>

            <SectionCard title="الفاتورة الإلكترونية">
                <div class="space-y-3 text-sm">
                    <EtaBadge :status="invoice.etaStatus" />
                    <p
                        v-if="invoice.etaUuid"
                        class="text-xs break-all text-muted-foreground"
                    >
                        الرقم المرجعي:
                        <span dir="ltr" class="font-mono">{{
                            invoice.etaUuid
                        }}</span>
                    </p>
                    <p v-else class="text-xs text-muted-foreground">
                        الفاتورة لسه مااتبعتتش لمنظومة مصلحة الضرائب.
                    </p>
                    <p
                        class="rounded-md bg-muted px-3 py-2 text-xs text-muted-foreground"
                    >
                        ملاحظة: الربط بالمنظومة محاكاة للعرض التوضيحي — مفيش
                        إرسال فعلي.
                    </p>
                </div>
            </SectionCard>

            <SectionCard title="السداد">
                <dl class="space-y-2.5 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">إجمالي الفاتورة</dt>
                        <dd class="font-semibold tabular-nums">
                            {{ formatMoney(invoice.total) }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">المدفوع</dt>
                        <dd class="font-semibold text-status-good tabular-nums">
                            {{ formatMoney(invoice.paid) }}
                        </dd>
                    </div>
                    <div
                        class="flex justify-between border-t border-border pt-2"
                    >
                        <dt class="font-medium">المتبقي</dt>
                        <dd
                            class="text-base font-bold tabular-nums"
                            :class="
                                invoice.remaining > 0
                                    ? 'text-status-critical'
                                    : 'text-status-good'
                            "
                        >
                            {{ formatMoney(invoice.remaining) }}
                        </dd>
                    </div>
                </dl>

                <!--
                    رصيد التاجر وقت الفاتورة دي — بيتحسب من الدفتر،
                    فالفاتورة القديمة بتفضل بأرقامها مهما دفع بعدها.
                -->
                <AccountSummary
                    v-if="summary"
                    :summary="summary"
                    class="mt-4"
                />
            </SectionCard>
        </div>

        <SectionCard title="بنود الفاتورة" flush>
            <div class="scrollbar-thin overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="border-b border-border text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الصنف
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الكود
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الكمية
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                السعر
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الخصم
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الإجمالي
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr v-for="item in invoice.items" :key="item.id">
                            <td class="px-5 py-3 font-medium">
                                {{ item.name }}
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{ item.sku }}
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap tabular-nums"
                            >
                                {{ formatQuantity(item.quantity, item.unit) }}
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(item.unitPrice) }}
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{
                                    item.discount > 0
                                        ? formatMoney(item.discount)
                                        : '—'
                                }}
                            </td>
                            <td
                                class="px-5 py-3 font-semibold whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(item.total) }}
                            </td>
                        </tr>
                    </tbody>
                    <tfoot class="border-t-2 border-border bg-muted/40 text-sm">
                        <tr>
                            <td
                                colspan="5"
                                class="px-5 py-2 text-muted-foreground"
                            >
                                إجمالي البنود
                            </td>
                            <td class="px-5 py-2 tabular-nums">
                                {{ formatMoney(invoice.subtotal) }}
                            </td>
                        </tr>
                        <tr v-if="invoice.discount > 0">
                            <td
                                colspan="5"
                                class="px-5 py-2 text-muted-foreground"
                            >
                                خصم على الفاتورة
                            </td>
                            <td class="px-5 py-2 tabular-nums">
                                − {{ formatMoney(invoice.discount) }}
                            </td>
                        </tr>
                        <tr>
                            <td
                                colspan="5"
                                class="px-5 py-2 text-muted-foreground"
                            >
                                ضريبة القيمة المضافة
                            </td>
                            <td class="px-5 py-2 tabular-nums">
                                {{ formatMoney(invoice.tax) }}
                            </td>
                        </tr>
                        <tr class="text-base font-bold">
                            <td colspan="5" class="px-5 py-3">الإجمالي</td>
                            <td
                                class="px-5 py-3 tabular-nums"
                                data-test="invoice-total"
                            >
                                {{ formatMoney(invoice.total) }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </SectionCard>

        <SectionCard
            v-if="invoice.payments.length"
            title="التحصيلات على الفاتورة"
            flush
        >
            <div class="scrollbar-thin overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="border-b border-border text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-5 py-2.5 text-start font-medium">
                                التاريخ
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الطريقة
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                المرجع
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                المبلغ
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr
                            v-for="payment in invoice.payments"
                            :key="payment.id"
                        >
                            <td
                                class="px-5 py-3 whitespace-nowrap tabular-nums"
                            >
                                {{ formatDateShort(payment.date) }}
                            </td>
                            <td class="px-5 py-3">
                                {{
                                    METHOD_LABELS[payment.method] ??
                                    payment.method
                                }}
                            </td>
                            <td
                                class="px-5 py-3 text-muted-foreground tabular-nums"
                            >
                                {{ payment.reference ?? '—' }}
                            </td>
                            <td
                                class="px-5 py-3 font-semibold text-status-good tabular-nums"
                            >
                                {{ formatMoney(payment.amount) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SectionCard>

        <!-- المرتجعات على الفاتورة دي — بتخلّي الفاتورة تحكي قصتها كاملة -->
        <SectionCard
            v-if="invoice.returns.length"
            title="المرتجعات على الفاتورة دي"
            flush
            data-test="invoice-returns"
        >
            <div class="scrollbar-thin overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="border-b border-border text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-5 py-2.5 text-start font-medium">
                                رقم المرتجع
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                التاريخ
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                السبب
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                القيمة
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr v-for="ret in invoice.returns" :key="ret.id">
                            <td class="px-5 py-3 font-medium">
                                <Link
                                    :href="`/returns/${ret.id}`"
                                    class="tabular-nums hover:underline"
                                    :data-test="`invoice-return-${ret.number}`"
                                >
                                    {{ ret.number }}
                                </Link>
                            </td>
                            <td
                                class="px-5 py-3 text-muted-foreground tabular-nums"
                            >
                                {{ formatDateShort(ret.date) }}
                            </td>
                            <td class="px-5 py-3 text-muted-foreground">
                                {{ ret.reason ?? '—' }}
                            </td>
                            <td class="px-5 py-3 font-semibold tabular-nums">
                                {{ formatMoney(ret.total, invoice.currency) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SectionCard>

        <AttachmentPanel
            :attachments="invoice.attachments"
            :upload-url="`/invoices/${invoice.id}/attachments`"
        />

        <SectionCard v-if="invoice.notes" title="ملاحظات">
            <p class="text-sm text-muted-foreground">{{ invoice.notes }}</p>
        </SectionCard>
    </div>
</template>
