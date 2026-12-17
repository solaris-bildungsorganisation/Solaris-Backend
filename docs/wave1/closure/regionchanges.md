# تقرير إغلاق تغيير المنطقة — FR-AUTH-032 و FR-AUTH-036

**الموجة:** Wave 1  
**تاريخ التحقق:** 2026-12-17  
**الحالة:** اجتازت اختبارات المجال وعتبة التغطية المطلوبة للـ Controllers والـ Service؛ تشغيل Postman يدويًا ضد خادم حي لم يُنفّذ.

## نطاق الإغلاق

| المتطلب | التنفيذ |
|---|---|
| FR-AUTH-032 — اختيار الموقع عند التسجيل أو طلب تغييره من الحساب | يقبل `POST /v1/auth/register` حقلي `country_id` و`region_id` الاختياريين معًا، ويتحقق من نشاطهما وتطابق المنطقة مع الدولة. من الحساب، يقدّم المستخدم طلبًا عبر `POST /v1/me/region-change-requests` ويتابع طلباته عبر `GET /v1/me/region-change-requests`. |
| FR-AUTH-036 — اعتماد تغيير المنطقة وتسجيله | يراجع المصرّح له الطلب ضمن نطاقه عبر `GET /v1/admin/region-change-requests`, و`GET /v1/admin/region-change-requests/{request}`, و`PATCH /v1/admin/region-change-requests/{request}`. الاعتماد يحدّث موقع المستخدم؛ الرفض يتطلب ملاحظات. تسجّل الخدمة أحداث الطلب والاعتماد والرفض في `activity_log`. |

تُمنع مراجعة المستخدم لطلبه، وتُحجب الطلبات الواقعة خارج نطاق المراجع. لا يُطبّق تغيير الحساب بمجرد تقديم الطلب؛ يتطلب قرارًا إداريًا ناجحًا، كما يُرفض التطبيق إذا تغيّر موقع المستخدم أو لم تعد الدولة والمنطقة متطابقتين.

## أدلة التحقق

| التحقق | النتيجة |
|---|---|
| `php artisan test --coverage --filter="RegisterTest|RegionChangeRequestTest|DemoDataSeederTest|RegionChangePostmanDemoDataTest"` | **ناجح:** 15 اختبارًا و131 assertion، تشمل التسجيل، وإنشاء الطلب ومراجعته، حالات الرفض، تغيّر موقع صاحب الطلب، تغيّر تطابق المنطقة، العزل والصلاحيات، والـ seeder التجريبي. |
| تغطية ملفات المجال | **محققة للـ Controllers والـ Service:** `RegisterController` ‏93.5٪؛ متحكم طلبات الحساب 100٪؛ متحكم الإدارة 93.1٪؛ `RegionChangeRequestService` ‏88.3٪. كما حققت طلبات التحقق 87.5٪ أو أكثر. |
| حدود تقرير التغطية | الإجمالي 9.4٪ يشمل كل `app`، وليس نطاق هذه المهمة وحده. `UserRegionChangePolicy` ‏50٪ و`ScopeGuard` ‏31.9٪ (حارس مشترك). لم تُضمّن `DemoDataSeeder` في تقرير المصدر لأن `phpunit.xml` يحدد `app` فقط؛ سلوكها مغطى باختبارات Seeder لكن نسبة تغطية ملفها غير محسوبة. |
| اختبار تدفق Postman على بيانات العرض | **ناجح آليًا:** اختبر `RegionChangePostmanDemoDataTest` تدفقًا متكاملًا مكافئًا مع `DemoDataSeeder`: تسجيل الدخول، مرجع الدول والمناطق، التسجيل، إنشاء الطلب، عرضه للمستخدم والمشرف، واعتماده. |
| `php artisan l5-swagger:generate` | **ناجح:** أُعيد توليد OpenAPI 3.1 في `storage/api-docs/api-docs.json`، مع أمثلة للمسارات وتسمية مخطط المصادقة `bearerAuth` المطابقة للعمليات. |
| تحليل ملف Postman وCSV | **ناجح:** مجموعة Postman بصيغة JSON 2.1 وملف التتبع CSV قابلان للتحليل. |
| تشغيل Postman ضد خادم حي | **لم يُنفّذ:** لم تُرسل المجموعة يدويًا من Postman إلى خادم Laravel حي؛ اختبار التكامل الآلي يغطي تسلسل endpoints على بيانات Seeder. |

## الملفات المرجعية

- مصفوفة التتبع: [`docs/traceability/region-changes.csv`](../../traceability/region-changes.csv)
- مجموعة العرض: [`solaris-wave1.postman_collection.json`](../../postman/solaris-wave1.postman_collection.json)
- مواصفات OpenAPI المولّدة: [`storage/api-docs/api-docs.json`](../../../storage/api-docs/api-docs.json)

في Postman، تُستخرج دولة سوريا ومنطقة حلب من نقاط بيانات المواقع. يُستخدم الحساب التجريبي `demo.academic_student@example.test` لإنشاء الطلب لأنه لا يملك طلبًا معلّقًا مسبقًا، ويُستخدم `demo.platform_admin@example.test` للمراجعة. استخدم قيمة `decision=approve` الافتراضية لتطبيق التغيير، أو غيّرها إلى `reject` لتجربة الرفض مع الملاحظات.

**انحرافات ومعروف:** عتبة 80٪ محققة لكل ملفات Controllers و`RegionChangeRequestService` المستهدفة. إذا شملت العتبة السياسة أيضًا، فتغطية `UserRegionChangePolicy` ‏50٪ وهي دون المطلوب؛ تغطية ملف Seeder غير مقاسة لأن مصدر PHPUnit لا يشمله. `ScopeGuard` مشترك ولا تعكس نسبته تغطية مسارات تغيير المنطقة وحدها. لم تُشغّل مجموعة Postman يدويًا ضد خادم حي. لم تُضِف المهمة هجرة مخططية؛ الخطة الحالية تستخدم الجداول والمفاتيح الموجودة. لا ثغرة أمنية ذات صلة بالتغيير أُبلغ عنها من التحقق النطاقي؛ الاختبارات تغطي المراجعة الذاتية والخارج عن النطاق.
