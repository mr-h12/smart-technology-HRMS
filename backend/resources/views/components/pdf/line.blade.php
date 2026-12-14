{{-- `dotsAfterValue` false: a filled line drops its dots (the time-permission letters, owner 2026-12-05); a blank one keeps them.
     `dots` false: never any dots, for a line the system fills, blank or not (owner 2026-12-14): nobody writes on it by hand. --}}
@props(['label', 'value' => null, 'dotsAfterValue' => true, 'dots' => true])
<p class="line"><span>{{ $label }}@if (filled($value)) <bdi>{{ $value }}</bdi>@endif</span>@if ($dots && ($dotsAfterValue || blank($value)))<span class="fill">&#8203;<span>{{ str_repeat('.', 5) }}</span>{{ str_repeat('.', 125) }}</span>@endif</p>