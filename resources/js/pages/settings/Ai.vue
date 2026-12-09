<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import PageHeader from '@/components/PageHeader.vue';
import SectionCard from '@/components/SectionCard.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Spinner } from '@/components/ui/spinner';
import type { BreadcrumbItem } from '@/types';

const props = defineProps<{
    scanEnabled: boolean;
    /** المساعد كله — لو مقفول من `.env` المفتاح اللي تحت مالوش أثر */
    assistantEnabled: boolean;
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const form = useForm({
    scan_enabled: props.scanEnabled,
});

function submit() {
    form.put('/settings/ai', { preserveScroll: true });
}
</script>

<template>
    <Head title="إعدادات المساعد" />

    <form class="flex flex-1 flex-col gap-5 p-4 md:p-6" @submit.prevent="submit">
        <PageHeader
            title="إعدادات المساعد"
            description="اللي المساعد مسموح له يعمله في النظام"
        />

        <SectionCard title="قراءة الصور">
            <!--
                لو المساعد كله مقفول من `.env`، المفتاح ده مالوش أثر.
                بنقولها صريح بدل ما المدير يفتحه ويفضل مستني الزرار
                يظهر وهو مش هيظهر.
            -->
            <p
                v-if="!props.assistantEnabled"
                class="mb-4 rounded-lg border border-status-warning/30 bg-status-warning/10 px-4 py-3 text-sm text-status-warning"
                data-test="assistant-off-note"
            >
                المساعد كله مقفول من إعدادات السيرفر، فالمفتاح ده مش هيبان
                أثره لحد ما يتفتح.
            </p>

            <label
                class="flex cursor-pointer items-start gap-3"
                data-test="scan-toggle"
            >
                <Checkbox
                    :model-value="form.scan_enabled"
                    @update:model-value="form.scan_enabled = $event === true"
                />
                <span class="space-y-1">
                    <span class="block text-sm font-medium">
                        «مسح فاتورة» و«مسح طلب»
                    </span>
                    <span class="block text-xs text-muted-foreground">
                        بيقرا صورة فاتورة أو ورقة طلب ويعمل منها مسودة
                        متملّية، والمستخدم بيراجعها قبل ما يأكّدها. وهو
                        مقفول دلوقتي لحد ما الدقة تبقى موثوقة: الرقم
                        المقروء غلط بيعدّي كأنه مكتوب.
                        <br />
                        قفله بيخفي الزراير ويقفل مسارها كمان —
                        <strong class="font-medium text-foreground">
                            والمسودات اللي اتعملت قبل كده بتفضل تتفتح
                            وتتأكّد عادي.
                        </strong>
                        <br />
                        «اسأل السيستم» مالوش علاقة بالمفتاح ده وبيفضل
                        شغّال.
                    </span>
                </span>
            </label>
        </SectionCard>

        <div class="flex justify-end">
            <Button
                type="submit"
                :disabled="form.processing"
                data-test="save-ai-settings"
            >
                <Spinner v-if="form.processing" class="size-4" />
                حفظ
            </Button>
        </div>
    </form>
</template>
