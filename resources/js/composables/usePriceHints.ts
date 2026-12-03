import { ref } from 'vue';
import { formatDateShort, formatMoney } from '@/lib/format';

/**
 * «آخر سعر» تحت سطر الفاتورة.
 *
 * السؤال اللي بيتسأل قبل كل سطر: «بعتله ده بكام المرة اللي فاتت؟».
 * من غير إجابة، اللي بيكتب الفاتورة بيفتح كشف التاجر في تاب تاني
 * ويدوّر بالعين، أو بيخمّن — والتخمين بيعمل سعرين مختلفين لنفس التاجر
 * على نفس الصنف في أسبوع.
 *
 * بيتجاب بنداء صغير وقت اختيار الصنف، مش مصفوفة بتتبعت مع الصفحة:
 * عشرين تاجر × خمسميت صنف يبقى عشرة آلاف سطر في كل فتحة، وأغلبهم
 * عمره ما هيتقرا.
 *
 * والنتيجة بتتكاش بمفتاح (نوع، صنف، طرف): نفس الصنف بيتختار ويتشال
 * ويترجع كذا مرة وإحنا بنكتب الفاتورة.
 */

export type PriceHint = {
    price: number;
    quantity: number;
    currency: string;
    priceEgp: number;
    date: string;
    number: string;
    invoiceId: number;
};

export type PriceHints = {
    /** آخر سعر مع التاجر أو المورد ده — null يعني عمره ما اتعامل */
    forParty: PriceHint | null;
    /** آخر سعر مع أي حد */
    anyone: PriceHint | null;
};

type Kind = 'sale' | 'purchase';

function keyOf(kind: Kind, productId: number, partyId: number | null): string {
    return `${kind}:${productId}:${partyId ?? 0}`;
}

export function usePriceHints(kind: Kind) {
    /** النتايج المحمّلة، بمفتاح (نوع، صنف، طرف) */
    const hints = ref(new Map<string, PriceHints>());

    /** اللي لسه بيتحمّل — عشان ما نكرّرش النداء لنفس المفتاح */
    const loading = ref(new Set<string>());

    async function load(
        productId: number | '',
        partyId: number | '' | null,
    ): Promise<void> {
        const product = Number(productId);
        const party =
            partyId === '' || partyId == null ? null : Number(partyId);

        if (!product) {
            return;
        }

        const key = keyOf(kind, product, party);

        if (hints.value.has(key) || loading.value.has(key)) {
            return;
        }

        loading.value.add(key);

        const query = new URLSearchParams({ type: kind });

        if (party !== null) {
            query.set(
                kind === 'purchase' ? 'supplier_id' : 'customer_id',
                String(party),
            );
        }

        try {
            const response = await fetch(
                `/products/${product}/price-hints?${query.toString()}`,
                { headers: { Accept: 'application/json' } },
            );

            if (!response.ok) {
                return;
            }

            const data = (await response.json()) as PriceHints;

            // Map جديدة عشان Vue يرصد التغيير
            hints.value = new Map(hints.value).set(key, {
                forParty: data.forParty ?? null,
                anyone: data.anyone ?? null,
            });
        } catch {
            /*
             * التلميح مش بيانات لازمة — لو النداء وقع (شبكة، تسجيل
             * خروج) السطر بيفضل فاضي والفورم بيشتغل عادي. مفيش داعي
             * نوقف المستخدم على حاجة مساعدة.
             */
        } finally {
            loading.value.delete(key);
        }
    }

    function hintsFor(
        productId: number | '',
        partyId: number | '' | null,
    ): PriceHints | null {
        const product = Number(productId);

        if (!product) {
            return null;
        }

        const party =
            partyId === '' || partyId == null ? null : Number(partyId);

        return hints.value.get(keyOf(kind, product, party)) ?? null;
    }

    return { load, hintsFor };
}

/** «آخر بيع للتاجر ده: 20 ج.م بتاريخ 3/12/2026» */
export function partyHintLabel(
    kind: Kind,
    hint: PriceHint | null,
    hasParty: boolean,
): string | null {
    if (!hasParty) {
        return null;
    }

    const what =
        kind === 'purchase' ? 'آخر شراء من المورد ده' : 'آخر بيع للتاجر ده';

    if (!hint) {
        return kind === 'purchase'
            ? 'لم يتم الشراء منه من قبل'
            : 'لم يتم البيع له من قبل';
    }

    return (
        `${what}: ${formatMoney(hint.price, hint.currency, 2)}` +
        ` بتاريخ ${formatDateShort(hint.date)}`
    );
}

/** «آخر سعر بيع لأي تاجر: 22 ج.م» — الصف التاني من التلميح */
export function anyoneHintLabel(
    kind: Kind,
    hint: PriceHint | null,
): string | null {
    if (!hint) {
        return null;
    }

    const what =
        kind === 'purchase' ? 'آخر سعر شراء من أي مورد' : 'آخر سعر بيع لأي تاجر';

    return (
        `${what}: ${formatMoney(hint.price, hint.currency, 2)}` +
        ` (${hint.number} — ${formatDateShort(hint.date)})`
    );
}
