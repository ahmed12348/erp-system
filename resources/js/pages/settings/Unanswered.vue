<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { MessageCircleQuestionMark } from '@lucide/vue';
import { watchDebounced } from '@vueuse/core';
import { ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import SectionCard from '@/components/SectionCard.vue';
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
};

const props = defineProps<{
    groups: Group[];
    totals: { questions: number; groups: number };
    filters: { search: string | null };
    breadcrumbs: BreadcrumbItem[];
}>();

defineOptions({
    layout: (page: { breadcrumbs: BreadcrumbItem[] }) => ({
        breadcrumbs: page.breadcrumbs,
    }),
});

const search = ref(props.filters.search ?? '');

watchDebounced(
    search,
    (value) => {
        router.get(
            '/settings/unanswered',
            value.trim() === '' ? {} : { search: value.trim() },
            { preserveState: true, replace: true, preserveScroll: true },
        );
    },
    { debounce: 400 },
);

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
                    <p class="text-sm text-muted-foreground">
                        <span class="font-medium text-foreground">{{
                            totals.groups
                        }}</span>
                        سؤال مختلف ·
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
                            </tr>

                            <!-- التفاصيل: الصيغ اللي اتسألت بيها، وآخر رد -->
                            <tr
                                v-if="openGroup === group.fingerprint"
                                class="bg-muted/40"
                            >
                                <td colspan="5" class="px-5 py-4">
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
                v-else
                :icon="MessageCircleQuestionMark"
                title="المساعد جاوب على كل حاجة"
                description="مفيش سؤال وقف قدامه لحد دلوقتي — أول ما يحصل هيبان هنا."
            />
        </SectionCard>
    </div>
</template>
