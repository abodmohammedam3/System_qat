# دليل إنشاء نسخة العميل وتثبيتها وإرسال التعديلات

هذا الدليل لثلاثة أشخاص في نفس الوقت:

- **أنت (المطوّر):** لتعرف كيف تُنشئ الحزمة وترسلها وكيف ترسل التعديلات.
- **العميل:** ليعرف كيف يثبّت النظام ويستلم التعديلات.
- **الفني/المساعد:** ليعرف ماذا يفحص عند حدوث مشكلة.

اقرأ القسم الذي تحتاجه فقط. كل الأوامر على ويندوز.

---

## الجزء 1: أسئلة سريعة قبل البدء

### هل يجب أن أنقل الملفات إلى قرص معيّن (مثل C:)؟

**لا.** الحزمة تعمل من أي قرص: `C:` أو `D:` أو `E:` أو فلاشة.

- **الحزمة نفسها:** فك ضغطها في أي مسار بسيط. المسار الموصى به `C:\System_qat_delivery`، لكن `D:\تسليم` يعمل أيضاً.
- **مثبّت XAMPP:** السكربت يبحث عنه في كل الأقراص (`C:\xampp`، `D:\xampp`، ...).
- **مسار تثبيت المشروع:** الافتراضي هو `<مجلد XAMPP>\htdocs\System_qat`. أي إن كان XAMPP على `D:` يصبح المشروع على `D:\xampp\htdocs\System_qat`.
- **تغيير المسار يدوياً:** قبل تشغيل `0_install_and_run.bat` افتح `cmd` واكتب:

```
set SQ_INSTALL_DIR=E:\apps\System_qat
"C:\System_qat_delivery\System_qat\setup\0_install_and_run.bat"
```

- **مسار فيه مسافات أو عربي:** مدعوم.
- **أدوات Patch وبوت GitHub:** تكتشف المشروع بنفسها (مجلدها، ثم المجلد الأعلى، ثم فحص الأقراص). لا تحتاج أن تعرف المسار.

**الخلاصة:** لا تفرض قرصاً على العميل. اترك السكربت يكتشف. استخدم `SQ_INSTALL_DIR` فقط إذا أراد العميل مساراً خاصاً.

### هل يحتاج العميل إنترنت؟

| العملية | تحتاج إنترنت؟ |
| :--- | :--- |
| تثبيت XAMPP | لا، إذا كان المثبّت داخل `setup\installers\` |
| نسخ المشروع وتشغيله | لا (`vendor` و`public\build` داخل الحزمة) |
| Composer غير مثبت على الجهاز | **نعم**، أو ثبّته مسبقاً |
| Node.js غير مثبت | لا يحتاج نظام التشغيل اليومي، ويحتاج إنترنت فقط لبناء الواجهة |
| تطبيق Patch محلي | لا |
| بوت GitHub | نعم |

---

## الجزء 2: إنشاء نسخة العميل (على جهازك)

### الخطوة 1: تأكد من الملفات

```
cd C:\Laravel\System_qat
```

تحقق من وجود:

```
artisan
composer.json
vendor\autoload.php
public\build\manifest.json
setup\0_install_and_run.bat
setup\installers\xampp-windows-x64-8.2.12-0-VS16-installer.exe
```

إن كان `public\build\manifest.json` مفقوداً شغّل `npm run build` أولاً. الحزمة يجب أن تحتويه حتى يعمل العميل بلا إنترنت.

### الخطوة 2: ابنِ الحزمة

```
powershell -NoProfile -ExecutionPolicy Bypass -File setup\make_client_package.ps1
```

خيارات:

```
:: مجلد خروج آخر
powershell -NoProfile -ExecutionPolicy Bypass -File setup\make_client_package.ps1 -OutDir D:\delivery

