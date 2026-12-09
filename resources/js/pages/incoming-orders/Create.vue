<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Camera, FileText, ImagePlus, Trash2 } from '@lucide/vue';
import { computed, onBeforeUnmount, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import SectionCard from '@/components/SectionCard.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type { BreadcrumbItem } from '@/types';

/**
 * رفع ورقة طلب.
 *
 * الشاشة دي بتتفتح على الموبايل أكتر من الكمبيوتر: الطلب بيوصل على
 * واتساب والمندوب واقف في الشارع. فزرار «صوّر بالكاميرا» موجود جنب
 * «اختار من الصور» — على الموبايل الاتنين بيفتحوا حاجتين مختلفين،
 * وعلى الكمبيوتر الأول بيختفي لأنه مالوش معنى.
 */

const props = defineProps<{
    customers: { id: number; name: string; city: string | null }[];
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const form = useForm({
    customer_id: '' as number | '',
    note: '',
    priority: 'normal' as 'normal' | 'urgent',
    images: [] as File[],
});

/** معاينات الصور — `URL.createObjectURL` لازم يتفكّ بعد ما نخلص */
const previews = ref<{ url: string; name: string; isPdf: boolean }[]>([]);

const cameraInput = ref<HTMLInputElement | null>(null);
const galleryInput = ref<HTMLInputElement | null>(null);

/**
 * الكاميرا على الموبايل بس.
 *
 * `capture` على الكمبيوتر بيفتح نفس نافذة الملفات، فزرارين بيعملوا
 * نفس الحاجة — والمستخدم بيقف يفكّر في الفرق اللي مش موجود.
 */
const onPhone = computed(
    () =>
        typeof navigator !== 'undefined' &&
        /android|iphone|ipad|ipod/i.test(navigator.userAgent),
);

function addFiles(event: Event) {
    const input = event.target as HTMLInputElement;
    const picked = Array.from(input.files ?? []);

    for (const file of picked) {
        form.images.push(file);
        previews.value.push({
            url: URL.createObjectURL(file),
            name: file.name,
            isPdf: file.type === 'application/pdf',
        });
    }

    // تفضية الحقل عشان اختيار نفس الملف تاني يشتغل
    input.value = '';
}

function removeAt(index: number) {
    URL.revokeObjectURL(previews.value[index].url);
    previews.value.splice(index, 1);
    form.images.splice(index, 1);
}

onBeforeUnmount(() => {
    previews.value.forEach((preview) => URL.revokeObjectURL(preview.url));
});

function submit() {
    form.post('/incoming-orders', { forceFormData: true });
}

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm';
</script>

<template>
    <Head title="طلب وارد جديد" />

    <form
        class="flex flex-1 flex-col gap-5 p-4 md:p-6"
        @submit.prevent="submit"
    >
        <PageHeader
            title="طلب وارد جديد"
            description="ارفع صورة الطلب زي ما وصلتك — واللي بيحضّروا هيوصلهم تنبيه."
        />

        <SectionCard title="الصور">
            <div class="space-y-4">
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-if="onPhone"
                        type="button"
                        variant="outline"
                        data-test="camera-button"
                        @click="cameraInput?.click()"
                    >
                        <Camera class="size-4" />
                        صوّر بالكاميرا
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        data-test="gallery-button"
                        @click="galleryInput?.click()"
                    >
                        <ImagePlus class="size-4" />
                        اختار صور أو PDF
                    </Button>
                </div>

                <!--
                    `capture="environment"` بيفتح الكاميرا الخلفية على
                    طول — الورقة قدام المستخدم مش وشّه.
                -->
                <input
                    ref="cameraInput"
                    type="file"
                    accept="image/*"
                    capture="environment"
                    class="hidden"
                    data-test="camera-input"
                    @change="addFiles"
                />
                <input
                    ref="galleryInput"
                    type="file"
                    accept="image/*,application/pdf"
                    multiple
                    class="hidden"
                    data-test="gallery-input"
                    @change="addFiles"
                />

                <p
                    v-if="!previews.length"
                    class="rounded-lg border border-dashed border-input px-4 py-8 text-center text-sm text-muted-foreground"
                >
                    لسه مفيش صور. ارفع صورة واحدة على الأقل — ينفع أكتر من واحدة
                    لو التاجر بعت الطلب على كذا رسالة.
                </p>

                <div
                    v-else
                    class="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4"
                >
                    <div
                        v-for="(preview, index) in previews"
                        :key="preview.url"
                        class="group relative overflow-hidden rounded-lg border border-border"
                    >
                        <div
                            v-if="preview.isPdf"
                            class="flex h-28 flex-col items-center justify-center gap-1 bg-muted/30 px-2 text-center"
                        >
                            <FileText class="size-6 text-muted-foreground" />
                            <span class="truncate text-xs">
                                {{ preview.name }}
                            </span>
                        </div>
                        <img
                            v-else
                            :src="preview.url"
                            :alt="preview.name"
                            class="h-28 w-full object-cover"
                        />
                        <Button
                            type="button"
                            variant="destructive"
                            size="icon"
                            class="absolute end-1 top-1 size-7"
                            :aria-label="`شيل ${preview.name}`"
                            :data-test="`remove-image-${index}`"
                            @click="removeAt(index)"
                        >
                            <Trash2 class="size-3.5" />
                        </Button>
                    </div>
                </div>

                <InputError :message="form.errors.images" />
                <InputError
                    :message="
                        (form.errors as Record<string, string>)['images.0']
                    "
                />
            </div>
        </SectionCard>

        <SectionCard title="بيانات الطلب">
            <div class="grid gap-4 md:grid-cols-2">
                <div class="space-y-2">
                    <Label for="customer">التاجر</Label>
                    <select
                        id="customer"
                        v-model="form.customer_id"
                        :class="SELECT_CLASS"
                        data-test="customer-select"
                    >
                        <option value="">لسه مش معروف</option>
                        <option
                            v-for="c in props.customers"
                            :key="c.id"
                            :value="c.id"
                        >
                            {{ c.name }}{{ c.city ? ` — ${c.city}` : '' }}
                        </option>
                    </select>
                    <p class="text-xs text-muted-foreground">
                        سيبها فاضية لو مش متأكّد مين باعت — اللي هيكتب الطلب
                        هيعرف من الصورة.
                    </p>
                    <InputError :message="form.errors.customer_id" />
                </div>

                <div class="space-y-2">
                    <Label for="priority">الأولوية</Label>
                    <select
                        id="priority"
                        v-model="form.priority"
                        :class="SELECT_CLASS"
                        data-test="priority-select"
                    >
                        <option value="normal">عادي</option>
                        <option value="urgent">مستعجل</option>
                    </select>
                    <p class="text-xs text-muted-foreground">
                        المستعجل بيطلع فوق في القايمة وبيتكتب في التنبيه.
                    </p>
                    <InputError :message="form.errors.priority" />
                </div>
            </div>

            <div class="mt-4 space-y-2">
                <Label for="note">ملاحظة</Label>
                <textarea
                    id="note"
                    v-model="form.note"
                    rows="3"
                    class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                    placeholder="أي حاجة قالها التاجر مش مكتوبة في الورقة — «عايزها قبل الضهر» مثلاً."
                    data-test="note-input"
                ></textarea>
                <InputError :message="form.errors.note" />
            </div>
        </SectionCard>

        <div class="flex justify-end gap-2">
            <Button
                type="submit"
                :disabled="form.processing || !form.images.length"
                data-test="submit-incoming"
            >
                <Spinner v-if="form.processing" class="size-4" />
                ارفع الطلب
            </Button>
        </div>
    </form>
</template>
