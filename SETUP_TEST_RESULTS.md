# نتائج اختبارات منظومة التثبيت والتحديث والصيانة — System_qat

هذا الملف يسجّل نتائج فعلية فقط. كل اختبار مذكور هنا نُفّذ فعلياً على الجهاز بتاريخ 2026-12-16/17. الاختبارات التي لم تُنفّذ مذكورة صراحةً في قسم «ما لم يُختبر».

---

## 1. بيئة الاختبار

| العنصر | القيمة الفعلية |
|---|---|
| نظام التشغيل | Microsoft Windows 10 Pro (64-bit)، Build 19042 |
| PowerShell | 5.1.19041.1682 |
| PHP | 8.2.12 (CLI، ZTS x64) عبر `C:\xampp\php\php.exe` |
| MariaDB | 10.4.32-MariaDB (XAMPP) عبر `C:\xampp\mysql\bin` |
| قاعدة الاختبار | MariaDB مؤقتة مستقلة على المنفذ `3307` ببيانات في `%TEMP%\sq_mysql_test\data` |
| قاعدة البيانات المستهدفة | `sq_engine_test` (قاعدة اختبار مؤقتة، لم تُلمس قاعدة الإنتاج ولا منطق ERP) |
| الفرع | `review` |
| المشروع المختبر | نسخة مؤقتة من المشروع في `%TEMP%\sq_tests_<id>\project` (وليست مجلد العمل الأصلي) |

**تنبيه:** خدمة MariaDB الأصلية على المنفذ 3306 لم تُعدّل ولم تُستخدم في الاختبارات.

---

## 2. الاختبارات الآلية (هارنس `setup/tests/run_setup_tests.ps1`)

الأمر المنفذ:
```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File setup/tests/run_setup_tests.ps1 -SkipClientPackage -ResultFile "%TEMP%\sq_setup_test_results.json"
```

النتيجة المسجلة في ملف النتائج (`generated_at`: 2026-12-17T02:43:11+03:00):
- `total`: **19**
- `passed`: **19**
- `failed`: **0**
- رمز الخروج: `0`

| # | الاختبار | النتيجة | التفصيل المسجل |
|---|---|---|---|
| 1 | Test fixture: migrations on temporary database | PASS | tables ready |
| 2 | Package builder creates signed package | PASS | TestPkg.zip created |
| 3 | Manifest content, hashes and signature file | PASS | files=2 deleted=1 package_id=sq-3.1.0-0d6612743dbb |
| 4 | Dry-run validates package and changes nothing | PASS | exit=0, project untouched |
| 5 | Tampered payload file is rejected | PASS | SHA-256 mismatch detected |
| 6 | Modified manifest fails RSA signature verification | PASS | signature rejected |
| 7 | ZIP path traversal (zip slip) is rejected | PASS | unsafe path blocked |
| 8 | Protected path (.env) is rejected | PASS | .env blocked |
| 9 | Downgrade version is rejected | PASS | downgrade blocked |
| 10 | Full update from ZIP: backup, deploy, health check, version | PASS | version=3.1.0، backup=`...\storage\backups\updates\update_20261217_024024_babb74` |
| 11 | Pre-update backup integrity verification | PASS | verified |
| 12 | Backup restore test on temporary test database | PASS | test restore OK |
| 13 | Manual backup creation (files + DB + settings) | PASS | dir=`...\storage\backups\manual\manual_20261217_024119_ce1208` |
| 14 | Backup retention keeps at least one verified backup | PASS | KEPT=2 DELETED=0 |
| 15 | Restore files from pre-update backup (add/modify/delete) | PASS | files restored to previous state |
| 16 | Migration failure: files rolled back and maintenance mode stays on | PASS | rolled back, DB backup kept, maintenance on |
| 17 | Diagnostics report redacts secrets | PASS | report=`...\diag\System_qat_Diagnostics_20261217_024213.txt` |
| 18 | Recovery repair keeps system healthy | PASS | repair done |
| 19 | Launcher: start, duplicate prevention, status, stop | PASS | started once, stopped cleanly |

### ملاحظات على التشغيل
- شُغّل الهارنس بخيار `-SkipClientPackage` (اختبار بناء حزمة العميل نُفّذ منفصلاً، انظر القسم 4).
- أثناء التطوير ظهرت أخطاء في أول تشغيلات الهارنس وأُصلحت (تفاصيلها في التقرير الهندسي النهائي، قسم 2): معامل `Test-WritableDirectory`، تلوث مخرجات `Write-Log`، وتشغيل خادم PHP من Launcher عبر WMI. النتيجة أعلاه بعد كل الإصلاحات.
- الهارنس ينظف مجلد الاختبار المؤقت وقاعدة الاختبار المؤقتة في `finally`، ويكافح أي عمليات PHP/cmd تخص المجلد المؤقت.

---

## 3. فحوص ثابتة وفحص صياغة