:: اسم آخر
powershell -NoProfile -ExecutionPolicy Bypass -File setup\make_client_package.ps1 -PackageName System_qat_Client_ClientA
```

**النتيجة:** ملف واحد:

```
setup\dist_updates\System_qat_Client_<التاريخ>.zip
```

**ماذا يطبع السكربت؟** المسار، والحجم، والبصمة `SHA256`، وعدد الملفات. **انسخ البصمة، سترسلها مع الملف.**

### الخطوة 3: تحقق قبل الإرسال

```
powershell -NoProfile -Command "$z='C:\Laravel\System_qat\setup\dist_updates\System_qat_Client_20261213.zip'; (Get-Item $z).Length/1MB; (Get-FileHash $z -Algorithm SHA256).Hash; Add-Type -AssemblyName System.IO.Compression.FileSystem; $a=[System.IO.Compression.ZipFile]::OpenRead($z); $a.Entries.Count; $a.Dispose()"
```

**المتوقع:** نحو 180–200 ميجابايت، وعدد ملفات أكبر من 10,000.

### ماذا تحتوي الحزمة؟

```
System_qat\
    artisan
    app\  config\  database\  public\  resources\  routes\  storage\  vendor\
    setup\                       <- كل أدوات التثبيت والتحديث
        installers\xampp-...exe  <- مثبّت XAMPP 8.2.12
    START_HERE.txt               <- رسالة البداية للعميل
```

**مستثنى عمداً:** `.git`، `node_modules`، `tests`، `.env`، ملفات السجل، أرشيفات `setup`، `storage\app\runtime`.

**لا يوجد `.env` في الحزمة.** السكربت ينشئه عند العميل بقيم ذلك الجهاز. هذا مقصود ولا تصلحه.

---

## الجزء 3: إرسال النسخة إلى العميل

### الطريقة 1: رابط سحابي (الأفضل)

1. ارفع ملف `.zip` إلى Google Drive أو OneDrive أو WeTransfer.
2. اجعل الرابط متاحاً لأي شخص لديه الرابط.
3. أرسل الرسالة الجاهزة في الجزء 8.

### الطريقة 2: فلاشة أو قرص خارجي

1. انسخ الملف.
2. بعد النسخ، تحقق من البصمة على الفلاشة قبل التسليم:

```
powershell -NoProfile -Command "(Get-FileHash 'F:\System_qat_Client_20261213.zip' -Algorithm SHA256).Hash"
```

### قواعد الإرسال

- أرسل **الملف المضغوط كما هو**. لا تفك ضغطه وترسله مجلداً.
- لا تعدّل اسم المجلد الداخلي `System_qat`.
- أرسل البصمة في رسالة منفصلة أو مع الرسالة.
- لا تستخدم `.rar` أو أدوات ضغط أخرى.
- لا ترسل `.env` ولا نسخة من قاعدة بيانات جهازك.

---

## الجزء 4: تثبيت النسخة عند العميل

### الخطوة 1: فك الضغط

1. انقر بزر الماوس الأيمن على الملف ثم **Extract All**.
2. اختر مساراً بسيطاً:

```
C:\System_qat_delivery
```

3. تأكد أن المسار الناتج:

```
C:\System_qat_delivery\System_qat\setup\0_install_and_run.bat
```

### الخطوة 2: تأكد من مثبّت XAMPP

افتح المجلد:

```
C:\System_qat_delivery\System_qat\setup\installers\
```

يجب أن ترى ملفاً اسمه:

```
xampp-windows-x64-8.2.12-0-VS16-installer.exe
```

حجمه نحو 150 ميجابايت. إن لم يكن موجوداً، إما أن تضع الملف هناك، أو تتصل بالإنترنت ليُنزّل تلقائياً.

### الخطوة 3: شغّل المثبّت

1. اضغط دبل كلك على:

```
C:\System_qat_delivery\System_qat\setup\0_install_and_run.bat
```

2. تظهر نافذة صلاحيات ويندوز (UAC). اختر **Yes**.
3. لا تغلق النافذة. التثبيت قد يأخذ 10–20 دقيقة في أول مرة.

### ماذا يحدث أثناء التثبيت؟

| الخطوة | التفصيل |
| :--- | :--- |
| 1 | تثبيت XAMPP صامتاً على `C:\xampp` (بلا أسئلة) |
| 2 | تفعيل إضافات PHP المطلوبة |
| 3 | تثبيت Composer إن لم يكن موجوداً |
| 4 | تثبيت Node.js إن لم يكن موجوداً (اختياري) |
| 5 | نسخ المشروع إلى `C:\xampp\htdocs\System_qat` |
| 6 | تشغيل MySQL |
| 7 | إنشاء `.env` وكلمة مرور قاعدة البيانات |
| 8 | إنشاء قاعدة البيانات وتشغيل الجداول والبيانات الأولى |
| 9 | بناء الكاشات |
| 10 | تسجيل الوركر والمجدول |
| 11 | إنشاء اختصار `System_qat` على سطح المكتب |
| 12 | فتح النظام في المتصفح |

### الخطوة 4: أول دخول

1. يفتح المتصفح على `http://127.0.0.1:8000`.
2. اسم المستخدم الافتراضي: `admin@erp.local`.
3. كلمة المرور: **تولّد عشوائياً**. ابحث عنها في:

```
C:\xampp\htdocs\System_qat\setup\install_log.txt
```

ابحث عن كلمة `كلمة مرور` أو `password`. السكربت يطبعها مرة واحدة بين سطرين من الرموز.
4. سيُطلب تغييرها عند أول دخول. غيّرها واحفظها في مكان آمن.

إن أردت كلمة محددة من البداية، قبل التثبيت:

```
set ADMIN_PASSWORD=كلمة-قوية-هنا
```

ثم شغّل `0_install_and_run.bat` من نفس النافذة.

### الخطوة 5: الاستخدام اليومي

بعد التثبيت لا تحتاج فتح XAMPP ولا تشغيل أي ملف. استخدم اختصار سطح المكتب:

```
System_qat
```

ماذا يفعل الاختصار:

1. يفحص MySQL والسيرفر.
2. يشغّل MySQL إن كان متوقفاً.
3. يشغّل السيرفر في نافذة مخفية.
4. يشغّل الوركر.
5. يفتح المتصفح.

### ماذا لو فشل التثبيت؟

1. لا تعِد التشغيل أكثر من مرتين.
2. اقرأ آخر 20 سطراً من:

```
C:\xampp\htdocs\System_qat\setup\install_log.txt
```

أو من مجلد الحزمة:

```
C:\System_qat_delivery\System_qat\setup\install_log.txt
```

3. أرسل هذا السطر إلى الدعم:

```
Select-String -Path "...\install_log.txt" -Pattern "\[FAILED\]"
```

**أشهر الحالات:**

| الرسالة | السبب | الحل |
| :--- | :--- | :--- |
| `Missing helpers\install_helper.ps1` | فك الضغط ناقص | أعد فك الضغط كاملاً |
| `XAMPP was not found` | لا مثبّت ولا إنترنت | ضع المثبّت في `setup\installers\` |
| `Cannot log in to MySQL` | كلمة مرور خاطئة | أدخل بيانات MySQL عند الطلب |
| `PHP extensions could not be enabled` | `php.ini` محمي | شغّل مرة أخرى كمسؤول |
| `port busy` | برنامج آخر على 8000 | ينتقل السكربت للمنفذ التالي تلقائياً |
| `npm run build failed` | Node غير مثبت والواجهة غير مبنية | استخدم حزمة تحتوي `public\build` |

---

## الجزء 5: إرسال التعديلات — الطريقة المحلية (Patch)

هذه الطريقة للتصحيحات السريعة. لا تحتاج إنترنت عند العميل، وتدعم **التعديل والإضافة والحذف**.

### أ. على جهازك: عدّل وابنِ

1. عدّل الملفات أو أضفها أو احذفها في المشروع.
2. إن كان التعديل في الواجهة (CSS/JS/Blade) شغّل:

```
npm run build
```

3. اضغط دبل كلك على:

```
setup\make_patch.bat
```

4. اختر:

| الخيار | متى تستخدمه |
| :--- | :--- |
| `1` | كل التغييرات من آخر حزمة أرسلتها (الافتراضي) |
| `2` | التغييرات غير المحفوظة في Git فقط (مقارنة بـ `HEAD`) |
| `3` | commit أو tag محدد |

**بديل بسطر أوامر:**

```
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\make_patch.ps1 -Base HEAD -Name System_qat_Patch_Fix1
```

5. النتيجة:

```
setup\dist_updates\System_qat_Patch_<التاريخ>.zip
```

6. احفظ البصمة التي يطبعها السكربت.

### ب. ماذا داخل حزمة Patch؟

```
System_qat_Patch_<التاريخ>\
    1_update_patch_dynamic.bat    <- العميل يضغط عليه
    helpers\                      <- أدوات مساعدة (تُنسخ دائماً)
    patch\app\...                 <- الملفات المعدّلة والمضافة بمساراتها
    patch_deleted.txt             <- الملفات المحذوفة أو المعاد تسميتها
    PATCH_INFO.txt                <- ملخص عربي
