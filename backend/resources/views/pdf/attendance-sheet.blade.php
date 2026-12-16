@extends('pdf.page')
{{-- Bare paper like the payslip: one employee's days in one payroll period. No money, no signature. --}}
@php
    $paper = 'bare';
    $groups = ['office' => 'موظفين مثبتين شركة', 'engineer' => 'مهندسين', 'permanent_worker' => 'عمال مثبتين', 'day_laborer' => 'عمال باليومية'];
@endphp

@section('css')
    main { font-size: 12pt; line-height: 1.1; padding: 12mm 12mm 14mm; }
    h1 { margin: 0; font-size: 24pt; line-height: 1.1; text-align: center; }
    .dates { margin: 1mm 0 4mm; font-size: 13pt; text-align: center; }
    .head { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 1mm 6mm; margin-bottom: 3mm; font-size: 12.5pt; }
    table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    thead { display: table-header-group; }
    tr { break-inside: avoid; }
    th, td { height: 6.6mm; padding: 0.3mm 1.5mm; border: 0.5pt solid; font-size: 12pt; text-align: center; vertical-align: middle; overflow-wrap: anywhere; }
    th { height: 7.5mm; }
    td.place { text-align: right; }
    td bdi { direction: ltr; unicode-bidi: isolate; }
    tr.off td { background: #eee; }
    tr.none td { color: #555; }
    .totals { display: flex; justify-content: space-between; gap: 4mm; margin-top: 3mm; font-size: 12.5pt; break-inside: avoid; }
    .summary { display: flex; flex-wrap: wrap; gap: 1.5mm 6mm; margin-top: 2mm; font-size: 12pt; break-inside: avoid; }
    .summary b { font-weight: bold; }
@endsection

@section('document')
@php
    $date = fn (string $value): string => str_replace('-', '/', $value);
    $num = fn (?int $minutes): string => $minutes ? (string) $minutes : '—';
    $totals = $snapshot['totals'];
    $summary = $snapshot['summary'] ?? null;   // a sheet printed before the summary has none
@endphp
<h1>{{ $title }}</h1>
<div class="dates">من <bdi>{{ $date($snapshot['period_start']) }}</bdi> إلى <bdi>{{ $date($snapshot['period_end']) }}</bdi></div>
<div class="head">
    <span>الاسم/ <bdi>{{ $snapshot['name_ar'] }}</bdi></span>
    <span>الكود/ <bdi>{{ $snapshot['code'] }}</bdi></span>
    <span>المجموعة/ <bdi>{{ $groups[$snapshot['group']] }}</bdi></span>
    @if (! empty($snapshot['department']))<span>القسم/ <bdi>{{ $snapshot['department'] }}</bdi></span>@endif
    <span>تاريخ الطباعة/ <bdi>{{ $date($snapshot['printed_at']) }}</bdi></span>
</div>
<table>
<colgroup><col style="width: 24mm"><col style="width: 22mm"><col><col style="width: 20mm"><col style="width: 20mm"><col style="width: 20mm"><col style="width: 20mm"></colgroup>
<thead><tr><th>التاريخ</th><th>اليوم</th><th>الموقع / نوع اليوم</th><th>الحضور</th><th>الانصراف</th><th>التأخير (د)</th><th>الإضافي (د)</th></tr></thead>
<tbody>
@foreach ($snapshot['days'] as $day)
<tr @class(['off' => $day['kind'] === 'leave', 'none' => $day['kind'] === 'state'])>
<td><bdi>{{ $date($day['date']) }}</bdi></td>
<td>{{ $day['weekday'] }}</td>
<td class="place"><bdi>{{ $day['kind'] === 'work' ? ($day['value'] ?? $dayTypes['present']) : ($dayTypes[$day['value']] ?? $day['value']) }}</bdi></td>
<td><bdi>{{ $day['in'] ?? '—' }}</bdi></td>
<td><bdi>{{ $day['out'] ?? '—' }}</bdi></td>
<td><bdi>{{ $day['kind'] === 'work' ? $num($day['late']) : '—' }}</bdi></td>
<td><bdi>{{ $day['kind'] === 'work' ? $num($day['ot']) : '—' }}</bdi></td>
</tr>
@endforeach
</tbody>
</table>
<div class="totals">
    <span>أيام الحضور/ <bdi>{{ $totals['worked'] }}</bdi></span>
    <span>أيام الغياب/ <bdi>{{ $totals['absent'] }}</bdi></span>
    <span>إجمالي التأخير/ <bdi>{{ $totals['late'] }}</bdi> دقيقة</span>
    <span>إجمالي الإضافي/ <bdi>{{ $totals['ot'] }}</bdi> دقيقة</span>
</div>
@if ($summary)
<div class="summary">
    <span>أيام التأخير/ <bdi>{{ $summary['late_days'] }}</bdi></span>
    @foreach ($summary['leave'] as $leave)<span>{{ $dayTypes[$leave['code']] ?? $leave['code'] }}/ <bdi>{{ $leave['days'] }}</bdi></span>@endforeach
</div>
@if ($summary['sites'] !== [])
<div class="summary"><b>أيام كل موقع:</b>
    @foreach ($summary['sites'] as $site)<span><bdi>{{ $site['name'] }}</bdi>/ <bdi>{{ $site['days'] }}</bdi></span>@endforeach
</div>
@endif
@if ($summary['balance'])
<div class="summary">
    <span>رصيد الإجازات المتبقي لسنة <bdi>{{ $summary['balance']['year'] }}</bdi>/ <bdi>{{ $summary['balance']['remaining'] }}</bdi> يوم</span>
    @if ($summary['balance']['casual_remaining'] !== null)<span>منه عارضة/ <bdi>{{ $summary['balance']['casual_remaining'] }}</bdi></span>@endif
</div>
@endif
@endif
<div class="serial">الرقم المسلسل <bdi>{{ $serial }}</bdi></div>
@endsection