| الفحص | الأمر | النتيجة |
|---|---|---|
| صياغة جميع ملفات PowerShell في `setup/` | `Parser::ParseFile` على كل `*.ps1` (يشمل `readable`) | `PS1_SYNTAX=OK` (لا أخطاء) |
| صياغة PHP | `php -l setup/helpers/db_helper.php` | `No syntax errors detected in setup/helpers/db_helper.php` |
| فحص وجود مثبّت XAMPP | `Dir setup/installers` | `xampp-windows-x64-8.2.12-0-VS16-installer.exe` موجود (157,583,456 بايت) |
| فحص توقيع المفاتيح | `generate_signing_keys.ps1` (سبق تشغيله) | `setup/update_public_key.xml` موجود، والخاص في `setup/keys/` مستثنى من Git |

---

## 4. اختبارات يدوية/وظيفية منفذة

### 4.1 إصلاح `prepare-php` (العيب المؤكد في السجل)
- **الدليل قبل الإصلاح:** `setup/install_log.txt` بتاريخ 2026-12-14 يسجل فشل خطوة Prepare PHP بسبب تحذير PHP على stderr (`Module "mysqli" is already loaded`).
- **الاختبار الأول بعد الإصلاح:** الأمر `powershell -NoProfile -ExecutionPolicy Bypass -File setup/helpers/install_helper.ps1 -Action prepare-php -PhpExe "C:\xampp\php\php.exe"`.
  - النتيجة: `exit 0` و`PHP_READY=C:\xampp\php\php.exe` (لم يعد التحذير سبب فشل).
  - كشف الاختبار عيباً إضافياً في منطق التعديل (إضافة `extension=tokenizer` وغيرها لموديولات مدمجة، وإزالة تعليق أسطر أمثلة في `php.ini`). أُصلح المنطق، وأُعيدت `php.ini` إلى نسختها الأصلية ثم أُعيد الاختبار.
- **الاختبار النهائي (بعد الإصلاح):**
  - التشغيل الأول: `exit 0`، `EXTENSIONS_ENABLED=gd`، `PHP_READY=C:\xampp\php\php.exe`.
  - الفرق في `php.ini` كان سطراً واحداً فقط: تحويل `;extension=gd` إلى `extension=gd`.
  - التشغيل الثاني (تأكيد عدم التكرار/الـ idempotency): `exit 0` و`PHP_READY=...` دون أي تغيير إضافي ودون `EXTENSIONS_ENABLED`.
  - `php -m` بعد الإصلاح: لا تحذيرات، والموديولات المطلوبة محمّلة (`pdo_mysql`, `mysqli`, `mbstring`, `openssl`, `curl`, `zip`, `gd`, `fileinfo`, `tokenizer`, `xml`, `ctype`, `bcmath`, `exif`).
- **إعادة الحالة الأصلية:** بعد الاختبار أُعيدت `C:\xampp\php\php.ini` من النسخة الأصلية، وأُزيل ملف `.sq_backup` الذي أنشأه الاختبار. (وقت التثبيت الفعلي للعميل سيفعّل `gd` تلقائياً).

### 4.2 بناء حزمة العميل (`make_client_package.ps1`)
- **الاختبار الأول:** نُفّذ `powershell -NoProfile -ExecutionPolicy Bypass -File setup/make_client_package.ps1 -OutDir "%TEMP%\sq_client_out"`.
  - رمز الخروج: `0` (`PKG_EXIT=0`).
  - النتيجة: `PACKAGE_MB=186.7`، `ENTRIES=10652`، `SHA256=297346F9D3EE92E72D65AC93B0E14C7FC3B1BCCA2E9911038EFD2E1A5A8EA739`، ملف التحقق `System_qat_Client_3.1.0_20261217.validation.txt`.
  - نص التحقق: `Checks: vendor OK, build manifest+assets OK, XAMPP installer OK, no secrets/secrets dirs OK, required tools OK`.
  - فحص محتوى الأرشيف يدوياً: يوجد `vendor/autoload.php` (مرة واحدة)، `public/build/manifest.json`، مثبّت XAMPP، `setup/update_public_key.xml`، `setup/helpers/update_engine.ps1`، `USER_GUIDE.md`، `VERSION`، `Release_Info.json`، `START_HERE.txt`؛ ولا توجد مسارات خاصة (`.env` الحقيقي، `setup/keys/`، `update_token`، `scripts/`، `tests/`، `node_modules/`، `.git/`). `.env.example` موجود وهو مسموح ومطلوب للتثبيت.
  - ملاحظة: هذا البناء الأول بدأ قبل تحديثي الأخير لـ `install_helper.ps1` و`README.md`، لذا أُعيد البناء النهائي بعد كل التعديلات (أدناه).
  - **البناء النهائي (بعد جميع التعديلات):** نُفّذ في 2026-12-17 02:50-02:57 ونجح برمز خروج `0`؛ الحجم `186.7 MB`؛ عدد العناصر `10668`؛ `SHA256=C0F74E1BF667936317545F456D5153EDF789108CFAD8C24AC3ED885A7EFE71E1`.
  - مسار الاختبار: `%TEMP%\sq_client_out2\System_qat_Client_3.1.0_20261217.zip` (ملف التحقق `...validation.txt` مكتوب بتاريخ 2026-12-17 02:57:55).
  - محتوى التحقق: `Version: 3.1.0`, `Size MB: 186.7`, `Entries: 10668`, `Checks: vendor OK, build manifest+assets OK, XAMPP installer OK, no secrets/secrets dirs OK, required tools OK`.
  - فحص خلوّه من المسارات الممنوعة: `REAL_ENV_COUNT=0` (لا يوجد `.env` حقيقي)، `FORBIDDEN_COUNT=0` (لا `setup/keys/`، `update_token`، `scripts/`، `tests/`، `node_modules/`، `.git/`، أو مفاتيح خاصة)، `vendor/autoload.php` مرة واحدة، `public/build/manifest.json` موجود، مثبّت XAMPP بحجم 157,583,456 بايت موجود، `VERSION=3.1.0` و`Release_Info.json` يطابقان (`min_version=2.0.0`, `type=client-package`)، والحزمة تحوي نسخة `install_helper.ps1` المحدثة (تحتوي `EXTENSIONS_ENABLED`) و`START_HERE.txt` و`setup/README.md` المحدثين.

