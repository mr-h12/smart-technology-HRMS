@extends('pdf.page')
@php($paper = 'frame-logo')

{{-- The company's «خطاب قبول توظيف» (docs/templates/job offer.docx): the offer with its salary, deadline and start date, the general
     terms, and the candidate's acceptance signed by hand. --}}
@section('css')
    .contact { margin: 0 0 6pt; font-size: 11pt; }
    .body { margin: 0 0 5pt; line-height: 1.6; text-align: justify; }
    .terms { margin: 0 0 6pt; padding-right: 16pt; }
    .terms li { margin: 0 0 2pt; }
    h2 { margin: 8pt 0 4pt; font-size: 14pt; text-align: center; }
    .hr { margin: 8pt 0 0; text-align: left; font-weight: bold; }
@if ($stamps['hr'] ?? null)
    /* The letter fills its page: a signed copy's signature stands beside the heading, in slightly closer lines, not on a second page. */
    .body { margin-bottom: 3pt; line-height: 1.35; }
    .terms, h2 { margin-bottom: 2pt; }
    h2 { margin-top: 4pt; }
    .hr { display: flex; align-items: center; justify-content: flex-end; gap: 8pt; margin: 2pt 0 0; }
@endif
@endsection

@section('document')
<p class="contact">الهاتف: <bdi dir="ltr">035829952 - 035829950</bdi> &nbsp; البريد الإلكتروني: <bdi dir="ltr">info@smarttechegy.com</bdi></p>
<x-pdf.line label="التاريخ:" :value="$issued" />
<x-pdf.line :label="$feminine ? 'الأستاذة/' : 'الأستاذ/'" :value="$snapshot['name_ar']" />
<x-pdf.line label="العنوان:" :value="$snapshot['address']" />
<p class="body">يسرّنا أن نُبلغكم بقبولكم للانضمام إلى فريق عمل Smart Technology، لوظيفة (<bdi>{{ $snapshot['job_title'] }}</bdi>) وذلك بعد مراجعة سيرتكم الذاتية واجتيازكم بنجاح مراحل التقييم والمقابلة الشخصية.</p>
<p class="body">نودّ إفادتكم أن الراتب الشهري الذي تم قبولكم عليه هو <bdi>{{ $salary }}</bdi> جنيه مصري، وفترة التقييم ثلاثة شهور، بالإضافة إلى المزايا التي سيتم توضيحها تفصيلاً عند استكمال إجراءات التعيين.</p>
<p class="body">نرجو منكم التكرم بتأكيد قبولكم لهذا العرض بالتوقيع أدناه وإعادة نسخة منه في مقر الشركة، والحضور شخصياً لتسليم مسوغات التعيين وهي (صورة البطاقة الشخصية - كعب عمل موجّه للشركة - فيش جنائي موجّه لشركة سمارت تكنولوجي للأنظمة المتكاملة - أصل المؤهل - أصل شهادة الميلاد - استمارة 6 تأمينات أو برنت تأمينات حديث - 3 صور شخصية - أصل الموقف من التجنيد) في موعد أقصاه يوم <bdi>{{ $replyBy }}</bdi>، على أن يكون تاريخ بداية العمل <bdi>{{ $starts }}</bdi>.</p>
<p class="body">نتطلع لانضمامكم إلى فريق العمل، ونتمنى لكم التوفيق والنجاح في مسيرتكم المهنية معنا.</p>
<p class="body">شروط عامة:</p>
<ul class="terms">
<li>الالتزام بسياسات الشركة وأنظمتها الداخلية.</li>
<li>تقديم الوثائق المطلوبة قبل مباشرة العمل.</li>
<li>فترة التجربة والتقييم 90 يوماً.</li>
</ul>
<x-pdf.line label="الوظيفة:" :value="$snapshot['job_title']" />
<x-pdf.line label="التوقيع:" hand />
<h2>إقرار قبول العرض الوظيفي</h2>
<p class="body">{{ $feminine ? 'أُقر أنا الأستاذة/' : 'أُقر أنا الأستاذ/' }} <bdi>{{ $snapshot['name_ar'] }}</bdi> بمراجعة بنود هذا العرض والموافقة عليه بالكامل.</p>
<x-pdf.line label="الاسم:" :value="$snapshot['name_ar']" />
<x-pdf.line label="التوقيع:" hand />
<x-pdf.line label="التاريخ:" hand />
@if ($stamps['hr'] ?? null)
<p class="hr"><span>قسم الموارد البشرية — <bdi>Smart Technology</bdi></span><img class="stamp" src="{{ $stamps['hr'] }}" alt="قسم الموارد البشرية"></p>
@else
<p class="hr">قسم الموارد البشرية — <bdi>Smart Technology</bdi></p>
@endif
@endsection
