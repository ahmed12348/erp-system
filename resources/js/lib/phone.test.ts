import { expect, test } from 'vitest';
import { whatsAppChatUrl, whatsAppShareUrl } from './phone';

/**
 * لينكات الواتساب.
 *
 * **زرار المشاركة الأساسي عمره ما بيحمل رقم.** ده مش تفصيلة شكلية:
 * أول ما رقم يدخل اللينك، واتساب بيفتح على «+20 10 01001001 مش على
 * واتساب» — رقم التاجر المسجّل غلط أو ناقص بيوقّف المشاركة كلها،
 * بينما اللي ضغط كان عايز يبعت للمحاسب أصلاً.
 *
 * الرقم مكانه في `whatsAppChatUrl` بس — ودي ورا «إرسال للتاجر» في
 * القايمة الصغيرة، يعني المستخدم طلب الطرف ده بالاسم.
 */

const TEXT = 'فاتورة S-2026-00001';

/** أي رقم تليفون في اللينك — سلسلة أرقام طويلة بره النص المرمّز */
function hasPhone(url: string): boolean {
    const [base, query = ''] = url.split('?');
    const params = new URLSearchParams(query);

    // الرقم بيدخل يا إما كـ `phone=` يا إما في المسار نفسه (`wa.me/201…`)
    return params.has('phone') || /\d{6,}/.test(base);
}

test('المشاركة على الكمبيوتر بإعداد التطبيق بتفتح التطبيق من غير رقم', () => {
    const url = whatsAppShareUrl(TEXT, 'app', false);

    expect(url).toBe(`whatsapp://send?text=${encodeURIComponent(TEXT)}`);
    expect(hasPhone(url)).toBe(false);
});

test('المشاركة على الكمبيوتر بإعداد الويب بتفتح واتساب ويب من غير رقم', () => {
    const url = whatsAppShareUrl(TEXT, 'web', false);

    expect(url).toBe(
        `https://web.whatsapp.com/send?text=${encodeURIComponent(TEXT)}`,
    );
    expect(hasPhone(url)).toBe(false);
});

test('المشاركة على الموبايل بترجع لواتساب من غير رقم', () => {
    for (const target of ['app', 'web'] as const) {
        const url = whatsAppShareUrl(TEXT, target, true);

        expect(url).toBe(`https://wa.me/?text=${encodeURIComponent(TEXT)}`);
        expect(hasPhone(url)).toBe(false);
    }
});

/** الرقم مكانه هنا بس — «إرسال للتاجر» بيطلب الطرف بالاسم */
test('لينك الشات لسه بياخد الرقم', () => {
    expect(hasPhone(whatsAppChatUrl('201012345678', TEXT, 'app', false))).toBe(
        true,
    );
    expect(hasPhone(whatsAppChatUrl('201012345678', TEXT, 'web', false))).toBe(
        true,
    );
});
