<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { History, TrendingUp } from '@lucide/vue';
import { ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import ProductAliases from '@/components/ProductAliases.vue';
import SectionCard from '@/components/SectionCard.vue';
import { formatDateShort, formatMoney, formatQuantity } from '@/lib/format';
import type { BreadcrumbItem } from '@/types';

const props = defineProps<{
    product: {
        id: number;
        sku: string;
        name: string;
        unit: string;
        minStock: number;
        /** المتوسط المرجّح — تقييم اللي على الرف وأساس حساب الربح */
        averageCost: number;
        /** آخر تكلفة واصلة — الشحنة الأخيرة جت بكام */
        lastCost: number;
        balance: number;
        value: number;
    };
    rows: {
        id: number;
        date: string;
        type: string;
        warehouse: string | null;
        quantity: number;
        unitCost: number | null;
        averageCostAfter: number | null;
        notes: string | null;
        balance: number;
        link: string | null;
        reference: string | null;
    }[];
    /** اللحظات اللي المتوسط اتزحزح فيها — مش كل حركة */
    costHistory: {
        id: number;
        date: string;
        quantity: number;
        unitCost: number | null;
        before: number | null;
        after: number;
        reference: string | null;
        link: string | null;
        notes: string | null;
    }[];
    /** الأسماء اللي اتعلّمها النظام من الفواتير الممسوحة */
    aliases: {
        id: number;
        alias: string;
        addedBy: string | null;
        addedAt: string | null;
    }[];
    warehouses: { id: number; name: string }[];
    filters: { warehouse_id: number | null };
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const warehouseId = ref(String(props.filters.warehouse_id ?? ''));

function apply() {
    router.get(
        `/inventory/${props.product.id}`,
        warehouseId.value ? { warehouse_id: warehouseId.value } : {},
        { preserveState: true, replace: true, preserveScroll: true },
    );
}

const TYPE_LABELS: Record<string, string> = {
    in: 'وارد',
    out: 'منصرف',
    adjust: 'تسوية',
    transfer: 'تحويل',
};
</script>

<template>
    <Head :title="product.name" />

    <div class="flex flex-1 flex-col gap-5 p-4 md:p-6">
        <PageHeader
            :title="product.name"
            :description="`كود الصنف ${product.sku}`"
        />

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div
                class="rounded-xl border border-border bg-card p-5 shadow-soft"
            >
                <p class="text-sm text-muted-foreground">الرصيد الحالي</p>
                <p
                    class="mt-2 text-xl font-bold tabular-nums"
                    :class="
                        product.balance < product.minStock
                            ? 'text-status-critical'
                            : ''
                    "
                    data-test="product-balance"
                >
                    {{ formatQuantity(product.balance, product.unit) }}
                </p>
            </div>
            <div
                class="rounded-xl border border-border bg-card p-5 shadow-soft"
            >
                <p class="text-sm text-muted-foreground">حد الطلب</p>
                <p class="mt-2 text-xl font-bold tabular-nums">
                    {{ formatQuantity(product.minStock, product.unit) }}
                </p>
            </div>
            <div
                class="rounded-xl border border-border bg-card p-5 shadow-soft"
            >
                <p class="text-sm text-muted-foreground">متوسط التكلفة</p>
                <p
                    class="mt-2 text-xl font-bold tabular-nums"
                    data-test="product-average-cost"
                >
                    {{ formatMoney(product.averageCost, 'EGP', 2) }}
                </p>
                <!-- الفرق بين الرقمين هو الحكاية كلها، فبيتقال هنا -->
                <p class="mt-1 text-xs text-muted-foreground">
                    آخر شحنة بـ
                    <span data-test="product-last-cost">{{
                        formatMoney(product.lastCost, 'EGP', 2)
                    }}</span>
                </p>
            </div>
            <div
                class="rounded-xl border border-border bg-card p-5 shadow-soft"
            >
                <p class="text-sm text-muted-foreground">قيمة الرصيد</p>
                <p
                    class="mt-2 text-xl font-bold tabular-nums"
                    data-test="product-value"
                >
                    {{ formatMoney(product.value) }}
                </p>
                <p class="mt-1 text-xs text-muted-foreground">بمتوسط التكلفة</p>
            </div>
        </div>

        <!--
            تاريخ التكلفة — الشحنات اللي غيّرت المتوسط بس.
            البيع مابيغيّرهوش، فعرض كل حركة كان هيبقى مية سطر بنفس الرقم.
        -->
        <SectionCard
            v-if="costHistory.length"
            title="تاريخ التكلفة"
            description="الحركات اللي زحزحت متوسط التكلفة — البيع بيخرج بالمتوسط فمابيغيّرهوش"
            flush
            data-test="cost-history"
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
                                المستند
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الكمية
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                تكلفة الحركة
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                المتوسط قبلها
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                المتوسط بعدها
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr
                            v-for="row in costHistory"
                            :key="row.id"
                            class="transition-colors hover:bg-accent/60"
                        >
                            <td
                                class="px-5 py-3 whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{ formatDateShort(row.date) }}
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap tabular-nums"
                            >
                                <Link
                                    v-if="row.link"
                                    :href="row.link"
                                    class="hover:text-primary hover:underline"
                                >
                                    {{ row.reference }}
                                </Link>
                                <span v-else class="text-muted-foreground">
                                    {{ row.reference ?? '—' }}
                                </span>
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap tabular-nums"
                            >
                                <span dir="ltr">
                                    {{ row.quantity >= 0 ? '+' : '−'
                                    }}{{
                                        formatQuantity(Math.abs(row.quantity))
                                    }}
                                </span>
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap tabular-nums"
                            >
                                {{
                                    row.unitCost !== null
                                        ? formatMoney(row.unitCost, 'EGP', 2)
                                        : '—'
                                }}
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{
                                    row.before !== null
                                        ? formatMoney(row.before, 'EGP', 2)
                                        : '—'
                                }}
                            </td>
                            <td
                                class="px-5 py-3 font-semibold whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(row.after, 'EGP', 2) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SectionCard>

        <SectionCard
            v-else
            title="تاريخ التكلفة"
            data-test="cost-history-empty"
        >
            <EmptyState
                :icon="TrendingUp"
                title="لسه مفيش تكلفة متسجّلة"
                description="أول فاتورة شراء أو إذن إضافة هتحسب متوسط التكلفة، وكل تغيير بعدها هيتسجّل هنا."
            />
        </SectionCard>

        <ProductAliases :product-id="product.id" :aliases="aliases" />

        <SectionCard title="حركة الصنف" flush>
            <template #actions>
                <select
                    v-model="warehouseId"
                    class="h-9 rounded-md border border-input bg-transparent px-3 text-sm"
                    data-test="movement-warehouse"
                    @change="apply"
                >
                    <option value="">كل المخازن</option>
                    <option v-for="w in warehouses" :key="w.id" :value="w.id">
                        {{ w.name }}
                    </option>
                </select>
            </template>

            <div v-if="rows.length" class="scrollbar-thin overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="border-b border-border text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-5 py-2.5 text-start font-medium">
                                التاريخ
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                النوع
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                المخزن
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                المرجع
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الكمية
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                التكلفة
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                المتوسط بعدها
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الرصيد بعدها
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr
                            v-for="row in rows"
                            :key="row.id"
                            class="transition-colors hover:bg-accent/60"
                        >
                            <td
                                class="px-5 py-3 whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{ formatDateShort(row.date) }}
                            </td>
                            <td class="px-5 py-3">
                                <span
                                    class="rounded-full px-2 py-0.5 text-xs font-medium"
                                    :class="
                                        row.quantity >= 0
                                            ? 'bg-status-good/10 text-status-good'
                                            : 'bg-status-warning/10 text-status-warning'
                                    "
                                >
                                    {{ TYPE_LABELS[row.type] ?? row.type }}
                                </span>
                            </td>
                            <td class="px-5 py-3 text-muted-foreground">
                                {{ row.warehouse ?? '—' }}
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap tabular-nums"
                            >
                                <Link
                                    v-if="row.link"
                                    :href="row.link"
                                    class="hover:text-primary hover:underline"
                                >
                                    {{ row.reference }}
                                </Link>
                                <span v-else class="text-muted-foreground">
                                    {{ row.reference ?? '—' }}
                                </span>
                            </td>
                            <td
                                class="px-5 py-3 font-semibold whitespace-nowrap tabular-nums"
                                :class="
                                    row.quantity >= 0
                                        ? 'text-status-good'
                                        : 'text-status-warning'
                                "
                            >
                                <span dir="ltr">
                                    {{ row.quantity >= 0 ? '+' : '−'
                                    }}{{
                                        formatQuantity(Math.abs(row.quantity))
                                    }}
                                </span>
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{
                                    row.unitCost
                                        ? formatMoney(row.unitCost, 'EGP', 2)
                                        : '—'
                                }}
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{
                                    row.averageCostAfter !== null
                                        ? formatMoney(
                                              row.averageCostAfter,
                                              'EGP',
                                              2,
                                          )
                                        : '—'
                                }}
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap tabular-nums"
                            >
                                {{ formatQuantity(row.balance) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <EmptyState
                v-else
                :icon="History"
                title="مفيش حركة على الصنف ده"
                description="الصنف لسه مادخلش ولا خرج من أي مخزن."
            />
        </SectionCard>
    </div>
</template>
