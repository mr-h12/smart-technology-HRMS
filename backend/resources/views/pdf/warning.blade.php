@extends('pdf.page')
@php($paper = 'frame-logo')

{{-- The company's «نموذج انذار» (docs/templates/نموذج انذار.docx): the warning's day, the employee and HR's text for the case. --}}
@section('css')
    .opening { margin: 0 0 8pt; line-height: 1.9; }
    .body { margin: 0 0 18pt; line-height: 1.9; text-align: justify; white-space: pre-line; }
@endsection

@section('document')
<p class="opening">إنه في <bdi>{{ $day }}</bdi><br>
من إدارة شركة/ سمارت تكنولوجي للأنظمة المتكاملة إلى {{ $feminine ? 'السيدة الموظفة' : 'السيد الموظف' }} / <bdi>{{ $snapshot['name_ar'] }}</bdi></p>
<x-pdf.line label="المسمى الوظيفي/" :value="$snapshot['job_title']" />
<x-pdf.line label="القسم/" :value="$snapshot['department']" />
<p class="body"><bdi>{{ $snapshot['body'] }}</bdi></p>
<x-pdf.line label="الاسم/" :value="$snapshot['name_ar']" />
<x-pdf.line label="التوقيع/" hand />
<x-pdf.line label="توقيع مدير القسم/" hand />
<x-pdf.line label="الموارد البشرية/" hand :stamp="$stamps['hr'] ?? null" />
<x-pdf.line label="مدير الشركة/" hand :stamp="$stamps['ceo'] ?? null" />
@endsection
