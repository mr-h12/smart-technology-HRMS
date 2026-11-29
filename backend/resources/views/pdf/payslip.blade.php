@extends('pdf.page')
@php($paper = 'frame-logo')

{{-- Placeholder: Task 7 replaces it with the payslip sheet. --}}
@section('document')
<p><bdi>{{ $snapshot['name_ar'] }}</bdi></p>
@endsection