### 4.3 فحص سلوك الأمان الأساسي (ضمن الهارنس)
- تعديل محتوى ملف داخل الحزمة → رفض `SHA-256 mismatch`.
- تعديل Manifest → رفض التوقيع `signature rejected`.
- مسار `../` داخل ZIP → رفض `unsafe path blocked`.
- محاولة الكتابة فوق `.env` → رفض `.env blocked`.
- حزمة بإصدار أقل/مساوٍ → رفض `downgrade blocked`.
- فشل Migration متعمد → استعادة الملفات، بقاء وضع الصيانة، والاحتفاظ بنسخة قاعدة البيانات (اختبار 16).

---

## 5. ما لم يُختبر (وأُعلن صراحةً)

| السيناريو | السبب | ما تم بدلاً منه |
|---|---|---|
| تثبيت كامل على جهاز نظيف (بلا PHP/Composer/Node/Git/إنترنت) عبر `0_install_and_run.bat` | يتطلب جهازاً/VM منفصلاً؛ تنفيذه على هذا الجهاز سيكرر تثبيت XAMPP وقد يعدل بيئة العمل | فحص وجود مثبّت XAMPP داخل الحزمة، اختبار `prepare-php` فعلياً، فحص صياغة PowerShell وPHP، ومراجعة منطق الحارس والاستثناءات |
| تشغيل مثبّت XAMPP الصامت وتسجيل مهام الوركر/المجدول (`schtasks`) وإنشاء اختصار سطح المكتب | يحتاج صلاحيات مسؤول وتعديل مهام النظام؛ لم يُشغّل حماية لبيئة المستخدم | فحص الكود وإصلاح وسيطات `schtasks`، وفحص كتابة الإصدار والاختصار في الكود |
| تحديث حقيقي من GitHub عبر الشبكة (`4_update_from_github.bat` / `apply-github`) | يحتاج مستودعاً وفرع `update` ورمز وصول إن كان خاصاً وشبكة | المحرك موحد ومختبر على مسار ZIP/package؛ مسار GitHub يستخدم نفس دوال التحقق والنسخ الاحتياطي والنشر |
| تعارض منفذ 8000 مع برنامج خارجي فعلي | البيئة الحالية لا تشغلها | منطق اختيار منفذ حر موجود ومختبر ضمنياً بإعداد مؤقت في الهارنس |
| اختبار HTTP بعد التحديث مع خادم Laravel دائم يعمل | الهارنس لا يبقي خادماً دائماً | تم اختبار Launcher وHTTP في اختبار Launcher (start/status/stop) وHealth Checks الداخلية |
| نظام Windows 11 / Windows 7 / 8 | لا يتوفر جهاز اختبار | أُعلن الدعم فقط لـ Windows 10 المختبر فعلياً |

---

## 6. الخلاصة

- الاختبارات الآلية: **19 من 19 ناجحة** (0 فشل).
- فحوص الصياغة: PowerShell وPHP سليمة.
- `prepare-php`: مُختبر فعلياً وناجح دون تحذيرات، مع إثبات عدم التكرار.
- حزمة العميل: بُنيت مرتين بنجاح (البناء الأول 186.7 MB / 10652 عنصراً، والبناء النهائي بعد كل التعديلات 186.7 MB / 10668 عنصراً برمز خروج 0) وخلت من الأسرار والمسارات الممنوعة.
- الاختبارات غير المنفذة مذكورة بوضوح أعلاه ولا يُدّعى نجاحها.
