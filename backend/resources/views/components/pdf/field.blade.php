{{-- A row the system fills at the company's position (--at): the value alone, with no dots, even when blank (owner 2026-12-14).
     A row written by hand is x-pdf.blank. --}}
@props(['at', 'label', 'value'])
<p class="slot v" style="--at: {{ $at }}pt"><span><span class="w">{{ $label }}</span>@if (filled($value)) <bdi>{{ $value }}</bdi>@endif</span></p>