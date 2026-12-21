@extends('pdf.page')
@php($paper = 'frame-logo')

{{-- The company's «مكافأة نهاية الخدمة» (docs/templates/مكافأة نهاية الخدمة.docx): the service, the last total wage and the bonus HR
     settled; the working prints only when HR kept the suggested half a month per full year (part years do not count, 2026-12-13). --}}
@section('css')
    .day { margin: 0 0 10pt; }
    .body { margin: 0 0 10pt; line-height: 1.9; text-align: justify; }
    .calc { margin: 0 0 6pt; padding-right: 18pt; }
    .lines { margin: 18pt 0 0; }
    .ceo { margin: 18pt 0 0; text-align: left; font-weight: bold; }
@endsection

@section('document')
<p class="day">إنه في يوم {{ $day['weekday'] }} تاريخ <bdi>{{ $day['date'] }}</bdi></p>
<p class="body">تؤكد شركة/ سمارت تكنولوجي للأنظمة المتكاملة بأن {{ $feminine ? 'الموظفة المذكورة' : 'الموظف المذكور' }}:</p>
<x-pdf.line :label="$feminine ? 'اسم الموظفة/' : 'اسم الموظف/'" :value="$snapshot['name_ar']" />
<x-pdf.line label="المسمى الوظيفي/" :value="$snapshot['job_title']" />
<x-pdf.line label="بطاقة رقم قومي/" :value="$snapshot['national_id']" />
<x-pdf.line label="قسم/" :value="$snapshot['department']" />
<p class="body">{{ $feminine ? 'عملت' : 'عمل' }} في الشركة مدة {{ $length }} وهي من <bdi>{{ $from }}</bdi>م إلى <bdi>{{ $to }}</bdi>م، {{ $feminine ? 'ومستحقاتها' : 'ومستحقاته' }} عن كل سنة طبقاً لقانون العمل هي نصف شهر وتحسب على آخر أجر شامل@if ($wage !== null)، وكان {{ $feminine ? 'أجرها' : 'أجره' }} في شهر <bdi>{{ $wageMonth }}</bdi> هو <bdi>{{ $wage }}</bdi> ج@endif.</p>
@if ($calc !== null)
<p class="calc">عدد السنوات الكاملة × نصف شهر: <bdi>{{ $calc }}</bdi> ج</p>
@endif
<p class="body">وبذلك تصبح مكافأة نهاية الخدمة {{ $feminine ? 'للموظفة المذكورة' : 'للموظف المذكور' }} هي <bdi>{{ $amount }}</bdi> ج</p>
<div class="lines">
<x-pdf.line :label="$feminine ? 'توقيع الموظفة/' : 'توقيع الموظف/'" hand />
<x-pdf.line label="الرقم القومي/" :value="$snapshot['national_id']" />
</div>
<p class="ceo">مدير الشركة</p>
@if ($stamps['ceo'] ?? null)<img class="stamp-under" src="{{ $stamps['ceo'] }}" alt="مدير الشركة">@endif
@endsection
