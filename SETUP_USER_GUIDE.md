# دليل المستخدم النهائي — System_qat

هذا الدليل للعميل أو المستخدم غير التقني. يشرح التثبيت والتشغيل والإيقاف والتحديث والنسخ الاحتياطي والاستعادة والتشخيص.

> ملاحظة عن الأنظمة: الإصدار الحالي تم اختباره فعلياً على Windows 10 x64. لم يُختبر على Windows 11 أو Windows 7/8 بعد.

---

## 1. تثبيت النظام لأول مرة

### المتطلبات
- جهاز Windows 10/11 (64 بت).
- مساحة فارغة لا تقل عن 1 جيجابايت.
- **لا تحتاج** إلى تثبيت PHP أو Composer أو Node.js أو Git يدوياً.
- **لا تحتاج إلى إنترنت** إذا كانت حزمة العميل تحتوي مثبّت XAMPP داخل `setup\installers\`.

### الخطوات
1. فك ضغط حزمة العميل `System_qat_Client_*.zip` في مسار بسيط، مثل:
   `C:\System_qat_delivery`
2. افتح المجلد:
   `C:\System_qat_delivery\System_qat\setup\`
3. تأكد من وجود مثبّت XAMPP في:
   `setup\installers\xampp-windows-x64-8.2.12-0-VS16-installer.exe`
   (الحجم نحو 150 ميجابايت. الملف الناقص لا يعمل).
4. اضغط ضغطتين على:
   `0_install_and_run.bat`
5. وافق على نافذة صلاحيات Windows (UAC) عند ظهورها. السبب: تثبيت XAMPP وتسجيل مهام التشغيل الخلفي يحتاج صلاحيات مسؤول.
6. انتظر حتى رسالة `INSTALLATION COMPLETE`. المثبت يقوم بـ:
   - تثبيت XAMPP (PHP + MariaDB) صامتاً.
   - تفعيل امتدادات PHP المطلوبة.
   - نسخ المشروع إلى مجلد التثبيت (الافتراضي `<قرص XAMPP>\htdocs\System_qat`).
   - إنشاء `.env` و`APP_KEY` وقاعدة البيانات والجداول والبيانات الأولى.
   - تسجيل الوركر والمجدول واختصار سطح المكتب `System_qat`.
   - فتح النظام في المتصفح.
7. إذا كانت MySQL لديك بكلمة مرور، سيطلب المثبت اسم المستخدم وكلمة المرور ويحفظهما في `.env` فقط.

> إذا وُجد تثبيت سابق في المجلد الهدف فإن المثبت **يتوقف لحماية الملفات والبيانات**. استخدم اختصار `System_qat` للتشغيل أو أدوات التحديث للتحديث.

### بعد التثبيت
- لا تفتح XAMPP ولا تشغّل أي ملف يومياً.
- استخدم اختصار **System_qat** على سطح المكتب.
- سجّل الدخول من بيانات المدير التي تظهر في `setup\install_log.txt` عند أول تثبيت، وغيّر كلمة المرور فوراً.

### مسار تثبيت مختلف (اختياري)
افتح نافذة الأوامر (cmd) ونفّذ:
```bat
set SQ_INSTALL_DIR=D:\Business\System_qat
"C:\System_qat_delivery\System_qat\setup\0_install_and_run.bat"
```
المسارات التي تحتوي مسافات أو أحرف عربية مدعومة.

---

## 2. تشغيل النظام

- اضغط ضغطتين على اختصار **System_qat** على سطح المكتب، أو على:
  `setup\System_qat_Launcher.bat`
- ما يحدث تلقائياً:
  1. يتحقق هل النظام يعمل بالفعل؛ إن كان يعمل يفتح المتصفح فقط دون تشغيل نسخة ثانية.
  2. يتحقق من قاعدة البيانات ويحاول تشغيل MariaDB إن كانت متوقفة.
  3. إن كان المنفذ 8000 مشغولاً ببرنامج آخر ينتقل تلقائياً إلى منفذ حر ويحدّث الإعداد.
  4. يشغّل خادم PHP في نافذة مخفية.
  5. ينتظر استجابة HTTP ثم يفتح المتصفح.
- سجل التشغيل: `storage\logs\launcher.log`

### حالة التشغيل
```bat
setup\System_qat_Launcher.bat status
```
- `SERVER=RUNNING` / `SERVER=STOPPED`
- `MYSQL=UP` / `MYSQL=DOWN`

---

## 3. إيقاف النظام وإعادة تشغيله

- **الإيقاف:**
  ضغطتان على `setup\System_qat_Stop.bat`
  يوقف خادم PHP الخاص بـ System_qat فقط. لا يوقف خدمة MySQL المشتركة (قد تستخدمها برامج أخرى).
- **إعادة التشغيل:**
  ضغطتان على `setup\System_qat_Restart.bat`

---

## 4. تحديث النظام

### الطريقة الأولى: حزمة تحديث محلية (بدون إنترنت)
1. استلم ملف `System_qat_Patch_*.zip` من الدعم.
2. فك ضغطه كاملاً في مجلد (لا تنقل الملفات يدوياً).
3. اضغط ضغطتين على الملف الموجود داخل المجلد المفكوك:
   `1_update_patch_dynamic.bat`
4. انتظر رسالة `SUCCESS`.
5. السكربت يقوم تلقائياً بـ:
   - التحقق من توقيع الحزمة وبصمات SHA-256.
   - التحقق من رقم الإصدار والتوافق.
   - أخذ نسخة احتياطية موثقة (ملفات + قاعدة بيانات + إعدادات).
   - فحص الملفات و`php -l`.
   - تفعيل وضع الصيانة، نشر الملفات، حذف الملفات القديمة، تنظيف أصول الواجهة القديمة.
   - تشغيل Migrations عند الحاجة، ثم فحص صحة النظام، وإلغاء وضع الصيانة.
   - عند أي فشل قبل Migration تُستعاد الملفات القديمة تلقائياً.
6. عند فشل Migration يبقى النظام في وضع الصيانة ولا تُستعاد قاعدة البيانات تلقائياً. راجع القسم 7.

### الطريقة الثانية: التحديث من GitHub
1. اضغط ضغطتين على:
   `setup\4_update_from_github.bat`
2. يحتاج الجهاز إلى إنترنت. لا يحتاج Git ولا Composer ولا Node.js.
3. يستخدم نفس محرك التحديث والتحقق والنسخ الاحتياطي والتراجع.

> ملاحظة: الملف `setup\2_github_smart_update.bat` أصبح غلافاً يستدعي نفس المحرك الموحد.

---

## 5. النسخ الاحتياطي

### يدوي (كامل: ملفات + قاعدة بيانات + إعدادات)
نفّذ من مجلد المشروع:
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action create -Type manual -Label "Before change"
```
نتيجة: مجلد جديد داخل:
`storage\backups\manual\<التاريخ والوقت>`
يحتوي `files.zip` و`database.sql` و`settings\env.backup` و`manifest.json` مع البصمات وحالة التحقق.

