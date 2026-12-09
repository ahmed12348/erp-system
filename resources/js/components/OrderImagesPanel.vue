<script setup lang="ts">
import {
    ChevronLeft,
    ChevronRight,
    FileText,
    RotateCw,
    ZoomIn,
    ZoomOut,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import SectionCard from '@/components/SectionCard.vue';
import { Button } from '@/components/ui/button';

/**
 * صور الطلب الوارد — كبيرة، وبتتدوّر وتتكبّر.
 *
 * الصور دي اسكرين شوت من واتساب أو صورة ورقة بالموبايل: مايلة،
 * ومقلوبة ٩٠ درجة ساعات، وخط اليد صغير. من غير تدوير وتكبير اللي
 * بيكتب الطلب هيفتح الصورة في تاب تاني ويفضل رايح جاي — ويضيّع مكانه
 * في الفورم كل مرة.
 *
 * والورقة الواحدة ساعات كذا صورة (التاجر بعت الطلب على تلات رسايل)،
 * فالتنقّل بينهم من هنا من غير ما الصفحة تتحرّك.
 *
 * التدوير بيترجع لصفر مع كل صورة جديدة: اللي اتدوّر كان للصورة اللي
 * فاتت، وتطبيقه على اللي بعدها بيقلبها هي بالغلط.
 */
const props = withDefaults(
    defineProps<{
        images: { previewUrl: string; name: string; isPdf: boolean }[];
        title?: string;
        /** بتفضل ثابتة جنب الفورم وانت بتكتب */
        sticky?: boolean;
    }>(),
    { title: 'صور الطلب', sticky: false },
);

const index = ref(0);
const rotation = ref(0);
const zoomed = ref(false);

const current = computed(() => props.images[index.value] ?? null);
const many = computed(() => props.images.length > 1);

watch(index, () => {
    rotation.value = 0;
});

function rotate() {
    rotation.value = (rotation.value + 90) % 360;
}

function step(by: number) {
    const count = props.images.length;

    if (count === 0) {
        return;
    }

    index.value = (index.value + by + count) % count;
}
</script>

<template>
    <SectionCard
        :title="props.title"
        :class="props.sticky ? 'lg:sticky lg:top-20' : ''"
    >
        <template v-if="current" #actions>
            <span v-if="many" class="text-xs text-muted-foreground">
                {{ index + 1 }} من {{ props.images.length }}
            </span>
            <Button
                v-if="!current.isPdf"
                type="button"
                variant="ghost"
                size="icon"
                class="size-8"
                aria-label="تدوير الصورة"
                data-test="order-image-rotate"
                @click="rotate"
            >
                <RotateCw class="size-4" />
            </Button>
            <Button
                v-if="!current.isPdf"
                type="button"
                variant="ghost"
                size="icon"
                class="size-8"
                :aria-label="zoomed ? 'تصغير' : 'تكبير'"
                data-test="order-image-zoom"
                @click="zoomed = !zoomed"
            >
                <component :is="zoomed ? ZoomOut : ZoomIn" class="size-4" />
            </Button>
        </template>

        <p v-if="!current" class="text-sm text-muted-foreground">
            مفيش صور مرفوعة على الطلب ده.
        </p>

        <template v-else>
            <a
                v-if="current.isPdf"
                :href="current.previewUrl"
                target="_blank"
                rel="noopener"
                class="flex flex-col items-center gap-2 rounded-lg border border-dashed border-input px-4 py-10 text-sm text-muted-foreground transition-colors hover:border-primary/50 hover:bg-accent"
            >
                <FileText class="size-7" />
                <span class="font-medium text-foreground">
                    {{ current.name }}
                </span>
                <span class="text-xs">افتح الـ PDF في تاب جديد</span>
            </a>

            <div
                v-else
                class="scrollbar-thin overflow-auto rounded-lg border border-border bg-muted/30"
                :class="zoomed ? 'max-h-[75vh]' : 'max-h-[55vh]'"
            >
                <img
                    :src="current.previewUrl"
                    :alt="current.name"
                    class="mx-auto origin-center transition-transform duration-200"
                    :class="zoomed ? 'max-w-none' : 'w-full'"
                    :style="{
                        transform: `rotate(${rotation}deg)${zoomed ? ' scale(1.6)' : ''}`,
                    }"
                    data-test="order-image"
                />
            </div>

            <!--
                شريط الصور: بيظهر لما تكون أكتر من واحدة بس. صورة
                واحدة ومعاها شريط فيه مربع واحد بيخلّي المستخدم يدوّر
                على التانية اللي مش موجودة.
            -->
            <div v-if="many" class="mt-3 flex items-center gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    class="size-8 shrink-0"
                    aria-label="الصورة اللي قبلها"
                    @click="step(-1)"
                >
                    <ChevronRight class="size-4" />
                </Button>

                <div class="flex flex-1 scrollbar-thin gap-2 overflow-x-auto">
                    <button
                        v-for="(image, i) in props.images"
                        :key="image.previewUrl"
                        type="button"
                        class="size-12 shrink-0 overflow-hidden rounded-md border-2 transition-colors"
                        :class="
                            i === index
                                ? 'border-primary'
                                : 'border-transparent opacity-70 hover:opacity-100'
                        "
                        :aria-label="`صورة ${i + 1}`"
                        :data-test="`order-image-thumb-${i}`"
                        @click="index = i"
                    >
                        <FileText
                            v-if="image.isPdf"
                            class="mx-auto size-5 text-muted-foreground"
                        />
                        <img
                            v-else
                            :src="image.previewUrl"
                            :alt="image.name"
                            class="size-full object-cover"
                        />
                    </button>
                </div>

                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    class="size-8 shrink-0"
                    aria-label="الصورة اللي بعدها"
                    @click="step(1)"
                >
                    <ChevronLeft class="size-4" />
                </Button>
            </div>
        </template>
    </SectionCard>
</template>
