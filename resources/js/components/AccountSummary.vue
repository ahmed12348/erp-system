<script setup lang="ts">
import { computed } from 'vue';
import { formatMoney } from '@/lib/format';

/**
 * ملخّص حساب الطرف وقت المستند ده.
 *
 *     الرصيد السابق
 *     قيمة الفاتورة
 *     المدفوع عند الفاتورة
 *     إجمالي المستحق
 *
 * مكوّن واحد للشاشة وللطباعة: الأرقام اللي التاجر بيشوفها على
 * الورقة لازم تكون نفسها اللي الموظف شايفها على الشاشة، وحرفيًا
 * نفس الحساب — مش نسختين بتفرقوا مع أول تعديل.
 *
 * الرقم السالب بيتعرض بقيمته المطلقة مع «لصالح التاجر». السالب
 * المجرّد على ورقة بيتقرا على إنه غلطة طبع.
 */
export type Summary = {
    previous: number;
    value: number;
    paid: number;
    due: number;
    currency: string;
    party: string;
    isReturn: boolean;
};

const props = defineProps<{
    summary: Summary;
    /** «التاجر» أو «المورد» */
    partyLabel?: string;
    /** نسخة الطباعة: من غير ألوان ولا خلفيات */
    print?: boolean;
}>();

const label = computed(() => props.partyLabel ?? 'التاجر');

const rows = computed(() => {
    const out = [
        { label: 'الرصيد السابق', value: props.summary.previous, sign: '' },
        {
            label: props.summary.isReturn ? 'قيمة المرتجع' : 'قيمة الفاتورة',
            value: props.summary.value,
            sign: props.summary.isReturn ? '−' : '',
        },
    ];

    // سطر المدفوع بيختفي لما يكون صفر — سطر بصفر بيشغل مكان من غير ما يقول حاجة
    if (props.summary.paid > 0) {
        out.push({
            label: props.summary.isReturn
                ? 'المدفوع عند المرتجع'
                : 'المدفوع عند الفاتورة',
            value: props.summary.paid,
            sign: '−',
        });
    }

    return out;
});

const dueLabel = computed(() =>
    props.summary.isReturn ? 'الرصيد بعد المرتجع' : 'إجمالي المستحق',
);

function amount(value: number): string {
    return formatMoney(Math.abs(value), props.summary.currency);
}
</script>

<template>
    <dl
        class="space-y-1 text-sm"
        :class="
            print
                ? 'w-72 border border-neutral-400 p-3'
                : 'rounded-lg border border-border bg-muted/30 p-4'
        "
        data-test="account-summary"
    >
        <div
            class="mb-1.5 border-b pb-1.5 text-xs font-medium"
            :class="
                print
                    ? 'border-neutral-300'
                    : 'border-border text-muted-foreground'
            "
        >
            ملخّص حساب {{ label }}: {{ summary.party }}
        </div>

        <div
            v-for="row in rows"
            :key="row.label"
            class="flex justify-between gap-4"
        >
            <dt :class="print ? 'text-neutral-600' : 'text-muted-foreground'">
                {{ row.label }}
            </dt>
            <dd class="tabular-nums">
                <span v-if="row.sign">{{ row.sign }} </span>
                {{ amount(row.value) }}
                <span
                    v-if="row.value < 0"
                    class="text-xs"
                    :class="print ? 'text-neutral-600' : 'text-status-good'"
                >
                    لصالح {{ label }}
                </span>
            </dd>
        </div>

        <div
            class="flex justify-between gap-4 pt-1.5 text-base font-bold"
            :class="
                print
                    ? 'border-t-2 border-neutral-800'
                    : 'border-t border-border'
            "
            data-test="account-due"
        >
            <dt>{{ dueLabel }}</dt>
            <dd class="tabular-nums">
                {{ amount(summary.due) }}
                <span
                    v-if="summary.due < 0"
                    class="text-xs font-normal"
                    :class="print ? 'text-neutral-600' : 'text-status-good'"
                >
                    لصالح {{ label }}
                </span>
            </dd>
        </div>
    </dl>
</template>
