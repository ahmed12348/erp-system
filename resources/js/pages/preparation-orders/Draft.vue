<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { CheckCheck, Plus, Save, Trash2, TriangleAlert } from '@lucide/vue';
import { computed, onMounted } from 'vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import ScanImagePanel from '@/components/ScanImagePanel.vue';
import SectionCard from '@/components/SectionCard.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { itemKey, useInvoiceScan } from '@/composables/useInvoiceScan';
import type { ScanReview } from '@/composables/useInvoiceScan';
import { formatQuantity } from '@/lib/format';
import type { BreadcrumbItem } from '@/types';

/**
 * مراجعة طلب تحضير ممسوح من صورة.
 *
 * نفس فورم الطلب العادي بس متملّي من الصورة، وجنبه الصورة الأصلية
 * عشان المستخدم يقارن من غير ما يفتحها في تاب تاني، والمشكوك فيه
 * معلّم أصفر.
 *
 * **ولا كرتونة محجوزة لحد دلوقتي.** الطلب المفتوح بيخصم من المتاح
 * للبيع في النظام كله، فورقة اتمسحت غلط كانت هتقفل بضاعة على تاجر
 * محدش طلبها. الحجز بيبدأ من «تأكيد الطلب»، وساعتها بس بيتفحص المتاح.
 *
 * **ولا سطر هنا فيه سعر** — زي أي شاشة طلب تحضير. الورقة بتروح لعامل
 * المخزن.
 */

type ProductOption = {
    id: number;
    sku: string;
    name: string;
    unit: string;
    /** المتاح لكل مخزن — الرصيد ناقص المحجوز بطلبات تانية */
    stock: Record<string, number>;
};

type DraftForm = {
    customer_id: number | null;
    date: string | null;
    notes: string | null;
    items: {
        product_id: number | null;
        quantity: number | null;
    }[];
};

