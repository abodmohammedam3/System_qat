# خطة الاختبار الشامل لنظام System_qat

> **هذا الملف موجّه إلى نموذج ذكاء اصطناعي لديه صلاحية قراءة وتشغيل الملفات على جهاز ويندوز.**
> اقرأ الملف كاملاً قبل أي أمر. لا تنفّذ أي خطوة على جهاز عميل حقيقي أو قاعدة بيانات إنتاج.
> هدفك: اختبار حزمة التوزيع والتثبيت والتحديث من طرف إلى طرف، وإثبات النتيجة بأدلة.

---

## 1. مهمتك في سطر واحد

أنشئ نسخة عميل، ثبّتها على جهاز آخر أو مستخدم ويندوز آخر، ثم أنشئ تعديلات (ملفات وقاعدة بيانات)، وأرسلها بالطريقتين (حزمة Patch محلية وبوت GitHub)، وتحقق أن كل تعديل وصل وطُبّق فعلاً، ثم اكتب تقريراً بالأدلة.

---

## 2. قواعد إلزامية (اقرأها قبل البدء)

1. **جهاز الاختبار فقط.** لا تختبر على جهاز فيه بيانات عميل حقيقية. استخدم جهازاً افتراضياً (VM) أو مستخدم ويندوز جديداً على جهاز التطوير.
2. **خُذ نسخة Snapshot قبل كل مرحلة.** إن لم يكن ممكناً، خذ نسخة من قاعدة البيانات ومن مجلد المشروع.
3. **لا ترفع شيئاً إلى GitHub ولا تحذف فرعاً** إلا إذا طلب مالك المستودع ذلك صراحةً. استخدم مستودعاً تجريبياً أو فرعاً باسم `update` مخصصاً للاختبار.
4. **لا تعدّل ملفات المشروع الأصلية على جهاز التطوير** إلا في فرع Git منفصل اسمه `qa-test`. ارجع إلى الفرع السابق بعد الاختبار.
5. **لا تنشر ولا ترسل للعميل** أي ملف نتج عن هذا الاختبار.
6. سجّل كل أمر تنفّذه ونتيجته. إن فشل شيء، لا تصلحه بصمت: سجّله في التقرير ثم تابع بقية السيناريوهات.
7. لا تستخدم `sudo` ولا تعطّل جدار الحماية ولا تغيّر إعدادات النظام العامة بلا ضرورة.
8. عند الحاجة لصلاحيات مسؤول في ويندوز: شغّل السكربت كما هو، فهو يطلب UAC بنفسه.

---

## 3. البيئة المطلوبة

| العنصر | المطلوب |
| :--- | :--- |
| الجهاز A (المطوّر) | المشروع `C:\Laravel\System_qat`، Git، PHP 8.2، MySQL، Node.js |
| الجهاز B (العميل) | ويندوز 10/11 نظيف، أو مستخدم ويندوز جديد على نفس الجهاز، بلا XAMPP ولا PHP |
| الشبكة | إنترنت مرة واحدة على الأقل لاختبار بوت GitHub. اختبار Patch لا يحتاج إنترنت |
| المساحة | 5 جيجابايت على الأقل في الجهاز B |
| أدوات | PowerShell 5.1، متصفح، محرر نصوص، Excel أو محرر Markdown للتقرير |

**ملاحظة عن جهاز واحد:** إن لم يتوفر جهاز ثانٍ، أنشئ مستخدماً ويندوز جديداً (مستخدم محلي عادي، ليس مسؤولاً)، وسجّل الدخول به، ونفّذ كل خطوات الجهاز B هناك. هذا يقارب التثبيت الحقيقي.

---

## 4. خريطة الملفات التي ستختبرها

| الملف | من يشغّله | وظيفته |
| :--- | :--- | :--- |
| `setup\make_client_package.ps1` | المطوّر | يبني حزمة العميل الواحدة `.zip` |
| `setup\0_install_and_run.bat` | العميل | تثبيت كامل بضغطة واحدة (XAMPP، المشروع، القاعدة، الاختصار، التشغيل) |
| `setup\System_qat_Launcher.bat` | العميل | التشغيل اليومي السريع (هدف اختصار سطح المكتب) |
| `setup\3_setup_and_launch.bat` | العميل | تثبيت/تشغيل يدوي حين تكون البيئة موجودة |
| `setup\make_patch.bat` | المطوّر | يبني حزمة تعديلات محلية (معدّل/مضاف/محذوف) |
| `1_update_patch_dynamic.bat` | العميل | يطبّق حزمة Patch محلياً بلا إنترنت |
| `setup\4_update_from_github.bat` | العميل | ينزّل تحديثات فرع `update` من GitHub |
| `setup\update_config.ini` | المطوّر | اسم المستودع والفرع |
| `setup\update_files.txt` | المطوّر | قائمة بيضاء اختيارية للملفات |

