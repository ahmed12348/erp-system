<?php

namespace App\Http\Controllers\Erp;

use App\Enums\ErpAbility;
use App\Http\Controllers\Controller;
use App\Services\UnansweredQuestionService;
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

        return Inertia::render('settings/Unanswered', [
            'groups' => $this->questions->groups($search),
            'totals' => $this->questions->totals(),
            'filters' => ['search' => $search],
            'breadcrumbs' => [
                ['title' => 'لوحة التحكم', 'href' => route('erp.dashboard')],
                ['title' => 'أسئلة ما اتجاوبتش', 'href' => route('unanswered.index')],
            ],
        ]);
    }
}
