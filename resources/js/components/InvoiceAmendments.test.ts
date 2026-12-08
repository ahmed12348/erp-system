import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { expect, test, vi } from 'vitest';

/**
 * أزرار التعديل والإلغاء وسجلها.
 *
 * اختبارات السيرفر بتتأكد إن الصلاحيات بتترفض، وده بيتأكد إن
 * **الزرار نفسه مابيظهرش** — المحاسب اللي شايف «إلغاء الفاتورة»
 * وبيدوس ويتقاله «ممنوع» تجربة سيئة حتى لو المنع شغّال.
 */

const abilities = { editConfirmedInvoice: true, cancelInvoice: true };

vi.mock('@inertiajs/vue3', () => ({
    router: { get: vi.fn() },
    useForm: () => ({ reason: '', processing: false, errors: {} }),
}));

vi.mock('@/composables/useAbilities', () => ({
    useAbilities: () => abilities,
}));

const { default: InvoiceAmendments } = await import('./InvoiceAmendments.vue');

const AMENDED = {
    count: 2,
    editable: true,
    blockedReason: null,
    history: [
        {
            event: 'amended',
            reason: 'الكمية اتكتبت غلط',
            user: 'أحمد',
            at: '2026-12-08 10:00:00',
            from: { total: 250, items: 1 },
            to: { total: 300, items: 2 },
        },
    ],
};

function render(amendments: object) {
    return renderToString(
        createSSRApp(InvoiceAmendments, {
            resource: 'sales',
            invoiceId: 1,
            number: 'S-2026-00001',
            amendments,
        }),
    );
}

test('العدّاد بيقول اتعدلت كام مرة', async () => {
    const html = await render(AMENDED);

    expect(html).toContain('اتعدلت 2 مرات');
    expect(html).toContain('تعديل');
    expect(html).toContain('إلغاء الفاتورة');
});

test('الفاتورة الممنوعة بتورّي السبب بدل الزرار', async () => {
    const html = await render({
        count: 0,
        editable: false,
        blockedReason: 'الفاتورة دي اتبعتت لمنظومة الفاتورة الإلكترونية.',
        history: [],
    });

    expect(html).toContain('منظومة');
    // الزرار اختفى — مفيش حاجة تتداس وترجع رفض
    expect(html).not.toContain('إلغاء الفاتورة');
});

/** المحاسب بيعدّل بس مابيلغيش — الزرار مالوش لازمة قدامه */
test('اللي مالوش صلاحية الإلغاء مابيشوفش زراره', async () => {
    abilities.cancelInvoice = false;

    const html = await render(AMENDED);

    expect(html).toContain('تعديل');
    expect(html).not.toContain('إلغاء الفاتورة');

    abilities.cancelInvoice = true;
});
