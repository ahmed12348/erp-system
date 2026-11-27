{{--
    فاتورة / مرتجع — تخطيط مستند، مش جدول عام.

    الفرق عن `pdf.table`: ده مستند بيروح للتاجر، فمحتاج صندوق بيانات
    الفاتورة وصندوق بيانات الطرف والإجماليات تحت الجدول في صندوق —
    مش صف أخير في جدول بيتقرا كأنه بند زيادة.

    الترويسة والتذييل جايين من `pdf.layout`، فبيتكرّروا على كل صفحة
    وترقيم «صفحة س من ص» بيشتغل لوحده.
--}}
@extends('pdf.layout')

@php
    $isReturn = $invoice['isReturn'] ?? false;
    $currency = $invoice['currency'] ?? 'EGP';
@endphp

@section('content')

    <style>
        /* صندوقين جنب بعض: بيانات المستند وبيانات الطرف */
        .boxes { width: 100%; border-collapse: separate; border-spacing: 6pt 0; margin-top: 10pt; }
        .boxes > tbody > tr > td { width: 50%; vertical-align: top; border: none; padding: 0; }

        .box {
            border: 0.6pt solid #ced4da;
            border-radius: 2pt;
            padding: 6pt 8pt;
        }

        .box-title {
            font-weight: 700;
            font-size: 9pt;
            color: #495057;
            border-bottom: 0.4pt solid #dee2e6;
            padding-bottom: 3pt;
            margin-bottom: 4pt;
        }

        .box table { margin: 0; }
        .box td { border: none; padding: 1.5pt 0; font-size: 9pt; }
        .box td.label { color: #6c757d; width: 38%; }

        /* جدول البنود */
        .items { margin-top: 10pt; }
        .items th { font-size: 8.5pt; padding: 4.5pt 5pt; }
        .items td { font-size: 9pt; padding: 4pt 5pt; }
        .items th.idx, .items td.idx { width: 20pt; text-align: center; }
        .items tbody tr:nth-child(even) td { background: #fbfcfd; }

        /* الإجماليات: صندوق على الشمال تحت الجدول */
        .totals-wrap { width: 100%; margin-top: 8pt; border-collapse: collapse; }
        .totals-wrap > tbody > tr > td { border: none; padding: 0; vertical-align: top; }

        .totals { width: 220pt; border: 0.6pt solid #ced4da; border-radius: 2pt; }
        .totals td { border: none; padding: 3pt 8pt; font-size: 9.5pt; }
        .totals tr.grand td {
            font-weight: 700;
            font-size: 11pt;
            background: #f1f3f5;
            border-top: 0.8pt solid #adb5bd;
        }

        /* ملخّص الحساب */
        .account { width: 100%; margin-top: 10pt; border: 0.6pt solid #ced4da; border-radius: 2pt; }
        .account td { border: none; padding: 4pt 8pt; font-size: 9.5pt; }
        .account tr.head td {
            font-weight: 700;
            font-size: 9pt;
            color: #495057;
            background: #f8f9fa;
            border-bottom: 0.4pt solid #dee2e6;
        }
        .account tr.due td {
            font-weight: 700;
            font-size: 10.5pt;
            background: #f1f3f5;
            border-top: 0.8pt solid #adb5bd;
        }
        .favour { font-size: 8pt; color: #2b8a3e; font-weight: 400; }

        /* التوقيعات */
        .signatures { width: 100%; margin-top: 26pt; border-collapse: collapse; }
        .signatures td {
            border: none;
            padding: 0 10pt;
            text-align: center;
            font-size: 9pt;
            color: #495057;
        }
        .sign-line { border-top: 0.6pt solid #adb5bd; margin-top: 26pt; padding-top: 3pt; }

        .notes {
            margin-top: 10pt;
            padding: 5pt 8pt;
            background: #f8f9fa;
            border-right: 2pt solid #ced4da;
            font-size: 9pt;
        }
    </style>

    {{-- ── صندوق الفاتورة وصندوق الطرف ───────────────────────── --}}
    <table class="boxes">
        <tr>
            <td>
                <div class="box">
                    <div class="box-title">بيانات {{ $isReturn ? 'المرتجع' : 'الفاتورة' }}</div>
                    <table>
                        <tr>
                            <td class="label">رقم المستند</td>
                            <td class="num"><strong>{{ $invoice['number'] }}</strong></td>
                        </tr>
                        <tr>
                            <td class="label">التاريخ</td>
                            <td class="num">{{ $invoice['date'] }}</td>
                        </tr>
                        @if (! empty($invoice['dueDate']))
                            <tr>
                                <td class="label">تاريخ الاستحقاق</td>
                                <td class="num">{{ $invoice['dueDate'] }}</td>
                            </tr>
                        @endif
                        @if (! empty($invoice['warehouse']))
                            <tr>
                                <td class="label">المخزن</td>
                                <td>{{ $invoice['warehouse'] }}</td>
                            </tr>
                        @endif
                        @if (! empty($invoice['salesRep']))
                            <tr>
                                <td class="label">المندوب</td>
                                <td>{{ $invoice['salesRep'] }}</td>
                            </tr>
                        @endif
                        @if (! empty($invoice['original']))
                            <tr>
                                <td class="label">على فاتورة</td>
                                <td class="num">{{ $invoice['original'] }}</td>
                            </tr>
                        @endif
                    </table>
                </div>
            </td>
            <td>
                <div class="box">
                    <div class="box-title">بيانات {{ $invoice['partyLabel'] }}</div>
                    <table>
                        <tr>
                            <td class="label">الاسم</td>
                            <td><strong>{{ $invoice['party']['name'] ?? '—' }}</strong></td>
                        </tr>
                        @if (! empty($invoice['party']['phone']))
                            <tr>
                                <td class="label">التليفون</td>
                                <td class="num">{{ $invoice['party']['phone'] }}</td>
                            </tr>
                        @endif
                        @if (! empty($invoice['party']['address']))
                            <tr>
                                <td class="label">العنوان</td>
                                <td>{{ $invoice['party']['address'] }}</td>
                            </tr>
                        @endif
                        @if (! empty($invoice['party']['taxNumber']))
                            <tr>
                                <td class="label">الرقم الضريبي</td>
                                <td class="num">{{ $invoice['party']['taxNumber'] }}</td>
                            </tr>
                        @endif
                    </table>
                </div>
            </td>
        </tr>
    </table>

    {{-- ── البنود ────────────────────────────────────────────── --}}
    <table class="items">
        <thead>
            <tr>
                <th class="idx">م</th>
                <th>الكود</th>
                <th>الصنف</th>
                <th>الوحدة</th>
                <th class="num">الكمية</th>
                <th class="num">السعر</th>
                <th class="num">الخصم</th>
                <th class="num">الإجمالي</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($invoice['items'] as $index => $item)
                <tr>
                    <td class="idx">{{ $index + 1 }}</td>
                    <td class="num">{{ $item['sku'] ?? '—' }}</td>
                    <td>{{ $item['name'] ?? '—' }}</td>
                    <td>{{ $item['unit'] ?? '—' }}</td>
                    <td class="num">{{ $item['quantity'] }}</td>
                    <td class="num">{{ $item['unitPrice'] }}</td>
                    <td class="num">{{ $item['discount'] }}</td>
                    <td class="num">{{ $item['total'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    {{-- ── الإجماليات في صندوق تحت الجدول ────────────────────── --}}
    <table class="totals-wrap">
        <tr>
            <td></td>
            <td style="width: 220pt;">
                <table class="totals">
                    @foreach ($invoice['totals'] as $label => $value)
                        <tr class="{{ $loop->last ? 'grand' : '' }}">
                            <td>{{ $label }}</td>
                            <td class="num" style="text-align: left;">{{ $value }}</td>
                        </tr>
                    @endforeach
                </table>
            </td>
        </tr>
    </table>

    {{-- ── ملخّص الحساب — بيختفي لو الإعداد مقفول ────────────── --}}
    @if (! empty($summary))
        <table class="account">
            <tr class="head">
                <td colspan="2">ملخّص حساب {{ $invoice['partyLabel'] }}: {{ $summary['party'] }}</td>
            </tr>
            <tr>
                <td>الرصيد السابق</td>
                <td class="num" style="text-align: left;">
                    {{ $summary['previousText'] }}
                    @if ($summary['previous'] < 0)
                        <span class="favour">لصالح {{ $invoice['partyLabel'] }}</span>
                    @endif
                </td>
            </tr>
            <tr>
                <td>{{ $isReturn ? 'قيمة المرتجع' : 'قيمة الفاتورة' }}</td>
                <td class="num" style="text-align: left;">
                    {{ $isReturn ? '− ' : '' }}{{ $summary['valueText'] }}
                </td>
            </tr>
            @if ($summary['paid'] > 0)
                <tr>
                    <td>المدفوع عند {{ $isReturn ? 'المرتجع' : 'الفاتورة' }}</td>
                    <td class="num" style="text-align: left;">− {{ $summary['paidText'] }}</td>
                </tr>
            @endif
            <tr class="due">
                <td>{{ $isReturn ? 'الرصيد بعد المرتجع' : 'إجمالي المستحق' }}</td>
                <td class="num" style="text-align: left;">
                    {{ $summary['dueText'] }}
                    @if ($summary['due'] < 0)
                        <span class="favour">لصالح {{ $invoice['partyLabel'] }}</span>
                    @endif
                </td>
            </tr>
        </table>
    @endif

    @if (! empty($invoice['notes']))
        <div class="notes"><strong>ملاحظات:</strong> {{ $invoice['notes'] }}</div>
    @endif

    {{-- ── التوقيعات ─────────────────────────────────────────── --}}
    <table class="signatures">
        <tr>
            <td><div class="sign-line">المحاسب</div></td>
            <td><div class="sign-line">أمين المخزن</div></td>
            <td><div class="sign-line">{{ $invoice['partyLabel'] }}</div></td>
        </tr>
    </table>

@endsection
