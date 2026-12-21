@extends('pdf.page')
{{-- Every payslip of a period, one sheet per row; each sheet prints its own serial and gender wording (bare paper: no fixed serial). --}}
@php($paper = 'bare')

@section('css')
    @include('pdf.payslip-css')
@endsection

@section('document')
@foreach ($sheets as $sheet)
<x-pdf.payslip-sheet :snapshot="$sheet['snapshot']" :serial="$sheet['serial']" :feminine="$sheet['feminine']" :stamps="$sheet['stamps']" />
@endforeach
@endsection
