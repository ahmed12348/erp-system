<script lang="ts">
/** حالة التعديل اللي السيرفر بيبعتها مع صفحة الفاتورة */
export type AmendmentState = {
    count: number;
    editable: boolean;
    blockedReason: string | null;
    history: {
        event: string;
        reason: string | null;
        user: string | null;
        at: string | null;
        from: { total?: number; items?: number } | null;
        to: { total?: number; items?: number } | null;
    }[];
};
</script>

<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { History, Pencil, XCircle } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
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
import { formatMoney } from '@/lib/format';

/**
 * تعديل وإلغاء فاتورة مؤكّدة — الأزرار والسجل.
 *
 * الفاتورة المؤكّدة المفروض تبقى نهائية، فالزرارين دول مش حركات
 * يومية: بيبانوا للمدير والمحاسب بس، والإلغاء للمدير لوحده.
 *
 * **اللي مش متاح بيتقال ليه.** لما الفاتورة تبقى متبعوتة للمنظومة أو
 * عليها مرتجع، الزرار بيتخفي ومكانه السبب — بدل ما المستخدم يدوس
 * ويلاقي رسالة رفض، أو يفضل يدوّر على زرار مش موجود.
 */
const props = defineProps<{
    /** `sales` أو `purchases` — بيحدّد المسار */
    resource: 'sales' | 'purchases';
    invoiceId: number;
    number: string;
    amendments: AmendmentState;
}>();

const { editConfirmedInvoice, cancelInvoice } = useAbilities();

const cancelling = ref(false);
const showHistory = ref(false);

const cancelForm = useForm({ reason: '' });

function edit() {
    router.get(`/${props.resource}/${props.invoiceId}/edit`);
}

function confirmCancel() {
    cancelForm.post(`/${props.resource}/${props.invoiceId}/cancel`, {
        preserveScroll: true,
        onSuccess: () => {
            cancelling.value = false;
            cancelForm.reset();
        },
    });
}
</script>

<template>
    <div class="flex flex-wrap items-center gap-2">
        <!--
            «اتعدلت N مرات» — بتفتح السجل.

            الرقم لوحده بيقول إن الفاتورة مش زي ما اتكتبت أول مرة،
            وده كفاية عشان اللي بيبص عليها ياخد باله ويفتح.
        -->
        <Button
            v-if="amendments.count > 0"
            variant="ghost"
            size="sm"
            data-test="amendment-count"
            @click="showHistory = true"
        >
            <History class="size-4" />
            اتعدلت {{ amendments.count }}
            {{ amendments.count === 1 ? 'مرة' : 'مرات' }}
        </Button>

        <template v-if="editConfirmedInvoice">
            <Button
                v-if="amendments.editable"
                variant="outline"
                size="sm"
                data-test="edit-invoice"
                @click="edit"
            >
                <Pencil class="size-4" />
                تعديل
            </Button>

            <!-- الممنوع بيتقال ليه، مش بيتخفي في صمت -->
            <p
                v-else-if="amendments.blockedReason"
                class="text-xs text-muted-foreground"
                data-test="amendment-blocked"
            >
                {{ amendments.blockedReason }}
            </p>
        </template>

        <Button
            v-if="cancelInvoice && amendments.editable"
            variant="outline"
            size="sm"
            class="text-status-critical"
            data-test="cancel-invoice"
            @click="cancelling = true"
        >
            <XCircle class="size-4" />
            إلغاء الفاتورة
        </Button>
    </div>

    <!-- سجل التعديلات -->
    <Dialog :open="showHistory" @update:open="showHistory = $event">
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>سجل تعديلات فاتورة {{ number }}</DialogTitle>
                <DialogDescription>
                    كل تعديل ومين عمله وإمتى والسبب اللي كتبه.
                </DialogDescription>
            </DialogHeader>

            <ul class="space-y-3 text-sm">
                <li
                    v-for="(entry, index) in amendments.history"
                    :key="index"
                    class="rounded-md border border-border p-3"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <span class="font-medium">
                            {{
                                entry.event === 'cancelled' ? 'إلغاء' : 'تعديل'
                            }}
                            — {{ entry.user ?? 'مستخدم محذوف' }}
                        </span>
                        <span
                            class="text-xs text-muted-foreground tabular-nums"
                        >
                            {{ entry.at }}
                        </span>
                    </div>

                    <p class="mt-1">{{ entry.reason ?? '—' }}</p>

                    <!--
                        الإجمالي قبل وبعد: «اتعدلت» لوحدها بتخلّي اللي
                        بيقرا يفتح نسختين ويقارن، والرقمين بيغنوه.
                    -->
                    <p
                        v-if="
                            entry.from?.total != null && entry.to?.total != null
                        "
                        class="mt-1 text-xs text-muted-foreground"
                    >
                        الإجمالي من
                        <span class="tabular-nums">
                            {{ formatMoney(entry.from.total) }}
                        </span>
                        لـ
                        <span class="tabular-nums">
                            {{ formatMoney(entry.to.total) }}
                        </span>
                        · البنود من {{ entry.from.items }} لـ
                        {{ entry.to.items }}
                    </p>
                </li>
            </ul>
        </DialogContent>
    </Dialog>

    <!-- الإلغاء — بسبب مكتوب -->
    <Dialog :open="cancelling" @update:open="cancelling = $event">
        <DialogContent class="sm:max-w-sm">
            <DialogHeader>
                <DialogTitle>إلغاء فاتورة {{ number }}</DialogTitle>
                <DialogDescription>
                    هترجع البضاعة للمخزن، والفاتورة هتخرج من كل رصيد وكل تقرير.
                    رقمها بيفضل محجوز عشان ما يحصلش فجوة في الترقيم.
                </DialogDescription>
            </DialogHeader>

            <div class="space-y-2">
                <Label for="cancel_reason">سبب الإلغاء</Label>
                <Input
                    id="cancel_reason"
                    v-model="cancelForm.reason"
                    placeholder="مثلاً: اتكتبت بالغلط على التاجر ده"
                    data-test="cancel-reason"
                    @keyup.enter="confirmCancel"
                />
                <InputError :message="cancelForm.errors.reason" />
            </div>

            <DialogFooter class="gap-2 sm:justify-start">
                <Button
                    variant="destructive"
                    :disabled="cancelForm.processing"
                    data-test="confirm-cancel"
                    @click="confirmCancel"
                >
                    <Spinner v-if="cancelForm.processing" class="size-4" />
                    أكّد الإلغاء
                </Button>
                <Button variant="outline" @click="cancelling = false">
                    رجوع
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