### النسخ التلقائي قبل كل تحديث
كل تحديث ينشئ نسخة موثقة في:
`storage\backups\updates\<رقم العملية>\`
تحتوي:
- `replaced_files\` (الملفات التي كانت موجودة قبل الاستبدال أو الحذف)
- `database_before.sql`
- `settings\env.backup`
- `manifest.json`
- `operation.log`

### إعدادات الاحتفاظ
في `setup\backup_config.ini`:
```ini
RetentionDays=30
MaxBackups=10
```
النسخ القديمة تُحذف تلقائياً بعد التحديث مع **عدم حذف آخر نسخة سليمة أبداً**.

### التحقق من نسخة
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action verify -BackupDir "storage\backups\updates\<ID>"
```
### اختبار الاستعادة على قاعدة بيانات اختبارية
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action test-restore -BackupDir "storage\backups\updates\<ID>"
```
ينشئ قاعدة مؤقتة `sq_restore_test_*` ويستورد النسخة ثم يحذفها.

### عرض النسخ
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action list
```

---

## 6. استعادة نسخة احتياطية

### عبر القائمة السهلة
اضغط ضغطتين على:
`setup\System_qat_Recovery.bat`

الخيارات:
1. حالة النظام وفحص الصحة.
2. إصلاح آمن (مجلدات، رابط التخزين، الكاش).
3. عرض النسخ الاحتياطية.
4. استعادة أحدث نسخة — **الملفات فقط**.
5. استعادة أحدث نسخة — **الملفات + قاعدة البيانات** (تدميرية، تطلب كتابة `YES`).
6. إنشاء تقرير تشخيصي.