### مواقع السجلات والنسخ الاحتياطية (ستحتاجها في كل تحقق)

| الملف/المجلد | موقعه |
| :--- | :--- |
| سجل التثبيت | `<المشروع>\setup\install_log.txt` |
| سجل التشغيل اليومي | `<المشروع>\storage\logs\launcher.log` |
| سجل Patch | `patch_update_log.txt` بجانب `1_update_patch_dynamic.bat` |
| نسخة Patch الاحتياطية | `<المشروع>\storage\backups\auto_update\<OP_ID>\` |
| سجل GitHub | `<المشروع>\storage\logs\github_update.log` |
| نسخة GitHub الاحتياطية | `<المشروع>\storage\backups\github_update\<OP_ID>\` |
| رقم الإصدار المثبّت | `<المشروع>\storage\app\system_version.json` |
| إعدادات التشغيل السريع | `<المشروع>\storage\app\runtime\launcher.env` |

---

## 5. طريقة العمل

1. اقرأ هذا الملف كاملاً.
2. أنشئ مجلد أدلة: `C:\qa_evidence\System_qat\<التاريخ>\`.
3. نفّذ المراحل بالترتيب. لا تنتقل لمرحلة قبل حفظ دليلها.
4. لكل اختبار: **افعل ← لاحظ ← احفظ الدليل ← سجّل PASS أو FAIL**.
5. في النهاية اكتب تقريراً بالتنسيق في القسم 12.

**شكل حفظ الدليل:** مجلد لكل اختبار، مثال:

```
C:\qa_evidence\System_qat\2026-12-13\
    T-01_package_build\   (ملف نصي بالأوامر والمخرجات + صورة الشاشة)
    T-05_install\         (install_log.txt + صورة + نسخة من .env بعد حجب كلمة المرور)
    T-12_patch_apply\     (patch_update_log.txt + operation.log + صورة SUCCESS)
