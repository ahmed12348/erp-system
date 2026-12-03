<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Check, MessageCircleQuestionMark, Undo2 } from '@lucide/vue';
import { watchDebounced } from '@vueuse/core';
import { ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import SectionCard from '@/components/SectionCard.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { BreadcrumbItem } from '@/types';

/**
 * «أسئلة ما اتجاوبتش» — الأسئلة اللي المساعد وقف قدامها.
 *
 * مش سجل أعطال: ده قائمة انتظار شغل. السطر اللي اتكرر 14 مرة هو
 * الأداة اللي المفروض تتعمل بعد كده، فالعدّاد هو العمود اللي
 * بيترتّب عليه كل حاجة.
 */

type Group = {
    fingerprint: string;
    question: string;
    asked: number;
    askers: number;
    lastAt: string | null;
    firstAt: string | null;
    domains: string[];
    channels: string[];
    users: string[];
    variants: string[];
    lastReply: string | null;
    /** اتعامل معاه إمتى ومين — في تبويب التاريخ بس */
    handledAt: string | null;
    handledBy: string | null;
};

const props = defineProps<{
    groups: Group[];
    totals: { questions: number; groups: number; handled: number };
    filters: { search: string | null; handled: boolean };
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const search = ref(props.filters.search ?? '');

/** فلاتر الصفحة الحالية — البحث والتبويب بيتنقلوا مع بعض */
function query(overrides: Record<string, string> = {}) {
    const term = search.value.trim();

    return {
        ...(term === '' ? {} : { search: term }),
        ...(props.filters.handled ? { handled: '1' } : {}),
        ...overrides,
    };
}

watchDebounced(
    search,
    () => {
        router.get('/settings/unanswered', query(), {
            preserveState: true,
            replace: true,
            preserveScroll: true,
        });
    },
    { debounce: 400 },
);

/** التبويب: قايمة الانتظار، ولا اللي اتعامل معاه */
function showHandled(handled: boolean) {
    router.get(
        '/settings/unanswered',
        handled ? query({ handled: '1' }) : { ...query(), handled: undefined },
        { preserveState: true, replace: true, preserveScroll: true },
    );
}

/**
 * «تم التعامل معاه».
 *
 * بيخبّي المجموعة من قايمة الانتظار ويسيبها في التاريخ. بالبصمة مش
 * بالسطر — السؤال اللي اتسأل 14 مرة بيتشال مرة واحدة.
 *
 * والسؤال اللي يتسأل **تاني** بعد كده بيرجع يبان لوحده: السطر الجديد
 * لسه ما اتعاملش معاه. وده المقصود — الأداة اتعملت والناس لسه بتسأل
 * يبقى فيه حاجة ناقصة.
 */
function markHandled(fingerprint: string, undo = false) {
    router.post(
        '/settings/unanswered/handled',
        { fingerprint, undo },
        { preserveScroll: true },
    );
}

/** المجموعة المفتوحة — واحدة في المرة، التفاصيل طويلة */
const openGroup = ref<string | null>(null);

function toggle(fingerprint: string) {
    openGroup.value = openGroup.value === fingerprint ? null : fingerprint;
}

/** أسماء المجالات بالعربي — نفس أسماء الوكلاء جوه الكود */
const DOMAIN_LABELS: Record<string, string> = {
    inventory: 'المخزن',
    sales: 'المبيعات',
    purchasing: 'المشتريات',
    admin: 'الإدارة',
    general: 'عام',
};

function domainLabel(domain: string): string {
    return DOMAIN_LABELS[domain] ?? domain;
}

/** «من 3 أيام» أوضح من تاريخ كامل في عمود ضيّق */
function sinceLabel(at: string | null): string {
    if (!at) {
        return '—';
    }

    const days = Math.floor(
        (Date.now() - new Date(at.replace(' ', 'T')).getTime()) / 86_400_000,
    );

    if (days <= 0) {
        return 'النهارده';
    }

    if (days === 1) {
        return 'إمبارح';
    }

    return days < 30 ? `من ${days} يوم` : `من ${Math.floor(days / 30)} شهر`;
}
</script>

<template>
    <Head title="أسئلة ما اتجاوبتش" />

    <div class="flex flex-1 flex-col gap-5 p-4 md:p-6">
        <PageHeader
            title="أسئلة ما اتجاوبتش"
            description="الأسئلة اللي المساعد ما لقاش أداة تجاوب عليها — الأكتر تكرارًا الأول"
        />

        <SectionCard flush>
            <template #actions>
                <div
                    class="flex w-full flex-wrap items-center justify-between gap-3"
                >
                    <!-- تبويبين: قايمة انتظار، وتاريخ -->
                    <div class="flex items-center gap-1">
                        <Button
                            type="button"
                            size="sm"
                            :variant="filters.handled ? 'ghost' : 'secondary'"
                            data-test="unanswered-tab-pending"
                            @click="showHandled(false)"
                        >
                            مستنية ({{ totals.groups }})
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            :variant="filters.handled ? 'secondary' : 'ghost'"
                            data-test="unanswered-tab-handled"
                            @click="showHandled(true)"
                        >
                            اتعامل معاها ({{ totals.handled }})
                        </Button>
                    </div>

                    <div class="flex items-center gap-3">
                        <p
                            v-if="!filters.handled"
                            class="text-sm text-muted-foreground"
                        >
                            <span class="font-medium text-foreground">{{
                                totals.questions
                            }}</span>
                            مرة اتسألوا
                        </p>

                        <Input
                            v-model="search"
                            class="w-56"
                            placeholder="دوّر في الأسئلة…"
                            aria-label="بحث في الأسئلة"
                            data-test="unanswered-search"
                        />
                    </div>
                </div>
            </template>

            <div v-if="groups.length" class="scrollbar-thin overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="border-b border-border text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-5 py-3 text-start font-medium">
                                السؤال
                            </th>
                            <th class="px-5 py-3 text-start font-medium">
                                اتسأل
                            </th>
                            <th class="px-5 py-3 text-start font-medium">
                                مين سأل
                            </th>
                            <th class="px-5 py-3 text-start font-medium">
                                المجال
                            </th>
                            <th class="px-5 py-3 text-start font-medium">
                                آخر مرة
                            </th>
                            <th class="w-40 px-5 py-3 text-start font-medium">
                                {{ filters.handled ? 'اتعامل معاه' : '' }}
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <template
                            v-for="group in groups"
                            :key="group.fingerprint"
                        >
                            <tr
                                class="cursor-pointer transition-colors hover:bg-accent/60"
                                data-test="unanswered-row"
                                @click="toggle(group.fingerprint)"
                            >
                                <td class="px-5 py-3 align-top">
                                    <p class="font-medium">
                                        {{ group.question }}
                                    </p>
                                    <p
                                        v-if="group.variants.length > 1"
                                        class="text-xs text-muted-foreground"
                                    >
                                        و{{ group.variants.length - 1 }} صيغة
                                        تانية
                                    </p>
                                </td>
                                <td
                                    class="px-5 py-3 align-top whitespace-nowrap tabular-nums"
                                >
                                    <span class="font-medium">{{
                                        group.asked
                                    }}</span>
                                    مرة
                                </td>
                                <td
                                    class="px-5 py-3 align-top whitespace-nowrap text-muted-foreground"
                                >
                                    {{
                                        group.users.length
                                            ? group.users.join('، ')
                                            : '—'
                                    }}
                                </td>
                                <td class="px-5 py-3 align-top">
                                    <span
                                        class="text-muted-foreground"
                                        data-test="unanswered-domains"
                                    >
                                        {{
                                            group.domains.length
                                                ? group.domains
                                                      .map(domainLabel)
                                                      .join('، ')
                                                : '—'
                                        }}
                                    </span>
                                    <span
                                        class="block text-xs text-muted-foreground"
                                    >
                                        {{ group.channels.join('، ') }}
                                    </span>
                                </td>
                                <td
                                    class="px-5 py-3 align-top whitespace-nowrap text-muted-foreground"
                                >
                                    {{ sinceLabel(group.lastAt) }}
                                </td>
                                <!--
                                    الزرار بيوقف انتشار الضغطة عشان
                                    السطر ما يفتحش ويتقفل معاه.
                                -->
                                <td class="px-5 py-3 align-top" @click.stop>
                                    <Button
                                        v-if="!filters.handled"
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        data-test="unanswered-handle"
                                        @click="markHandled(group.fingerprint)"
                                    >
                                        <Check class="size-4" />
                                        تم التعامل معاه
                                    </Button>
                                    <div v-else class="space-y-1">
                                        <p
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{ group.handledBy ?? '—' }}
                                            ·
                                            {{ sinceLabel(group.handledAt) }}
                                        </p>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            data-test="unanswered-undo"
                                            @click="
                                                markHandled(
                                                    group.fingerprint,
                                                    true,
                                                )
                                            "
                                        >
                                            <Undo2 class="size-4" />
                                            رجّعها للقايمة
                                        </Button>
                                    </div>
                                </td>
                            </tr>

                            <!-- التفاصيل: الصيغ اللي اتسألت بيها، وآخر رد -->
                            <tr
                                v-if="openGroup === group.fingerprint"
                                class="bg-muted/40"
                            >
                                <td colspan="6" class="px-5 py-4">
                                    <p
                                        class="text-xs font-medium text-muted-foreground"
                                    >
                                        اتسأل بالصيغ دي:
                                    </p>
                                    <ul
                                        class="mt-1 space-y-0.5 text-sm"
                                        data-test="unanswered-variants"
                                    >
                                        <li
                                            v-for="(
                                                variant, i
                                            ) in group.variants"
                                            :key="i"
                                        >
                                            — {{ variant }}
                                        </li>
                                    </ul>

                                    <p
                                        v-if="group.lastReply"
                                        class="mt-3 text-xs text-muted-foreground"
                                    >
                                        آخر رد: {{ group.lastReply }}
                                    </p>

                                    <p
                                        class="mt-3 text-xs text-muted-foreground"
                                    >
                                        أول مرة {{ sinceLabel(group.firstAt) }}
                                        ·
                                        {{ group.askers }} مستخدم
                                    </p>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <EmptyState
                v-else-if="filters.search"
                :icon="MessageCircleQuestionMark"
                title="مفيش سؤال بالبحث ده"
                description="جرّب كلمة تانية أو امسح البحث."
            />

            <EmptyState
                v-else-if="filters.handled"
                :icon="MessageCircleQuestionMark"
                title="لسه مفيش حاجة اتعامل معاها"
                description="أول ما تعلّم سؤال «تم التعامل معاه» هيبان هنا بتاريخه ومين عمله."
            />

            <EmptyState
                v-else
                :icon="MessageCircleQuestionMark"
                title="مفيش حاجة مستنية"
                description="إما المساعد جاوب على كل حاجة، أو كل اللي وقف قدامه اتعامل معاه."
            />
        </SectionCard>
    </div>
</template>
