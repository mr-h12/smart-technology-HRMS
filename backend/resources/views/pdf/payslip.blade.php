@extends('pdf.page')
{{-- Bare paper: every sheet carries its own serial, so the combined PDF shows each page's own number. --}}
@php($paper = 'bare')

@section('css')
    @include('pdf.payslip-css')
@endsection

@section('document')
<x-pdf.payslip-sheet :snapshot="$snapshot" :serial="$serial" :feminine="$feminine" :stamps="$stamps ?? ['hr' => null, 'ceo' => null]" />
@endsection