```

احفظ مخرجات الأوامر في ملف نصي، مثال:

```
powershell -NoProfile -Command "Get-Content 'C:\xampp\htdocs\System_qat\setup\install_log.txt' -Tail 60" > C:\qa_evidence\...\T-05_install\install_log_tail.txt
```

---

## 6. المرحلة أ — فحص ما قبل الاختبار (بلا تغيير)

### T-01: وجود الملفات الأساسية

```
cd C:\Laravel\System_qat
```
ثم تحقق من وجود: `artisan`، `composer.json`، `setup\0_install_and_run.bat`، `setup\1_update_patch_dynamic.bat`، `setup\make_patch.bat`، `setup\4_update_from_github.bat`، `setup\helpers\`، `setup\installers\`.

**النتيجة المتوقعة:** كلها موجودة.
**دليل:** قائمة الملفات في ملف نصي.

### T-02: سلامة مثبّت XAMPP

```
powershell -NoProfile -Command "$f='C:\Laravel\System_qat\setup\installers\xampp-windows-x64-8.2.12-0-VS16-installer.exe'; (Get-Item $f).Length; (Get-FileHash $f -Algorithm SHA256).Hash"
```

**المتوقع:** الحجم 157,583,456 بايت، والبصمة `12E818CE5AEC79FE646606DF3A80B35DA865EC0213646AD7C92044DCFCEC7535`.
**إن اختلف الحجم أو البصمة:** FAIL. لا تتابع، الملف ناقص أو معدّل.

### T-03: حالة Git

```
git status --short
git branch --show-current
git log -1 --oneline
```

**المتوقع:** تعرف الفرع الحالي وآخر commit. إن كانت هناك تعديلات غير محفوظة، سجّلها.

---

## 7. المرحلة ب — إنشاء حزمة العميل

### T-04: بناء الحزمة

```
cd C:\Laravel\System_qat
powershell -NoProfile -ExecutionPolicy Bypass -File setup\make_client_package.ps1
```

**المتوقع:**
- ملف واحد في `setup\dist_updates\System_qat_Client_<التاريخ>.zip`.
- السكربت يطبع `Package` و`Size` و`SHA256` و`Files`.
- الحجم نحو 180–200 ميجابايت.

احفظ المخرجات كاملة كدليل.

### T-05: فحص محتوى الحزمة

```
powershell -NoProfile -Command "$z='C:\Laravel\System_qat\setup\dist_updates\System_qat_Client_20261213.zip'; Add-Type -AssemblyName System.IO.Compression.FileSystem; $a=[System.IO.Compression.ZipFile]::OpenRead($z); $a.Entries.Count; ($a.Entries | Where-Object { $_.FullName -match '\.env$|node_modules|/tests/|dist_updates|storage/app/runtime' } | Select-Object -First 10 -ExpandProperty FullName); $a.Dispose()"
```

**المتوقع:**
- عدد الملفات أكثر من 10,000.
- لا تظهر أي نتائج للملفات المستثناة (`.env`، `node_modules`، `tests`، `dist_updates`، `storage/app/runtime`).
- يوجد مدخل واحد للجذر اسمه `System_qat/`.
- يوجد `System_qat/setup/installers/xampp-...exe`.
- يوجد `System_qat/vendor/autoload.php` و`System_qat/public/build/manifest.json`.

### T-06: فحص سلامة الأرشيف

```
unzip -t "C:\Laravel\System_qat\setup\dist_updates\System_qat_Client_20261213.zip" | tail -3
```

**المتوقع:** `No errors detected`.

---

## 8. المرحلة ج — التثبيت على جهاز/مستخدم آخر

> إن استخدمت مستخدم ويندوز جديداً: سجّل الدخول به، ولا تنسخ ملفات من مجلد المستخدم القديم.

### T-07: نقل الحزمة

1. انسخ ملف `.zip` إلى الجهاز B (شبكة، فلاشة، أو مشاركة).
2. تحقق من البصمة على الجهاز B بعد النسخ:

```
powershell -NoProfile -Command "(Get-FileHash 'D:\System_qat_Client_20261213.zip' -Algorithm SHA256).Hash"
```

**المتوقع:** نفس البصمة التي طبعها سكربت البناء. إن اختلفت: FAIL (النقل أفسد الملف). أعد النقل.

### T-08: فك الضغط في مسار بسيط

1. فك الضغط إلى `C:\System_qat_delivery`.
2. تحقق أن المسار الناتج هو `C:\System_qat_delivery\System_qat\setup\`.

**اختبار مسار فيه مسافات** (سيناريو منفصل، رقمه T-08b): أعد فك الضغط إلى `C:\QA Test Folder\Delivery Copy` ثم كرر T-09. المتوقع: ينجح أيضاً.

**اختبار مسار عربي** (T-08c): فك الضغط إلى `C:\اختبار النظام\تسليم`. المتوقع: ينجح. إن فشل، سجّل FAIL مع الرسالة.

### T-09: التثبيت بضغطة واحدة

1. من داخل `C:\System_qat_delivery\System_qat\setup\` اضغط دبل كلك على `0_install_and_run.bat`.
2. وافق على UAC.
3. لا تلمس الجهاز حتى تنتهي الرسالة `INSTALLATION COMPLETE` أو تظهر رسالة `[FAILED]`.

**المتوقع بالترتيب:**
1. يوجد مثبّت XAMPP ويُثبَّت صامتاً على `C:\xampp`.
2. PHP يعمل والإضافات مفعّلة.
3. Composer موجود أو يُنزَّل.
4. المشروع نُسخ إلى `C:\xampp\htdocs\System_qat`.
5. MySQL يعمل.
6. `.env` أُنشئ.
7. `migrate` ثم `db:seed` مرة واحدة.
8. الكاشات بُنيت.
9. مهام الوركر والمجدول سُجّلت.
10. اختصار `System_qat` على سطح المكتب.
11. النظام يفتح في المتصفح.

**التحقق بعد الانتهاء:**

```
powershell -NoProfile -Command "Get-Content 'C:\xampp\htdocs\System_qat\setup\install_log.txt' -Tail 60"
powershell -NoProfile -Command "Select-String -Path 'C:\xampp\htdocs\System_qat\setup\install_log.txt' -Pattern '\[FAILED\]|\[WARNING\]'"
Test-Path 'C:\xampp\htdocs\System_qat\artisan'
Test-Path 'C:\xampp\htdocs\System_qat\.env'
Test-Path 'C:\xampp\htdocs\System_qat\vendor\autoload.php'
Test-Path 'C:\xampp\htdocs\System_qat\public\build\manifest.json'
Test-Path "$env:USERPROFILE\Desktop\System_qat.lnk"
```

**المتوقع:** لا `[FAILED]`، وكل `Test-Path` = `True`.

**تحقق قاعدة البيانات:**

```
C:\xampp\mysql\bin\mysql.exe -u root -e "SHOW DATABASES LIKE 'hash_dp'; USE hash_dp; SELECT COUNT(*) AS migrations FROM migrations; SELECT COUNT(*) AS users FROM users;"
```

**المتوقع:** قاعدة `hash_dp` موجودة، عدد migrations أكبر من صفر، وحساب مدير واحد على الأقل.

**تحقق الوركر والمجدول:**

```
schtasks /query /fo LIST | findstr /i "System_qat"
```

**المتوقع:** مهمتان: وركر ومجدول. إن لم توجد، سجّلها WARNING لا FAIL لأن السكربت يعتبرها تحذيراً.

**كلمة مرور المدير:** إن لم تضبط `ADMIN_PASSWORD`، يولّد السكربت كلمة عشوائية ويطبعها مرة واحدة في مخرجات `db:seed`. ابحث عنها في السجل:

```
powershell -NoProfile -Command "Select-String -Path 'C:\xampp\htdocs\System_qat\setup\install_log.txt' -Pattern 'كلمة مرور|password' -Context 0,3"
```

**المتوقع:** سطران يفصلان الكلمة، أو رسالة أن `ADMIN_PASSWORD` كان محدداً. إن لم تجدها، افتح النظام واستخدم شاشة استعادة كلمة المرور أو أعد التثبيت مع `set ADMIN_PASSWORD=...`.

### T-10: الدخول إلى النظام

1. افتح `http://127.0.0.1:8000`.
2. سجّل الدخول بحساب المدير.
3. تحقق أن الصفحة الرئيسية تفتح بلا خطأ 500، وأن القوائم العربية تظهر.

