@extends('pdf.page')
@php($paper = 'frame-logo')

@section('document')
<x-pdf.line label="الاسم/" :value="$snapshot['name_ar']" />
<x-pdf.line :label="$feminine ? 'رقم الموظفة/' : 'رقم الموظف/'" :value="$snapshot['code']" />
<x-pdf.line label="القسم/" :value="$snapshot['department']" />
<x-pdf.line label="الوظيفة/" :value="$snapshot['job_title']" />
<x-pdf.line label="تاريخ العمل/" :value="$workDate" />
<x-pdf.line label="وقت الانصراف/" :value="$checkout" />
<x-pdf.line label="مدة العمل الإضافي/" :value="$duration" />
<h2>سبب العمل الإضافي</h2>
{{-- The page's normal white-space collapses a typed line break, so the reason takes only the lines its limit counts. --}}
<p><bdi>{{ $snapshot['reason'] }}</bdi></p>
<x-pdf.sign-line :label="$feminine ? 'توقيع الموظفة/' : 'توقيع الموظف/'" />
<h2>التوقيعات</h2>
<x-pdf.sign-line label="المدير المسئول/" />
<x-pdf.sign-line label="الموارد البشرية/" :stamp="$stamps['hr'] ?? null" />
<x-pdf.sign-line label="مدير الشركة/" :stamp="$stamps['ceo'] ?? null" />
@endsection
