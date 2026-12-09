<?php

/*
 * إعدادات التنبيهات.
 *
 * الأنواع والقنوات معرّفة هنا عشان إضافة تنبيه جديد (حد الائتمان،
 * البيع تحت التكلفة، المتأخرات) تبقى سطر في المصفوفة دي + كلاس
 * Notification — من غير migration ولا تعديل في الواجهة.
 */

return [
    /*
     * الأنواع المتاحة.
     *
     * `roles` = الأدوار اللي بتستقبل النوع ده افتراضيًا، والمستخدم
     * يقدر يقفله من شاشة إعدادات التنبيهات.
     */
    'types' => [
        'low_stock' => [
            'label' => 'صنف نزل تحت حد الطلب',
            'description' => 'أول ما رصيد صنف ينزل تحت الحد — مرة واحدة، مش مع كل بيعة.',
            'roles' => ['admin', 'accountant'],
            // الجرس والإيميل — الإيميل بيتخطى لوحده لو MAIL_ مش متظبّط
            'default' => ['database' => true, 'mail' => true],
        ],
        'out_of_stock' => [
            'label' => 'صنف خلص',
            'description' => 'لما الرصيد يوصل صفر.',
            'roles' => ['admin', 'accountant'],
            // الجرس والإيميل — الإيميل بيتخطى لوحده لو MAIL_ مش متظبّط
            'default' => ['database' => true, 'mail' => true],
        ],
        'below_cost' => [
            'label' => 'بيع تحت التكلفة',
            'description' => 'لما فاتورة بيع تتحفظ وفيها بند أرخص من متوسط تكلفته — ومعاها الخسارة بالجنيه.',
            // المندوب مش في القايمة عن قصد: هو اللي بيبيع، والتنبيه
            // ده مراجعة على البيعة مش إشعار ليها
            'roles' => ['admin', 'accountant'],
            'default' => ['database' => true, 'mail' => true],
        ],
        'invoice_amended' => [
            'label' => 'تعديل أو إلغاء فاتورة مؤكّدة',
            'description' => 'لما فاتورة مؤكّدة تتعدّل أو تتلغي — ومعاها السبب والإجمالي قبل وبعد.',
            /*
             * المدير لوحده. ده تنبيه **مراجعة**: المحاسب هو اللي
             * بيعدّل غالبًا، وتنبيه بيوصل لنفس اللي عمل الحركة
             * بيبقى ضوضاء مش رقابة.
             */
            'roles' => ['admin'],
            'default' => ['database' => true, 'mail' => true],
        ],
        'incoming_order' => [
            'label' => 'طلب وارد جديد',
            'description' => 'أول ما حد يرفع صورة طلب من تاجر — عشان اللي بيحضّر يشوفها وهي لسه طازة.',
            /*
             * **الأدوار هنا بتتظبّط من `.env`**، مش محفورة في الكود.
             *
             * مين بيحضّر الطلبات بيفرق من مكان لمكان: في محل المحاسب
             * هو اللي بيكتبها، وفي مكان تاني فيه مندوب مخصّص لده.
             * فبدل ما كل واحد يعدّل الملف، السطر ده بيتكتب في `.env`:
             * ERP_INCOMING_ORDER_ROLES=admin,accountant,sales
             *
             * والمستخدم الواحد يقدر يقفله عن نفسه من شاشة التنبيهات
             * زي أي نوع تاني — ده بيحدّد الأدوار، مش الأشخاص.
             */
            'roles' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('ERP_INCOMING_ORDER_ROLES', 'admin,accountant'))
            ))),
            'default' => ['database' => true, 'mail' => false],
        ],        'daily_digest' => [
            'label' => 'ملخّص النواقص اليومي',
            'description' => 'كل يوم 9 الصبح — كل الأصناف تحت حد الطلب في رسالة واحدة.',
            'roles' => ['admin', 'accountant'],
            // الجرس والإيميل — الإيميل بيتخطى لوحده لو MAIL_ مش متظبّط
            'default' => ['database' => true, 'mail' => true],
        ],
    ],

    /*
     * القنوات.
     *
     * **الجرس بس هو اللي شغّال من غير أي إعداد.** باقي القنوات بتتخفي
     * خالص من شاشة الإعدادات لحد ما مفاتيحها تتحط في `.env` — النظام
     * بيشتغل كامل من غير MAIL_ ولا VAPID_ ولا WHATSAPP_.
     *
     * `requires` بيقول إيه اللي لازم يكون متظبّط عشان القناة تظهر.
     */
    'channels' => [
        'database' => [
            'label' => 'داخل النظام',
            'description' => 'جرس التنبيهات في الشريط العلوي.',
            'requires' => null,
        ],
        'mail' => [
            'label' => 'إيميل',
            'description' => 'رسالة عربية على إيميل المستخدم.',
            'requires' => 'mail',
        ],
        'push' => [
            'label' => 'إشعار المتصفح',
            'description' => 'بيوصل حتى والنظام مقفول — محتاج إذن من المتصفح.',
            'requires' => 'push',
        ],
        'whatsapp' => [
            'label' => 'واتساب',
            'description' => 'رسالة على رقم الواتساب المسجّل.',
            'requires' => 'whatsapp',
        ],
    ],

    /* ميعاد الملخّص اليومي */
    'digest_at' => env('ERP_DIGEST_AT', '09:00'),

    /* Web Push — مفاتيح VAPID */
    'push' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', env('APP_URL')),
    ],

    /*
     * واتساب — Meta Cloud API الرسمي.
     *
     * مقفول لحد ما المفاتيح تتحط في .env. من غيرها القناة بتختفي من
     * الإعدادات وما بتتحاولش أصلاً.
     */
    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v21.0'),
        /*
         * قوالب الرسايل. واتساب مابيسمحش ببعت رسالة حرة لمستخدم
         * مابدأش محادثة في آخر 24 ساعة، فالتنبيهات لازم تبقى قوالب
         * معتمدة من Meta.
         */
        'templates' => [
            'low_stock' => env('WHATSAPP_TEMPLATE_LOW_STOCK', 'low_stock_alert'),
            'daily_digest' => env('WHATSAPP_TEMPLATE_DIGEST', 'daily_stock_digest'),
            /*
             * مشاركة مستند (طلب تحضير / فاتورة) مع التاجر.
             *
             * متغيّراته بالترتيب: اسم الشركة، نوع المستند ورقمه،
             * ولينك الـ PDF الموقّع.
             */
            'document' => env('WHATSAPP_TEMPLATE_DOCUMENT', 'document_share'),
        ],
        'language' => env('WHATSAPP_TEMPLATE_LANG', 'ar'),
    ],
];
