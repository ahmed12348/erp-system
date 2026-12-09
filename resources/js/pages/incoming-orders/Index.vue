<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Inbox, Plus, Search } from '@lucide/vue';
import { watchDebounced } from '@vueuse/core';
import { reactive } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import Pagination from '@/components/Pagination.vue';
import type { PaginatorMeta } from '@/components/Pagination.vue';
import SectionCard from '@/components/SectionCard.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatNumber } from '@/lib/format';
import type { BreadcrumbItem } from '@/types';

type Row = {
    id: number;
    customer: string | null;
    note: string | null;
    status: string;
    statusLabel: string;
    priority: string;
    priorityLabel: string;
    isUrgent: boolean;
    uploadedBy: string | null;
    uploadedAt: string | null;
    claimedBy: string | null;
    imageCount: number;
    preparationOrder: { id: number; number: string } | null;
};

const props = defineProps<{
    orders: { data: Row[] } & PaginatorMeta;
    hasAny: boolean;
    filters: Record<string, string | undefined>;
    statuses: { value: string; label: string }[];
    customers: { id: number; name: string }[];
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const filters = reactive({
    search: props.filters.search ?? '',
    status: props.filters.status ?? '',
    customer_id: props.filters.customer_id ?? '',
    priority: props.filters.priority ?? '',
});

function apply() {
    router.get(
        '/incoming-orders',
        Object.fromEntries(
            Object.entries(filters).filter(([, value]) => value !== ''),
        ),
        { preserveState: true, replace: true, preserveScroll: true },
    );
}

watchDebounced(() => filters.search, apply, { debounce: 350 });

/** الجديد هو اللي محتاج حد يمسكه — فهو اللي بيتلوّن */
const STATUS_TONE: Record<string, string> = {
    new: 'bg-status-warning/10 text-status-warning',
    in_progress: 'bg-primary/10 text-primary',
    done: 'bg-status-good/10 text-status-good',
    cancelled: 'bg-muted text-muted-foreground',
};

const SELECT_CLASS =
    'h-9 rounded-md border border-input bg-transparent px-3 text-sm';

/** «٩ ديسمبر ٢:٤٥ م» — الساعة مهمة هنا، الورقة بتوصل والناس مستنية */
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
    <Head title="الطلبات الواردة" />

    <div class="flex flex-1 flex-col gap-5 p-4 md:p-6">
        <PageHeader
            title="الطلبات الواردة"
            :description="`${formatNumber(orders.total)} طلب`"
        >
            <template #actions>
                <Button as-child>
                    <Link href="/incoming-orders/create">
                        <Plus class="size-4" />
                        ارفع طلب وارد
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <SectionCard flush>
            <template #actions>
                <div class="flex flex-wrap items-center gap-2">
                    <div class="relative">
                        <Search
                            class="absolute start-2.5 top-2.5 size-4 text-muted-foreground"
                        />
                        <Input
                            v-model="filters.search"
                            class="h-9 w-56 ps-8"
                            placeholder="اسم التاجر أو الملاحظة"
                            data-test="incoming-search"
                        />
                    </div>
                    <select
                        v-model="filters.status"
                        :class="SELECT_CLASS"
                        data-test="filter-status"
                        @change="apply"
                    >
                        <option value="">كل الحالات</option>
                        <option
                            v-for="s in statuses"
                            :key="s.value"
                            :value="s.value"
                        >
                            {{ s.label }}
                        </option>
                    </select>
                    <select
                        v-model="filters.customer_id"
                        :class="SELECT_CLASS"
                        @change="apply"
                    >
                        <option value="">كل التجار</option>
                        <option
                            v-for="c in customers"
                            :key="c.id"
                            :value="c.id"
                        >
                            {{ c.name }}
                        </option>
                    </select>
                    <select
                        v-model="filters.priority"
                        :class="SELECT_CLASS"
                        data-test="filter-priority"
                        @change="apply"
                    >
                        <option value="">كل الأولويات</option>
                        <option value="urgent">المستعجل بس</option>
                    </select>
                </div>
            </template>

            <EmptyState
                v-if="!hasAny"
                :icon="Inbox"
                title="الصندوق فاضي"
                description="لما يوصلك طلب على واتساب، ارفع صورته هنا بدل ما تفضل تدوّر عليها في المحادثات — وهتوصل تنبيه للي بيحضّروا."
            />

            <EmptyState
                v-else-if="!orders.data.length"
                :icon="Search"
                title="الفلتر مش جايب نتيجة"
                description="غيّر الفلتر أو امسحه عشان تشوف باقي الطلبات."
            />

            <div v-else class="scrollbar-thin overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="border-b border-border text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الطلب
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                التاجر
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                وصل
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                صور
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                الحالة
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                ماسكه
                            </th>
                            <th class="px-5 py-2.5 text-start font-medium">
                                رفعه
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr
                            v-for="row in orders.data"
                            :key="row.id"
                            class="transition-colors hover:bg-accent/60"
                        >
                            <td class="px-5 py-3 font-medium whitespace-nowrap">
                                <Link
                                    :href="`/incoming-orders/${row.id}`"
                                    class="tabular-nums hover:underline"
                                    :data-test="`incoming-${row.id}`"
                                >
                                    #{{ row.id }}
                                </Link>
                                <span
                                    v-if="row.isUrgent"
                                    class="bg-status-danger/10 text-status-danger ms-2 rounded-md px-2 py-0.5 text-xs font-medium"
                                >
                                    مستعجل
                                </span>
                            </td>
                            <td class="px-5 py-3">
                                {{ row.customer ?? 'من غير تاجر' }}
                            </td>
                            <td
                                class="px-5 py-3 whitespace-nowrap text-muted-foreground"
                            >
                                {{ moment(row.uploadedAt) }}
                            </td>
                            <td class="px-5 py-3 tabular-nums">
                                {{ formatNumber(row.imageCount) }}
                            </td>
                            <td class="px-5 py-3">
                                <span
                                    class="rounded-md px-2 py-0.5 text-xs font-medium"
                                    :class="STATUS_TONE[row.status]"
                                >
                                    {{ row.statusLabel }}
                                </span>
                                <Link
                                    v-if="row.preparationOrder"
                                    :href="`/preparation-orders/${row.preparationOrder.id}`"
                                    class="ms-2 text-xs text-muted-foreground hover:underline"
                                >
                                    {{ row.preparationOrder.number }}
                                </Link>
                            </td>
                            <td class="px-5 py-3 text-muted-foreground">
                                {{ row.claimedBy ?? '—' }}
                            </td>
                            <td class="px-5 py-3 text-muted-foreground">
                                {{ row.uploadedBy ?? '—' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pagination v-if="orders.data.length" :meta="orders" />
        </SectionCard>
    </div>
</template>