**المتوقع:** دخول ناجح. إن ظهرت شاشة تغيير كلمة المرور الإجبارية، فهذا سلوك صحيح؛ غيّرها وسجّل الملاحظة.

**دليل:** صورة للشاشة + نتيجة:

```
powershell -NoProfile -Command "(Invoke-WebRequest 'http://127.0.0.1:8000/login' -UseBasicParsing).StatusCode"
```

### T-11: التشغيل اليومي والاختصار

1. أغلق المتصفح.
2. اقفل نافذة السيرفر إن كانت ظاهرة (السكربت يشغّله مخفياً).
3. اضغط دبل كلك على اختصار `System_qat` على سطح المكتب.
4. قِس الزمن حتى ظهور الصفحة.

**المتوقع:** لا نوافذ سوداء، لا أسئلة، النظام يفتح في أقل من 10 ثوانٍ على جهاز بارد، ونحو 4 ثوانٍ أو أقل بعد أول تشغيل.
**عند الفشل:** افحص `storage\logs\launcher.log`.

### T-12: إعادة تشغيل الجهاز

1. أعد تشغيل الجهاز B.
2. لا تفتح XAMPP يدوياً.
3. اضغط اختصار سطح المكتب.

**المتوقع:** يشغّل MySQL تلقائياً ثم السيرفر ثم يفتح المتصفح.
**إن فشل:** سجّل FAIL مع آخر 20 سطراً من `launcher.log`.

### T-13: تثبيت ثانٍ على نفس الجهاز (Idempotency)

شغّل `0_install_and_run.bat` مرة أخرى في نفس مسار الحزمة.

**المتوقع:** ينتهي بنجاح، ويحافظ على `.env` وقاعدة البيانات، ولا يعيد Seeders (لأن القاعدة غير فارغة).
**التحقق:** عدد الحسابات لم يتضاعف، و`install_log.txt` يظهر فيه `Existing .env preserved` و`Existing APP_KEY preserved`، ولا يظهر `First installation`.
**إن ظهر Seeders ثانياً:** FAIL (خطر تكرار البيانات).

---

## 9. المرحلة د — تعديلات الملفات وقاعدة البيانات

> نفّذ هذه المرحلة على الجهاز A في فرع Git منفصل، ولا تعمل على `main` أو `review`.

### T-14: تجهيز فرع اختبار

```
cd C:\Laravel\System_qat
git checkout -b qa-test
git status
```

سجّل اسم آخر commit قبل البدء (ستحتاجه كـ `BASE`).

### T-15: تعديل ملف موجود (Modify)

اختر ملفاً آمناً للعرض، مثال `resources/views/auth/login.blade.php` أو أي `app/Http/Controllers` بسيط. أضف تعليقاً مميزاً:

```php
// QA-MARKER-MODIFY-2026-12-13
```

احفظ التغيير. لا تعمل commit بعد.

### T-16: إضافة ملف جديد (Add)

أنشئ:

```
resources/views/qa_probe.blade.php
```

بداخله نص عربي واضح: `System_qat QA probe page`.
ثم أضف مساراً مؤقتاً لعرضه إن أردت التحقق البصري، أو اكتف بفحص وجود الملف ومحتواه بعد التطبيق.

### T-17: تعديل قاعدة البيانات (Migration)

أنشئ ملف migration:

```
php artisan make:migration qa_add_probe_column --table=users
```

عدّل `up()` ليضيف عموداً:

```php
Schema::table('users', function (Blueprint $table) {
    $table->string('qa_probe')->nullable();
});
```

و`down()`:

```php
Schema::table('users', function (Blueprint $table) {
    $table->dropColumn('qa_probe');
});
```

**تحقق على الجهاز A قبل الإرسال:** لا تشغّل `migrate` على قاعدة التطوير إلا إن أردت. الأفضل ترك الترحيل للعميل لتختبر أن Migration يعمل من الحزمة.

### T-18: تعديل الواجهة (Build)

1. عدّل شيئاً في `resources/css/app.css` أو `resources/js/app.js`، مثال إضافة صنف `.qa-build-marker { color: #123456; }`.
2. شغّل:

```
npm run build
```

**المتوقع:** `public/build/manifest.json` وملفات `public/build/assets/` تتغير.

