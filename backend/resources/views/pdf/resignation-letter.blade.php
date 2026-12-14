@extends('pdf.page')
@php($paper = 'frame-logo')

{{-- The company's «إستقالة» (docs/templates/إستقالة.docx): the employee's letter to the general manager; no date line on the paper. --}}
@section('css')
    .to { margin: 0 0 10pt; font-weight: bold; }
    .body { margin: 0 0 10pt; line-height: 1.9; text-align: justify; }
    .lines { margin: 18pt 0 0; }
@endsection

@section('document')
<p class="to">السيد/ المدير العام لشركة سمارت تكنولوجي للأنظمة المتكاملة</p>
<p class="body">تحية طيبة وبعد،،،</p>
<p class="body">برجاء التكرم بالموافقة على قبول استقالتي من العمل بالشركة، علماً بأنني سألتزم بتسليم كافة المهام الموكلة إليّ خلال فترة العمل، وعلماً بأنني قد استلمت كافة مستحقاتي (مسوغات التعيين - ومستحقاتي المالية) من الشركة.</p>
<p class="body">وتفضلوا سيادتكم بقبول فائق الاحترام والتقدير…</p>
<div class="lines">
<x-pdf.line :label="$feminine ? 'مقدمة لسيادتكم/' : 'مقدم لسيادتكم/'" :value="$snapshot['name_ar']" />
<x-pdf.line :label="$feminine ? 'اسم الموظفة/' : 'اسم الموظف/'" :value="$snapshot['name_ar']" />
<x-pdf.line label="التوقيع/" hand />
<x-pdf.line label="الرقم القومي/" :value="$snapshot['national_id']" />
</div>
@endsection
