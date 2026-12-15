@extends('pdf.page')
@php($paper = 'frame-logo')

{{-- The company's «شهادة إخلاء طرف» (docs/templates/شهادة اخلاء طرف.docx): dated on the clearance day; the contract ends on the case's
     last day; the departments sign by hand. --}}
@section('css')
    .day { margin: 0 0 10pt; }
    .body { margin: 0 0 10pt; line-height: 1.9; text-align: justify; }
    .signs { margin: 6pt 0 0; }
    .sign { margin: 0 0 10pt; white-space: nowrap; }
    .ceo { margin: 18pt 0 0; text-align: left; font-weight: bold; }
@endsection

@section('document')
<p class="day">اليوم: {{ $day['weekday'] }} &nbsp; التاريخ: <bdi>{{ $day['date'] }}</bdi></p>
<p class="body">تشهد شركة/ سمارت تكنولوجي للأنظمة المتكاملة بأن {{ $feminine ? 'الموظفة المذكورة بياناتها أدناه' : 'الموظف المذكورة بياناته أدناه' }}</p>
<x-pdf.line :label="$feminine ? 'اسم الموظفة/' : 'اسم الموظف/'" :value="$snapshot['name_ar']" />
<x-pdf.line label="المسمى الوظيفي/" :value="$snapshot['job_title']" />
<x-pdf.line label="بطاقة رقم قومي/" :value="$snapshot['national_id']" />
<x-pdf.line label="قسم/" :value="$snapshot['department']" />
<p class="body">{{ $feminine ? 'قد أنهت فترة عملها لدينا، وتعتبر العلاقة التعاقدية بينها' : 'قد أنهى فترة عمله لدينا، وتعتبر العلاقة التعاقدية بينه' }} وبين الشركة منتهية اعتباراً من تاريخ <bdi>{{ $ends }}</bdi>م.</p>
<p class="body">وبناءً على هذا، يشهد قسم الموارد البشرية والشؤون الإدارية بأن {{ $feminine ? 'الموظفة المذكورة قد قامت' : 'الموظف المذكور قد قام' }} بتسليم كافة العهد (المالية، والعينية، والأجهزة الرقمية، والمستندات، وخط الهاتف) التي كانت {{ $feminine ? 'بحوزتها طوال فترة عملها، وبذلك تكون قد أخلت طرفها' : 'بحوزته طوال فترة عمله، وبذلك يكون قد أخلى طرفه' }} تماماً تجاه الشركة، {{ $feminine ? 'وليس لها أو عليها' : 'وليس له أو عليه' }} أي مطالبات أو التزامات مستقبلية.</p>
<p class="body">توقيع واعتماد الإدارات المعنية:</p>
<div class="signs">
<p class="sign">• قسم المشتريات: <x-pdf.dots :count="40" :pitch="0" /> التوقيع/ <x-pdf.dots :count="25" :pitch="0" /></p>
<p class="sign">• قسم الحسابات: <x-pdf.dots :count="40" :pitch="0" /> التوقيع/ <x-pdf.dots :count="25" :pitch="0" /></p>
<p class="sign">• إدارة الموارد البشرية (HR): <x-pdf.dots :count="40" :pitch="0" /> التوقيع/ @if ($stamps['hr'] ?? null)<img class="stamp" src="{{ $stamps['hr'] }}" alt="توقيع الموارد البشرية">@else<x-pdf.dots :count="25" :pitch="0" />@endif</p>
</div>
<p class="ceo">مدير الشركة</p>
@if ($stamps['ceo'] ?? null)<img class="stamp-under" src="{{ $stamps['ceo'] }}" alt="مدير الشركة">@endif
@endsection