**تنبيه مهم:** `public/build` مستثنى في Git، لذلك `make_patch.bat` لا يضمّه تلقائياً. لإرساله:

1. بعد بناء حزمة Patch، فك ضغطها.
2. انسخ مجلد `public\build` من المشروع إلى `<حزمة>\patch\public\build`.
3. أعد ضغط المجلد (نفس اسم المجلد) قبل الإرسال.

بديل مقبول: تجاهل بناء الأصول في حزمة Patch، ودع العميل يشغّل `npm run build` أو استخدم بوت GitHub الذي يبني تلقائياً عند تغيّر `resources/`.

### T-19: حذف ملف (Delete)

الملف المحذوف يجب أن يكون **متتبعاً في Git** ليظهر في قائمة الحذف. لذلك:

1. اعمل commit للتعديلات السابقة في `qa-test`.
2. أنشئ ملفاً متتبعاً إضافياً:

```
resources/views/qa_delete_me.blade.php
git add resources/views/qa_delete_me.blade.php
git commit -m "QA: add temporary file for delete test"
```

3. احذف الملف من القرص:

```
git rm resources/views/qa_delete_me.blade.php
git commit -m "QA: delete temporary file"
```

**النتيجة:** الفرق بين commit الإضافة وcommit الحذف يعطي حالة `D`.

---

## 10. المرحلة هـ — إرسال Patch وتطبيقه

### T-20: بناء حزمة Patch

```
cd C:\Laravel\System_qat
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\make_patch.ps1 -Base <BASE> -Name System_qat_Patch_QA1 -NoExplorer
```

استبدل `<BASE>` بمعرّف commit قبل تعديلاتك (من T-14).

**المتوقع:** سطور `PATCH_ZIP=` و`PATCH_SHA256=` و`PATCH_FILES=` و`PATCH_DELETED=`، وملف في `setup\dist_updates\System_qat_Patch_QA1.zip`.

**تحقق من المحتوى:**

```
powershell -NoProfile -Command "Add-Type -AssemblyName System.IO.Compression.FileSystem; $a=[System.IO.Compression.ZipFile]::OpenRead('C:\Laravel\System_qat\setup\dist_updates\System_qat_Patch_QA1.zip'); $a.Entries | Select-Object -ExpandProperty FullName; $a.Dispose()"
```

**المتوقع أن يظهر:**
- `System_qat_Patch_QA1\1_update_patch_dynamic.bat`
- `System_qat_Patch_QA1\helpers\...`
- `System_qat_Patch_QA1\patch\resources\views\qa_probe.blade.php`
- `System_qat_Patch_QA1\patch\resources\views\auth\login.blade.php`
- `System_qat_Patch_QA1\patch\database\migrations\...qa_add_probe_column.php`
- `System_qat_Patch_QA1\patch_deleted.txt` (عند وجود حذف)

**المتوقع ألا يظهر:** `.env`، `vendor/`، `node_modules/`، `storage/`، أي `.zip` أو `.exe`.

### T-21: نقل الحزمة والتحقق

انسخ `System_qat_Patch_QA1.zip` إلى الجهاز B، وتحقّق من البصمة، ثم فك الضغط في `C:\qa_patches\QA1`.

### T-22: تطبيق الحزمة (Patch 1)

1. اضغط دبل كلك على `1_update_patch_dynamic.bat` داخل مجلد الحزمة المفكوك.
2. راقب الخطوات حتى `SUCCESS`.

**المتوقع:**
- يكتشف المشروع تلقائياً في `C:\xampp\htdocs\System_qat`.
- ينشئ نسخة قاعدة بيانات إلزامية.
- يفحص صياغة PHP.
- يفعّل وضع الصيانة.
- ينسخ الملفات.
- يشغّل `migrate --force`.
- يصفّر ويعيد بناء الكاش.
- يفحص الصحة.
- يخرج من الصيانة ويعرض `SUCCESS`.

**التحقق:**

```
powershell -NoProfile -Command "Get-Content 'C:\qa_patches\QA1\patch_update_log.txt' -Tail 40"
powershell -NoProfile -Command "Select-String -Path 'C:\qa_patches\QA1\patch_update_log.txt' -Pattern '\[FAILED\]'"
powershell -NoProfile -Command "Select-String -Path 'C:\xampp\htdocs\System_qat\resources\views\auth\login.blade.php' -Pattern 'QA-MARKER-MODIFY'"
Test-Path 'C:\xampp\htdocs\System_qat\resources\views\qa_probe.blade.php'
Get-ChildItem 'C:\xampp\htdocs\System_qat\storage\backups\auto_update' | Sort-Object LastWriteTime -Descending | Select-Object -First 1
Get-Content 'C:\xampp\htdocs\System_qat\storage\app\system_version.json'
```

**المتوقع:** العلامة موجودة، الملف الجديد موجود، مجلد نسخة احتياطية جديد فيه `database_before.sql` و`replaced_files` و`manifest.json` و`operation.log`، وملف الإصدار يحمل `patch:`.

