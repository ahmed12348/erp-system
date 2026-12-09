<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { PackagePlus, Plus, ShoppingCart, Trash2 } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import PriceHintRow from '@/components/PriceHintRow.vue';
import ScanInvoiceDialog from '@/components/ScanInvoiceDialog.vue';
import SectionCard from '@/components/SectionCard.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useAbilities } from '@/composables/useAbilities';
import { usePriceHints } from '@/composables/usePriceHints';
import { formatMoney, formatNumber } from '@/lib/format';
import type { BreadcrumbItem } from '@/types';

type Supplier = {
    id: number;
    name: string;
    country: string | null;
    currency: string;
};

type ProductOption = {
    id: number;
    sku: string;
    name: string;
    unit: string;
    lastCost: number;
};

/**
 * الفورم في وضع **تعديل فاتورة شراء مؤكّدة**.
 *
 * نفس الشاشة متملّية، وزيادة خانة سبب التعديل. مصاريف الوصول بتتوزّع
 * من الأول على البنود الجديدة وقت الحفظ — شحن اتوزّع على تلات بنود
 * مش هو نفسه لما يتوزّع على اتنين.
 */
type Editing = {
    id: number;
    number: string;
    supplierId: number;
    warehouseId: number;
    date: string;
    dueDate: string | null;
    currency: string;
    exchangeRate: number;
    discount: number;
    shippingCost: number;
    customsCost: number;
    clearanceCost: number;
    notes: string | null;
    items: { product_id: number; quantity: number; unit_price: number }[];
};

