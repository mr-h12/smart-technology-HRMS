@extends('pdf.page')
@php($paper = 'frame-logo')

@section('document')
<x-pdf.line label="التاريخ/" :value="$requestDate" />
<x-pdf.line label="الاسم/" :value="$snapshot['name_ar']" />
<x-pdf.line :label="$feminine ? 'رقم الموظفة/' : 'رقم الموظف/'" :value="$snapshot['code']" />
<x-pdf.line label="القسم/" :value="$snapshot['department']" />
<x-pdf.line label="الوظيفة/" :value="$snapshot['job_title']" />
<x-pdf.line label="مبلغ السلفة/" :value="$amount" />
<x-pdf.line label="سبب السلفة/" :value="$snapshot['reason']" />
<h2>طريقة التسديد</h2>
<p class="choices">
    <x-pdf.choice :circle="[13, 13]" :gap="6" :marked="$snapshot['repayment_method'] === 'receipts'">عند تقديم الفواتير</x-pdf.choice>
    <x-pdf.choice :circle="[13, 13]" :gap="6" :marked="$snapshot['repayment_method'] === 'cash'">الدفع نقدًا</x-pdf.choice>
    <x-pdf.choice :circle="[13, 13]" :gap="6" :marked="$snapshot['repayment_method'] === 'salary_deduction'">يخصم شهريًا من الراتب</x-pdf.choice>
</p>
<x-pdf.sign-line :label="$feminine ? 'توقيع الموظفة/' : 'توقيع الموظف/'" />
<h2>رأي المدير المسئول</h2>
<p class="choices"><x-pdf.choice :circle="[13, 13]" :gap="6">أوصي بقبول السلفة</x-pdf.choice></p>
<x-pdf.sign-line label="التوقيع/" :stamp="$stamps['manager'] ?? null" />
<h2>قسم الشؤون المالية والإدارية</h2>
{{-- HR's copy only: the copy without the salary has no salary key, so neither the label nor «غير متاح» prints on it. --}}
@if (array_key_exists('salary', $snapshot))
<x-pdf.line :label="$feminine ? 'راتب الموظفة/' : 'راتب الموظف/'" :value="$salary ?? 'غير متاح'" />
@endif
<x-pdf.line label="تاريخ التعيين/" :value="$hireDate" />
<p class="choices">
    <span>هل توجد سلفة سابقة؟</span>
    <x-pdf.choice :circle="[13, 13]" :gap="6" :marked="$snapshot['previous_advance'] === true">نعم</x-pdf.choice>
    <x-pdf.choice :circle="[13, 13]" :gap="6" :marked="$snapshot['previous_advance'] === false">لا</x-pdf.choice>
</p>
<x-pdf.line label="ملاحظات/" :value="$snapshot['finance_remarks']" />
<x-pdf.line label="توقيع المالية/" hand :stamp="$stamps['hr'] ?? null" />
<h2>مدير الشركة</h2>
<p class="choices">
    <x-pdf.choice :circle="[13, 13]" :gap="6">موافق</x-pdf.choice>
    <x-pdf.choice :circle="[13, 13]" :gap="6">غير موافق</x-pdf.choice>
</p>
<x-pdf.sign-line label="التوقيع/" :stamp="$stamps['ceo'] ?? null" />
@endsection
