# دليل المطور — System_qat (التثبيت والتوزيع والتحديث)

هذا الدليل لجهاز المطور فقط. العميل لا يحتاج Composer أو Node.js أو Vite أو Git.

---

## 1. المعمارية باختصار

```
setup/
  0_install_and_run.bat        Installer (عميل جديد)
  System_qat_Launcher.bat      Launcher (start)
  System_qat_Stop.bat          Launcher (stop)
  System_qat_Restart.bat       Launcher (restart)
  1_update_patch_dynamic.bat   ZIP Adapter -> update_engine.ps1
  4_update_from_github.bat     GitHub Adapter -> update_engine.ps1
  2_github_smart_update.bat    غلاف متوافق -> 4_update_from_github.bat
  Create_Diagnostics_Report.bat
  System_qat_Recovery.bat
  make_patch.bat               واجهة بناء حزمة تحديث
  make_client_package.ps1      بناء حزمة العميل
  release_config.ini           Version / MinVersion / Build
  backup_config.ini            RetentionDays / MaxBackups
  update_config.ini            Repo / Branch
  update_public_key.xml        المفتاح العام للتحقق من التوقيع (يُوزّع للعميل)
  keys/update_private_key.xml  المفتاح الخاص (سري، مستثنى من Git)
  helpers/
    common_lib.ps1             سجل، مسارات آمنة، تشغيل خارجي، إصدارات
    backup_lib.ps1             نسخ/تحقق/استعادة/تقليم/اختبار استعادة
    backup_manager.ps1         واجهة النسخ الاحتياطي CLI
    update_engine.ps1          محرك التحديث الموحد (ZIP + GitHub)
    make_patch.ps1             مولّد حزمة تحديث موقعة
    install_helper.ps1         مساعدات التثبيت والتشغيل
    patch_helper.ps1           اكتشاف الأدوات/المشروع
    db_helper.php              .env آمن + MySQL + backup/restore/health
    launcher.ps1               start/stop/restart/status
    diagnostics.ps1            تقرير تشخيص مع Redaction
    recovery.ps1               إصلاح/استعادة/حالة
    generate_signing_keys.ps1  توليد مفاتيح RSA
    github_update.ps1          Shim قديم -> update_engine.ps1
  tests/
    run_setup_tests.ps1        اختبارات آلية مع MariaDB مؤقتة
```

مجلد خاص بالبيئة الحالية فقط:
- `VERSION` في جذر المشروع يحتوي إصدار التطبيق (`3.1.0`).
- `setup/release_config.ini` يحتوي `Version`, `MinVersion`, `Build`.

---

## 2. إعداد مفاتيح التوقيع (مرة واحدة)

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\generate_signing_keys.ps1
```
- يُنشئ:
  - `setup\keys\update_private_key.xml` (سري جداً؛ لا يُرفع إلى Git ولا يُرسل للعميل).
  - `setup\update_public_key.xml` (يُرفع إلى Git ويُوزّع داخل حزمة العميل).
- إذا أعدت التوليد بـ `-Force` فستحتاج إلى إصدار حزمة عميل جديدة تحمل المفتاح العام الجديد؛ الحزم القديمة الموقعة بالمفتاح القديم لن تُقبل.
- المحرك يرفض أي حزمة ZIP/محلية إذا كان المشروع يحوي `setup\update_public_key.xml` ولا يطابق توقيعها.

---

## 3. إعداد Build (Vite) على جهاز المطور

- ملفات `public\build` لا يمكن أن تُبنى عند العميل.
- قبل أي إصدار يتضمن JS/CSS/Blade/واجهة:
```bat
npm ci
npm run build
```
- `make_patch.ps1` يتحقق تلقائياً:
  - إذا تغيرت مصادر الواجهة ولم يكن `public\build\manifest.json` أحدث منها يرفض البناء ويطلب `npm run build` أو `-RunBuild`.
  - يضيف كامل `public\build` إلى `payload\public\build` في الحزمة.
- `update_engine.ps1` بعد النشر يحذف ملفات `public/build` القديمة غير المرجعية في `manifest.json` الجديد (ويحتفظ بها في النسخة الاحتياطية للتراجع).

---

## 4. إصدار تحديث جديد (ZIP محلي)

1. عدّل الملفات (لا ترفع أسراراً إلى Git).
2. إن غيّرت `composer.json` أو `composer.lock` أو `vendor/`: **لا تستخدم حزمة تحديث**. ابنِ حزمة عميل كاملة جديدة (لأن العميل لا يملك Composer). الباني يرفض ذلك صراحة.
3. اضبط الإصدار في `setup\release_config.ini` (أو `VERSION`) ثم:
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\make_patch.ps1 -Base HEAD -Version 3.1.1 -MinVersion 2.0.0 -NoExplorer
```
أو اضغط ضغطتين على `setup\make_patch.bat` واختر نوع المقارنة.