const props = defineProps<{
    suppliers: Supplier[];
    warehouses: { id: number; name: string }[];
    products: ProductOption[];
    categories: { id: number; name: string }[];
    units: string[];
    /** كود مقترح للصنف السريع — P-0001، P-0002 … */
    suggestedSku: string;
    rates: Record<string, number>;
    today: string;
    editing?: Editing;
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const { quickAddProduct } = useAbilities();

const page = usePage();

/**
 * زرار المسح بيختفي لو قراءة الصور مقفولة.
 *
 * ليه مفتاح لوحده: «اسأل السيستم» بيفضل شغّال والمسح بيتقفل —
 * الاتنين مش نفس القرار.
 */
const scanEnabled = computed(() => page.props.aiScanEnabled === true);

/*
 * على نظام فاضي الفورم ده مالوش معنى — مفيش مخازن ولا موردين نختار منهم.
 * بنوضّح الناقص بدل ما نعرض قوايم فاضية.
 *
 * الأصناف استثناء: لو المستخدم معاه صلاحية الإضافة السريعة، نسيبه يدخل
 * الفورم ويضيف الصنف من جواه — ده بالظبط سيناريو أول فاتورة شراء على
 * نظام فاضي، البضاعة لسه داخلة لأول مرة فالأصناف بتتعرّف وهو بيكتبها.
 */
const missing = computed(() => {
    const items: string[] = [];

    if (!props.warehouses.length) {
        items.push('مخزن');
    }

    if (!props.suppliers.length) {
        items.push('مورد');
    }

    if (!props.products.length && !quickAddProduct.value) {
        items.push('صنف');
    }

    return items;
});

type Line = {
    product_id: number | '';
    quantity: number | string;
    unit_price: number | string;
};

const form = useForm({
    supplier_id: props.editing?.supplierId ?? ('' as number | ''),
    warehouse_id:
        props.editing?.warehouseId ??
        props.warehouses[0]?.id ??
        ('' as number | ''),
    date: props.editing?.date ?? props.today,
    due_date: props.editing?.dueDate ?? '',
    currency: props.editing?.currency ?? 'EGP',
    exchange_rate: props.editing?.exchangeRate ?? 1,
    shipping_cost: (props.editing?.shippingCost ?? 0) as number | string,
    customs_cost: (props.editing?.customsCost ?? 0) as number | string,
    clearance_cost: (props.editing?.clearanceCost ?? 0) as number | string,
    discount: (props.editing?.discount ?? 0) as number | string,
    notes: props.editing?.notes ?? '',
    /** سبب التعديل — إجباري في وضع التعديل بس */
    reason: '',
    items: (props.editing?.items.map((item) => ({
        product_id: item.product_id,
        quantity: item.quantity,
        unit_price: item.unit_price,
    })) ?? [{ product_id: '', quantity: 1, unit_price: '' }]) as Line[],
});

/*
 * اختيار المورد ما بيغيّرش العملة.
 *
 * كان بيغيّرها لعملة المورد، فالفورم كان بيقلب لدولار من ورا المستخدم
 * وفواتير محلية كتير اتحفظت بعملة غلط. دلوقتي الفورم بيبدأ بالجنيه
 * وسعر صرف ١ دايمًا، والتبديل لدولار أو يورو بإيد المستخدم — ولما
 * يبدّل بإيده بس، بنقترح سعر الصرف المعروف للعملة دي.
 */
watch(
    () => form.currency,
    (currency) => {
        form.exchange_rate =
            currency === 'EGP'
                ? 1
                : (props.rates[currency] ?? form.exchange_rate);
    },
);

const productsById = computed(
    () => new Map(props.products.map((p) => [p.id, p])),
);

/**
 * «آخر شراء» — بيتجاب وقت اختيار الصنف، سطرين تحت الخانة.
 *
 * السعر بيرجع **بعملة الفاتورة الأصلية** مش بالجنيه: خانة السعر هنا
 * بعملة المورد، والرقم اللي بيتحط فيها لازم يكون بنفس العملة.
 */
const priceHints = usePriceHints('purchase');

function loadHints(line: Line) {
    priceHints.load(line.product_id, form.supplier_id);
}

// الصنف أو المورد اتغيّر — التلميح بيعتمد على الاتنين
watch(
    () => form.supplier_id,
    () => form.items.forEach(loadHints),
);

function addLine() {
    form.items.push({ product_id: '', quantity: 1, unit_price: '' });
}

function removeLine(index: number) {
    form.items.splice(index, 1);

    if (form.items.length === 0) {
        addLine();
    }
}

function lineTotal(line: Line): number {
    return Number(line.quantity || 0) * Number(line.unit_price || 0);
}

const subtotal = computed(() =>
    form.items.reduce((sum, line) => sum + lineTotal(line), 0),
);
const total = computed(() =>
    Math.max(subtotal.value - Number(form.discount || 0), 0),
);
const rate = computed(() => Number(form.exchange_rate || 0));
const totalEgp = computed(() => total.value * rate.value);

const landedTotal = computed(
    () =>
        Number(form.shipping_cost || 0) +
        Number(form.customs_cost || 0) +
        Number(form.clearance_cost || 0),
);

/** التكلفة الواصلة = (سعر الوحدة × الصرف) + نصيب البند من المصاريف ÷ الكمية */
function landedUnitCost(line: Line): number {
    const quantity = Number(line.quantity || 0);

    if (quantity <= 0) {
        return 0;
    }

    const share =
        subtotal.value > 0
            ? landedTotal.value * (lineTotal(line) / subtotal.value)
            : 0;

    return Number(line.unit_price || 0) * rate.value + share / quantity;
}

function submit() {
    const payload = form.transform((data) => ({
        ...data,
        due_date: data.due_date === '' ? null : data.due_date,
        items: data.items.filter((line) => line.product_id !== ''),
    }));

    /*
     * التعديل بيروح على نفس الفاتورة بـ PUT — السيرفر بيعكس الكميات
     * القديمة ويطبّق الجديدة ويعيد حساب التكلفة في معاملة واحدة.
     */
    if (props.editing) {
        payload.put(`/purchases/${props.editing.id}`, { preserveScroll: true });

        return;
    }

    payload.post('/purchases', { preserveScroll: true });
}

/*
 * إضافة صنف من غير ما تسيب الفاتورة.
 *
 * بنبعت الصنف لوحده على /products/quick، والرد بيرجّع نفس الصفحة بـ props
 * متحدّثة — فبنلاقي الصنف الجديد بالكود بتاعه ونحطه في السطر اللي المستخدم
 * كان واقف عليه. اللي اتكتب في الفاتورة لحد دلوقتي مابيضيعش.
 */
const quickOpen = ref(false);
const quickLineIndex = ref<number | null>(null);

const quickForm = useForm({
    name: '',
    sku: '',
    unit: props.units[0] ?? 'قطعة',
    category_id: '' as number | '',
    purchase_price: '' as number | string,
    sale_price: '' as number | string,
});

function openQuickAdd(index: number | null = null) {
    quickLineIndex.value = index;
    quickForm.defaults({
        name: '',
        sku: props.suggestedSku,
        unit: props.units[0] ?? 'قطعة',
        category_id: '',
        purchase_price: '',
        sale_price: '',
    });
    quickForm.reset();
    quickForm.clearErrors();
    quickOpen.value = true;
}

function submitQuickAdd() {
    const sku = quickForm.sku;
    const index = quickLineIndex.value;

    quickForm.post('/products/quick', {
        preserveScroll: true,
        // بنحافظ على حالة الفورم المحلية (بنود الفاتورة) ونجدّد الـ props بس
        preserveState: true,
        onSuccess: async () => {
            quickOpen.value = false;

            await nextTick();

            const created = props.products.find((p) => p.sku === sku);

            if (created && index !== null && form.items[index]) {
                form.items[index].product_id = created.id;

                if (form.items[index].unit_price === '') {
                    form.items[index].unit_price = created.lastCost || '';
                }
            }

            quickLineIndex.value = null;
        },
    });
}

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm';
</script>

<template>
    <Head :title="editing ? `تعديل ${editing.number}` : 'فاتورة شراء جديدة'" />

    <div v-if="missing.length" class="flex flex-1 flex-col gap-5 p-4 md:p-6">
        <PageHeader
            title="فاتورة شراء جديدة"
            description="فاتورة استيراد بعملة المورد — مصاريف الشحن والجمارك بتتوزّع على الأصناف بالتناسب"
        />

        <SectionCard flush>
            <EmptyState
                large
                :icon="ShoppingCart"
                title="لسه بدري على فاتورة الشراء"
                :description="`لازم تسجّل ${missing.join(' و')} الأول عشان تقدر تعمل فاتورة شراء.`"
                :action="
                    missing.includes('مخزن')
                        ? { label: 'أضف أول مخزن', href: '/warehouses' }
                        : null
                "
                :secondary="{ label: 'رجوع للمشتريات', href: '/purchases' }"
            />
        </SectionCard>
    </div>

    <form
        v-else
        class="flex flex-1 flex-col gap-5 p-4 md:p-6"
        @submit.prevent="submit"
    >
        <PageHeader
            :title="
                editing ? `تعديل فاتورة ${editing.number}` : 'فاتورة شراء جديدة'
            "
            :description="
                editing
                    ? 'الحفظ بيرجّع كميات الفاتورة القديمة ويطبّق الجديدة ويعيد توزيع المصاريف — والرقم بيفضل زي ما هو'
                    : 'فاتورة استيراد بعملة المورد — مصاريف الشحن والجمارك بتتوزّع على الأصناف بالتناسب'
            "
        >
            <template v-if="scanEnabled && !editing" #actions>
                <ScanInvoiceDialog type="purchase" />
            </template>
        </PageHeader>

        <div class="grid gap-5 lg:grid-cols-3">
            <SectionCard title="بيانات الفاتورة">
                <div class="space-y-4">
                    <div class="space-y-2">
                        <Label for="supplier_id">المورد</Label>
                        <select
                            id="supplier_id"
                            v-model="form.supplier_id"
                            :class="SELECT_CLASS"
                            required
                            data-test="purchase-supplier"
                        >
                            <option value="" disabled>اختر المورد</option>
                            <option
                                v-for="s in suppliers"
                                :key="s.id"
                                :value="s.id"
                            >
                                {{ s.name
                                }}{{ s.country ? ` — ${s.country}` : '' }}
                            </option>
                        </select>
                        <InputError :message="form.errors.supplier_id" />
                    </div>

                    <div class="space-y-2">
                        <Label for="warehouse_id">المخزن</Label>
                        <select
                            id="warehouse_id"
                            v-model="form.warehouse_id"
                            :class="SELECT_CLASS"
                            required
                        >
                            <option
                                v-for="w in warehouses"
                                :key="w.id"
                                :value="w.id"
                            >
                                {{ w.name }}
                            </option>
                        </select>
                        <InputError :message="form.errors.warehouse_id" />
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div class="space-y-2">
                            <Label for="currency">العملة</Label>
                            <select
                                id="currency"
                                v-model="form.currency"
                                :class="SELECT_CLASS"
                                data-test="purchase-currency"
                            >
                                <option value="EGP">جنيه مصري</option>
                                <option value="USD">دولار أمريكي</option>
                                <option value="EUR">يورو</option>
                                <option value="TRY">ليرة تركية</option>
                            </select>
                            <InputError :message="form.errors.currency" />
                        </div>
                        <div class="space-y-2">
                            <Label for="exchange_rate">سعر الصرف</Label>
                            <Input
                                id="exchange_rate"
                                v-model="form.exchange_rate"
                                type="number"
                                step="0.0001"
                                min="0.0001"
                                dir="ltr"
                                class="text-start"
                                data-test="purchase-rate"
                            />
                            <InputError :message="form.errors.exchange_rate" />
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div class="space-y-2">
                            <Label for="date">تاريخ الفاتورة</Label>
                            <Input
                                id="date"
                                v-model="form.date"
                                type="date"
                                required
                            />
                            <InputError :message="form.errors.date" />
                        </div>
                        <div class="space-y-2">
                            <Label for="due_date">الاستحقاق</Label>
                            <Input
                                id="due_date"
                                v-model="form.due_date"
                                type="date"
                            />
                            <InputError :message="form.errors.due_date" />
                        </div>
                    </div>
                </div>
            </SectionCard>

            <SectionCard title="الأصناف" flush class="lg:col-span-2">
                <template #actions>
                    <Button
                        v-if="quickAddProduct"
                        type="button"
                        variant="outline"
                        size="sm"
                        data-test="purchase-quick-product"
                        @click="openQuickAdd()"
                    >
                        <PackagePlus class="size-4" />
                        صنف جديد
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="addLine"
                    >
                        <Plus class="size-4" />
                        إضافة سطر
                    </Button>
                </template>

                <p
                    v-if="!products.length"
                    class="border-b border-border bg-muted/40 px-5 py-3 text-sm text-muted-foreground"
                >
                    لسه مافيش أصناف مسجّلة — اضغط «صنف جديد» وضيفه من هنا من غير
                    ما تسيب الفاتورة.
                </p>

                <div class="scrollbar-thin overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead
                            class="border-b border-border text-xs text-muted-foreground"
                        >
                            <tr>
                                <th class="px-3 py-2.5 text-start font-medium">
                                    الصنف
                                </th>
                                <th
                                    class="w-24 px-3 py-2.5 text-start font-medium"
                                >
                                    الكمية
                                </th>
                                <th
                                    class="w-32 px-3 py-2.5 text-start font-medium"
                                >
                                    السعر ({{ form.currency }})
                                </th>
                                <th
                                    class="w-32 px-3 py-2.5 text-start font-medium"
                                >
                                    الإجمالي
                                </th>
                                <th
                                    class="w-36 px-3 py-2.5 text-start font-medium"
                                >
                                    التكلفة الواصلة
                                </th>
                                <th class="w-10 px-3 py-2.5"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            <tr
                                v-for="(line, index) in form.items"
                                :key="index"
                            >
                                <td class="px-3 py-2">
                                    <div class="flex items-center gap-1">
                                        <select
                                            v-model="line.product_id"
                                            :class="SELECT_CLASS"
                                            :data-test="`pline-product-${index}`"
                                            @change="loadHints(line)"
                                        >
                                            <option value="" disabled>
                                                اختر الصنف
                                            </option>
                                            <option
                                                v-for="p in products"
                                                :key="p.id"
                                                :value="p.id"
                                            >
                                                {{ p.name }} ({{ p.sku }})
                                            </option>
                                        </select>
                                        <button
                                            v-if="quickAddProduct"
                                            type="button"
                                            class="flex size-9 shrink-0 items-center justify-center rounded-md border border-input text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
                                            aria-label="إضافة صنف جديد للسطر ده"
                                            :data-test="`pline-add-product-${index}`"
                                            @click="openQuickAdd(index)"
                                        >
                                            <PackagePlus class="size-4" />
                                        </button>
                                    </div>
                                    <p
                                        v-if="
                                            productsById.get(
                                                Number(line.product_id),
                                            )
                                        "
                                        class="mt-1 text-xs text-muted-foreground"
                                    >
                                        آخر تكلفة:
                                        {{
                                            formatMoney(
                                                productsById.get(
                                                    Number(line.product_id),
                                                )!.lastCost,
                                            )
                                        }}
                                    </p>
                                </td>
                                <td class="px-3 py-2">
                                    <Input
                                        v-model="line.quantity"
                                        type="number"
                                        step="0.001"
                                        min="0.001"
                                        dir="ltr"
                                        class="text-start"
                                        :data-test="`pline-qty-${index}`"
                                    />
                                </td>
                                <td class="px-3 py-2">
                                    <Input
                                        v-model="line.unit_price"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        dir="ltr"
                                        class="text-start"
                                        :data-test="`pline-price-${index}`"
                                    />

                                    <!-- آخر شراء — الضغط بيملا الخانة -->
                                    <PriceHintRow
                                        :hints="
                                            priceHints.hintsFor(
                                                line.product_id,
                                                form.supplier_id,
                                            )
                                        "
                                        kind="purchase"
                                        :has-party="form.supplier_id !== ''"
                                        @pick="line.unit_price = $event"
                                    />
                                </td>
                                <td
                                    class="px-3 py-2 font-semibold tabular-nums"
                                >
                                    {{
                                        formatMoney(
                                            lineTotal(line),
                                            form.currency,
                                            2,
                                        )
                                    }}
                                </td>
                                <td
                                    class="px-3 py-2 tabular-nums"
                                    :data-test="`pline-landed-${index}`"
                                >
                                    {{ formatMoney(landedUnitCost(line)) }}
                                </td>
                                <td class="px-3 py-2">
                                    <button
                                        type="button"
                                        class="text-muted-foreground transition-colors hover:text-status-critical"
                                        :aria-label="`حذف السطر ${index + 1}`"
                                        @click="removeLine(index)"
                                    >
                                        <Trash2 class="size-4" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <InputError class="px-5 pb-3" :message="form.errors.items" />
            </SectionCard>
        </div>

        <div class="grid gap-5 lg:grid-cols-2">
            <SectionCard
                title="مصاريف الاستيراد"
                description="بالجنيه المصري — بتتوزّع على الأصناف بالتناسب مع قيمة كل بند"
            >
                <div class="grid gap-3 sm:grid-cols-3">
                    <div class="space-y-2">
                        <Label for="shipping_cost">الشحن</Label>
                        <Input
                            id="shipping_cost"
                            v-model="form.shipping_cost"
                            type="number"
                            step="0.01"
                            min="0"
                            dir="ltr"
                            class="text-start"
                            data-test="purchase-shipping"
                        />
                        <InputError :message="form.errors.shipping_cost" />
                    </div>
                    <div class="space-y-2">
                        <Label for="customs_cost">الجمارك</Label>
                        <Input
                            id="customs_cost"
                            v-model="form.customs_cost"
                            type="number"
                            step="0.01"
                            min="0"
                            dir="ltr"
                            class="text-start"
                            data-test="purchase-customs"
                        />
                        <InputError :message="form.errors.customs_cost" />
                    </div>
                    <div class="space-y-2">
                        <Label for="clearance_cost">التخليص</Label>
                        <Input
                            id="clearance_cost"
                            v-model="form.clearance_cost"
                            type="number"
                            step="0.01"
                            min="0"
                            dir="ltr"
                            class="text-start"
                            data-test="purchase-clearance"
                        />
                        <InputError :message="form.errors.clearance_cost" />
                    </div>
                </div>
                <p class="mt-3 text-sm text-muted-foreground">
                    إجمالي المصاريف
                    <span class="font-semibold text-foreground">
                        {{ formatMoney(landedTotal) }}
                    </span>
                </p>
            </SectionCard>

            <SectionCard title="الإجمالي">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="space-y-2">
                        <Label for="discount">خصم ({{ form.currency }})</Label>
                        <Input
                            id="discount"
                            v-model="form.discount"
                            type="number"
                            step="0.01"
                            min="0"
                            dir="ltr"
                            class="text-start"
                        />
                        <InputError :message="form.errors.discount" />
                        <Label for="notes" class="mt-3 block">ملاحظات</Label>
                        <Input id="notes" v-model="form.notes" />
                    </div>

                    <dl class="space-y-2 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">إجمالي البنود</dt>
                            <dd class="font-medium tabular-nums">
                                {{ formatMoney(subtotal, form.currency, 2) }}
                            </dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">سعر الصرف</dt>
                            <dd class="font-medium tabular-nums">
                                {{ formatNumber(rate, 4) }}
                            </dd>
                        </div>
                        <div
                            class="flex justify-between border-t border-border pt-2 font-bold"
                        >
                            <dt>الإجمالي ({{ form.currency }})</dt>
                            <dd class="tabular-nums" data-test="purchase-total">
                                {{ formatMoney(total, form.currency, 2) }}
                            </dd>
                        </div>
                        <div class="flex justify-between text-base font-bold">
                            <dt>بالجنيه المصري</dt>
                            <dd
                                class="tabular-nums"
                                data-test="purchase-total-egp"
                            >
                                {{ formatMoney(totalEgp) }}
                            </dd>
                        </div>
                        <div class="flex justify-between text-muted-foreground">
                            <dt>+ مصاريف الاستيراد</dt>
                            <dd class="tabular-nums">
                                {{ formatMoney(landedTotal) }}
                            </dd>
                        </div>
                        <div
                            class="flex justify-between border-t border-border pt-2 font-semibold"
                        >
                            <dt>التكلفة الكلية الواصلة</dt>
                            <dd class="tabular-nums">
                                {{ formatMoney(totalEgp + landedTotal) }}
                            </dd>
                        </div>
                    </dl>
                </div>
            </SectionCard>
        </div>

        <!-- سبب التعديل — إجباري، وبيتسجّل في السجل وبينبّه المدير -->
        <SectionCard v-if="editing" title="سبب التعديل">
            <div class="space-y-2">
                <Label for="reason">ليه بتعدّل الفاتورة دي؟</Label>
                <Input
                    id="reason"
                    v-model="form.reason"
                    placeholder="مثلاً: سعر الصرف اتكتب غلط"
                    data-test="amend-reason"
                />
                <InputError :message="form.errors.reason" />
                <p class="text-xs text-muted-foreground">
                    بيتسجّل على الفاتورة وفي سجل النشاط، وبيوصل تنبيه للمدير.
                </p>
            </div>
        </SectionCard>

        <div class="flex justify-end gap-2">
            <Button v-if="editing" variant="outline" type="button" as-child>
                <a :href="`/purchases/${editing.id}`">رجوع من غير حفظ</a>
            </Button>
            <Button
                type="submit"
                :disabled="form.processing"
                data-test="save-purchase"
            >
                <Spinner v-if="form.processing" />
                {{ editing ? 'احفظ التعديل' : 'حفظ الفاتورة' }}
            </Button>
        </div>

        <Dialog v-model:open="quickOpen">
            <DialogContent class="max-w-lg">
                <DialogHeader>
                    <DialogTitle>صنف جديد</DialogTitle>
                    <DialogDescription>
                        البيانات الأساسية بس — تقدر تكمّل باقي بيانات الصنف
                        بعدين من صفحة الأصناف. الفاتورة اللي بتكتبها مش هتضيع.
                    </DialogDescription>
                </DialogHeader>

                <div class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2 sm:col-span-2">
                            <Label for="quick-name">اسم الصنف</Label>
                            <Input
                                id="quick-name"
                                v-model="quickForm.name"
                                placeholder="زيت عباد شمس 1 لتر"
                                autocomplete="off"
                                data-test="quick-product-name"
                            />
                            <InputError :message="quickForm.errors.name" />
                        </div>

                        <div class="space-y-2">
                            <Label for="quick-sku">كود الصنف</Label>
                            <Input
                                id="quick-sku"
                                v-model="quickForm.sku"
                                dir="ltr"
                                class="text-start"
                                autocomplete="off"
                                data-test="quick-product-sku"
                            />
                            <InputError :message="quickForm.errors.sku" />
                        </div>

                        <div class="space-y-2">
                            <Label for="quick-unit">الوحدة</Label>
                            <select
                                id="quick-unit"
                                v-model="quickForm.unit"
                                :class="SELECT_CLASS"
                                data-test="quick-product-unit"
                            >
                                <option v-for="u in units" :key="u" :value="u">
                                    {{ u }}
                                </option>
                            </select>
                            <InputError :message="quickForm.errors.unit" />
                        </div>

                        <div class="space-y-2">
                            <Label for="quick-category">
                                التصنيف
                                <span class="text-muted-foreground"
                                    >(اختياري)</span
                                >
                            </Label>
                            <select
                                id="quick-category"
                                v-model="quickForm.category_id"
                                :class="SELECT_CLASS"
                                data-test="quick-product-category"
                            >
                                <option value="">بدون تصنيف</option>
                                <option
                                    v-for="c in categories"
                                    :key="c.id"
                                    :value="c.id"
                                >
                                    {{ c.name }}
                                </option>
                            </select>
                            <InputError
                                :message="quickForm.errors.category_id"
                            />
                        </div>

                        <div class="space-y-2">
                            <Label for="quick-sale-price">سعر البيع</Label>
                            <Input
                                id="quick-sale-price"
                                v-model="quickForm.sale_price"
                                type="number"
                                step="0.01"
                                min="0"
                                dir="ltr"
                                class="text-start"
                                data-test="quick-product-sale-price"
                            />
                            <InputError
                                :message="quickForm.errors.sale_price"
                            />
                        </div>
                    </div>

                    <DialogFooter>
                        <!-- مش <form> عشان ما يتداخلش مع فورم الفاتورة اللي حواليه -->
                        <Button
                            type="button"
                            :disabled="quickForm.processing"
                            data-test="quick-product-submit"
                            @click="submitQuickAdd"
                        >
                            <Spinner v-if="quickForm.processing" />
                            إضافة الصنف
                        </Button>
                    </DialogFooter>
                </div>
            </DialogContent>
        </Dialog>
    </form>
</template>