### الفرق المهم
- **استعادة الملفات فقط:** تعيد كود التطبيق ولا تمس بيانات العملاء.
- **استعادة قاعدة البيانات:** تُرجع البيانات إلى لحظة النسخة وتفقد أي عمليات أُدخلت بعدها. لا تُنفّذ إلا بعد التأكد، ولا يقوم النظام بذلك تلقائياً عند فشل تحديث الملفات.

### سطر الأوامر
استعادة الملفات فقط:
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action restore -BackupDir "<مسار النسخة>" -RestoreFiles
```
استعادة الملفات وقاعدة البيانات:
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action restore -BackupDir "<مسار النسخة>" -RestoreFiles -RestoreDatabase -ConfirmDatabaseRestore
```
قبل استعادة قاعدة البيانات يأخذ النظام نسخة أمان تلقائية `pre_restore_database_*.sql` داخل مجلد النسخة.

---

## 7. التعامل مع فشل التحديث

1. اقرأ الرسالة النهائية وسجل العملية:
   - السجل: `storage\logs\updates\<رقم العملية>.log`
   - النسخة: مسار `Backup` الظاهر في الرسالة.
2. **فشل قبل Migration:** الملفات عادت تلقائياً إلى الإصدار السابق والنظام يعمل. أبلغ الدعم بالرسالة والسجل.
3. **فشل Migration:** الملفات عادت إلى السابق، لكن النظام يبقى في وضع الصيانة، وقاعدة البيانات **لم تُستعد تلقائياً**.
   - لا تستعد قاعدة البيانات إلا بعد مراجعة الدعم، لأن الاستعادة قد تفقد عمليات أحدث.
   - عند القرار بالاستعادة:
     ```powershell
     powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action restore -BackupDir "<مسار النسخة>" -RestoreFiles -RestoreDatabase -ConfirmDatabaseRestore
     ```
   - لإلغاء وضع الصيانة بعد استعادة/إصلاح:
     ```powershell
     cd /d "<مجلد المشروع>"
     "C:\xampp\php\php.exe" artisan up
     ```
4. إذا فشل التحديث بسبب حزمة تالفة أو غير متوافقة أو توقيع غير صحيح: لم يتغير أي شيء. اطلب من الدعم حزمة جديدة.

---

## 8. إنشاء تقرير تشخيصي وإرساله للدعم

اضغط ضغطتين على:
`setup\Create_Diagnostics_Report.bat`

النتيجة:
`storage\diagnostics\System_qat_Diagnostics_<التاريخ>.txt`

يحتوي التقرير:
- إصدار النظام وإصدار PHP والامتدادات الناقصة.
- إصدار خادم قاعدة البيانات وحالة الاتصال.
- إصدار Windows وحالة الخدمات والمنافذ.
- المساحة الحرة وحالة مجلدات التخزين.
- حالة ملفات التطبيق وملفات Build.
- آخر عمليات التحديث وآخر الأخطاء بعد حجب الأسرار.

**لا يحتوي التقرير على:** `APP_KEY` أو كلمات المرور أو مفاتيح GitHub أو بيانات العملاء أو الفواتير أو الأرصدة أو القيود المحاسبية. أي قيم حساسة في السجلات تُستبدل بـ `[REDACTED]`.