```

**ملاحظة مهمة:** `public\build` مستثنى من Git، لذلك لا يدخل تلقائياً. إن عدّلت الواجهة:

1. افتح الحزمة المفكوكة.
2. انسخ مجلد `public\build` من المشروع إلى `patch\public\build`.
3. أعد ضغط المجلد قبل الإرسال.

### ج. على جهاز العميل: طبّق

1. فك ضغط الحزمة كما هي. لا تنقل الملفات يدوياً.
2. اضغط دبل كلك على:

```
1_update_patch_dynamic.bat
```

3. انتظر رسالة `SUCCESS`.

ماذا يفعل السكربت:

1. يجد المشروع تلقائياً.
2. يتحقق من PHP 8.2 والأدوات.
3. يقرأ `.env` بأمان.
4. يعمل نسخة احتياطية لقاعدة البيانات (إلزامية).
5. يفحص صياغة كل ملف PHP قبل النسخ.
6. يفعّل وضع الصيانة.
7. ينسخ الملفات ويحذف ما في `patch_deleted.txt`.
8. يشغّل `composer install` إن تغيّرت الحزم.
9. يشغّل `migrate --force`.
10. يصفّر الكاش ويعيد بناءه.
11. يفحص صحة النظام.
12. يخرج من الصيانة ويسجل رقم الإصدار.

**أين النسخة الاحتياطية؟**

```
C:\xampp\htdocs\System_qat\storage\backups\auto_update\<OP_ID>\
    database_before.sql
    replaced_files\
    manifest.json
    operation.log