**التحقق من قاعدة البيانات:**

```
C:\xampp\mysql\bin\mysql.exe -u root -e "USE hash_dp; SHOW COLUMNS FROM users LIKE 'qa_probe'; SELECT migration FROM migrations ORDER BY id DESC LIMIT 5;"
```

**المتوقع:** العمود `qa_probe` موجود، وآخر migration هو `qa_add_probe_column`.
**إن لم يوجد العمود:** FAIL حتى لو قال السكربت SUCCESS. هذه أهم نقطة تحقق.

### T-23: التحقق من الكاش

```
powershell -NoProfile -Command "Get-ChildItem 'C:\xampp\htdocs\System_qat\bootstrap\cache' | Select-Object Name, LastWriteTime"
```

**المتوقع:** `config.php` و`routes-v7.php` (وما شابه) بتاريخ حديث، ومجلد `views` فيه ملفات جديدة.
**تحقق وظيفي:** أعد تحميل صفحة الدخول واطلب صفحة داخلية؛ لا يظهر خطأ 500 ولا صفحة بيضاء.

### T-24: التحقق من بناء الواجهة

- إن نسخت `public\build` داخل الحزمة: افحص وجود `qa-build-marker` في ملفات `public/build/assets/*.css`:

```
powershell -NoProfile -Command "Select-String -Path 'C:\xampp\htdocs\System_qat\public\build\assets\*.css' -Pattern 'qa-build-marker' | Select-Object -First 3"
```

- إن لم تنقلها: افتح الصفحة وتحقق أن التصميم سليم، ثم سجّل أن بناء الأصول لم يُختبر في هذا المسار.

### T-25: تطبيق حزمة الحذف (Patch 2)

1. ابنِ حزمة ثانية بالفرع نفسه، بـ `-Base` = آخر commit بعد إضافة الملف المؤقت (أي الأساس الذي يظهر فيه الحذف)، و`-Name System_qat_Patch_QA2`.
2. تحقق أن `patch_deleted.txt` موجود ويحتوي `resources/views/qa_delete_me.blade.php`.
3. طبّقها على الجهاز B.

**المتوقع:**
- السكربت يطبع `Removing files listed in patch_deleted.txt`.
- الملف غير موجود بعد التطبيق.

**التحقق:**

```
Test-Path 'C:\xampp\htdocs\System_qat\resources\views\qa_delete_me.blade.php'
powershell -NoProfile -Command "Get-Content 'C:\qa_patches\QA2\patch_update_log.txt' | Select-String 'Deletion|DELETED|Removing'"
```

**المتوقع:** `False`، وسطر يذكر تطبيق قائمة الحذف.

### T-26: تطبيق الحزمة نفسها مرتين

طبّق `System_qat_Patch_QA1` مرة أخرى.

**المتوقع:** ينتهي بنجاح أو برسالة واضحة أن الملفات نفسها، ولا يتلف شيئاً. الملفات المحذوفة سابقاً لا تعود. لا تظهر أخطاء PHP.

### T-27: اختبار العودة عن التعديل (Rollback)

1. أنشئ حزمة Patch تحتوي ملف PHP فيه خطأ صياغة مقصود (احذف فاصلة منقوطة).
2. طبّقها.

**المتوقع:** يرفضها السكربت في خطوة `Patch PHP Syntax Check`، ويطبع `[FAILED]`، ولا ينسخ أي ملف، ولا يدخل في صيانة دائمة.

**التحقق:** الملف الأصلي على الجهاز B لم يتغير (قارن البصمة قبل وبعد).

### T-28: اختبار حزمة مرفوضة (أمان)

جهّز حزمة Patch فيها `patch\.env` أو مسار فيه `..` أو رابط رمزي.

**المتوقع:** `[FAILED]` برسالة رفض، ولا نسخ. لا تُنشئ الحزمة يدوياً لتجاوز الفحص؛ الغرض إثبات أن الفحص يعمل.

---

## 11. المرحلة و — بوت GitHub

### T-29: تجهيز فرع `update`

1. تأكد أن لديك إذن المالك.
2. من الجهاز A:

```
git checkout qa-test
git push origin qa-test:update
```

**المتوقع:** فرع `update` موجود على GitHub ويحتوي المشروع كاملاً.

### T-30: الفحص التجريبي بلا نسخ

على الجهاز B:

```
powershell -NoProfile -ExecutionPolicy Bypass -File "C:\xampp\htdocs\System_qat\setup\helpers\github_update.ps1" -DryRun
```

**المتوقع:** يطبع `New` و`Changed` و`Same` و`Skipped`، ولا ينسخ شيئاً.

### T-31: التطبيق الفعلي

1. اضغط دبل كلك على `setup\4_update_from_github.bat` على الجهاز B.
2. راقب حتى الانتهاء.