const props = defineProps<{
    draft: {
        id: number;
        number: string;
        form: DraftForm;
        review: ScanReview | null;
        warehouseId: number;
        scannedAt: string | null;
        image: { previewUrl: string; name: string; isPdf: boolean } | null;
    };
    customers: { id: number; name: string; city: string | null }[];
    warehouses: { id: number; name: string }[];
    products: ProductOption[];
    today: string;
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const scan = useInvoiceScan();

onMounted(() => scan.seed(props.draft.review, 'order'));

type Line = {
    product_id: number | '';
    quantity: number | string;
};

const form = useForm({
    customer_id: (props.draft.form.customer_id ?? '') as number | '',
    warehouse_id: props.draft.warehouseId,
    date: props.draft.form.date ?? props.today,
    notes: props.draft.form.notes ?? '',
    items: (props.draft.form.items ?? []).map((item) => ({
        product_id: (item.product_id ?? '') as number | '',
        quantity: item.quantity ?? 1,
    })) as Line[],
});

// المسح ممكن يرجع من غير أي سطر — الفورم محتاج سطر فاضي على الأقل
if (form.items.length === 0) {
    form.items.push({ product_id: '', quantity: 1 });
}

const productsById = computed(
    () => new Map(props.products.map((p) => [p.id, p])),
);

function onProductChange(index: number) {
    scan.confirm(itemKey(index, 'product_id'));
}

function addLine() {
    form.items.push({ product_id: '', quantity: 1 });
}

function removeLine(index: number) {
    form.items.splice(index, 1);

    if (form.items.length === 0) {
        addLine();
    }
}

/** المتاح للصنف في المخزن المختار — نفس اللي التأكيد بيتفحص عليه */
function availableFor(productId: number | ''): number | null {
    const product = productsById.value.get(Number(productId));

    if (!product || !form.warehouse_id) {
        return null;
    }

    return product.stock[String(form.warehouse_id)] ?? 0;
}

/** السطور اللي الكمية فيها أكبر من المتاح — تحذير قبل ما التأكيد يرفض */
const shortLines = computed(() =>
    form.items
        .map((line, index) => ({ line, index }))
        .filter(({ line }) => {
            const available = availableFor(line.product_id);

            return available !== null && Number(line.quantity || 0) > available;
        }),
);

/** السطور اللي لسه مالهاش صنف — التأكيد بيرفضها */
const unmatched = computed(
    () => form.items.filter((line) => line.product_id === '').length,
);

const unresolved = computed(() => scan.pending.value.size);

function payload() {
    return (data: Record<string, unknown>) => ({
        ...data,
        items: (data.items as Line[]).filter((line) => line.product_id !== ''),
    });
}

/** «حفظ المسودة» — بيحفظ المراجعة من غير ما يحجز حاجة */
function saveDraft() {
    form.transform((data) => ({
        ...data,
        // المسودة بتقبل سطر من غير صنف — بيتحفظ في القراءة ومابيتكتبش بند
        items: data.items,
    })).put(`/preparation-orders/drafts/${props.draft.id}`, {
        preserveScroll: true,
    });
}

/** «تأكيد الطلب» — من هنا بس بتتحجز الكميات */
function confirmOrder() {
    form.transform(payload()).post(
        `/preparation-orders/drafts/${props.draft.id}/confirm`,
        { preserveScroll: true },
    );
}

function discard() {
    if (!window.confirm('متأكد إنك عايز تلغي المسودة دي؟')) {
        return;
    }

    router.delete(`/preparation-orders/drafts/${props.draft.id}`);
}

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm';
</script>

<template>
    <Head title="مراجعة طلب ممسوح" />

    <div class="flex flex-1 flex-col gap-5 p-4 md:p-6">
        <PageHeader
            title="مراجعة طلب ممسوح"
            :description="`مسودة ${draft.number} — راجع الأصناف والكميات، والكميات مش محجوزة لحد ما تأكّد`"
        >
            <template #actions>
                <Button
                    type="button"
                    variant="ghost"
                    data-test="discard-order-draft"
                    @click="discard"
                >
                    <Trash2 class="size-4" />
                    إلغاء المسودة
                </Button>
            </template>
        </PageHeader>

        <!--
            الوعد الأساسي بيتقال فوق: المسودة مش بتحجز.
            من غيره المستخدم بيفتكر إن البضاعة اتقفلت فعلاً.
        -->
        <div
            class="flex items-start gap-3 rounded-xl border border-border bg-muted/40 p-4 text-sm"
            data-test="draft-notice"
        >
            <TriangleAlert
                class="mt-0.5 size-5 shrink-0 text-muted-foreground"
            />
            <p class="text-muted-foreground">
                المسودة دي <span class="font-medium">مابتحجزش</span> أي كميات
                ومش ظاهرة في المخزن. أول ما تدوس «تأكيد الطلب» هيتفحص المتاح
                وتتحجز الكميات.
                <span v-if="unresolved" class="font-medium text-foreground">
                    لسه فيه {{ unresolved }} خانة متعلّمة محتاجة مراجعة.
                </span>
            </p>
        </div>

        <div class="grid gap-5 lg:grid-cols-3">
            <div class="flex flex-col gap-5 lg:col-span-2">
                <SectionCard title="بيانات الطلب">
                    <div class="space-y-4">
                        <div class="space-y-2">
                            <Label for="customer_id">التاجر</Label>
                            <select
                                id="customer_id"
                                v-model="form.customer_id"
                                :class="[
                                    SELECT_CLASS,
                                    scan.reviewClass('customer_id'),
                                ]"
                                data-test="draft-order-customer"
                                @change="scan.confirm('customer_id')"
                            >
                                <option value="">اختر التاجر</option>
                                <option
                                    v-for="c in customers"
                                    :key="c.id"
                                    :value="c.id"
                                >
                                    {{ c.name
                                    }}{{ c.city ? ` — ${c.city}` : '' }}
                                </option>
                            </select>
                            <!-- اللي اتقرا من الورق، عشان المقارنة تبقى بالعين -->
                            <p
                                v-if="draft.review?.party.extracted"
                                class="text-xs text-muted-foreground"
                                data-test="draft-order-party-raw"
                            >
                                على الورق: «{{ draft.review.party.extracted }}»
                            </p>
                            <InputError :message="form.errors.customer_id" />
                        </div>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="space-y-2">
                                <Label for="warehouse_id">المخزن</Label>
                                <select
                                    id="warehouse_id"
                                    v-model="form.warehouse_id"
                                    :class="SELECT_CLASS"
                                    data-test="draft-order-warehouse"
                                >
                                    <option
                                        v-for="w in warehouses"
                                        :key="w.id"
                                        :value="w.id"
                                    >
                                        {{ w.name }}
                                    </option>
                                </select>
                                <InputError
                                    :message="form.errors.warehouse_id"
                                />
                            </div>
                            <div class="space-y-2">
                                <Label for="date">التاريخ</Label>
                                <Input
                                    id="date"
                                    v-model="form.date"
                                    type="date"
                                    :class="scan.reviewClass('date')"
                                    data-test="draft-order-date"
                                    @input="scan.confirm('date')"
                                />
                                <InputError :message="form.errors.date" />
                            </div>
                        </div>

                        <div class="space-y-2">
                            <Label for="notes">ملاحظات</Label>
                            <Input id="notes" v-model="form.notes" />
                            <InputError :message="form.errors.notes" />
                        </div>
                    </div>
                </SectionCard>

                <SectionCard title="الأصناف" flush>
                    <template #actions>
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

                    <div class="scrollbar-thin overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead
                                class="border-b border-border text-xs text-muted-foreground"
                            >
                                <tr>
                                    <th
                                        class="px-3 py-2.5 text-start font-medium"
                                    >
                                        الصنف
                                    </th>
                                    <th
                                        class="w-32 px-3 py-2.5 text-start font-medium"
                                    >
                                        الكمية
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
                                        <select
                                            v-model="line.product_id"
                                            :class="[
                                                SELECT_CLASS,
                                                scan.reviewClass(
                                                    itemKey(
                                                        index,
                                                        'product_id',
                                                    ),
                                                ),
                                            ]"
                                            :data-test="`draft-order-product-${index}`"
                                            @change="onProductChange(index)"
                                        >
                                            <option value="">اختر الصنف</option>
                                            <option
                                                v-for="p in products"
                                                :key="p.id"
                                                :value="p.id"
                                            >
                                                {{ p.name }} ({{ p.sku }})
                                            </option>
                                        </select>

                                        <!--
                                            اللي كان مكتوب على الورق.
                                            ده اللي بيخلّي المستخدم يقدر
                                            يصحّح من غير ما يفتح الصورة
                                            ويقارن سطر بسطر.
                                        -->
                                        <p
                                            v-if="
                                                scan.rawItem(index)?.extracted
                                                    .name
                                            "
                                            class="mt-1 text-xs text-muted-foreground"
                                            :data-test="`draft-order-raw-${index}`"
                                        >
                                            على الورق: «{{
                                                scan.rawItem(index)!.extracted
                                                    .name
                                            }}»
                                        </p>

                                        <p
                                            v-if="
                                                availableFor(
                                                    line.product_id,
                                                ) !== null
                                            "
                                            class="mt-1 text-xs"
                                            :class="
                                                Number(line.quantity || 0) >
                                                availableFor(line.product_id)!
                                                    ? 'font-semibold text-status-critical'
                                                    : 'text-muted-foreground'
                                            "
                                        >
                                            المتاح:
                                            {{
                                                formatQuantity(
                                                    availableFor(
                                                        line.product_id,
                                                    )!,
                                                )
                                            }}
                                        </p>
                                        <InputError
                                            :message="
                                                form.errors[
                                                    `items.${index}.product_id` as keyof typeof form.errors
                                                ]
                                            "
                                        />
                                    </td>
                                    <td class="px-3 py-2">
                                        <Input
                                            v-model="line.quantity"
                                            type="number"
                                            step="0.001"
                                            min="0.001"
                                            dir="ltr"
                                            :class="[
                                                'text-start',
                                                scan.reviewClass(
                                                    itemKey(index, 'quantity'),
                                                ),
                                            ]"
                                            :data-test="`draft-order-qty-${index}`"
                                            @input="
                                                scan.confirm(
                                                    itemKey(index, 'quantity'),
                                                )
                                            "
                                        />
                                        <InputError
                                            :message="
                                                form.errors[
                                                    `items.${index}.quantity` as keyof typeof form.errors
                                                ]
                                            "
                                        />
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

                    <InputError
                        class="px-5 pb-3"
                        :message="form.errors.items"
                    />
                </SectionCard>

                <div
                    v-if="unmatched"
                    class="rounded-xl border border-status-warning/30 bg-status-warning/5 p-4 text-sm"
                    data-test="draft-order-unmatched"
                >
                    <p class="font-semibold text-status-warning">
                        فيه {{ unmatched }} سطر لسه من غير صنف
                    </p>
                    <p class="mt-0.5 text-muted-foreground">
                        اختار الصنف أو امسح السطر — التأكيد مش هيعدّي بسطر فاضي.
                    </p>
                </div>

                <div
                    v-if="shortLines.length"
                    class="rounded-xl border border-status-critical/30 bg-status-critical/5 p-4 text-sm"
                    data-test="draft-order-short"
                >
                    <p class="font-semibold text-status-critical">
                        الرصيد مش كافي
                    </p>
                    <ul class="mt-1 space-y-0.5 text-muted-foreground">
                        <li v-for="{ line, index } in shortLines" :key="index">
                            {{
                                productsById.get(Number(line.product_id))?.name
                            }}
                            — المتاح
                            {{ formatQuantity(availableFor(line.product_id)!) }}
                            والمطلوب
                            {{ formatQuantity(Number(line.quantity || 0)) }}
                        </li>
                    </ul>
                </div>

                <div class="flex flex-wrap justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="form.processing"
                        data-test="save-order-draft"
                        @click="saveDraft"
                    >
                        <Spinner v-if="form.processing" />
                        <Save v-else class="size-4" />
                        حفظ المسودة
                    </Button>
                    <Button
                        type="button"
                        :disabled="form.processing"
                        data-test="confirm-order-draft"
                        @click="confirmOrder"
                    >
                        <Spinner v-if="form.processing" />
                        <CheckCheck v-else class="size-4" />
                        تأكيد الطلب وحجز الكميات
                    </Button>
                </div>
            </div>

            <!-- صورة الطلب جنب الفورم -->
            <ScanImagePanel :image="draft.image" class="lg:col-span-1" />
        </div>
    </div>
</template>