```

**أين السجل؟**

```
patch_update_log.txt        (بجانب 1_update_patch_dynamic.bat)
```

### د. الحذف وإعادة التسمية

- الحذف تلقائي عبر `patch_deleted.txt`.
- إعادة التسمية تظهر كحذف + إضافة، وتُعالج بنفس الطريقة.
- لا تحذف ملفاً يدوياً على جهاز العميل. اجعل الحزمة تفعل ذلك حتى تُحفظ النسخة.

### هـ. عند فشل Patch

| الرسالة | المعنى | الحل |
| :--- | :--- | :--- |
| `Patch rejected` | مسار غير آمن أو ملف محمي | لا تعدّل الحزمة يدوياً؛ أعد بناءها بشكل صحيح |
| `A patched PHP file has a syntax error` | خطأ في ملف أرسلته | صحّح الملف وأرسل حزمة جديدة |
| `Database backup failed` | لا `mysqldump` أو بيانات خاطئة | تأكد أن MySQL يعمل و`mysqldump.exe` موجود |
| `vendor\autoload.php missing` | المشروع غير مثبّت | شغّل التثبيت أولاً |
| `Migration failed` | خطأ في الترحيل | النظام يبقى في صيانة. راجع `operation.log` والنسخة الاحتياطية |

---

## الجزء 6: إرسال التعديلات — الطريقة من GitHub

هذه الطريقة لا تحتاج أن ترسل ملفاً. العميل ينزّل بنفسه.

### أ. الإعداد مرة واحدة (عندك)

1. تحقق من الإعدادات في:

```
setup\update_config.ini
```

```
Repo=abodmohammedam3/System_qat
Branch=update
```

2. البوت يقرأ من **هذا الفرع فقط**. لا يستخدم `main` ولا `review`.
3. إن كان المستودع خاصاً، ضع رمز GitHub في:

```
setup\update_token.txt
```

سطر واحد فقط. هذا الملف مستثنى من Git ولا يُرسل.

4. اختياري: حدّد ملفات معينة في `setup\update_files.txt`. اتركه فارغاً ليفحص كل الملفات.

### ب. انشر التعديل

1. ارفع التعديلات إلى فرع `update`:

```
git push origin HEAD:update
```

2. تأكد على GitHub أن الفرع يحتوي الملفات الجديدة.
3. **مهم:** الفرع يجب أن يحتوي المشروع كاملاً، لا ملفات التعديل فقط. البوت يبني المقارنة بنفسه.

### ج. العميل يستلم

1. اضغط دبل كلك على:

```
C:\xampp\htdocs\System_qat\setup\4_update_from_github.bat
```

2. البوت:

   - يكتشف المشروع.
   - يعرض اسم الفرع.
   - ينزّل الفرع كمضغوط.
   - يقارن بصمات الملفات.
   - يعرض `New` و`Changed`.
   - ينسخ المختلف فقط.
   - يشغّل `composer install` عند تغيّر الحزم.
   - يبني الواجهة عند تغيّر `resources/`.
   - يشغّل `migrate --force`، ويصفّر الكاش، ويعيد تشغيل الوركر، ويفحص الصحة.

3. **النسخة الاحتياطية:**

```
storage\backups\github_update\<OP_ID>\
```

4. **السجل:**

```
storage\logs\github_update.log
```

### د. تجربة بلا نسخ

```
powershell -NoProfile -ExecutionPolicy Bypass -File "C:\xampp\htdocs\System_qat\setup\helpers\github_update.ps1" -DryRun
```

تظهر قائمة التغييرات فقط. استخدمها قبل أي تحديث حقيقي.

### هـ. حدود بوت GitHub

| الحد | التوضيح |
| :--- | :--- |
| لا يحذف ملفات | يحذّر فقط. الحذف بحزمة Patch |
| يحتاج إنترنت | نعم، في كل تحديث |
| يحتاج فرع `update` | نعم، وإلا يظهر خطأ 404 واضح |
| يحتاج Node لبناء الواجهة | نعم، فقط عند تغيّر `resources/` |
| لا يحفظ قاعدة البيانات | نسخة ملفات فقط، والترحيل مسؤوليتك |

---

## الجزء 7: أي طريقة أستخدم؟

| الحالة | الطريقة |
| :--- | :--- |
| عميل جديد أول مرة | حزمة العميل + `0_install_and_run.bat` |
| تصحيح سريع بلا إنترنت عند العميل | `make_patch.bat` ← `1_update_patch_dynamic.bat` |
| حذف ملف أو إعادة تسمية | Patch فقط |
| تعديل قاعدة البيانات (Migration) | الاثنان يعملان، Patch يضمن نسخة قاعدة أولاً |
| تعديلات كثيرة ومتكررة | فرع `update` + `4_update_from_github.bat` |
| شبكة العميل مقطوعة دائماً | Patch فقط |
| تعديل الواجهة (CSS/JS) | Patch مع نسخ `public\build`، أو GitHub (يبني تلقائياً) |

---

## الجزء 8: رسائل جاهزة للإرسال

### رسالة أول تسليم

```
مرحباً،
مرفق نسخة نظام System_qat.

1. فك ضغط الملف في مسار بسيط مثل C:\System_qat_delivery
2. افتح المجلد: System_qat\setup
3. اضغط دبل كلك على: 0_install_and_run.bat
4. وافق على نافذة الصلاحيات (Yes)
5. انتظر حتى رسالة INSTALLATION COMPLETE
6. بعدها استخدم اختصار System_qat على سطح المكتب

لا تحتاج إنترنت أثناء التثبيت (مثبّت XAMPP مرفق).
بصمة الملف SHA256: <البصمة>
اسم المستخدم: admin@erp.local
كلمة المرور: تظهر مرة واحدة في نهاية التثبيت، وفي الملف:
C:\xampp\htdocs\System_qat\setup\install_log.txt