المخرجات:
- `setup\dist_updates\System_qat_Patch_<version>_<stamp>.zip`
- داخل ZIP:
  - `update_manifest.json` (النسخة، البناء، التاريخ، `min_version`، `package_id`، الملفات مع SHA-256 والحجم، المحذوف، Migrations، `php_min`).
  - `update_signature.txt` (توقيع RSA-SHA256 لبايتات ملف Manifest).
  - `payload\<مسارات المشروع>`.
  - `1_update_patch_dynamic.bat` + `helpers\` المحدثة.
  - `UPDATE_INFO.txt`.

`make_patch.ps1` يحدّث `setup/.patch_base.txt` تلقائياً بآخر Commit.

### سياسة الإصدارات
- `VERSION` و`release_config.ini` يحددان الإصدار الحالي (`3.1.0`) والحد الأدنى (`2.0.0`).
- لا يمكن تطبيق إصدار مساوٍ أو أقل من المثبت (منع التكرار/التخفيض).
- `package_id` ثابت بناءً على الإصدار + بصمات الملفات.
- سجل العمليات في `storage\app\update_history.jsonl`.

---

## 5. إنشاء Manifest يدوياً (عند الحاجة القصوى)

لا يُنصح به. إذا احتجت، يجب أن يطابق البنية التالية بدقة ويمر عبر `update_engine.ps1`:

```json
{
  "manifest_version": 1,
  "product": "System_qat",
  "package_id": "sq-3.1.1-abcdef123456",
  "version": "3.1.1",
  "build": "1",
  "release_date": "2026-12-16T00:00:00.0000000+03:00",
  "min_version": "2.0.0",
  "update_type": "patch",
  "payload_root": "payload",
  "php_min": "8.2.0",
  "composer_changed": false,
  "requires_new_install": false,
  "migrations": ["database/migrations/2026_12_16_000001_example.php"],
  "files": [
    {"path": "app/Example.php", "sha256": "HEX", "size": 123, "action": "modified"}
  ],
  "deleted": [
    {"path": "app/Old.php"}
  ]
}
```
- يجب أن يحتوي `payload_root` على الملفات المذكورة فقط (لا ملفات إضافية).
- يجب توقيع بايتات `update_manifest.json` بمفتاح `setup\keys\update_private_key.xml` وكتابة Base64 في `update_signature.txt`.
- المسارات المحمية مرفوضة: `.env*` (عدا `.env.example`)، `storage/`، `vendor/`، `node_modules/`، `.git`، `tests/`، `scripts/`، `composer.json/lock`، `setup/keys/`، `scripts` التنفيذية، `.exe/.msi/.dll/...`، وملفات `.bat/.ps1/.vbs` خارج `setup/`.

---

## 6. بناء حزمة العميل (نسخة مستقلة)

المتطلبات:
- `vendor\autoload.php` موجود (نفّذ `composer install --no-dev --optimize-autoloader` إذا لزم).
- `public\build\manifest.json` وأصوله موجودة (`npm run build`).
- `setup\installers\xampp-windows-x64-8.2.12-0-VS16-installer.exe` موجود (150 MB) — وإلا استخدم `-AllowOnlineInstaller` صراحةً.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\make_client_package.ps1
```
خيارات:
```powershell
... -OutDir D:\delivery -PackageName System_qat_Client_ClientA -Version 3.1.0
```
المخرجات:
- `setup\dist_updates\System_qat_Client_<version>_<date>.zip`
- ملف تحقق: `...\System_qat_Client_<...>.validation.txt` (الحجم، SHA-256، عدد العناصر).

