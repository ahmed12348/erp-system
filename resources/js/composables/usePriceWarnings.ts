import { computed, type ComputedRef } from 'vue';
import { formatMoney } from '@/lib/format';

/**
 * تحذيرات سعر البيع على بنود الفاتورة.
 *
 * درجتين عن قصد:
 *
 *  - **أصفر**: السعر تحت سعر الجملة. ده مش غلط — التاجر الكبير بياخد
 *    أرخص — بس يستاهل نظرة.
 *  - **أحمر**: السعر تحت **متوسط التكلفة المرجّح**. دي بيعة بالخسارة،
 *    والتحذير بيقول الخسارة بكام بالظبط.
 *
 * المقارنة على **الصافي بعد خصم البند**، مش على السعر المكتوب: البند
 * اللي سعره فوق التكلفة وخصمه بينزّله تحتها لسه بيع بالخسارة.
 *
 * والمقارنة بالمتوسط مش بآخر سعر شراء: شحنة واحدة غالية كانت هتخلّي
 * نص الفواتير تطلع حمرا والبضاعة اللي بتتباع معظمها من شحنة أرخص —
 * وتحذير بيرن كل يوم محدش بيبصّله.
 *
 * نفس الحساب بيشتغل على السيرفر في `BelowCostService` — الفورم بيحذّر،
 * والسيرفر بيسجّل وبينبّه.
 */

export type PricedProduct = {
    id: number;
    name: string;
    wholesalePrice: number | null;
    averageCost: number;
};

export type PricedLine = {
    product_id: number | '';
    quantity: number | string;
    unit_price: number | string;
    discount: number | string;
};

export type PriceWarning = {
    level: 'below-cost' | 'below-wholesale';
    /** الصافي للوحدة بعد خصم البند */
    price: number;
    /** الحد اللي اتكسر — التكلفة أو سعر الجملة */
    threshold: number;
    /** الخسارة على البند كله — للأحمر بس */
    loss: number;
    name: string;
    message: string;
};

/** الصافي للوحدة بعد خصم البند — ده الرقم اللي بيتقارن */
function netUnitPrice(line: PricedLine): number | null {
    const quantity = Number(line.quantity || 0);

    if (quantity <= 0) {
        return null;
    }

    const gross = quantity * Number(line.unit_price || 0);
    const net = gross - Number(line.discount || 0);

    return net / quantity;
}

export function warningFor(
    line: PricedLine,
    product: PricedProduct | undefined,
): PriceWarning | null {
    if (!product) {
        return null;
    }

    const price = netUnitPrice(line);

    if (price === null) {
        return null;
    }

    /*
     * الصنف اللي متوسطه صفر لسه ماوصلتش له تكلفة (اتسجّل بالإيد
     * ومادخلش بفاتورة شراء) — أي سعر هيبان فوق الصفر فالتحذير مالوش
     * معنى.
     */
    const cost = product.averageCost;

    // هامش قرش: التقريب مايعملش تحذير على بيعة بسعر التكلفة بالظبط
    if (cost > 0 && price + 0.005 < cost) {
        const loss = (cost - price) * Number(line.quantity || 0);

        return {
            level: 'below-cost',
            price,
            threshold: cost,
            loss,
            name: product.name,
            message:
                `السعر ${formatMoney(price, 'EGP', 2)} تحت متوسط التكلفة ` +
                `${formatMoney(cost, 'EGP', 2)} — خسارة ${formatMoney(loss, 'EGP', 2)}`,
        };
    }

    const wholesale = product.wholesalePrice;

    if (wholesale !== null && wholesale > 0 && price + 0.005 < wholesale) {
        return {
            level: 'below-wholesale',
            price,
            threshold: wholesale,
            loss: 0,
            name: product.name,
            message:
                `السعر ${formatMoney(price, 'EGP', 2)} تحت سعر الجملة ` +
                `${formatMoney(wholesale, 'EGP', 2)}`,
        };
    }

    return null;
}

/**
 * تحذيرات كل السطور، مفهرسة برقم السطر.
 *
 * `products` بتتبعت كـ Map عشان الشاشة تبني فهرس واحد بدل ما تدوّر في
 * الكتالوج لكل سطر في كل إعادة رسم.
 */
export function usePriceWarnings(
    lines: () => PricedLine[],
    products: () => Map<number, PricedProduct>,
): {
    warnings: ComputedRef<Map<number, PriceWarning>>;
    belowCost: ComputedRef<PriceWarning[]>;
    totalLoss: ComputedRef<number>;
} {
    const warnings = computed(() => {
        const found = new Map<number, PriceWarning>();

        lines().forEach((line, index) => {
            const warning = warningFor(
                line,
                products().get(Number(line.product_id)),
            );

            if (warning) {
                found.set(index, warning);
            }
        });

        return found;
    });

    const belowCost = computed(() =>
        [...warnings.value.values()].filter(
            (warning) => warning.level === 'below-cost',
        ),
    );

    const totalLoss = computed(() =>
        belowCost.value.reduce((sum, warning) => sum + warning.loss, 0),
    );

    return { warnings, belowCost, totalLoss };
}

/**
 * نص السؤال قبل الحفظ.
 *
 * بيتقال فيه الأصناف والخسارة بالأرقام — «في بنود تحت التكلفة، تمام؟»
 * سؤال محدش بيقراه، وكل الناس بتدوس «تمام».
 */
export function belowCostConfirmation(
    warnings: PriceWarning[],
    loss: number,
): string {
    const items = warnings
        .map((warning) => `• ${warning.name}: ${warning.message}`)
        .join('\n');

    return (
        `الفاتورة دي فيها بيع تحت التكلفة بإجمالي خسارة ${formatMoney(loss, 'EGP', 2)}:\n\n` +
        `${items}\n\n` +
        'الحفظ هيتسجّل في سجل النشاط وهيوصل تنبيه للمدير. تكمّل؟'
    );
}
