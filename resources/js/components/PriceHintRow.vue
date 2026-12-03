<script setup lang="ts">
import { computed } from 'vue';
import {
    anyoneHintLabel,
    partyHintLabel,
    type PriceHints,
} from '@/composables/usePriceHints';

/**
 * سطر «آخر سعر» تحت خانة السعر.
 *
 * سطرين: آخر سعر مع الطرف ده (ده اللي بيحكم المفاوضة — التاجر
 * بيفتكر آخر سعر أخده)، وآخر سعر مع أي حد (شبكة أمان لما الطرف
 * جديد، وبيوضّح إن السعر اللي اتأخذ كان استثناء).
 *
 * الضغط على السطر بيملا الخانة. ده أهم حتة فيه: التلميح اللي لازم
 * المستخدم يقراه ويكتبه بإيده بيتقرا مرة واتنين وبعدين بيتجاهل.
 */
const props = defineProps<{
    hints: PriceHints | null;
    kind: 'sale' | 'purchase';
    /** فيه طرف مختار؟ من غيره السطر الأول مالوش معنى */
    hasParty: boolean;
}>();

const emit = defineEmits<{ pick: [price: number] }>();

const partyLabel = computed(() =>
    partyHintLabel(props.kind, props.hints?.forParty ?? null, props.hasParty),
);

const anyoneLabel = computed(() =>
    anyoneHintLabel(props.kind, props.hints?.anyone ?? null),
);

/*
 * السطر التاني بيختفي لما يكون نفس الفاتورة بتاعت السطر الأول —
 * تكرار نفس الرقم مرتين بيخلّي الاتنين يتجاهلوا.
 */
const showAnyone = computed(
    () =>
        anyoneLabel.value !== null &&
        props.hints?.anyone?.invoiceId !== props.hints?.forParty?.invoiceId,
);
</script>

<template>
    <div v-if="partyLabel || showAnyone" class="mt-1 space-y-0.5">
        <button
            v-if="partyLabel"
            type="button"
            class="block text-start text-xs text-muted-foreground transition-colors"
            :class="
                hints?.forParty
                    ? 'hover:text-primary hover:underline'
                    : 'cursor-default'
            "
            :disabled="!hints?.forParty"
            data-test="price-hint-party"
            @click="hints?.forParty && emit('pick', hints.forParty.price)"
        >
            {{ partyLabel }}
        </button>

        <button
            v-if="showAnyone"
            type="button"
            class="block text-start text-xs text-muted-foreground transition-colors hover:text-primary hover:underline"
            data-test="price-hint-anyone"
            @click="hints?.anyone && emit('pick', hints.anyone.price)"
        >
            {{ anyoneLabel }}
        </button>
    </div>
</template>
