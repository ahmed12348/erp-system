import { renderToString } from 'vue/server-renderer';
import { createSSRApp } from 'vue';
import { expect, test } from 'vitest';
import ReportTable from './ReportTable.vue';

/**
 * الجدول بيترسم فعلاً.
 *
 * اختبارات السيرفر بتتأكد من الأرقام، بس مابتشغّلش القالب — غلطة
 * زي `row.suppliers` مكتوبة `row.supplier` بتعدّي منها كلها وتوقع
 * على الشاشة قدام المستخدم. ده بيشغّل القالب نفسه بالبيانات اللي
 * `PriceReportService` بترجّعها بالظبط.
 */

const LAST_PRICES = {
    rows: [
        {
            id: 1,
            sku: 'PIPE-1',
            name: 'ماسورة بلاستيك',
            unit: 'متر',
            traders: 1,
            suppliersCount: 1,
            lastSale: 150,
            lastPurchase: 200,
            parties: [
                {
                    type: 'sale',
                    partyId: 1,
                    party: 'وليد عبد العظيم',
                    price: 150,
                    currency: 'EGP',
                    priceEgp: 150,
                    quantity: 10,
                    date: '2026-12-01',
                    number: 'S-2026-00001',
                    invoiceId: 1,
                    link: '/sales/1',
                },
                {
                    type: 'purchase',
                    partyId: 2,
                    party: 'مورد تركي',
                    price: 4,
                    currency: 'USD',
                    priceEgp: 200,
                    quantity: 100,
                    date: '2026-11-20',
                    number: 'P-2026-00007',
                    invoiceId: 2,
                    link: '/purchases/2',
                },
            ],
        },
    ],
};

const SUPPLIER_PRICES = {
    rows: [
        {
            id: 1,
            sku: 'PIPE-1',
            name: 'ماسورة بلاستيك',
            unit: 'متر',
            cheapestName: 'مورد صيني',
            cheapestLanded: 210,
            spread: 10,
            estimated: true,
            suppliers: [
                {
                    id: 2,
                    name: 'مورد صيني',
                    currency: 'USD',
                    lastPrice: 4.2,
                    rate: 50,
                    landed: 210,
                    averageLanded: 210,
                    averagePrice: 4.2,
                    orders: 1,
                    quantity: 100,
                    estimated: false,
                    cheapest: true,
                    date: '2026-12-01',
                    number: 'P-2026-00008',
                    link: '/purchases/3',
                    purchases: [
                        {
                            date: '2026-12-01',
                            number: 'P-2026-00008',
                            invoiceId: 3,
                            link: '/purchases/3',
                            price: 4.2,
                            currency: 'USD',
                            rate: 50,
                            quantity: 100,
                            landed: 210,
                            estimated: false,
                        },
                    ],
                },
                {
                    id: 1,
                    name: 'مورد تركي',
                    currency: 'USD',
                    lastPrice: 4,
                    rate: 50,
                    landed: 220,
                    averageLanded: 220,
                    averagePrice: 4,
                    orders: 1,
                    quantity: 100,
                    estimated: true,
                    cheapest: false,
                    date: '2026-11-20',
                    number: 'P-2026-00007',
                    link: '/purchases/2',
                    purchases: [
                        {
                            date: '2026-11-20',
                            number: 'P-2026-00007',
                            invoiceId: 2,
                            link: '/purchases/2',
                            price: 4,
                            currency: 'USD',
                            rate: 50,
                            quantity: 100,
                            landed: 220,
                            estimated: true,
                        },
                    ],
                },
            ],
        },
    ],
};

function render(report: string, data: object, print = false) {
    return renderToString(createSSRApp(ReportTable, { report, data, print }));
}

test('آخر الأسعار بيرسم الصنف وتحته أطرافه', async () => {
    const html = await render('last_prices', LAST_PRICES);

    expect(html).toContain('ماسورة بلاستيك');
    expect(html).toContain('وليد عبد العظيم');
    expect(html).toContain('مورد تركي');
    // السعر بعملته والمقابل بالجنيه — الاتنين على السطر
    expect(html).toContain('$');
    expect(html).toContain('ج.م');
});

test('مقارنة الموردين بتعلّم الأرخص وبتحذّر من الرقم التقديري', async () => {
    const html = await render('supplier_prices', SUPPLIER_PRICES);

    expect(html).toContain('مورد صيني');
    expect(html).toContain('الأرخص');
    // الرقم الناقص لازم يتعلّم، وإلا بيتقارن كأنه كامل
    expect(html).toContain('تقديري');
});

/** الورقة المطبوعة مافيهاش روابط ولا أسهم فتح */
test('نسخة الطباعة بتترسم من غير روابط', async () => {
    const html = await render('supplier_prices', SUPPLIER_PRICES, true);

    expect(html).toContain('ماسورة بلاستيك');
    expect(html).not.toContain('<a ');
});
