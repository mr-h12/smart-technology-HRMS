<?php

return [
    'no_phone' => 'لا يوجد رقم موبايل مسجّل لهذا الموظف.',
    'unknown_employee' => 'بعض الموظفين المختارين غير موجودين.',
    'payslip_not_approved' => 'مرتبات هذه الفترة لم تُعتمد بعد، فلا تُرسل مفرداتها.',
    'payslip' => [
        'title' => 'مفردات مرتب :name',
        'period' => 'راتب شهر :month، من :start إلى :end',
        'additions_head' => 'الإضافات:',
        'deductions_head' => 'الخصومات:',
        'additions' => 'إجمالي الإضافات: :amount',
        'deductions' => 'إجمالي الخصومات: :amount',
        'net' => 'الصافي: :amount',
    ],
    'payslip_email' => [
        'subject' => 'مفردات مرتب شهر :month',
        'male' => 'الأستاذ',
        'female' => 'الأستاذة',
        'body' => ":title :name،\n\nمرفق مفردات مرتبك عن شهر :month، من :start إلى :end.\n\nمع التحية،\nإدارة الموارد البشرية\nسمارت تكنولوجي للأنظمة المتكاملة",
    ],
];
