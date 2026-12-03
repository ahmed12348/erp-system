<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\FormatsErpData;
use App\Models\Payment;
use App\Services\CustomerService;
use App\Services\PaymentService;
use App\Services\SupplierService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[Title('تفاصيل سند')]
#[Description('تفاصيل سند دفع أو تحصيل كاملة: المبلغ والعملة، الطرف ورقم تليفونه ورصيده، طريقة الدفع، التاريخ، الفاتورة المربوطة، المستخدم اللي سجّله، والمرجع والملاحظات. بتشتغل برقم السند، ولو مابعتّش رقم بترجّع آخر سند. دي الأداة اللي بترد على «هات تفاصيل أكتر» بعد سؤال عن دفع.')]
class PaymentDetails extends Tool
{
    use FormatsErpData;

    private const TYPES = [
        Payment::TYPE_RECEIPT => 'سند تحصيل من تاجر',
        Payment::TYPE_DISBURSEMENT => 'سند دفع لمورد',
        Payment::TYPE_EXPENSE => 'سند مصروف',
    ];

    public function __construct(
        private readonly CustomerService $customers,
        private readonly SupplierService $suppliers,
    ) {}

    public function handle(Request $request): Response
    {
        $id = (int) $request->get('id');
        $reference = trim((string) $request->get('reference'));
        $type = (string) $request->get('type');

        $payment = $this->find($id, $reference, isset(self::TYPES[$type]) ? $type : null);

        if (! $payment) {
            if ($id > 0) {
                return Response::text("مفيش سند رقم {$id}.");
            }

            if ($reference !== '') {
                return Response::text("مفيش سند مرجعه يشبه «{$reference}».");
            }

            return Response::text('لسه مفيش سندات خزينة في السيستم.');
        }

        $lines = [
            (self::TYPES[$payment->type] ?? 'سند').' رقم '.$payment->id,
            'التاريخ: '.$payment->date->toDateString(),
            'المبلغ: '.$this->money($payment->amount, $payment->currency),
            'الطريقة: '.(PaymentService::METHOD_LABELS[$payment->method] ?? $payment->method),
        ];

        if ($payment->currency !== 'EGP') {
            $lines[] = 'سعر الصرف: '.(float) $payment->exchange_rate
                .' · بالجنيه: '.$this->money((float) $payment->amount * (float) $payment->exchange_rate);
        }

        $lines = [...$lines, ...$this->partyLines($payment)];

        $lines[] = 'الفاتورة المربوطة: '.($payment->invoice?->number ?? 'مش مربوط بفاتورة');
        $lines[] = 'سجّله: '.($payment->user?->name ?? '—');
        $lines[] = 'المرجع: '.($payment->reference ?? '—');
        $lines[] = 'ملاحظات: '.($payment->notes ?? '—');

        return Response::text(implode("\n", $lines));
    }

    /**
     * بيانات الطرف — ومعاها تليفونه ورصيده.
     *
     * التليفون هنا عن قصد: «هات رقمه أكلمه» هو السؤال اللي بييجي ورا
     * «مين دفع» على طول، والرقم المقصود هو **رقم التاجر أو المورد**
     * مش رقم الموظف اللي سجّل السند.
     *
     * @return array<int, string>
     */
    private function partyLines(Payment $payment): array
    {
        $customer = $payment->customer;
        $supplier = $payment->supplier;

        if ($customer !== null) {
            return [
                'التاجر: '.$customer->name,
                'تليفون التاجر: '.($customer->phone ?? 'مش مسجّل'),
                'المحافظة: '.($customer->city ?? '—'),
                'رصيد التاجر دلوقتي: '.$this->money($this->customers->balanceFor($customer)),
            ];
        }

        if ($supplier !== null) {
            return [
                'المورد: '.$supplier->name,
                'تليفون المورد: '.($supplier->phone ?? 'مش مسجّل'),
                'البلد: '.($supplier->country ?? '—'),
                'المستحق للمورد دلوقتي: '
                    .$this->money($this->suppliers->summary($supplier)['balance'], $supplier->currency),
            ];
        }

        return [
            'الطرف: مصروف — مالوش تاجر ولا مورد',
            'بند المصروف: '.($payment->expense?->category?->name ?? '—'),
        ];
    }

    private function find(int $id, string $reference, ?string $type): ?Payment
    {
        $query = Payment::query()->with([
            'customer:id,name,phone,city',
            'supplier:id,name,phone,country,currency,opening_balance',
            'invoice:id,number',
            'user:id,name',
            'expense:id,number,expense_category_id',
            'expense.category:id,name',
        ]);

        if ($id > 0) {
            return $query->find($id);
        }

        if ($reference !== '') {
            return $query->where('reference', 'like', '%'.$reference.'%')
                ->latest('date')
                ->latest('id')
                ->first();
        }

        // مفيش رقم ولا مرجع — «آخر عملية دفع» بالظبط
        return $query
            ->when($type !== null, fn (Builder $inner) => $inner->where('type', $type))
            ->latest('date')
            ->latest('id')
            ->first();
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('رقم السند زي ما بيظهر في قايمة السندات. سيبه فاضي عشان تجيب آخر سند.')
                ->min(1),
            'reference' => $schema->string()
                ->description('مرجع السند أو جزء منه (رقم شيك أو رقم تحويل) — بديل عن رقم السند.'),
            'type' => $schema->string()
                ->description('لما مابتبعتش رقم: نوع آخر سند تجيبه — receipt تحصيل، disbursement دفع لمورد، expense مصروف (الافتراضي: أي نوع).')
                ->enum([Payment::TYPE_RECEIPT, Payment::TYPE_DISBURSEMENT, Payment::TYPE_EXPENSE]),
        ];
    }
}
