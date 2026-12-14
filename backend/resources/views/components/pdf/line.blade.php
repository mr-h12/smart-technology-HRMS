{{-- A designed row. A row the system fills prints its value alone, with no dots, even when the value is blank (owner 2026-12-14).
     A row written or signed by hand says `hand` and keeps its leader. (A blank `value` cannot mark a system row: Blade drops a null attribute.) --}}
@props(['label', 'value' => null, 'hand' => false])
<p class="line"><span>{{ $label }}@if (filled($value)) <bdi>{{ $value }}</bdi>@endif</span>@if ($hand)<span class="fill">&#8203;<span>{{ str_repeat('.', 5) }}</span>{{ str_repeat('.', 125) }}</span>@endif</p>