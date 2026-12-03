<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[Title('آخر السندات')]
#[Description('آخر عمليات الدفع والتحصيل: المبلغ، الطرف (تاجر أو مورد)، طريقة الدفع، التاريخ، والفاتورة المربوطة. دي الأداة الصح لأي سؤال عن فلوس اتدفعت أو اتحصّلت — «آخر عملية دفع»، «آخر تحصيل من فلان»، «مدفوعات الشهر ده». ينفع تفلتر بالنوع (داخل/خارج) أو بالطرف أو بطريقة الدفع أو بفترة. **ماتستعملش سجل النشاط للسؤال ده** — سجل النشاط بيقول مين سجّل السند، مش السند نفسه.')]
class RecentPayments extends Tool
{
    use FormatsErpData;

    private const TYPES = [
        Payment::TYPE_RECEIPT => 'تحصيلات من التجار',
        Payment::TYPE_DISBURSEMENT => 'مدفوعات للموردين',
        Payment::TYPE_EXPENSE => 'مصروفات',
    ];

    public function handle(Request $request): Response
    {
        $type = (string) $request->get('type');
        $party = trim((string) $request->get('party'));
        $method = (string) $request->get('method');
        $limit = (int) ($request->get('limit') ?: 10);

        $payments = Payment::query()
            ->with(['customer:id,name', 'supplier:id,name', 'invoice:id,number', 'user:id,name'])
            ->when(isset(self::TYPES[$type]), fn (Builder $query) => $query->where('type', $type))
            ->when(filled($party), fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner
                    ->whereHas('customer', fn (Builder $c) => $c->where('name', 'like', '%'.$party.'%'))
                    ->orWhereHas('supplier', fn (Builder $s) => $s->where('name', 'like', '%'.$party.'%'))
            ))
            ->when(
                in_array($method, PaymentService::METHODS, true),
                fn (Builder $query) => $query->where('method', $method)
            )
            ->when(filled($request->get('from')), fn (Builder $query) => $query->where(
                'date', '>=', Carbon::parse((string) $request->get('from'))->toDateString()
            ))
            // «أقل من بكرة» عشان اليوم الأخير يدخل على MySQL و SQLite
            ->when(filled($request->get('to')), fn (Builder $query) => $query->where(
                'date', '<', Carbon::parse((string) $request->get('to'))->addDay()->toDateString()
            ))
            ->latest('date')
            ->latest('id')
            ->limit($limit)
            ->get();

        if ($payments->isEmpty()) {
            return Response::text($this->nothing($type, $party));
        }

        $rows = $payments->map(fn (Payment $payment): array => [
            // رقم السند — اللي بيسأل «تفاصيل أكتر» محتاجه عشان يجيبها
            'سند رقم '.$payment->id,
            $payment->date->toDateString(),
            $this->directionOf($payment),
            $this->partyOf($payment),
            $this->money($payment->amount, $payment->currency),
            PaymentService::METHOD_LABELS[$payment->method] ?? $payment->method,
            $payment->invoice?->number ?? '—',
        ])->all();

        return Response::text(
            $this->heading($type, $party, $payments->count())."\n\n"
            .$this->table(
                ['السند', 'التاريخ', 'الاتجاه', 'الطرف', 'المبلغ', 'الطريقة', 'الفاتورة'],
                $rows
            )
            ."\n\nلتفاصيل سند بعينه (المستخدم اللي سجّله، الملاحظات، رصيد "
            .'الطرف) استعمل أداة تفاصيل السند برقمه.'
        );
    }

    /** داخل ولا خارج — ده أول حاجة بتتسأل على أي سند */
    private function directionOf(Payment $payment): string
    {
        return $payment->type === Payment::TYPE_RECEIPT ? 'تحصيل (داخل)' : 'دفع (خارج)';
    }

    /**
     * الطرف.
     *
     * المصروف مالوش طرف — بنقول كده صراحةً بدل شرطة، عشان اللي بيقرا
     * مايفتكرش إن الاسم ناقص من البيانات.
     */
    private function partyOf(Payment $payment): string
    {
        return $payment->customer?->name
            ?? $payment->supplier?->name
            ?? 'مصروف (مفيش طرف)';
    }

    private function heading(string $type, string $party, int $count): string
    {
        $label = self::TYPES[$type] ?? 'سندات الخزينة';

        return 'آخر '.$count.' من '.$label.($party !== '' ? " لـ «{$party}»" : '');
    }

    /**
     * مفيش نتايج — والجملة بتقول ليه بالظبط.
     *
     * «لسه مفيش سندات» غير «مفيش سندات لأحمد». اللي بيقرا الرد بيحوّله
     * لكلام للمستخدم، والفرق ده هو اللي بيمنعه يقول «مفيش بيانات» وخلاص.
     */
    private function nothing(string $type, string $party): string
    {
        $label = self::TYPES[$type] ?? 'سندات خزينة';

        return $party !== ''
            ? "مفيش {$label} لـ «{$party}»."
            : "لسه مفيش {$label} في السيستم.";
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()
                ->description('نوع السند: receipt تحصيل من تاجر، disbursement دفع لمورد، expense مصروف (الافتراضي: الكل).')
                ->enum([Payment::TYPE_RECEIPT, Payment::TYPE_DISBURSEMENT, Payment::TYPE_EXPENSE]),
            'party' => $schema->string()
                ->description('اسم التاجر أو المورد أو جزء منه — للفلترة على طرف واحد.'),
            'method' => $schema->string()
                ->description('طريقة الدفع: cash نقدي، bank تحويل بنكي، check شيك.')
                ->enum(PaymentService::METHODS),
            'from' => $schema->string()
                ->description('تاريخ البداية بصيغة YYYY-MM-DD (اختياري).'),
            'to' => $schema->string()
                ->description('تاريخ النهاية بصيغة YYYY-MM-DD (اختياري).'),
            'limit' => $schema->integer()
                ->description('عدد السندات اللي ترجع (الافتراضي 10).')
                ->min(1)
                ->max(50),
        ];
    }
}
