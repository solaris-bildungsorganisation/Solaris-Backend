<?php

return [

    /*
    | R05-05: الوسطاء الموثوقون (عناوين IP أو CIDR مفصولة بفواصل).
    | تُقرأ هنا وليس في bootstrap/app.php لأن env() هناك يُنفَّذ قبل تحميل ملف .env.
    | القيمة الفارغة = مصفوفة فارغة (لا null) حتى لا يثق Laravel تلقائيًا بأي وسيط.
    */
    'proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_PROXIES', '')),
    ))),

];
