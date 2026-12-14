@extends('pdf.page')
@php($paper = 'frame-logo')

{{-- The company's «استلام خط موبايل» (docs/templates/استلام خط موبايل.docx): one receipt, the custody item's line and hand-over day
     where the paper has blanks. --}}
@section('css')
    .lines { margin: 18pt 0 0; }
    .written { margin: 18pt 0 0; }
@endsection

@section('document')
<div class="lines">
<x-pdf.line label="الاسم/" :value="$snapshot['name_ar']" />
<x-pdf.line label="رقم الخط/" :value="$snapshot['line_number']" />
<x-pdf.line label="التوقيع/" hand />
</div>
<p class="written">تحريراً في <bdi>{{ $written }}</bdi></p>
@endsection
