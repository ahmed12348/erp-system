<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { FileChartColumn, Printer, Search, Tag, Warehouse } from '@lucide/vue';
import { watchDebounced } from '@vueuse/core';
import { computed, reactive } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import DownloadMenu from '@/components/DownloadMenu.vue';
import PageHeader from '@/components/PageHeader.vue';
import ReportTable from '@/components/reports/ReportTable.vue';
import SectionCard from '@/components/SectionCard.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { BreadcrumbItem } from '@/types';

const props = defineProps<{
    report: string;
    filters: {
        from: string;
        to: string;
        groupBy: string;
        search: string | null;
        customerId: number | null;
        supplierId: number | null;
    };
    data: Record<string, unknown>;
    /** قايمة التقارير جاية من السيرفر — مصدر واحد مع التحميل */
    reports: { value: string; label: string; snapshot: boolean }[];
    /** التجار والموردين — بييجوا لتقارير الأسعار بس */
    parties: {
        customers: { value: number; label: string }[];
        suppliers: { value: number; label: string }[];
    } | null;
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const state = reactive({
    report: props.report,
    from: props.filters.from,
    to: props.filters.to,
    groupBy: props.filters.groupBy,
    search: props.filters.search ?? '',
    customerId: props.filters.customerId?.toString() ?? '',
    supplierId: props.filters.supplierId?.toString() ?? '',
});

/** التقرير الحالي لقطة لحظية؟ وقتها خانات التاريخ مالهاش معنى */
const isSnapshot = computed(
    () =>
        props.reports.find((r) => r.value === state.report)?.snapshot ?? false,
);

/*
 * تقارير الأسعار بتتفلتر بالصنف مش برقم الفاتورة.
 *
 * سطور التقارير دي أصناف، واللي بيدوّر فيها بيكتب «ماسورة» — فاللافتة
 * بتتغيّر معاها، وإلا هو بيكتب رقم فاتورة ومايطلعش حاجة.
 */
const isPriceReport = computed(() => props.parties !== null);

const searchLabel = computed(() =>
    isPriceReport.value ? 'اسم الصنف أو الكود' : 'رقم الفاتورة',
);

/** الفلاتر الفاضية ما بتتحطش في الرابط — يفضل نضيف ومقروء */
function query(): Record<string, string> {
    return Object.fromEntries(
        Object.entries(state).filter(([, value]) => value !== ''),
    ) as Record<string, string>;
}

function apply() {
    router.get('/reports', query(), {
        preserveState: true,
        replace: true,
        preserveScroll: true,
    });
}

watchDebounced(() => state.search, apply, { debounce: 350 });

/*
 * تبديل التقرير بيصفّي فلاتر الأطراف.
 *
 * من غير كده المورد اللي اتفلتر عليه في «آخر الأسعار» بيفضل في
 * الرابط وانت في تقرير تاني — ومع أول رجوع لتقرير الأسعار بتلاقي
 * نفسك مفلتر من غير ما تطلب، وبتحسب إن مفيش بيانات.
 */
function changeReport() {
    state.customerId = '';
    state.supplierId = '';
    apply();
}

function openPrint() {
    window.open(
        `/reports/print?${new URLSearchParams(query()).toString()}`,
        '_blank',
    );
}

/** نفس فلاتر الشاشة بتروح للتحميل، فالملف بيطابق اللي قدامك */
const exportHref = computed(
    () => `/exports/report?${new URLSearchParams(query()).toString()}`,
);

/** كل التقارير بترجع المفتاح rows — لو فاضي نعرض حالة فاضية بدل جدول بعناوين بس */
const rowCount = computed(() => ((props.data.rows as unknown[]) ?? []).length);

const SELECT_CLASS =
    'h-9 rounded-md border border-input bg-transparent px-3 text-sm';
</script>

<template>
    <Head title="التقارير" />

    <div class="flex flex-1 flex-col gap-5 p-4 md:p-6">
        <PageHeader
            title="التقارير"
            description="تقارير المبيعات والأرباح وتقييم المخزون"
        >
            <template #actions>
                <Button
                    variant="outline"
                    data-test="report-print"
                    @click="openPrint"
                >
                    <Printer class="size-4" />
                    طباعة / حفظ PDF
                </Button>
                <DownloadMenu :href="exportHref" />
            </template>
        </PageHeader>

        <SectionCard flush>
            <template #actions>
                <div class="flex flex-wrap items-center gap-2">
                    <select
                        v-model="state.report"
                        :class="SELECT_CLASS"
                        data-test="report-type"
                        @change="changeReport"
                    >
                        <option
                            v-for="r in reports"
                            :key="r.value"
                            :value="r.value"
                        >
                            {{ r.label }}
                        </option>
                    </select>

                    <!--
                        البحث — بيشتغل على كل تقرير، مطابقة جزئية.
                        «0001» بتجيب S-2026-00001، و«ماسورة» بتجيب
                        «ماسورة بلاستيك» في تقارير الأسعار.
                    -->
                    <div class="relative">
                        <Search
                            class="absolute start-2.5 top-2.5 size-4 text-muted-foreground"
                        />
                        <Input
                            v-model="state.search"
                            class="h-9 w-44 ps-8"
                            :placeholder="searchLabel"
                            :aria-label="`بحث بـ${searchLabel}`"
                            data-test="report-search"
                        />
                    </div>

                    <!-- فلاتر الأطراف — تقارير الأسعار بس -->
                    <template v-if="parties">
                        <select
                            v-if="report === 'last_prices'"
                            v-model="state.customerId"
                            :class="SELECT_CLASS"
                            aria-label="التاجر"
                            data-test="report-customer"
                            @change="apply"
                        >
                            <option value="">كل التجار</option>
                            <option
                                v-for="customer in parties.customers"
                                :key="customer.value"
                                :value="customer.value.toString()"
                            >
                                {{ customer.label }}
                            </option>
                        </select>

                        <select
                            v-model="state.supplierId"
                            :class="SELECT_CLASS"
                            aria-label="المورد"
                            data-test="report-supplier"
                            @change="apply"
                        >
                            <option value="">كل الموردين</option>
                            <option
                                v-for="supplier in parties.suppliers"
                                :key="supplier.value"
                                :value="supplier.value.toString()"
                            >
                                {{ supplier.label }}
                            </option>
                        </select>
                    </template>

                    <template v-if="!isSnapshot">
                        <Input
                            v-model="state.from"
                            type="date"
                            class="h-9 w-38"
                            aria-label="من تاريخ"
                            @change="apply"
                        />
                        <Input
                            v-model="state.to"
                            type="date"
                            class="h-9 w-38"
                            aria-label="إلى تاريخ"
                            @change="apply"
                        />
                    </template>

                    <select
                        v-if="state.report === 'period'"
                        v-model="state.groupBy"
                        :class="SELECT_CLASS"
                        data-test="report-group"
                        @change="apply"
                    >
                        <option value="day">باليوم</option>
                        <option value="month">بالشهر</option>
                    </select>
                </div>
            </template>

            <div v-if="rowCount > 0" class="scrollbar-thin overflow-x-auto">
                <ReportTable
                    :report="report"
                    :data="data"
                    :group-by="filters.groupBy"
                />
            </div>

            <!--
                البحث أول احتمال نقوله: لو المستخدم كاتب رقم فاتورة
                وماطلعش حاجة، «سجّل أول فاتورة بيع» إجابة غلط على سؤاله.
            -->
            <EmptyState
                v-else-if="state.search"
                large
                :icon="Search"
                title="مفيش نتيجة للرقم ده"
                :description="`مفيش فاتورة رقمها فيه «${state.search}» في التقرير ده. جرّب جزء من الرقم، أو امسح البحث.`"
            />

            <!--
                تقارير الأسعار بتتملى من الفواتير، مش من المخزون —
                «سجّل أول فاتورة شراء» إجابة غلط على «مفيش أسعار».
            -->
            <EmptyState
                v-else-if="isPriceReport"
                large
                :icon="Tag"
                title="مفيش أسعار متسجّلة لسه"
                :description="
                    report === 'supplier_prices'
                        ? 'المقارنة بتتبني على فواتير الشراء المؤكّدة — سجّل أول فاتورة شراء والأسعار هتظهر لوحدها.'
                        : 'آخر الأسعار بتتبني على الفواتير المؤكّدة — سجّل أول فاتورة بيع أو شراء والأسعار هتظهر لوحدها.'
                "
                :action="{
                    label: 'فاتورة شراء جديدة',
                    href: '/purchases/create',
                }"
            />

            <EmptyState
                v-else-if="isSnapshot"
                large
                :icon="Warehouse"
                title="مفيش أصناف في المخزن"
                description="تقييم المخزون بيحسب الكميات بالتكلفة وبسعر البيع — سجّل أول فاتورة شراء الأول."
                :action="{
                    label: 'فاتورة شراء جديدة',
                    href: '/purchases/create',
                }"
            />

            <EmptyState
                v-else-if="report === 'purchase_invoices'"
                large
                :icon="FileChartColumn"
                title="مفيش مشتريات في الفترة دي"
                description="وسّع الفترة أو سجّل أول فاتورة شراء، والتقرير هيتملى لوحده."
                :action="{
                    label: 'فاتورة شراء جديدة',
                    href: '/purchases/create',
                }"
            />

            <EmptyState
                v-else
                large
                :icon="FileChartColumn"
                title="مفيش مبيعات في الفترة دي"
                description="وسّع الفترة أو سجّل أول فاتورة بيع، والتقرير هيتملى لوحده."
                :action="{ label: 'فاتورة بيع جديدة', href: '/sales/create' }"
            />
        </SectionCard>
    </div>
</template>