**المتوقع:**
- يعرض المشروع والفرع `update`.
- ينزّل الفرع كمضغوط.
- يقارن البصمات (SHA-256).
- ينسخ المختلف فقط.
- يشغّل `composer install` عند تغيّر الحزم.
- يبني الواجهة عند تغيّر `resources/`.
- يشغّل `migrate --force`، ويصفّر الكاش، ويعيد تشغيل الوركر، ويفحص الصحة.

**التحقق:**

```
powershell -NoProfile -Command "Get-Content 'C:\xampp\htdocs\System_qat\storage\logs\github_update.log' -Tail 60"
powershell -NoProfile -Command "Get-Content 'C:\xampp\htdocs\System_qat\storage\app\system_version.json'"
```

**المتوقع:** سطور `New`/`Changed` صحيحة، وسجل بلا أخطاء، وملف إصدار محدّث بمصدر `github`.

### T-32: التحقق أن البوت لا يحذف

احذف ملفاً في فرع `update` وارفع الحذف، ثم شغّل البوت.

**المتوقع:** البوت يحذّر أن الملف موجود محلياً وغير موجود في الفرع، **ولا يحذفه**. الحذف مسؤولية حزمة Patch فقط. سجّل هذه النتيجة كسلوك مقصود.

### T-33: فرع غير موجود

غيّر مؤقتاً في `update_config.ini`:

```
Branch=no_such_branch_qa
```

ثم شغّل `4_update_from_github.bat`.

**المتوقع:** رسالة خطأ واضحة عن 404 أو فرع غير موجود، وتوقف بلا نسخ. أعد `Branch=update` بعد الاختبار.

### T-34: مستودع خاص (اختياري)

1. أنشئ مستودعاً خاصاً تجريبياً.
2. ضع رمز وصول في `setup\update_token.txt` (سطر واحد).
3. غيّر `Repo` و`Branch` مؤقتاً.
4. شغّل البوت.

**المتوقع:** نجاح التحديث. ثم احذف `update_token.txt` وأعد المحاولة: المتوقع رسالة خطأ مصادقة واضحة.
**تنبيه:** لا تضع الرمز في Git ولا في التقرير.

### T-35: قائمة بيضاء

أضف في `update_files.txt` سطراً واحداً مثل:

```
routes/web.php
```

شغّل البوت.

**المتوقع:** يحدّث `routes/web.php` فقط ويتجاهل بقية التغييرات. أعد الملف فارغاً بعد الاختبار.

---

## 12. المرحلة ز — سيناريوهات الفشل والظروف الحدّية

| # | السيناريو | كيف تنفّذه | المتوقع |
| :--- | :--- | :--- | :--- |
| T-36 | MySQL متوقف | أوقف MySQL ثم شغّل الاختصار | يشغّله تلقائياً، أو رسالة تطلب فتح XAMPP Control Panel وتشغيل MySQL، وسجل واضح |
| T-37 | المنفذ 8000 مشغول | شغّل برنامجاً على 8000 ثم الاختصار | ينتقل للمنفذ التالي أو يعرض رسالة واضحة، ولا يعطّل النظام |
| T-38 | حزمة Patch بلا `vendor` | احذف `vendor` من المشروع ثم طبّق Patch | رسالة واضحة أن `vendor\autoload.php` مفقود، وتوقف بلا تلف |
| T-39 | مثبّت XAMPP مفقود + بلا إنترنت | انسخ الحزمة بلا مثبّت، واقطع الشبكة | رسالة `XAMPP was not found` مع إرشاد واضح. لا تعليق ولا شاشة سوداء صامتة |
| T-40 | بلا Composer وبلا إنترنت | جهاز نظيف، اقطع الشبكة | سجّل السلوك. **المتوقع حالياً:** توقف برسالة واضحة أن Composer غير موجود. هذا حد معروف: التثبيت بلا إنترنت يحتاج Composer وNode مثبتين مسبقاً أو متصلين |
| T-41 | قاعدة بيانات بكلمة مرور | اضبط كلمة مرور لـ root ثم أعد التثبيت | يطلب بيانات MySQL ويكتبها في `.env`، أو رسالة واضحة إن كانت خاطئة |
| T-42 | مجلد فيه مسافات/عربي | T-08b وT-08c | نجاح كامل |
| T-43 | مسار تثبيت على قرص D | `set SQ_INSTALL_DIR=D:\apps\System_qat` ثم شغّل `0_install_and_run.bat` | يثبّت هناك ويشغّل، والاختصار يشير إليه |
| T-44 | مفتاح APP_KEY موجود | أعد التثبيت على نسخة قائمة | لا يغيّر `APP_KEY` (وإلا فسدت البيانات المشفرة) |
| T-45 | Patch بلا تغييرات | `make_patch.ps1 -Base HEAD` بلا تعديلات | رسالة `Nothing to send` وخروج بالرمز 3، بلا ملف zip |
| T-46 | Patch لحذف ملف غير موجود | حزمة فيها `patch_deleted.txt` لملف محذوف مسبقاً | يستمر بلا فشل، والملف المفقود يُتخطى بهدوء. تحقق أن السجل يذكر `DELETED=` بعدد أقل من أسطر القائمة، وأن النتيجة النهائية SUCCESS |
| T-47 | Migration فاشلة | Migration بخطأ SQL مقصود | `[CRITICAL]`، النظام يبقى في صيانة، النسخة الاحتياطية مذكورة في الرسالة |
| T-48 | مساحة قرص منخفضة | املأ قرص الاختبار (بحذر) | رسالة خطأ واضحة، لا نسخة نصف مكتملة تُعتبر ناجحة |
| T-49 | إيقاف العملية بالمنتصف | أغلق نافذة Patch في منتصف النسخ | النظام قد يبقى في صيانة. المتوقع: وجود نسخة احتياطية كاملة وبيانات كافية للاستعادة. سجّل السلوك، وانتقل |
| T-50 | تشغيل سكربت Patch من داخل مجلد المشروع | ضع الحزمة داخل `C:\xampp\htdocs\System_qat\qa_patch` | يكتشف المشروع (المجلد الأعلى) ويطبّق بلا أسئلة |