الحزمة تحتوي:
- التطبيق + `vendor/` + `public/build/`.
- `START_HERE.txt` + `USER_GUIDE.md`.
- `Release_Info.json` + `VERSION` + `storage\app\system_version.json` (الإصدار).
- كل أدوات `setup\` المحدثة + مثبّت XAMPP + المفتاح العام.

الحزمة **تستثني وتُرفض** إذا احتوت:
- `.env` أو `.env.testing` أو `setup/update_token.txt` أو `setup/keys/` أو `scripts/` أو `tests/` أو `node_modules/` أو `.git` أو سجلات/قواعد/أرشيفات أو أي `*.pem`/مفتاح خاص.
- التحقق Также يرفض البناء إذا كان `public/build/manifest.json` يشير لملف أصل غير موجود.
- سكربت البناء يطبع `PACKAGE_ZIP`, `PACKAGE_MB`, `SHA256`, `ENTRIES`.

### اختبار الحزمة
- ثبّتها على جهاز اختباري نظيف بلا PHP/Composer/Node/Git وبلا إنترنت.
- تحقق من SHA-256 قبل النقل.
- شغّل `setup\0_install_and_run.bat` وتأكد من إنشاء الاختصار وفتح النظام.

---

## 7. نشر تحديث على GitHub

1. الفرع المعتمد في `setup/update_config.ini` هو `update` (لا `main`، لا `review`).
2. ارفع الملفات إلى فرع `update`:
```bat
git push origin HEAD:update
```
3. يجب أن يحتوي فرع `update` على:
   - `VERSION` صالح (مثل `3.1.1`).
   - `setup/release_config.ini` (اختياري لـ MinVersion).
   - المشروع كاملاً (ليس ملفات معدلة فقط) لأن GitHub Adapter يقارن البصمات محلياً.
   - يُفضّل بشدة أن يحتوي الفرع على `update_manifest.json` **موقّع** + `update_signature.txt` + `payload/` (نفس بنية حزمة التحديث). بهذه الحالة يمر بنفس التحقق الصارم والتوقيع. في غيابه يبني المحرك Manifest مؤقتاً من فرع `update` فوق HTTPS (مع تحقق مسارات وبصمات و`VERSION` إلزامي).
4. للمستودع الخاص: ضع رمز GitHub في `setup\update_token.txt` (سطر واحد، غير متتبع في Git ولا يُسجَّل في السجلات).
5. `setup\update_files.txt` قائمة سماح اختيارية (سطر لكل مسار أو مجلد منتهٍ بـ `/`).
6. على العميل: `setup\4_update_from_github.bat` أو `setup\2_github_smart_update.bat` (نفس المحرك، بلا Git).

### اختبار قبل النشر
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\update_engine.ps1 -Action apply-github -DryRun
```
يعرض خطة التحديث دون تعديل أي شيء.

---

## 8. تسلسل محرك التحديث (مطبق في `update_engine.ps1`)

1. جلب الحزمة (ZIP/Package/GitHub).
2. التحقق من الإصدار (semver، ليس تخفيضاً، ليس مساوياً).
3. التحقق من التوافق (min_version، PHP، عدم وجود composer_changed/requires_new_install).
4. التحقق من التوقيع الرقمي (RSA-SHA256 عبر المفتاح العام في المشروع).
5. التحقق من ملف ZIP (بدون Zip Slip، بدون Symlink، حد الحجم والعدد).
6. التحقق من المسارات المحمية والامتدادات الممنوعة وقائمة الملفات والحذف وSHA-256.
7. التحقق من المساحة الحرة والملفات الأساسية وصلاحية الكتابة و`artisan --version`.
8. إنشاء نسخة احتياطية إلزامية (الملفات المتأثرة + قاعدة البيانات + `.env` المضبوط الصلاحيات) والتحقق منها.
9. نسخ الملفات إلى Staging مؤقت والتحقق من SHA-256 و`php -l` لكل PHP.
10. تفعيل وضع الصيانة.
11. نشر الملفات + حذف الملفات المطلوبة + إزالة أصول Vite القديمة غير المرجعية.
12. تشغيل Migrations إن وُجدت.
13. `optimize:clear` ثم `config:cache` و`route:cache` و`view:cache` و`queue:restart`.
14. Health Checks: اتصال DB + `manifest.json` + وجود كل أصول Vite + بصمات الملفات المنشورة + `artisan --version`.
15. إلغاء وضع الصيانة.
16. فحص HTTP إذا كان الخادم المحلي يعمل.
17. كتابة `storage/app/system_version.json` + `VERSION` + سجل `update_history.jsonl`.
18. تقليم النسخ القديمة بأمان + حفظ `operation.log` داخل النسخة.

