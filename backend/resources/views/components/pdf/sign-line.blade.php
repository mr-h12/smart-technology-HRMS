@props(['label'])
<div class="sign-line"><x-pdf.line :label="$label" hand /><span class="date">التاريخ/ <x-pdf.dots :count="8" /> / <x-pdf.dots :count="8" /> / 20م</span></div>