عند أي مشكلة أرسل لي آخر 20 سطراً من install_log.txt.
```

### رسالة إرسال Patch

```
مرحباً،
مرفق تحديث للنظام.

1. فك ضغط الملف كما هو (لا تنقل الملفات يدوياً)
2. اضغط دبل كلك على: 1_update_patch_dynamic.bat
3. انتظر رسالة SUCCESS

لا تحتاج إنترنت. السكربت يعمل نسخة احتياطية قبل التطبيق.
عند أي مشكلة أرسل لي patch_update_log.txt.
```

### رسالة تفعيل تحديث GitHub

```
مرحباً،
لتحديث النظام من الإنترنت:

1. افتح: C:\xampp\htdocs\System_qat\setup
2. اضغط دبل كلك على: 4_update_from_github.bat
3. انتظر انتهاء التنزيل والتحديث

السكربت ينزّل التعديلات المنشورة فقط، ويحفظ نسخة احتياطية.
إن ظهر خطأ أرسل لي الملف:
C:\xampp\htdocs\System_qat\storage\logs\github_update.log
```

---

## الجزء 9: قائمة فحص قبل كل تسليم

- [ ] `vendor\autoload.php` موجود.
- [ ] `public\build\manifest.json` موجود.
- [ ] مثبّت XAMPP داخل `setup\installers\` وحجمه أكبر من 140 ميجابايت.
- [ ] الحزمة بُنيت بالسكربت، لا بضغط يدوي.
- [ ] `unzip -t` بلا أخطاء.
- [ ] البصمة محفوظة ومرسلة مع الملف.
- [ ] لا `.env` داخل الحزمة.
- [ ] رقم الإصدار في `storage\app\system_version.json` صحيح.
- [ ] جرّبت الحزمة أو Patch على جهاز/مستخدم اختبار قبل الإرسال.

---

## الجزء 10: مواقع مهمة على جهاز العميل

| الملف | المسار |
| :--- | :--- |
| المشروع | `C:\xampp\htdocs\System_qat` (أو `<قرص XAMPP>\htdocs\System_qat`) |
| سجل التثبيت | `...\setup\install_log.txt` |
| سجل التشغيل | `...\storage\logs\launcher.log` |
| سجل Patch | `...\storage\logs\` و`patch_update_log.txt` |
| سجل GitHub | `...\storage\logs\github_update.log` |
| نسخ Patch الاحتياطية | `...\storage\backups\auto_update\` |
| نسخ GitHub الاحتياطية | `...\storage\backups\github_update\` |
| رقم الإصدار | `...\storage\app\system_version.json` |
| إعدادات التشغيل | `...\storage\app\runtime\launcher.env` |
| اختصار سطح المكتب | `%USERPROFILE%\Desktop\System_qat.lnk` |

---

## الجزء 11: ملاحظات صريحة

1. **التثبيت بلا إنترنت يحتاج شرطين:** مثبّت XAMPP داخل الحزمة، وأن يكون Composer موجوداً على الجهاز. إن لم يكن Composer موجوداً ولا إنترنت، يتوقف التثبيت برسالة واضحة. إن أردت ضماناً كاملاً، ضع `composer.phar` في الحزمة أو ثبّت Composer مسبقاً.
2. **بوت GitHub لا يحذف ملفات.** هذا مقصود لحماية العميل.
3. **لا توجد نسخة تلقائية لقاعدة البيانات في بوت GitHub.** استخدم Patch عند تغيير بنية البيانات الحساسة.
4. **إذا فشل Migration، يبقى النظام في الصيانة.** لا تُستعاد قاعدة البيانات تلقائياً حتى لا تضيع معاملات أحدث.
5. **XAMPP المرفق غير موقّع رقمياً.** ويندوز قد يعرض تحذيراً. هذا طبيعي لمثبتات XAMPP الرسمية.
6. **اختبر كل تغيير على جهاز اختبار قبل إرساله.** الدليل الكامل: `setup\AI_ACCEPTANCE_TEST_PLAN.md`.