عند الفشل:
- قبل بدء Migration: استعادة كل الملفات المتأثرة/المحذوفة/الجديدة وإلغاء الصيانة.
- بعد بدء Migration: استعادة الملفات فقط، إبقاء الصيانة مفعّلة، عدم استعادة قاعدة البيانات تلقائياً، وطباعة أمر الاستعادة اليدوي.

---

## 9. النسخ الاحتياطي والاستعادة (للمطور)

```powershell
# نسخة يدوية كاملة
powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action create -Type manual -Label "Before upgrade"

# تحقق
... -Action verify -BackupDir "<dir>"

# اختبار استعادة على قاعدة بيانات اختبارية
... -Action test-restore -BackupDir "<dir>"

# قائمة/أحدث/تقليم
... -Action list
... -Action latest
... -Action prune

# استعادة ملفات
... -Action restore -BackupDir "<dir>" -RestoreFiles

# استعادة ملفات + قاعدة بيانات (تتطلب تأكيداً صريحاً)
... -Action restore -BackupDir "<dir>" -RestoreFiles -RestoreDatabase -ConfirmDatabaseRestore
```
الإعدادات في `setup\backup_config.ini`. النسخة الوحيدة السليمة لا تُحذف.

---

## 10. الاختبارات

تشغيل الاختبارات الآلية (تستخدم نسخة مؤقتة من المشروع وقاعدة MariaDB مؤقتة على منفذ 3307 — لا تلمس بيانات حقيقية):
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\tests\run_setup_tests.ps1
```
خيارات:
- `-SkipClientPackage` لتخطي بناء حزمة العميل الكبيرة.
- `-SkipLauncher` لتخطي اختبار Launcher.
- `-ResultFile <path.json>` لحفظ النتائج.

قبل الاختبارات يجب توفّر MariaDB في `C:\xampp\mysql\bin` وPHP في `C:\xampp\php\php.exe` (أو تشغيل MariaDB على المنفذ 3307 مسبقاً).

اختبار التثبيت الكامل:
- استخدم حزمة عميل مبنية حديثاً على جهاز نظيف أو VM.
- تأكد من عدم وجود PHP/Composer/Node/Git، وافصل الإنترنت، ثم شغّل `0_install_and_run.bat`.

---

## 11. اختبارات Windows والتوافق

- تم التنفيذ والاختبار فعلياً على Windows 10 Pro x64 Build 19042 مع PowerShell 5.1 وPHP 8.2.12 وMariaDB 10.4.32.
- Windows 11 لم يُختبر في هذه الجلسة؛ اختبره على VM قبل إعلان الدعم.
- لا يُدعم Windows 7/8.
- سكربتات PowerShell مكتوبة بأحرف ASCII داخل الكود لتجنب مشكلة قراءة Windows PowerShell 5.1 للملفات غير الموقعة BOM؛ الرسائل العربية موجودة في ملفات `.md` و`.bat` مع `chcp 65001`.

---

## 12. التعامل مع فشل التحديث يدوياً

1. اقرأ `storage\logs\updates\<op>.log`.
2. تحقق من النسخة:
   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action verify -BackupDir "<backup>"
   ```
3. استعادة الملفات إن لم تكن استُعيدت تلقائياً:
   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\recovery.ps1 -Action restore-backup -BackupDir "<backup>" -RestoreFiles
   ```
4. إذا فشل Migration وقررت الاستعادة بعد المراجعة:
   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\backup_manager.ps1 -Action restore -BackupDir "<backup>" -RestoreFiles -RestoreDatabase -ConfirmDatabaseRestore
   ```
5. بعد الإصلاح:
   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File setup\helpers\recovery.ps1 -Action repair
   ```
6. أعد الاختبار على بيئة اختبارية قبل إرسال أي حزمة جديدة للعملاء.

---

## 13. سياسات Git

- لا تعمل على `main`.
- لا Force Push.
- لا تحذف فروعاً.
- لا تنشر إصداراً قبل اجتياز الاختبارات.
- لا ترفع `setup/keys/` أو `setup/update_token.txt` أو `.env` أو النسخ الاحتياطية.
