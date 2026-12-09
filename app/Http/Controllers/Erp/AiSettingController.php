<?php

namespace App\Http\Controllers\Erp;

use App\Enums\ErpAbility;
use App\Http\Controllers\Controller;
use App\Services\AiService;
use App\Services\AppSettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * إعدادات المساعد — للمدير لوحده.
 *
 * مفتاح واحد دلوقتي: قراءة الصور. مقفول افتراضيًا، والمدير بيفتحه لما
 * يبقى جاهز — من غير ما يستنى deploy أو يعدّل `.env` على السيرفر.
 */
class AiSettingController extends Controller
{
    public function __construct(private readonly AppSettingService $settings) {}

    public function edit(): Response
    {
        Gate::authorize(ErpAbility::ManageUsers->value);

        $ai = app(AiService::class);

        return Inertia::render('settings/Ai', [
            'scanEnabled' => $this->settings->bool(
                AiService::SCAN_SETTING,
                (bool) config('ai.scan_enabled'),
            ),
            /*
             * المساعد كله مقفول من `.env`؟ يبقى المفتاح ده مالوش أثر.
             * بنقول كده صريح بدل ما المدير يفتحه ويستنى الزرار يظهر
             * وما يظهرش.
             */
            'assistantEnabled' => $ai->isEnabled(),
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'إعدادات المساعد', 'href' => route('ai-settings.edit')],
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize(ErpAbility::ManageUsers->value);

        $validated = $request->validate([
            'scan_enabled' => ['required', 'boolean'],
        ]);

        $this->settings->put(AiService::SCAN_SETTING, $validated['scan_enabled']);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $validated['scan_enabled']
                ? 'اتفتحت قراءة الصور — زراير «مسح فاتورة» و«مسح طلب» ظهرت.'
                : 'اتقفلت قراءة الصور. المسودات القديمة زي ما هي بتتفتح عادي.',
        ]);

        return back();
    }
}
