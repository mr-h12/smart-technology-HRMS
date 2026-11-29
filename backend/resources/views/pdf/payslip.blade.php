@extends('pdf.page')
{{-- Bare paper: every sheet carries its own serial, so the combined PDF shows each page's own number. --}}
@php($paper = 'bare')

@section('css')
    main { font-size: 14pt; line-height: 1.15; }
    .sheet { position: relative; width: 210mm; height: 296mm; padding: 13mm 15mm 0; overflow: hidden; }
    .sheet + .sheet { break-before: page; }
    .sheet h1 { margin: 0; font-size: 26pt; line-height: 1.1; text-align: center; }
    .sheet .dates { margin: 1mm 0 5mm; font-size: 11pt; text-align: center; }
    .sheet .head { display: flex; justify-content: space-between; gap: 6mm; margin-bottom: 2.5mm; }
    .sheet .head > span { min-width: 0; }
    .sheet .head > span:first-child { flex: 1 1 auto; }
    .sheet .head > span + span { flex: none; white-space: nowrap; }
    .sheet table { width: 100%; margin-top: 3mm; border-collapse: collapse; table-layout: fixed; }
    .sheet th, .sheet td { height: 8mm; padding: 0.8mm 2mm; border: 0.5pt solid; font-size: 13pt; vertical-align: middle; overflow-wrap: anywhere; }
    .sheet th { text-align: center; }
    .sheet td.item { text-align: right; }
    .sheet td.n { text-align: center; }
    .sheet td.n bdi { direction: ltr; unicode-bidi: isolate; }
    .sheet td.notes { font-size: 12pt; line-height: 1.3; text-align: right; vertical-align: top; }
    .sheet td.notes div + div { margin-top: 3mm; }
    .sheet tr.total td { font-size: 14pt; }
    .sheet .sign { display: flex; align-items: baseline; gap: 3mm; width: 95mm; margin: 12mm auto 0 0; }
    .sheet .sign .rule { flex: 1; border-bottom: 0.7pt dotted; }
    .sheet .serial { position: absolute; bottom: 8pt; left: 26pt; }
@endsection

@section('document')
<x-pdf.payslip-sheet :snapshot="$snapshot" :serial="$serial" :feminine="$feminine" />
@endsection
