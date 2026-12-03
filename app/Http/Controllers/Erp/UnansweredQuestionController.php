<?php

namespace App\Http\Controllers\Erp;

use App\Enums\ErpAbility;
use App\Http\Controllers\Controller;
use App\Services\UnansweredQuestionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * شاشة «أسئلة ما اتجاوبتش» — للمدير لوحده.
 *
 * كل سؤال المساعد وقف قدامه، متجمّع بالمتشابه ومعاه عدّاد. السطر
 * اللي اتكرر 14 مرة هو الأداة اللي المفروض تتعمل بعد كده.
 *
 * للمدير لوحده زي سجل النشاط بالظبط: الصفحة فيها أسئلة الناس
 * بنصّها، فهي سجل على شغلهم مش إعداد.
 */
class UnansweredQuestionController extends Controller
{
    public function __construct(private readonly UnansweredQuestionService $questions) {}

    public function index(Request $request): Response
    {
        Gate::authorize(ErpAbility::ManageUsers->value);

        $search = $request->string('search')->trim()->value();
        // التبويب التاني تاريخ مش قايمة انتظار — بيتفتح بالطلب
        $handled = $request->boolean('handled');

        return Inertia::render('settings/Unanswered', [
            'groups' => $this->questions->groups($search, handled: $handled),
            'totals' => $this->questions->totals(),
            'filters' => ['search' => $search, 'handled' => $handled],
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'أسئلة ما اتجاوبتش', 'href' => route('unanswered.index')],
            ],
        ]);
    }

    /**
     * «تم التعامل معاه» — بيخبّي المجموعة من قايمة الانتظار.
     *
     * بالبصمة مش بالسطر: السؤال اللي اتسأل 14 مرة بيتشال مرة واحدة.
     * والسطور بتفضل في الجدول، فالتبويب التاني بيعرض «ده اتعمل إمتى
     * ومين عمله».
     */
    public function handle(Request $request): RedirectResponse
    {
        Gate::authorize(ErpAbility::ManageUsers->value);

        $data = $request->validate([
            'fingerprint' => ['required', 'string'],
            // الرجوع لقايمة الانتظار — لو حد علّم بالغلط
            'undo' => ['nullable', 'boolean'],
        ]);

        $undo = (bool) ($data['undo'] ?? false);

        $affected = $undo
            ? $this->questions->markPending($data['fingerprint'])
            : $this->questions->markHandled($data['fingerprint'], $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $affected === 0
                ? 'المجموعة دي اتغيّرت قبل ما توصلها.'
                : ($undo
                    ? 'رجعت لقايمة الانتظار.'
                    : 'اتعلّمت «تم التعامل معاه» وهتختفي من القايمة.'),
        ]);

        return back();
    }
}