أرسل ملف التقرير الناتج فقط للدعم. التشخيص لا يمنح الدعم تحكماً عن بُعد في الجهاز.

---

## 9. الإصلاح الآمن (Recovery)

- من القائمة: `setup\System_qat_Recovery.bat` ثم الخيار 2.
- أو:
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\recovery.ps1 -Action repair
```
الإصلاح الآمن:
- يعيد إنشاء مجلدات التخزين الناقصة.
- يعيد رابط `public\storage` إن كان مفقوداً.
- ينشئ `.env` من `.env.example` فقط إذا كان مفقوداً (لا يستبدل الموجود).
- ينشئ `APP_KEY` فقط إذا كان مفقوداً.
- ينظف ويعيد بناء الكاش.
- يتحقق من الصحة ولا يحذف بيانات.

---

## 10. رسائل الأخطاء الشائعة

| الرسالة | السبب | الحل |
|---|---|---|
| `PHP extensions could not be enabled` | تعذر تعديل `php.ini` أو فشل فحص الامتدادات | شغّل المثبت كمسؤول وتأكد من وجود `C:\xampp\php\php.exe` |
| `XAMPP was not found` | لا مثبّت XAMPP في الحزمة ولا إنترنت | ضع مثبّت XAMPP في `setup\installers\` |
| `Existing System_qat installation detected` | يوجد تثبيت قائم في المجلد الهدف | استخدم اختصار `System_qat` للتشغيل أو أدوات التحديث، لا تعِد التثبيت فوق البيانات |
| `Cannot log in to MySQL` | بيانات MySQL غير صحيحة | أدخل اسم المستخدم وكلمة المرور عند طلب المثبت أو صحح `.env` |
| `An existing .env preserved` | `.env` موجود ولم يُلمس | سلوك طبيعي |
| `Database did not start` | MariaDB متوقفة أو تعارض | افتح XAMPP Control Panel ثم Start أمام MySQL وأعد المحاولة |
| `Port 8000 is already in use` | برنامج آخر يستخدم المنفذ | Launcher ينتقل تلقائياً لمنفذ حر ويسجّل ذلك |
| `Update package validation failed` | حزمة تالفة/موقعة بشكل خاطئ/غير متوافقة | لا تتخطَّ التحديث؛ اطلب حزمة جديدة من الدعم |
| `SHA-256 mismatch` | الملفات تغيّرت بعد بناء الحزمة | أعد تنزيل الحزمة من المصدر الأصلي |
| `Package signature verification failed` | الحزمة غير موثوقة أو معدّلة | أوقف التحديث وأبلغ الدعم |
| `Database migration failed` | فشل Migration | النظام في وضع الصيانة؛ راجع السجل والدعم قبل أي استعادة |
| `public\build\manifest.json is missing` | ملفات الواجهة المبنية ناقصة | لا تستخدم Node على جهاز العميل؛ استخدم حزمة العميل الرسمية الكاملة |
| `valet / node not found` (غير متوقع في التثبيت) | الحزمة ناقصة vendor أو build | استخدم حزمة عميل مكتملة لا تحتوي حذفاً لـ vendor أو public/build |

---

## 11. مواقع مهمة

| العنصر | المسار |
|---|---|
| المشروع | `C:\xampp\htdocs\System_qat` أو `<قرص XAMPP>\htdocs\System_qat` |
| سجل التثبيت | `setup\install_log.txt` |
| سجل التشغيل | `storage\logs\launcher.log` |
| سجل خادم PHP | `storage\logs\server.out.log` و`server.err.log` |
| سجلات التحديث | `storage\logs\updates\` |
| تاريخ التحديثات | `storage\app\update_history.jsonl` |
| النسخ الاحتياطية | `storage\backups\` |
| التقارير التشخيصية | `storage\diagnostics\` |
| إعدادات التشغيل | `storage\app\runtime\launcher.env` |
| رقم الإصدار | `storage\app\system_version.json` |
| الأدوات المساعدة | `setup\helpers\` |
