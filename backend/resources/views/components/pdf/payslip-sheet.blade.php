@props(['snapshot', 'serial', 'feminine'])
@php
    // Labels of the payslip's own rows: the template's wording first, the payroll components after it.
    $labels = [
        'insured_basic' => 'الراتب الأساسي', 'incentives' => 'حوافز', 'travel' => 'بدل سفر', 'overtime' => 'وقت أضافى', 'transport' => 'بدل انتقالات',
        'outside' => 'خارج الإسكندرية', 'lateness' => 'تأخير', 'advances' => 'سلفه', 'absence' => 'غياب',
        'wages' => 'اليوميات', 'allowance' => 'بدل', 'tower' => 'بدل انتقالات البرج', 'bonus' => 'مكافأة', 'leave_cashout' => 'صرف نقدي للإجازات', 'unpaid_leave' => 'إجازة بدون أجر',
        'sick_cut' => 'خصم الإجازة المرضية', 'not_employed' => 'أيام خارج فترة العمل', 'deduction' => 'خصم', 'negligence' => 'خصم الإهمال',
        'insurance_employee' => 'التأمينات (حصة الموظف)', 'income_tax' => 'ضريبة كسب العمل',
    ];
    $money = fn (string $value): string => \App\Modules\Payroll\Domain\Money::round2($value);
    $date = fn (string $value): string => str_replace('-', '/', $value);
    [$endYear, $endMonth] = explode('-', $snapshot['period_end']);
@endphp
<div @class(['sheet', 'dense' => count($snapshot['rows']) > 12])>
<h1>راتب شهر <bdi>{{ (int) $endMonth }}/{{ $endYear }}</bdi></h1>
<div class="dates">من <bdi>{{ $date($snapshot['period_start']) }}</bdi> إلى <bdi>{{ $date($snapshot['period_end']) }}</bdi></div>
<div class="head"><span>اسم الشركة/ سمارت تكنولوجى للأنظمة المتكاملة</span><span>الرقم التأمينى/ <bdi>{{ $snapshot['company_insurance_number'] }}</bdi></span></div>
<div class="head"><span>{{ $feminine ? 'اسم الموظفة/' : 'اسم الموظف/' }} <bdi>{{ $snapshot['name_ar'] }}</bdi></span><span>الرقم التأمينى/ <bdi>{{ $snapshot['insurance_no'] }}</bdi></span><span>الرقم القومى/ <bdi>{{ $snapshot['national_id'] }}</bdi></span></div>
<div class="grid">
<table>
<colgroup><col style="width: 41mm"><col style="width: 27mm"><col style="width: 27mm"><col style="width: 27mm"><col style="width: 58mm"></colgroup>
<thead><tr><th>البنود</th><th>أضافة</th><th>خصم</th><th>الصافى</th><th>ملاحظات</th></tr></thead>
<tbody>
@foreach ($snapshot['rows'] as $row)
<tr>
<td class="item">{{ $labels[$row['key']] ?? $row['key'] }}</td>
<td class="n"><bdi>{{ $row['kind'] === 'add' ? $money($row['amount']) : '' }}</bdi></td>
<td class="n"><bdi>{{ $row['kind'] === 'deduct' ? $money($row['amount']) : '' }}</bdi></td>
{{-- The row's net is signed, so the column adds up to the total (the Excel sheet printed a deduction as a plus). --}}
<td class="n"><bdi>{{ $money($row['kind'] === 'deduct' ? \App\Modules\Payroll\Domain\Money::sub('0', $row['amount']) : $row['amount']) }}</bdi></td>
@if ($loop->first)
<td class="notes" rowspan="{{ $loop->count + 1 }}">
@foreach ($snapshot['notes'] as $note)
<div>@switch($note['kind'])
@case('bank_transfer')تم تحويل الراتب على حساب بنكي @if (! empty($note['account']))رقم/ <bdi>{{ $note['account'] }}</bdi> @endif بتاريخ <bdi>{{ $date($note['date']) }}</bdi>@break
@case('cash')استلام نقدي بتاريخ <bdi>{{ $date($note['date']) }}</bdi>@break
@case('will_bank')يُصرف بتحويل على حساب بنكي @if (! empty($note['account']))رقم/ <bdi>{{ $note['account'] }}</bdi>@endif @break
@default يُصرف نقدًا
@endswitch</div>
@endforeach
</td>
@endif
</tr>
@endforeach
<tr class="total">
<td class="item">اجمالى الراتب</td>
<td class="n"><bdi>{{ $money($snapshot['additions']) }}</bdi></td>
<td class="n"><bdi>{{ $money($snapshot['deductions']) }}</bdi></td>
<td class="n"><bdi>{{ $money($snapshot['net']) }}</bdi></td>
</tr>
</tbody>
</table>
</div>
<div class="sign"><span>{{ $feminine ? 'توقيع الموظفة/' : 'توقيع الموظف/' }}</span><span class="rule"></span></div>
<div class="serial">الرقم المسلسل <bdi>{{ $serial }}</bdi></div>
</div>
