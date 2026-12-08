<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown, ChevronLeft } from '@lucide/vue';
import { ref } from 'vue';
import {
    formatDate,
    formatDateShort,
    formatMoney,
    formatNumber,
    formatQuantity,
} from '@/lib/format';

/**
 * جدول التقرير — نفس المكوّن بيتستخدم في الشاشة وفي صفحة الطباعة
 * عشان الأرقام اللي بتتطبع تبقى هي نفسها اللي على الشاشة بالظبط.
 */
const props = defineProps<{
    report: string;
    data: Record<string, unknown>;
    groupBy?: string;
    /** نسخة مضغوطة بحدود للطباعة */
    print?: boolean;
}>();

const cell = props.print
    ? 'border border-neutral-300 px-2 py-1.5'
    : 'px-5 py-3';
const head = props.print
    ? 'border border-neutral-300 px-2 py-2 text-start font-semibold bg-neutral-100'
    : 'px-5 py-2.5 text-start font-medium';

function periodLabel(value: string): string {
    // "2026-11" شهري، "2026-11-14" يومي
    return value.length === 7 ? `${value}` : formatDate(value);
}

/*
 * السطور المفتوحة في تقرير الفترة.
 *
 * «اليوم ده كان 40 ألف — طب أنهي فواتير؟» سؤال طبيعي، والفواتير بتيجي
 * مع التقرير أصلاً فالفتح مابيعملش أي نداء. الفتح على الشاشة بس:
 * الورقة المطبوعة ما ينفعش حد يدوس عليها.
 */
const expanded = ref<Set<string>>(new Set());

function toggle(period: string) {
    if (props.print) {
        return;
    }

    const next = new Set(expanded.value);

    if (!next.delete(period)) {
        next.add(period);
    }

    expanded.value = next;
}

/** نغمة حالة الفاتورة في تقرير الفواتير */
const STATUS_TONE: Record<string, string> = {
    confirmed: 'text-status-good',
    draft: 'text-muted-foreground',
    cancelled: 'text-status-critical',
};
</script>

