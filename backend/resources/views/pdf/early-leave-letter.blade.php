@extends('pdf.page')
@php($paper = 'frame-logo')

{{-- The company's «طلب أنصراف باكراً» (docs/templates/طلب أنصراف باكرا.docx) for the one-day early-leave permission (owner 2026-12-09):
     the paper's address, subject and closing, with its request worded for the permission's day and window. The employee's signature
     drawn for them replaces the dots of «التوقيع/»; HR and the CEO sign by hand. The lines the system fills (name, job title,
     department, manager) carry no dots even when blank (owner 2026-12-14); only the hand-signed lines, marked `hand`, keep them. --}}
@section('css')
    .to { margin: 8pt 0 10pt; }
    .body { margin: 0 0 10pt; line-height: 1.9; text-align: justify; }
    .subject { margin: 0 0 6pt; font-weight: bold; text-decoration: underline; }
    .lines { margin: 14pt 0 0; }
    .ceo { margin: 18pt 0 0; text-align: left; font-weight: bold; }
    .employee-sign { display: flex; align-items: center; gap: 6pt; margin: 0 0 6pt; }
    .employee-sign img { height: 34pt; max-width: 160pt; object-fit: contain; }
@endsection

@section('document')
<x-pdf.line :label="$feminine ? 'مقدمة إلى سيادتكم/' : 'مقدم إلى سيادتكم/'" :value="$snapshot['name_ar']" />
<x-pdf.line label="الوظيفة/" :value="$snapshot['job_title']" />
<x-pdf.line label="قسم/" :value="$snapshot['department']" />
<p class="to">إلى مدير شركة سمارت تكنولوجي للأنظمة المتكاملة وقسم الموارد البشرية</p>
<p class="body">تحية طيبة وبعد،،،</p>
<p class="subject">الموضوع</p>
<p class="body">أتقدم إلى سيادتكم بطلب الانصراف باكراً عن مواعيد العمل الرسمية <bdi>{{ $day }}</bdi> من الساعة <bdi>{{ $from }}</bdi> إلى الساعة <bdi>{{ $to }}</bdi>، وذلك للأسباب التالية: @if (filled($snapshot['reason']))<bdi>{{ $snapshot['reason'] }}</bdi>@else<x-pdf.dots :count="40" />@endif</p>
<p class="body">وتفضلوا سيادتكم بقبول فائق الاحترام والتقدير.</p>
<p class="body">تحريراً في <bdi>{{ $written }}</bdi></p>
<div class="lines">
<x-pdf.line :label="$feminine ? 'مقدمة لسيادتكم/' : 'مقدم لسيادتكم/'" :value="$snapshot['name_ar']" />
@if ($employeeSignature)
<p class="employee-sign"><span>التوقيع/</span><img src="{{ $employeeSignature }}" alt="التوقيع"></p>
@else
<x-pdf.line label="التوقيع/" hand />
@endif
<x-pdf.line label="المدير المسئول/" :value="$snapshot['manager']" :stamp="$stamps['manager'] ?? null" />
<x-pdf.line label="توقيع الموارد البشرية/" hand :stamp="$stamps['hr'] ?? null" />
</div>
<p class="ceo">توقيع مدير الشركة</p>
@if ($stamps['ceo'] ?? null)<img class="stamp-under" src="{{ $stamps['ceo'] }}" alt="توقيع مدير الشركة">@endif
@endsection
