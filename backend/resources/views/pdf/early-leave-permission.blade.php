@extends('pdf.page')
@php($paper = 'frame-logo')

{{-- The company's «إذن انصراف» (docs/templates/إذن انصراف.pdf, the layout of «إذن تأخير»; owner 2026-12-05) as a letter: its own words, with the
     permission's values where the paper has dots. The paper names no duration. The employee's
     signature drawn for them (owner, 2026-12-06) replaces the dots of «التوقيع/». --}}
@section('css')
    .to { margin: 0 0 12pt; }
    .letter { margin: 0 0 12pt; line-height: 1.9; text-align: justify; }
    .closing { margin: 6pt 0 18pt; text-align: center; }
    .from { margin: 0 0 6pt; }
    .written { margin: 18pt 0 12pt; }
    .employee-sign { display: flex; align-items: center; gap: 6pt; margin: 0 0 6pt; }
    .employee-sign img { height: 34pt; max-width: 160pt; object-fit: contain; }
@endsection

@section('document')
<p class="to">مقدم لسيادتكم / <bdi>{{ $addressee }}</bdi></p>
<p class="letter">أرجو من سيادتكم التكرم والموافقة على منحي إذن بالانصراف مبكراً عن العمل
وذلك خلال <bdi>{{ $day }}</bdi> من الساعة <bdi>{{ $from }}</bdi> إلى الساعة <bdi>{{ $to }}</bdi>
وذلك للأسباب التالية: @if (filled($snapshot['reason']))<bdi>{{ $snapshot['reason'] }}</bdi>@else<x-pdf.dots :count="40" />@endif</p>
<p class="closing">وتفضلوا سيادتكم بقبول فائق الاحترام والتقدير،،،</p>
<p class="from">{{ $feminine ? 'مقدمة لسيادتكم' : 'مقدم لسيادتكم' }}</p>
<x-pdf.line label="الاسم/" :value="$snapshot['name_ar']" />
@if ($employeeSignature)
<p class="employee-sign"><span>التوقيع/</span><img src="{{ $employeeSignature }}" alt="التوقيع"></p>
@else
<x-pdf.line label="التوقيع/" hand />
@endif
<x-pdf.line label="الوظيفة/" :value="$snapshot['job_title']" />
<x-pdf.line label="المدير المسئول/" :value="$snapshot['manager']" :stamp="$stamps['manager'] ?? null" />
<p class="written">تحريراً في <bdi>{{ $written }}</bdi></p>
<x-pdf.sign-line label="الموارد البشرية/" :stamp="$stamps['hr'] ?? null" />
<x-pdf.sign-line label="مدير الشركة/" :stamp="$stamps['ceo'] ?? null" />
@endsection
