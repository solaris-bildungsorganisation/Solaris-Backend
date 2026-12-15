# تقرير إغلاق الموجة الأولى — نطاق RBAC والتواصل والمؤشرات (CLOSE-01)

**الفرع:** `feature/CLOSE-01-rbac-com-metrics`  
**النطاقات المغطاة:** الصلاحيات والنطاقات (`RBAC`)، إدارة أنواع وقوالب الإشعارات (`COM`)، المؤشرات والإحصاءات (`Metrics`).

---

## 1. ملخص ما أُنجز

### أ. الصلاحيات والنطاقات (`RBAC`)

- تثبيت مصدر الحقيقة الموحد (`Database\Seeders\Rbac\RbacCatalog` في `database/seeders/Rbac/RbacCatalog.php`) متطابقاً مع `Solaris_Authorization_Matrix_Wave1.xlsx` (14 دوراً × 55 صلاحية = 770 قاعدة)، مع مزامنة `Database\Seeders\Rbac\RoleSeeder` لتعريفات الأدوار دون أسماء أدوار مكتوبة يدوياً.
- تفعيل حارس النطاق (`ScopeGuard`) والتسلسل الهرمي للنطاقات (`Global` ← `Country` ← `Region` ← `Organization` وفروعها) مع عزل الصلاحيات حسب السياق (`BR-AUTH-001`)، وتطبيق قرار التحقق الثنائي للأدوار الإدارية (`MfaGuard` — `D8` / `NFR-SEC-002`).
- تسجيل الأحداث الأمنية الحساسة في `activity_log` (رفض التحقق الثنائي عبر `MfaGuard`، إسناد وسحب الأدوار، تبديل النطاق النشط، وتجاوز `super_admin`).
- إنجاز وتوثيق واجهات استعلام الصلاحيات والنطاقات وتبديل النطاق النشط في الجلسة (`GET /api/v1/me/permissions`, `GET /api/v1/me/scopes`, `POST /api/v1/me/scope`) وفق تعريفات OpenAPI (`sanctum` و `Accept-Language`) مع عزل الجلسة (`ResolveAccessScope`).
- تطبيق قواعد منع تصعيد الصلاحيات (`RoleAssignmentService`) بما يشمل منع الإسناد الذاتي، احترام تدرج الرتب، تطابق النطاق، وضوابط عضوية المؤسسات، وقصر إسناد `super_admin` على `SuperAdminSeeder` (`BR-AUTH-004` / `D3`).

---

## 2. نسب التغطية الفعلية والتحقق من الجودة (≥ 80%)

| المحور | المكونات الرئيسية | نسبة تغطية الأسطر المحققة | حالة الاختبارات (مجموعة RBAC والأمان) |
| :--- | :--- | :---: | :--- |
| **RBAC** | `PermissionController` (100%)، `ScopeController` (100%)، `ResolveAccessScope` (100%)، `EffectiveAccess` (100%)، `MfaGuard` (100%)، `AccessResolver` (96.40%)، `RoleAssignmentService` (94.02%)، `ScopeGuard` (93.33%) | **93.33% – 100%** (جميع الملفات ≥ 80%) | مجموعة RBAC الموجهة: 74 اختباراً / 377 تأكيداً ناجحة؛ واختبار `AuthorizationMatrixTest` في تشغيل منفصل: 39 اختباراً / 1404 تأكيدات ناجحة، ويغطي مصفوفة 14 دوراً × 55 صلاحية |

---

## 3. الانحرافات عن المتطلبات (Deviations from Requirements)

1. **واجهة إدارة الأدوار (`FR-AUTH-022`):** كلاس `App\Http\Controllers\Api\V1\Admin\UserRoleController` فارغ لأن واجهة إدارة الأدوار غير مطلوبة في الموجة الأولى، بينما منطق الخدمة (`RoleAssignmentService`) والتقييد والتسجيل في `activity_log` مكتمل بالكامل؛ كما أن مسارات مراجعة طلبات نوع الحساب ودعوات المؤسسات منفصلة في وحداتها الخاصة.

---

## 4. المشاكل المعروفة والملاحظات الفنية (Known Issues & Technical Notes)

- **السيدرز الأساسية:** `SuperAdminSeeder` يُعرّف مفتاح سياق الإدارة نصياً بدلاً من استيراده من `RbacCatalog`، كما أن `RoleSeeder` و `PermissionSeeder` يقومان بالإضافة والتحديث دون حذف أي سجلات قديمة غير معرّفة في الكتالوج.
- **طبقة حماية الجلسة (401 مقابل 409):** في مسار `POST /api/v1/me/scope`، يرفض وسيط `session.valid` التوكن غير المرتبط بجلسة برمز `401` قبل وصول الطلب للمتحكم، ويبقى رد `409` داخل `ScopeController` كطبقة حماية دفاعية إضافية.
- **الخلاصة:** لا توجد أي مشاكل حرجة تمنع اعتماد وإطلاق نطاق RBAC ضمن الموجة الأولى.
