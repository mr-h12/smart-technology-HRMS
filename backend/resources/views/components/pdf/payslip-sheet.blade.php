@props(['snapshot', 'serial', 'feminine', 'stamps' => ['hr' => null, 'ceo' => null]])
@php
    $money = fn (string $value): string => \App\Modules\Payroll\Domain\Money::round2($value);
    $date = fn (string $value): string => str_replace('-', '/', $value);
    [$endYear, $endMonth] = explode('-', $snapshot['period_end']);
    $daily = array_key_exists('days', $snapshot);   // a day laborer's half month (owner, 2026-12-18)
@endphp
<div @class(['sheet', 'dense' => count($snapshot['rows']) > 12, 'daily' => $daily])>
<h1>{{ $daily ? 'يوميات' : 'راتب' }} شهر <bdi>{{ (int) $endMonth }}/{{ $endYear }}</bdi></h1>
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
<td class="item">{{ \App\Modules\Pdf\Application\Types\PayslipRows::label($row['key']) }}</td>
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
@if ($daily)
<table class="days">
<colgroup><col style="width: 22mm"><col style="width: 56mm"><col><col><col><col><col><col></colgroup>
<thead><tr><th>التاريخ</th><th>الموقع</th><th>اليومية</th><th>بدل الموقع</th><th>انتقالات</th><th>إضافي</th><th>تأخير</th><th>الإجمالي</th></tr></thead>
<tbody>
@foreach ($snapshot['days'] as $day)
<tr>
<td class="n"><bdi>{{ $date($day['date']) }}</bdi></td>
<td class="item place"><bdi>{{ $day['place'] }}</bdi></td>
@foreach (['wages', 'allowance', 'transport', 'overtime', 'lateness', 'total'] as $key)
<td class="n"><bdi>{{ bccomp($day[$key], '0', 6) === 0 ? '' : $money($day[$key]) }}</bdi></td>
@endforeach
</tr>
@endforeach
</tbody>
</table>
@endif
{{-- HR (who closed the period) and the CEO (who approved it) sign every payslip (owner, 2026-12-18). --}}
<div class="signs">
    <x-pdf.signature data-stamp-line="hr" label="توقيع الموارد البشرية" :image="$stamps['hr'] ?? null" :dots="25" />
    <x-pdf.signature data-stamp-line="company_manager" label="توقيع مدير الشركة" :image="$stamps['ceo'] ?? null" :dots="25" />
</div>
<div class="sign"><span>{{ $feminine ? 'توقيع الموظفة/' : 'توقيع الموظف/' }}</span><span class="rule"></span></div>
<div class="serial">الرقم المسلسل <bdi>{{ $serial }}</bdi></div>
</div>
