<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { FileText, ScanLine, Upload } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { AiError, aiRequest } from '@/lib/ai';

/**
 * «مسح طلب» — بيرفع صورة ورقة الطلب وبيودّيك على المسودة.
 *
 * نفس شكل «مسح فاتورة» بالظبط، والفرق في الوعد اللي بيتقال: المسودة
 * هنا **مابتحجزش** كميات. الطلب المفتوح بيخصم من المتاح للبيع في
 * النظام كله، فورقة اتمسحت غلط كانت هتقفل بضاعة على تاجر محدش طلبها
 * لحد ما حد ياخد باله.
 */
type ScanResponse = {
    draftId: number;
    redirect: string;
};

withDefaults(
    defineProps<{
        /** على صفحة القايمة الزرار بيبقى جنب «طلب جديد» */
        variant?: 'outline' | 'ghost';
    }>(),
    { variant: 'outline' },
);

/** نفس حدود المرفقات في النظام */
const MAX_BYTES = 8 * 1024 * 1024;
const ACCEPTED = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

const open = ref(false);
const scanning = ref(false);
const error = ref<string | null>(null);
const selected = ref<File | null>(null);
const input = ref<HTMLInputElement | null>(null);

function openDialog() {
    selected.value = null;
    error.value = null;
    open.value = true;
}

function pick(event: Event) {
    const files = (event.target as HTMLInputElement).files;
    const file = files?.[0] ?? null;

    error.value = null;

    if (!file) {
        selected.value = null;

        return;
    }

    // بنتأكد هنا قبل ما نرفع — أرحم للمستخدم من إنه يستنى الرفع ويترفض
    if (!ACCEPTED.includes(file.type)) {
        error.value = 'الملف لازم يكون صورة (JPG أو PNG أو WEBP) أو PDF.';
        selected.value = null;

        return;
    }

    if (file.size > MAX_BYTES) {
        error.value = 'الملف لازم يكون أقل من 8 ميجا.';
        selected.value = null;

        return;
    }

    selected.value = file;
}

async function scan() {
    const file = selected.value;

    if (!file || scanning.value) {
        return;
    }

    scanning.value = true;
    error.value = null;

    const body = new FormData();

    body.append('file', file);

    try {
        const result = await aiRequest<ScanResponse>(
            '/ai/scan-preparation-order',
            { method: 'POST', body },
        );

        open.value = false;

        router.visit(result.redirect);
    } catch (e) {
        error.value =
            e instanceof AiError ? e.message : 'مقدرتش أقرا الطلب. جرّب تاني.';
    } finally {
        scanning.value = false;
    }
}
</script>

<template>
    <Button
        type="button"
        :variant="variant"
        size="sm"
        data-test="scan-order-button"
        @click="openDialog"
    >
        <ScanLine class="size-4" />
        مسح طلب
    </Button>

    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md" data-test="scan-order-dialog">
            <DialogHeader class="text-start">
                <DialogTitle>مسح طلب تحضير</DialogTitle>
                <DialogDescription>
                    ارفع صورة ورقة الطلب أو سكرين شوت من الواتساب. هتتعمل
                    **مسودة** تراجعها قبل ما تتأكّد — **ومفيش كميات بتتحجز** غير
                    بعد «تأكيد الطلب».
                </DialogDescription>
            </DialogHeader>

            <div class="space-y-3">
                <button
                    type="button"
                    class="flex w-full flex-col items-center gap-2 rounded-lg border border-dashed border-input px-4 py-7 text-sm text-muted-foreground transition-colors hover:border-primary/50 hover:bg-accent"
                    data-test="scan-order-picker"
                    @click="input?.click()"
                >
                    <component
                        :is="selected ? FileText : Upload"
                        class="size-6"
                    />
                    <span v-if="selected" class="font-medium text-foreground">
                        {{ selected.name }}
                    </span>
                    <span v-else>اختار صورة الطلب أو ملف PDF</span>
                    <span class="text-xs">
                        JPG أو PNG أو WEBP أو PDF — أقل من 8 ميجا
                    </span>
                </button>

                <input
                    ref="input"
                    type="file"
                    class="hidden"
                    accept="image/jpeg,image/png,image/webp,application/pdf"
                    data-test="scan-order-input"
                    @change="pick"
                />

                <p
                    v-if="error"
                    class="rounded-lg bg-destructive/10 px-3 py-2 text-xs text-destructive"
                    data-test="scan-order-error"
                >
                    {{ error }}
                </p>

                <p
                    v-if="scanning"
                    class="text-center text-xs text-muted-foreground"
                >
                    بقرا الطلب… ممكن تاخد شوية حسب وضوح الصورة.
                </p>
            </div>

            <DialogFooter>
                <Button
                    type="button"
                    variant="ghost"
                    :disabled="scanning"
                    @click="open = false"
                >
                    إلغاء
                </Button>
                <Button
                    type="button"
                    :disabled="!selected || scanning"
                    data-test="scan-order-submit"
                    @click="scan"
                >
                    <Spinner v-if="scanning" class="size-4" />
                    <ScanLine v-else class="size-4" />
                    اقرا الطلب
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