---

## 13. تقرير النتيجة

اكتب ملفاً واحداً: `C:\qa_evidence\System_qat\<التاريخ>\REPORT.md` بهذا الشكل:

```markdown
# تقرير اختبار System_qat - <التاريخ>

## الملخص
- عدد الاختبارات: xx
- نجح: xx | فشل: xx | لم يُنفّذ: xx
- الحكم: جاهز للتسليم / جاهز بشروط / غير جاهز

## البيئة
- الجهاز A: ويندوز <الإصدار>، PHP <الإصدار>، MySQL <الإصدار>
- الجهاز B: ويندوز <الإصدار>، مستخدم <جديد/عادي/مسؤول>
- مسار التثبيت: <المسار>
- نسخة الحزمة: <اسم الملف> / SHA256 <البصمة>

## جدول النتائج
| # | الاختبار | المتوقع | النتيجة | الدليل |
| :--- | :--- | :--- | :--- | :--- |
| T-01 | وجود الملفات | كلها موجودة | PASS | T-01_files.txt |

## المشاكل
### QA-01: <عنوان>
- الشدة: حرجة / عالية / متوسطة / منخفضة
- الاختبار: T-xx
- الخطوات: ...
- النتيجة الفعلية: ...
- المتوقع: ...
- السجل: مسار الملف والأسطر
- اقتراح الإصلاح: ...

## ما لم يُختبر ولماذا
- ...

## ملاحظات على التوثيق
- ...
```

**حدود الشدة:**
- **حرجة:** فشل التثبيت أو Migration أو ضياع بيانات.
- **عالية:** تعديل لا يُطبّق، أو كاش قديم، أو رفض حزمة صحيحة.
- **متوسطة:** رسالة خطأ غير واضحة أو خطوة تحتاج تدخلاً يدوياً.
- **منخفضة:** صياغة أو ترتيب رسائل.

---

## 14. معايير القبول النهائية

اعتبر النظام جاهزاً للتسليم فقط إذا تحقق كل ما يلي:

1. T-02 وT-06 نجحا: الحزمة كاملة وسليمة.
2. T-09 نجح بلا `[FAILED]`، ومع اختصار سطح مكتب عامل.
3. T-10 نجح: دخول فعلي للنظام.
4. T-13 نجح: لا تكرار للبيانات عند التثبيت الثاني.
5. T-22 نجح: ملف معدّل وملف جديد وMigration ظهرت فعلاً في النظام وقاعدة البيانات.
6. T-23 نجح: الكاش أُعيد بناؤه.
7. T-25 نجح: الملف المحذوف اختفى فعلاً.
8. T-27 وT-28 نجحا: الحزم السيئة تُرفض بلا تلف.
9. T-31 نجح: بوت GitHub طبّق تعديلاً فعلياً، أو T-33 نجح إن كان الفرع غير متاح.
10. لا مشاكل حرجة أو عالية مفتوحة.

---

## 15. ما لا يغطيه هذا الاختبار

- الأداء تحت حمل حقيقي (آلاف المستخدمين).
- نسخ MySQL من نوع MyISAM أثناء الكتابة.
- التثبيت على ويندوز Server أو على استضافة إنتاج.
- اختبار شاشات النظام الوظيفية كلها (هذا اختبار توزيع وتحديث، لا اختبار وظيفي كامل).
- استعادة قاعدة البيانات تلقائياً بعد Migration فاشلة: النظام لا يفعلها عمداً لحماية البيانات الأحدث.

اذكر هذه الحدود في التقرير حتى لا تُفهم النتيجة على أنها ضمان كامل.