<template>
    <table
        class="w-full text-sm"
        :class="print ? 'border-collapse text-[13px]' : ''"
    >
        <!-- مبيعات على فترة -->
        <template v-if="report === 'period'">
            <thead
                :class="
                    print
                        ? ''
                        : 'border-b border-border text-xs text-muted-foreground'
                "
            >
                <tr>
                    <th :class="head">الفترة</th>
                    <th :class="head">عدد الفواتير</th>
                    <th :class="head">صافي المبيعات</th>
                    <th :class="head">الضريبة</th>
                    <th :class="head">الإجمالي</th>
                    <th :class="head">المحصّل</th>
                </tr>
            </thead>
            <tbody :class="print ? '' : 'divide-y divide-border'">
                <template v-for="row in data.rows as any[]" :key="row.period">
                    <tr
                        :class="
                            print
                                ? ''
                                : 'cursor-pointer transition-colors hover:bg-accent/60'
                        "
                        :data-test="`period-${row.period}`"
                        @click="toggle(row.period)"
                    >
                        <td :class="cell">
                            <span class="flex items-center gap-1.5">
                                <component
                                    :is="
                                        expanded.has(row.period)
                                            ? ChevronDown
                                            : ChevronLeft
                                    "
                                    v-if="!print"
                                    class="size-3.5 text-muted-foreground"
                                />
                                {{ periodLabel(row.period) }}
                            </span>
                        </td>
                        <td :class="cell" class="tabular-nums">
                            {{ formatNumber(row.count) }}
                        </td>
                        <td :class="cell" class="tabular-nums">
                            {{ formatMoney(row.net) }}
                        </td>
                        <td :class="cell" class="tabular-nums">
                            {{ formatMoney(row.tax) }}
                        </td>
                        <td :class="cell" class="font-semibold tabular-nums">
                            {{ formatMoney(row.total) }}
                        </td>
                        <td :class="cell" class="tabular-nums">
                            {{ formatMoney(row.paid) }}
                        </td>
                    </tr>

                    <!-- فواتير اليوم المفتوح — بأرقامها وإجمالياتها -->
                    <tr
                        v-if="!print && expanded.has(row.period)"
                        :data-test="`period-invoices-${row.period}`"
                    >
                        <td colspan="6" class="bg-muted/30 px-5 py-3">
                            <ul class="space-y-1.5 text-xs">
                                <li
                                    v-for="invoice in row.invoices ?? []"
                                    :key="invoice.id"
                                    class="flex items-center justify-between gap-4"
                                >
                                    <Link
                                        :href="`/sales/${invoice.id}`"
                                        class="font-medium tabular-nums hover:underline"
                                        :data-test="`period-invoice-${invoice.number}`"
                                    >
                                        {{ invoice.number }}
                                    </Link>
                                    <span class="flex items-center gap-4">
                                        <span class="text-muted-foreground">
                                            المحصّل
                                            {{ formatMoney(invoice.paid) }}
                                        </span>
                                        <span
                                            class="font-semibold tabular-nums"
                                        >
                                            {{ formatMoney(invoice.total) }}
                                        </span>
                                    </span>
                                </li>
                            </ul>
                        </td>
                    </tr>
                </template>
            </tbody>
            <tfoot :class="print ? '' : 'border-t-2 border-border bg-muted/40'">
                <tr class="font-bold">
                    <td :class="cell">الإجمالي</td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatNumber((data.totals as any).count) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).net) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).tax) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).total) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).paid) }}
                    </td>
                </tr>
            </tfoot>
        </template>

        <!-- فاتورة في كل سطر — مبيعات أو مشتريات -->
        <template
            v-else-if="
                report === 'sale_invoices' || report === 'purchase_invoices'
            "
        >
            <thead
                :class="
                    print
                        ? ''
                        : 'border-b border-border text-xs text-muted-foreground'
                "
            >
                <tr>
                    <th :class="head">رقم الفاتورة</th>
                    <th :class="head">التاريخ</th>
                    <th :class="head">
                        {{
                            report === 'purchase_invoices' ? 'المورد' : 'التاجر'
                        }}
                    </th>
                    <th :class="head">المندوب</th>
                    <th :class="head">الصافي</th>
                    <th :class="head">الضريبة</th>
                    <th :class="head">الإجمالي</th>
                    <th :class="head">المحصّل</th>
                    <th :class="head">المتبقي</th>
                    <th :class="head">الحالة</th>
                </tr>
            </thead>
            <tbody :class="print ? '' : 'divide-y divide-border'">
                <tr
                    v-for="row in data.rows as any[]"
                    :key="row.id"
                    :class="print ? '' : 'transition-colors hover:bg-accent/60'"
                >
                    <td :class="cell" class="font-medium whitespace-nowrap">
                        <!-- الرقم بيفتح الفاتورة — ده أهم حاجة في التقرير ده -->
                        <Link
                            v-if="!print"
                            :href="row.link"
                            class="tabular-nums hover:underline"
                            :data-test="`report-invoice-${row.number}`"
                        >
                            {{ row.number }}
                        </Link>
                        <span v-else class="tabular-nums">{{
                            row.number
                        }}</span>
                    </td>
                    <td :class="cell" class="whitespace-nowrap tabular-nums">
                        {{ formatDateShort(row.date) }}
                    </td>
                    <td :class="cell">{{ row.party }}</td>
                    <td :class="cell" class="text-muted-foreground">
                        {{ row.rep ?? '—' }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney(row.net) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney(row.tax) }}
                    </td>
                    <td :class="cell" class="font-semibold tabular-nums">
                        {{ formatMoney(row.total) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney(row.paid) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney(row.remaining) }}
                    </td>
                    <td :class="cell">
                        <span :class="print ? '' : STATUS_TONE[row.status]">
                            {{ row.statusLabel }}
                        </span>
                    </td>
                </tr>
            </tbody>
            <tfoot :class="print ? '' : 'border-t-2 border-border bg-muted/40'">
                <tr class="font-bold">
                    <td :class="cell" colspan="4">
                        الإجمالي ({{ formatNumber((data.totals as any).count) }}
                        فاتورة مؤكّدة)
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).net) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).tax) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).total) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).paid) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).remaining) }}
                    </td>
                    <td :class="cell"></td>
                </tr>
            </tfoot>
        </template>

        <!-- مبيعات حسب الصنف -->
        <template v-else-if="report === 'product'">
            <thead
                :class="
                    print
                        ? ''
                        : 'border-b border-border text-xs text-muted-foreground'
                "
            >
                <tr>
                    <th :class="head">الصنف</th>
                    <th :class="head">التصنيف</th>
                    <th :class="head">الكمية</th>
                    <th :class="head">المبيعات</th>
                    <th :class="head">التكلفة</th>
                    <th :class="head">الربح</th>
                    <th :class="head">هامش الربح</th>
                </tr>
            </thead>
            <tbody :class="print ? '' : 'divide-y divide-border'">
                <tr v-for="row in data.rows as any[]" :key="row.id">
                    <td :class="cell" class="font-medium">{{ row.name }}</td>
                    <td :class="cell" class="text-muted-foreground">
                        {{ row.category ?? '—' }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatQuantity(row.quantity, row.unit) }}
                    </td>
                    <td :class="cell" class="font-semibold tabular-nums">
                        {{ formatMoney(row.revenue) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney(row.cost) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney(row.profit) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatNumber(row.margin, 1) }}%
                    </td>
                </tr>
            </tbody>
        </template>

        <!-- مبيعات حسب التاجر -->
        <template v-else-if="report === 'customer'">
            <thead
                :class="
                    print
                        ? ''
                        : 'border-b border-border text-xs text-muted-foreground'
                "
            >
                <tr>
                    <th :class="head">التاجر</th>
                    <th :class="head">المحافظة</th>
                    <th :class="head">عدد الفواتير</th>
                    <th :class="head">المبيعات</th>
                    <th :class="head">المحصّل</th>
                    <th :class="head">المتبقي</th>
                </tr>
            </thead>
            <tbody :class="print ? '' : 'divide-y divide-border'">
                <tr v-for="row in data.rows as any[]" :key="row.id">
                    <td :class="cell" class="font-medium">{{ row.name }}</td>
                    <td :class="cell" class="text-muted-foreground">
                        {{ row.city ?? '—' }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatNumber(row.invoices) }}
                    </td>
                    <td :class="cell" class="font-semibold tabular-nums">
                        {{ formatMoney(row.total) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney(row.paid) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney(row.outstanding) }}
                    </td>
                </tr>
            </tbody>
        </template>

        <!--
            آخر الأسعار — الصنف في سطر، وأطرافه تحته.

            الأطراف مفتوحة دايمًا مش بالضغط: التقرير ده بيتقرا سطر
            سطر، واللي فاتحه عايز يشوف كل الأسعار مرة واحدة مش يفتح
            صنف ورا صنف.
        -->
        <template v-else-if="report === 'last_prices'">
            <thead
                :class="
                    print
                        ? ''
                        : 'border-b border-border text-xs text-muted-foreground'
                "
            >
                <tr>
                    <th :class="head">الصنف / الطرف</th>
                    <th :class="head">النوع</th>
                    <th :class="head">السعر</th>
                    <th :class="head">بالجنيه</th>
                    <th :class="head">آخر تعامل</th>
                </tr>
            </thead>
            <tbody :class="print ? '' : 'divide-y divide-border'">
                <template v-for="row in data.rows as any[]" :key="row.id">
                    <tr :class="print ? 'font-semibold' : 'bg-muted/40'">
                        <td :class="cell" class="font-semibold">
                            {{ row.name }}
                            <span class="text-xs text-muted-foreground">
                                {{ row.sku }}
                            </span>
                        </td>
                        <td :class="cell" class="text-xs text-muted-foreground">
                            {{ row.traders }} تاجر · {{ row.suppliersCount }}
                            مورد
                        </td>
                        <td :class="cell" class="text-xs text-muted-foreground">
                            آخر بيع
                        </td>
                        <td :class="cell" class="font-semibold tabular-nums">
                            {{
                                row.lastSale === null
                                    ? '—'
                                    : formatMoney(row.lastSale)
                            }}
                        </td>
                        <td :class="cell" class="tabular-nums">
                            <span class="text-xs text-muted-foreground">
                                آخر شراء
                            </span>
                            {{
                                row.lastPurchase === null
                                    ? '—'
                                    : formatMoney(row.lastPurchase)
                            }}
                        </td>
                    </tr>

                    <tr
                        v-for="party in row.parties"
                        :key="`${row.id}-${party.type}-${party.partyId}`"
                        :data-test="`price-${row.sku}-${party.type}-${party.partyId}`"
                    >
                        <td :class="cell" class="ps-9">{{ party.party }}</td>
                        <td :class="cell">
                            <span
                                :class="
                                    print
                                        ? ''
                                        : party.type === 'sale'
                                          ? 'text-status-good'
                                          : 'text-muted-foreground'
                                "
                            >
                                {{ party.type === 'sale' ? 'بيع' : 'شراء' }}
                            </span>
                        </td>
                        <!--
                            السعر بعملته والمقابل بالجنيه في عمودين:
                            الشراء بالدولار والبيع بالجنيه على نفس
                            الورقة، ورقم من غير عملته بيتقارن غلط.
                        -->
                        <td :class="cell" class="font-medium tabular-nums">
                            {{ formatMoney(party.price, party.currency, 2) }}
                        </td>
                        <td :class="cell" class="tabular-nums">
                            {{ formatMoney(party.priceEgp, 'EGP', 2) }}
                        </td>
                        <td :class="cell" class="whitespace-nowrap">
                            <span class="tabular-nums">
                                {{ formatDateShort(party.date) }}
                            </span>
                            <Link
                                v-if="!print"
                                :href="party.link"
                                class="ms-2 text-muted-foreground tabular-nums hover:underline"
                            >
                                {{ party.number }}
                            </Link>
                            <span v-else class="ms-2 tabular-nums">
                                {{ party.number }}
                            </span>
                        </td>
                    </tr>
                </template>
            </tbody>
        </template>

        <!--
            مقارنة أسعار الموردين — الأرخص واصل بالجنيه بيتصدّر.

            سطر المورد بيتفتح على تاريخ شرائه: اتجاه السعر مع الوقت
            هو اللي بيقول هل المورد بيغلى علينا بالتدريج ولا لأ،
            وآخر سعر لوحده مابيقولش ده.
        -->
        <template v-else-if="report === 'supplier_prices'">
            <thead
                :class="
                    print
                        ? ''
                        : 'border-b border-border text-xs text-muted-foreground'
                "
            >
                <tr>
                    <th :class="head">الصنف / المورد</th>
                    <th :class="head">آخر سعر</th>
                    <th :class="head">سعر الصرف</th>
                    <th :class="head">التكلفة الواصلة</th>
                    <th :class="head">متوسط الواصل</th>
                    <th :class="head">آخر فاتورة</th>
                </tr>
            </thead>
            <tbody :class="print ? '' : 'divide-y divide-border'">
                <template v-for="row in data.rows as any[]" :key="row.id">
                    <tr :class="print ? 'font-semibold' : 'bg-muted/40'">
                        <td :class="cell" class="font-semibold">
                            {{ row.name }}
                            <span class="text-xs text-muted-foreground">
                                {{ row.sku }}
                            </span>
                        </td>
                        <td
                            :class="cell"
                            colspan="2"
                            class="text-xs text-muted-foreground"
                        >
                            الأرخص: {{ row.cheapestName }}
                        </td>
                        <td :class="cell" class="font-semibold tabular-nums">
                            {{ formatMoney(row.cheapestLanded, 'EGP', 2) }}
                        </td>
                        <td
                            :class="cell"
                            colspan="2"
                            class="text-xs text-muted-foreground"
                        >
                            <!-- فرق الأرخص عن الأغلى: هل المقارنة تستاهل مكالمة -->
                            <span v-if="row.spread > 0">
                                فرق {{ formatMoney(row.spread, 'EGP', 2) }}
                                للوحدة
                            </span>
                        </td>
                    </tr>

                    <template
                        v-for="supplier in row.suppliers"
                        :key="`${row.id}-${supplier.id}`"
                    >
                        <tr
                            :class="
                                print
                                    ? ''
                                    : 'cursor-pointer transition-colors hover:bg-accent/60'
                            "
                            :data-test="`supplier-price-${row.sku}-${supplier.id}`"
                            @click="toggle(`${row.id}-${supplier.id}`)"
                        >
                            <td :class="cell" class="ps-9">
                                <span class="flex items-center gap-1.5">
                                    <component
                                        :is="
                                            expanded.has(
                                                `${row.id}-${supplier.id}`,
                                            )
                                                ? ChevronDown
                                                : ChevronLeft
                                        "
                                        v-if="!print"
                                        class="size-3.5 text-muted-foreground"
                                    />
                                    {{ supplier.name }}
                                    <span
                                        v-if="supplier.cheapest"
                                        class="rounded bg-status-good/10 px-1.5 py-0.5 text-xs text-status-good"
                                    >
                                        الأرخص
                                    </span>
                                </span>
                            </td>
                            <td :class="cell" class="font-medium tabular-nums">
                                {{
                                    formatMoney(
                                        supplier.lastPrice,
                                        supplier.currency,
                                        2,
                                    )
                                }}
                            </td>
                            <td :class="cell" class="tabular-nums">
                                {{ formatNumber(supplier.rate, 2) }}
                            </td>
                            <td
                                :class="cell"
                                class="font-semibold tabular-nums"
                            >
                                {{ formatMoney(supplier.landed, 'EGP', 2) }}
                                <!--
                                    الرقم ده محسوب بالسعر × سعر الصرف من
                                    غير مصاريف وصول متسجّلة، يعني **أقل
                                    من الحقيقة** — ولو عدّى من غير علامة
                                    المقارنة بتورّي مورد أرخص وهو مش أرخص.
                                -->
                                <span
                                    v-if="supplier.estimated"
                                    class="text-xs text-status-warning"
                                    title="مفيش مصاريف وصول متسجّلة للشراء ده — الرقم ناقص"
                                >
                                    * تقديري
                                </span>
                            </td>
                            <td :class="cell" class="tabular-nums">
                                {{
                                    formatMoney(
                                        supplier.averageLanded,
                                        'EGP',
                                        2,
                                    )
                                }}
                                <span class="text-xs text-muted-foreground">
                                    ({{ supplier.orders }})
                                </span>
                            </td>
                            <td :class="cell" class="whitespace-nowrap">
                                <span class="tabular-nums">
                                    {{ formatDateShort(supplier.date) }}
                                </span>
                                <Link
                                    v-if="!print"
                                    :href="supplier.link"
                                    class="ms-2 text-muted-foreground tabular-nums hover:underline"
                                >
                                    {{ supplier.number }}
                                </Link>
                                <span v-else class="ms-2 tabular-nums">
                                    {{ supplier.number }}
                                </span>
                            </td>
                        </tr>

                        <!-- تاريخ شراء المورد — الأحدث الأول -->
                        <tr
                            v-if="
                                !print &&
                                expanded.has(`${row.id}-${supplier.id}`)
                            "
                            :data-test="`supplier-history-${row.sku}-${supplier.id}`"
                        >
                            <td colspan="6" class="bg-muted/30 px-5 py-3">
                                <ul class="space-y-1.5 text-xs">
                                    <li
                                        v-for="purchase in supplier.purchases"
                                        :key="purchase.invoiceId"
                                        class="flex items-center justify-between gap-4"
                                    >
                                        <Link
                                            :href="purchase.link"
                                            class="font-medium tabular-nums hover:underline"
                                        >
                                            {{ purchase.number }}
                                        </Link>
                                        <span
                                            class="flex items-center gap-4 text-muted-foreground"
                                        >
                                            <span class="tabular-nums">
                                                {{
                                                    formatDateShort(
                                                        purchase.date,
                                                    )
                                                }}
                                            </span>
                                            <span class="tabular-nums">
                                                {{
                                                    formatQuantity(
                                                        purchase.quantity,
                                                        row.unit,
                                                    )
                                                }}
                                            </span>
                                            <span class="tabular-nums">
                                                {{
                                                    formatMoney(
                                                        purchase.price,
                                                        purchase.currency,
                                                        2,
                                                    )
                                                }}
                                                ×
                                                {{
                                                    formatNumber(
                                                        purchase.rate,
                                                        2,
                                                    )
                                                }}
                                            </span>
                                            <span
                                                class="font-semibold text-foreground tabular-nums"
                                            >
                                                {{
                                                    formatMoney(
                                                        purchase.landed,
                                                        'EGP',
                                                        2,
                                                    )
                                                }}
                                            </span>
                                        </span>
                                    </li>
                                </ul>
                            </td>
                        </tr>
                    </template>
                </template>
            </tbody>
        </template>

        <!-- تقييم المخزون -->
        <template v-else>
            <thead
                :class="
                    print
                        ? ''
                        : 'border-b border-border text-xs text-muted-foreground'
                "
            >
                <tr>
                    <th :class="head">الصنف</th>
                    <th :class="head">التصنيف</th>
                    <th :class="head">الرصيد</th>
                    <th :class="head">التكلفة</th>
                    <th :class="head">القيمة بالتكلفة</th>
                    <th :class="head">القيمة بسعر البيع</th>
                </tr>
            </thead>
            <tbody :class="print ? '' : 'divide-y divide-border'">
                <tr v-for="row in data.rows as any[]" :key="row.id">
                    <td :class="cell" class="font-medium">{{ row.name }}</td>
                    <td :class="cell" class="text-muted-foreground">
                        {{ row.category ?? '—' }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatQuantity(row.total, row.unit) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney(row.cost) }}
                    </td>
                    <td :class="cell" class="font-semibold tabular-nums">
                        {{ formatMoney(row.value) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney(row.retailValue) }}
                    </td>
                </tr>
            </tbody>
            <tfoot :class="print ? '' : 'border-t-2 border-border bg-muted/40'">
                <tr class="font-bold">
                    <td :class="cell" colspan="4">
                        الإجمالي ({{ formatNumber((data.totals as any).items) }}
                        صنف)
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).cost) }}
                    </td>
                    <td :class="cell" class="tabular-nums">
                        {{ formatMoney((data.totals as any).retail) }}
                    </td>
                </tr>
            </tfoot>
        </template>
    </table>
</template>
