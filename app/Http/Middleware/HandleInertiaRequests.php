<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AiService;
use App\Services\IncomingOrderService;
use App\Services\InventoryService;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
                // دور المستخدم وصلاحياته — الواجهة بتخفي أزرار الإضافة والتعديل على أساسها
                'role' => $user?->erpRole()?->value,
                'can' => $user?->abilityFlags() ?? [
                    'manageMasterData' => false,
                    'quickAddProduct' => false,
                    'manageUsers' => false,
                ],
            ],
            // بيخفي زرار «اسأل السيستم» و«مسح فاتورة» لو المساعد مقفول أو
            // مفيش مفتاح API متظبّط — بدل ما المستخدم يضغط ويلاقي رسالة عطل
            'aiEnabled' => fn (): bool => $user !== null && app(AiService::class)->isEnabled(),
            /*
             * «مسح فاتورة» و«مسح طلب» — مفتاح لوحده فوق `aiEnabled`.
             *
             * «اسأل السيستم» مابيتأثرش بيه: المحادثة بتقرا أرقام
             * محسوبة، والمسح بيكتب مسودة من قراءة صورة.
             */
            'aiScanEnabled' => fn (): bool => $user !== null && app(AiService::class)->scanEnabled(),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // بيغذّي عدّاد الجرس في الشريط العلوي — lazy عشان ما يتحسبش لو مفيش مستخدم
            'lowStockCount' => fn () => $user ? app(InventoryService::class)->lowStockCount() : 0,
            /*
             * عدّاد «الطلبات الواردة الجديدة» جنب العنصر في القائمة.
             *
             * الورقة اللي محدش فتحها لسه — ودي الحاجة الوحيدة اللي
             * محتاجة تبان من بره الشاشة: الباقي حد ماسكه.
             */
            'incomingOrdersNew' => fn (): int => $user !== null
                ? app(IncomingOrderService::class)->newCount()
                : 0,
            /*
             * «فتح واتساب على» — بيتقرا في كل صفحة فيها زرار مشاركة،
             * فأرخص إنه ييجي مع الصفحة من إنه يتسأل عنه بنداء منفصل.
             */
            'whatsapp' => [
                'target' => $user?->whatsapp_target ?? User::WHATSAPP_APP,
                'direct' => fn (): bool => $user !== null
                    && app(WhatsAppService::class)->enabled(),
            ],
            'today' => now()->toDateString(),
            'currentTeam' => fn () => $user?->currentTeam ? $user->toUserTeam($user->currentTeam) : null,
            'teams' => fn () => $user?->toUserTeams(includeCurrent: true) ?? [],
        ];
    }
}
