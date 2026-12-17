# تقرير فحص الحالة الحالية لمنظومة التثبيت والتوزيع والتحديث والصيانة — System_qat

- تاريخ الفحص: 2026-12-16 (بتوقيت تنفيذ المهمة)
- الفرع: `review`
- آخر Commit عند الفحص: `5a10111` («اصلاح اول مرحله»)
- حالة Git عند الفحص: شجرة العمل نظيفة (لا ملفات معدلة أو غير متتبعة قبل بدء التنفيذ)
- بيئة الفحص الفعلية: Windows 10 Pro x64 Build 19042 (PowerShell 5.1.19041.1682)، PHP 8.2.12، Composer 2.10.2، Node.js v24.14.1، MariaDB 10.4.32 (XAMPP 8.2.12).
- ملاحظة: لم يُعدَّل أي منطق ERP (المشتريات، المبيعات، التوزيع، القيود، المخزون، الأرصدة، الصلاحيات). جميع التعديلات محصورة في `setup/` وملفات الإصدار الجديدة و`.gitignore`.

---

## 1. جرد ملفات `setup/` الفعلي

| اسم الملف | المسار | النوع | الوظيفة الفعلية | المدخلات | المخرجات | الاعتماديات | الحالة قبل الإصلاح | المخاطر |
|---|---|---|---|---|---|---|---|---|
| `0_install_and_run.bat` | `setup/0_install_and_run.bat` | BAT | تثبيت XAMPP/Composer/Node ونسخ المشروع وتشغيله | المشروع، `setup\installers\xampp*.exe` أو إنترنت | نسخة مثبتة في `<xampp>\htdocs\System_qat` | XAMPP، PowerShell، Composer، Node، UAC | يحتاج إصلاحاً | ينسخ `.env` الخاص بالمطور إذا وُجد؛ يكتب فوق تثبيت قائم؛ يفرض Composer/Node رغم وجود `vendor` و`build` |
| `1_update_patch_dynamic.bat` | `setup/1_update_patch_dynamic.bat` | BAT | تطبيق حزمة Patch محلية | مجلد `patch\` و`patch_deleted.txt` | نسخة محدثة | PHP، mysqldump، PowerShell | يحتاج إصلاحاً | لا يوجد Manifest أو SHA-256 أو توقيع؛ يستخدم robocopy مباشرة فوق المشروع؛ لا Staging؛ لا فحص توافق إصدار؛ Composer/Node على جهاز العميل عند الحاجة |
| `2_github_smart_update.bat` | `setup/2_github_smart_update.bat` | BAT | تحديث بيئة التطوير عبر Git | Git، فرع `update` | fast-forward | Git، PHP، mysqldump، Composer، NPM | يحتاج إصلاحاً | منطق تحديث منفصل مكرر؛ يشترط Git؛ يتعارض مع قاعدة «العميل لا يحتاج Git» |
| `3_setup_and_launch.bat` | `setup/3_setup_and_launch.bat` | BAT | تهيئة بيئة موجودة وتشغيل artisan serve | `.env`، vendor، build | خادم يعمل | PHP، MySQL، Composer/Node عند النقص | يحتاج إصلاحاً | يكرر منطق الإعداد؛ يرفض المنفذ المشغول بدل التعامل معه؛ لا يستفيد من Launcher الموحد |
| `4_update_from_github.bat` | `setup/4_update_from_github.bat` | BAT | تشغيل `github_update.ps1` | `update_config.ini` | تحديث من فرع GitHub | إنترنت، PowerShell، PHP | يحتاج إصلاحاً | يعتمد على `github_update.ps1` المنفصل؛ لا نسخة قاعدة بيانات إلزامية؛ لا يدعم حذف ملفات؛ يبني الواجهة بـ npm على جهاز العميل |
| `System_qat_Launcher.bat` | `setup/System_qat_Launcher.bat` | BAT | تشغيل سريع مخفي | `launcher.env`، `start-server.vbs` | خادم PHP + متصفح | php.exe، MySQL، curl، VBS | يحتاج إصلاحاً | لا توجد وظيفة إيقاف/إعادة تشغيل/حالة؛ يعتمد على VBS قديم؛ لا حفظ PID؛ لا يوقف خدماته بطريقة منظمة |
| `helpers/install_helper.ps1` | `setup/helpers/install_helper.ps1` | PS1 | تثبيت XAMPP، تهيئة PHP، Composer، Node، MySQL، مهام الوركر، اختصار، preflight، runtime، lint | خيارات Action | ملفات بيئة ومهام | PowerShell، XAMPP | يحتاج إصلاحاً (عيب مؤكد) | `prepare-php` يفشل عند كتابة PHP تحذيراً على stderr (`Module mysqli is already loaded`) بسبب `$ErrorActionPreference=Stop` — الدليل في `setup/install_log.txt` بتاريخ 12/14/2026 |
| `helpers/patch_helper.ps1` | `setup/helpers/patch_helper.ps1` | PS1 | اكتشاف PHP/الأدوات/المشروع، تحقق أمني، نسخ احتياطي، rollback ملفات، فحص منفذ/MySQL/HTTP | Action، مسارات | قيم ومجلدات نسخ | PowerShell | سليم جزئياً (يُعاد استخدامه) | يبقى كأداة مساعدة؛ لا يغني عن محرك تحديث موحد ومنطق Staging |
| `helpers/db_helper.php` | `setup/helpers/db_helper.php` | PHP | قراءة `.env`، فحص PHP/DB، إنشاء DB، mysqldump آمن، health-check | Action، مسار المشروع | قيم آمنة، ملفات SQL | PHP + pdo_mysql + mysqldump | سليم جزئياً (يُعاد استخدامه) | لا يحتوي استيراد قاعدة بيانات أو معلومات نسخة الخادم — أُضيفت |
| `helpers/github_update.ps1` | `setup/helpers/github_update.ps1` | PS1 | تنزيل فرع GitHub ومقارنة الملفات ونسخ المختلف وتشغيل composer/npm/migrate | `update_config.ini` | تحديث مباشر | إنترنت، Composer، Node | يحتاج إصلاحاً | محرك تحديث ثانٍ مستقل؛ لا Manifest/SHA-256/توقيع؛ لا نسخة قاعدة بيانات؛ يستخدم أدوات مطور على جهاز العميل |
| `helpers/make_patch.ps1` | `setup/helpers/make_patch.ps1` | PS1 | بناء حزمة Patch من فروق Git | Git base، مشروع | ZIP فيه `patch\` | Git | يحتاج إصلاحاً | لا Manifest ولا SHA-256 ولا توقيع؛ لا يضم `public\build` تلقائياً؛ لا يتحقق من حداثة Build |
| `helpers/elevate.ps1` | `setup/helpers/elevate.ps1` | PS1 | رفع صلاحيات UAC | مسار BAT | نافذة مرتفعة | PowerShell | سليم | يُعاد استخدامه |
| `helpers/make_patch.ps1` (مرجع) | `setup/make_patch.bat` | BAT | واجهة اختيار Base للمطور | اختيار 1/2/3 | استدعاء make_patch.ps1 | PowerShell، Git | يحتاج إصلاحاً | يمرر Base فقط دون Version/سياسة الإصدار |
| `make_client_package.ps1` | `setup/make_client_package.ps1` | PS1 | إنشاء ZIP للعميل | المشروع | ZIP + SHA256 | PowerShell، robocopy، tar | يحتاج إصلاحاً | لا يستثني `scripts/` (تحوي أدوات FTP) ولا مفاتيح التوقيع؛ لا يتحقق من أصول Vite المرتبطة؛ يسمح بحزمة بلا مثبّت XAMPP (ليست أوفلاين)؛ لا يكتب معلومات إصدار متسقة |
| `update_config.ini` | `setup/update_config.ini` | INI | إعداد Repo/Branch | — | إعدادات | — | سليم | كلمة المرور/التوكن تُقرأ من `update_token.txt`؛ يجب عدم تسجيله |
| `update_files.txt` | `setup/update_files.txt` | TXT | قائمة سماح اختيارية | — | — | — | سليم | يُعاد استخدامه في المسار الفرعي لـ GitHub |
| `client_START_HERE.txt` | `setup/client_START_HERE.txt` | TXT | دليل بدء العميل | — | — | — | يحتاج تحديثاً | يذكر تنزيل XAMPP/Composer/Node أثناء التثبيت |
| `worker/install-backup-worker.bat` | `setup/worker/install-backup-worker.bat` | BAT | تسجيل مهام الوركر والمجدول | مسار المشروع | مهام Windows | schtasks، UAC | سليم عموماً | يكرر جزءاً من `install_helper.ps1` (install-worker-tasks) |
| `worker/uninstall-backup-worker.bat` | `setup/worker/uninstall-backup-worker.bat` | BAT | حذف المهام | — | حذف | schtasks | سليم | — |
| `installers/README.md` | `setup/installers/README.md` | MD | توثيق مثبت XAMPP | — | — | — | سليم | — |
| `installers/xampp-windows-x64-8.2.12-0-VS16-installer.exe` | `setup/installers/` | EXE | مثبت XAMPP 8.2.12 (غير متتبع في Git) | — | — | — | سليم (150.3 MB) | غير متتبع في Git حسب `.gitignore` |
| `*.zip` داخل setup | `setup/System_qat_Update_Toolkit.zip`, `System_qat_Developer_Patch_Builder.zip`, `dist_updates/*.zip` | ZIP | أرشيفات قديمة/مخرجات بناء | — | — | — | غير مستخدمة/قديمة | يجب ألا تُوزّع داخل حزمة العميل؛ استُبعدت |
| `readable/*` | `setup/readable/` | TXT | نسخ نصية قديمة للسكربتات للمراجعة | — | — | — | مكررة/قديمة | نسخ لا تعكس النسخة الفعلية؛ حُدّثت لاحقاً |
| `AI_ACCEPTANCE_TEST_PLAN.md`, `CLIENT_DELIVERY_AND_UPDATE_GUIDE.md`, `README.md`, `WORKFLOW_GUIDE.md` | `setup/` | MD | أدلة قديمة | — | — | — | تحتاج تحديثاً | تصف المحركات القديمة؛ أُضيفت الأدلة النهائية |

---

## 2. خريطة الاعتماديات (قبل الإصلاح)

- `setup/0_install_and_run.bat`
  - يستدعي `helpers/elevate.ps1`، `helpers/install_helper.ps1` (ensure-xampp, prepare-php, ensure-composer, ensure-node, start-xampp-mysql, install-worker-tasks, write-runtime, write-version, create-shortcut)، و`helpers/db_helper.php` (check-php, init-local-env, test-db-server, get-safe-info, inspect-db, create-db).
  - يعتمد على `artisan`، `vendor/autoload.php`، `public/build/manifest.json`، ووجود `C:\xampp` أو مثبت XAMPP.
  - يعدل مجلد التثبيت مباشرة عبر robocopy.
  - ينفذ Migrations وSeeds في التثبيت الجديد فقط (وفق `DB_STATE`).
  - ثم يستدعي `setup/System_qat_Launcher.bat`.
- `setup/System_qat_Launcher.bat`
  - يقرأ `storage/app/runtime/launcher.env`، يستدعي `helpers/patch_helper.ps1` (detect-php)، `helpers/install_helper.ps1` (write-runtime, start-xampp-mysql, pick-port, start-server, preflight)، ويشغل `storage/app/runtime/start-server.vbs` (PHP built-in server) و`storage/app/worker/start-hidden.vbs`.
  - لا يحتاج إنترنت أو Git. يعتمد على PHP/MySQL محليين.
- `setup/1_update_patch_dynamic.bat`
  - يستدعي `helpers/patch_helper.ps1` (detect-php, detect-tool mysqldump/composer, validate-and-backup-patch, rollback-files, http-health-check)، `helpers/install_helper.ps1` (php-lint, apply-deletions, write-version)، و`helpers/db_helper.php` (check-php, get-safe-info, backup-db, health-check).
  - يعدل المشروع عبر robocopy للـ `patch\`، ويحذف عبر `patch_deleted.txt`، وينفذ `artisan migrate --force` وCaches.
  - يحتاج إنترنت فقط إذا غيّرت الحزمة composer.json/lock.
- `setup/2_github_smart_update.bat`
  - يستدعي `patch_helper.ps1` (detect-php, detect-tool git/mysqldump/composer/npm)، `db_helper.php` (backup-db, health-check)، Git fetch/merge، Composer/NPM.
  - يعتمد على Git وفرع `update` وشجرة نظيفة.
- `setup/4_update_from_github.bat` → `helpers/github_update.ps1`
  - يستدعي `patch_helper.ps1` (detect-php, detect-tool composer/npm)، `db_helper.php` (health-check)، `install_helper.ps1` (write-version)، وينزّل ZIP فرع GitHub عبر HTTPS، وينسخ المختلف فقط، ويشغل Composer/NPM/migrate/Caches.
  - لا يحتاج Git، لكنه يحتاج إنترنت، ولا يملك Manifest/توقيع/فحص SHA-256 للحزمة بشكل موحد.
- `setup/make_patch.bat` → `helpers/make_patch.ps1` (على جهاز المطور): Git diff، وينسخ `1_update_patch_dynamic.bat` و`helpers/` و`patch\` في ZIP.
- `setup/make_client_package.ps1` (على جهاز المطور): robocopy للمشروع واستثناءات ثم tar/ZipFile.

### ملفات تعتمد على مسارات/بيئة ثابتة (قبل الإصلاح)
- `install_helper.ps1 start-xampp-mysql`: يفحص المنفذ 3306 ثابتاً ويبحث عن خدمة MySQL/MariaDB.
- `System_qat_Launcher.bat`: يفترض وجود `storage\app\runtime\start-server.vbs` وقد ينشئه عبر `write-runtime`.
- `1_update_patch_dynamic.bat`: يكتب سجلاً بجانب الحزمة (`patch_update_log.txt`) ويستخدم `%TEMP%\sq_db_state.txt` في المثبت.
- `github_update.ps1`: يقرأ `setup/update_config.ini` و`update_files.txt` و`update_token.txt` من مجلد `setup` الخاص بالمشروع.
- `0_install_and_run.bat`: الهدف الافتراضي `C:\xampp\htdocs\System_qat` مع إمكانية `SQ_INSTALL_DIR`.

### الملفات التي تنفذ Migrations
- `0_install_and_run.bat`: `artisan migrate --force` دائماً بعد نسخ المشروع، و`db:seed` عند قاعدة جديدة فارغة.
- `1_update_patch_dynamic.bat`: `artisan migrate --force`.
- `2_github_smart_update.bat`: `artisan migrate --force`.
- `3_setup_and_launch.bat`: `artisan migrate --force`.
- `github_update.ps1`: `Invoke-Artisan "migrate --force"`.

### الملفات التي تحذف أو تستبدل ملفات
- `1_update_patch_dynamic.bat`: robocopy (بدون `/MIR`) + `apply-deletions` لقائمة `patch_deleted.txt`.
- `2_github_smart_update.bat`: `git merge --ff-only`.
- `github_update.ps1`: `Copy-Item -Force` للملفات الجديدة/المختلفة فقط (لا يحذف).
- `0_install_and_run.bat`: robocopy من مصدر التثبيت إلى `INSTALL_DIR` (قد يستبدل نسخة قائمة دون حماية).
- `make_client_package.ps1`: يحذف ملفات وقت التشغيل من مجلد Staging فقط.

---

## 3. المشكلات المكتشفة (مع الأدلة ومستوى الخطورة)

| # | المشكلة | الدليل | التصنيف | الخطورة | الإصلاح المقترح/المنفذ | الملفات المتأثرة |
|---|---|---|---|---|---|---|
| 1 | فشل خطوة `prepare-php` في المثبت بسبب اعتبار تحذير PHP على stderr خطأً قاتلاً | `setup/install_log.txt`: `PHP Warning: Module "mysqli" is already loaded... At install_helper.ps1:202 char:17 ... [FAILED] Step=Prepare PHP ExitCode=1` | أخطاء تمنع التثبيت | عالية | تعديل `prepare-php` ليعزل `$ErrorActionPreference` أثناء تنفيذ `php -m`، وقراءة stdout فقط، وتفعيل/إضافة الامتدادات بدقة | `setup/helpers/install_helper.ps1` |
| 2 | المثبت ينسخ `.env` ومنطق المطور إلى مجلد التثبيت، وقد يكتب فوق تثبيت قائم | `0_install_and_run.bat` robocopy يستثني `*.log .git node_modules .phpunit.cache` فقط | فقدان ملفات/بيانات | عالية | استثناء `.env*` و`storage` القديم ومجلدات المطور، وإضافة حارس يرفض الكتابة فوق تثبيت قائم (`.env` + `artisan`) | `setup/0_install_and_run.bat` |
| 3 | فرض Composer/Node/الإنترنت في التثبيت رغم أن الحزمة تحتوي `vendor` و`public/build` | `0_install_and_run.bat` الخطوات 4 و5 تنفذ دائماً `ensure-composer` و`ensure-node` | أخطاء تمنع التثبيت دون إنترنت | عالية | تشغيلهما فقط عند غياب `vendor\autoload.php` أو `public\build\manifest.json` | `setup/0_install_and_run.bat` |
| 4 | تعدد محركات التحديث (ZIP/محلي/GitHub) بسلوك وحماية مختلفة | `1_update_patch_dynamic.bat`, `2_github_smart_update.bat`, `4_update_from_github.bat` + `github_update.ps1` | تكرار وتعارض + أخطاء تمنع التحديث | عالية | محرك موحد `update_engine.ps1` (ZIP Adapter + GitHub Adapter + نفس مراحل التحقق/النسخ/النشر/التراجع) | ملفات setup والتحديث |
| 5 | لا يوجد Manifest ولا SHA-256 ولا توقيع لحزم Patch | `make_patch.ps1` ينسخ `patch\` فقط بلا بيانات وصفية | أخطاء أمنية | عالية | `update_manifest.json` يتضمن الإصدار والملفات والحذف وSHA-256 والتوقيع الرقمي RSA | `setup/helpers/make_patch.ps1`, `update_engine.ps1`, `generate_signing_keys.ps1` |
| 6 | GitHub updater ينفذ Composer/NPM على جهاز العميل ولا يأخذ نسخة قاعدة بيانات ولا يدعم الحذف | `github_update.ps1` خطوات 7-8 و13 | أخطاء تمنع التحديث + توافق العميل | عالية | GitHub Adapter ينشئ Manifest مؤقتاً من فرع `update` (يتطلب `VERSION` أو Manifest موقّع)، ويمر بنفس مسار النسخ الاحتياطي والـ Staging والتحقق والتراجع | `update_engine.ps1`, `github_update.ps1` (Shim), `2_*` و`4_*.bat` |
| 7 | حزم Patch لا تشمل `public\build` تلقائياً وتتجاهل Manifest Vite | `make_patch.ps1` لا يفحص `public/build` (وهو مستثنى في `.gitignore`) | عدم تناسق واجهة | متوسطة | بناء الحزمة يتطلب Build حديثاً عند تغيّر مصادر الواجهة ويضم كامل `public/build`، والمحرك يحذف أصول Vite القديمة غير المرجعية | `make_patch.ps1`, `update_engine.ps1` |
| 8 | كاتب الإصدار يخلط إصدار الأداة (3.0.0) بإصدار التطبيق | `0_install_and_run.bat` يمرر `TOOL_VERSION=3.0.0` إلى `write-version` | مشكلات تجربة/سياسة إصدارات | متوسطة | ملف `VERSION` + `setup/release_config.ini` (Version 3.1.0, MinVersion 2.0.0) | `VERSION`, `release_config.ini`, المثبت، محرك التحديث |
| 9 | Launcher لا يدعم الإيقاف/إعادة التشغيل/الحالة، ولا يمنع تكراراً بشكل كامل، ولا يحفظ PID، ويعتمد على VBS | `System_qat_Launcher.bat` | مشكلات Launcher/تجربة مستخدم | متوسطة | `launcher.ps1` مع Actions: start/stop/restart/status، كشف المنفذ، منع التكرار، سجل PID/JSON، إيقاف عمليات المشروع فقط، وتشغيل خادم منفصل عبر WMI | `launcher.ps1`, `System_qat_Launcher.bat`, `System_qat_Stop.bat`, `System_qat_Restart.bat` |
| 10 | لا توجد أداة تشخيص أو تقارير مع Redaction | لا يوجد ملف تشخيص في `setup` | نقص تشخيص/أمن | عالية | `diagnostics.ps1` + `Create_Diagnostics_Report.bat` مع حجب الأسرار | `setup/helpers/diagnostics.ps1` |
| 11 | لا توجد أداة نسخ احتياطي يدوية/تحقق/استعادة/اختبار استعادة/سياسة احتفاظ | `patch_helper.ps1` ينسخ الملفات فقط ولا يحوي تحقق نسخة أو استعادة DB | فقدان بيانات/تعافي | عالية | `backup_lib.ps1` + `backup_manager.ps1` + إضافات `db_helper.php` (استيراد/فحص/عد الجداول) | `backup_lib.ps1`, `backup_manager.ps1`, `db_helper.php` |
| 12 | لا توجد أداة تعافٍ بعد فشل التحديث أو التثبيت | لا يوجد | أخطاء تمنع التشغيل | متوسطة | `recovery.ps1` + `System_qat_Recovery.bat` (repair/status/restore) | `recovery.ps1` |
| 13 | `make_client_package.ps1` لا يستثني `scripts/` (أدوات FTP ومفاتيح محتملة) ولا يمنع المفاتيح الخاصة، ولا يتحقق من اكتمال أصول Vite | `make_client_package.ps1` قائمة الاستثناءات | أخطاء أمنية | عالية | استثناء `scripts`, `setup/keys`, `.env*`, `update_token.txt`, `.freebuff`, `.cloud-attachments` + فحص أسرار + تحقق من أصول Vite + متطلبات أوفلاين + كتابة `Release_Info.json` | `setup/make_client_package.ps1` |
| 14 | `install-worker-tasks` في `install_helper.ps1` يحتوي هروب علامات اقتباس غير سليم في أمر `schtasks` | الأسطر الخاصة بـ `schtasks.exe /create` | مشكلات Windows | متوسطة | بناء وسيطات `-tr` بشكل صحيح | `setup/helpers/install_helper.ps1` |
| 15 | تحديث Git/فرع `update` يعرض قائمة مرتبة بلا تحقق نسخة/توافق مع قاعدة البيانات، ويستخدم `git merge` دون حماية | `2_github_smart_update.bat` | أخطاء تحديث | متوسطة | استبداله بغلاف للمحرك الموحد | `setup/2_github_smart_update.bat` |
| 16 | نسخ `readable/*.txt` قديمة ولا تعكس الكود الفعلي | مقارنة المحتوى | تكرار/توثيق | منخفضة | تحديثها آلياً من الملفات الفعلية بعد الإصلاح | `setup/readable/` |
| 17 | لا يوجد Staging ولا `php -l` ولا Health Check منظم بعد النشر في GitHub updater، وrollback الملفات لا يعيد المحذوفات في بعض الحالات | `github_update.ps1` / `1_update_patch_dynamic.bat` | فقدان ملفات/تحديث فاشل | عالية | Staging مع تحقق SHA-256 و`php -l`، نسخ احتياطي لكل الملفات المتأثرة والمحذوفة، Health Checks، Rollback كامل للملفات، وإبقاء الصيانة عند بدء Migration | `update_engine.ps1`, `backup_lib.ps1` |

---

## 4. البنية الموحدة المعتمدة بعد الإصلاح (المرحلة الثانية)

| المكوّن الوظيفي | الملف الفعلي | المسؤولية |
|---|---|---|
| Installer | `setup/0_install_and_run.bat` + `helpers/install_helper.ps1` + `helpers/db_helper.php` | تثبيت مستقل، حارس عدم الكتابة فوق تثبيت قائم، تخطي Composer/Node عند توفرهما في الحزمة |
| Launcher | `setup/helpers/launcher.ps1` + `System_qat_Launcher.bat` + `System_qat_Stop.bat` + `System_qat_Restart.bat` | تشغيل/إيقاف/إعادة تشغيل/حالة، منع التكرار، معالجة تعارض المنفذ، التحقق من MySQL وHTTP |
| Package Builder (عميل) | `setup/make_client_package.ps1` | بناء حزمة عميل مستقلة والتحقق منها |
| Update Engine | `setup/helpers/update_engine.ps1` | المحرك الموحد للتحديث لكل المصادر |
| ZIP Adapter | `update_engine.ps1 -Action apply-zip/apply-package` + `1_update_patch_dynamic.bat` | استقبال وتطبيق حزمة محلية |
| GitHub Adapter | `update_engine.ps1 -Action apply-github` + `4_update_from_github.bat` + `github_update.ps1` (Shim) | تنزيل فرع/حزمة عبر HTTPS دون Git |
| Package Validator | `update_engine.ps1` (Test-PackageBeforeApply + Expand-ZipValidated) | تحقق التوقيع والإصدار والمسارات وSHA-256 وZip Slip والمساحة والأداء |
| Backup Manager | `setup/helpers/backup_lib.ps1` + `backup_manager.ps1` + `backup_config.ini` | نسخ احتياطي ملفات + قاعدة بيانات + إعدادات، تحقق، اختبار استعادة، تقليم، استعادة |
| Deployment Manager | `update_engine.ps1` (Staging + Deploy + Stale Build Cleanup) | نشر آمن للملفات وإزالة ملفات Vite القديمة |
| Migration Manager | `update_engine.ps1` + `db_helper.php` | تنفيذ Migrations بعد النسخ الاحتياطي مع عدم استعادة DB تلقائياً عند فشلها |
| Rollback Manager | `backup_lib.ps1 Restore-FilesFromBackup` + `update_engine.ps1` | استعادة الملفات/المحذوفات/الجديد تلقائياً عند الفشل |
| Health Checker | `update_engine.ps1 Invoke-HealthChecks` + `db_helper.php health-check` | فحص DB وVite Manifest وبصمات الملفات وبدء Laravel |
| Diagnostics | `setup/helpers/diagnostics.ps1` + `Create_Diagnostics_Report.bat` | تقرير تشخيصي مع Redaction بدون أسرار أو بيانات عملاء |
| Recovery | `setup/helpers/recovery.ps1` + `System_qat_Recovery.bat` | إصلاح آمن، حالة النظام، استعادة أحدث نسخة |
| Package Builder (تحديث) | `setup/helpers/make_patch.ps1` + `make_patch.bat` + `generate_signing_keys.ps1` + `update_public_key.xml` | بناء حزمة تحديث موقعة بـ Manifest |

---

## 5. قرارات هندسية موثقة

1. **حماية الأسرار:** مفتاح التوقيع الخاص في `setup/keys/update_private_key.xml` (مستثنى من Git ومن حزم العملاء)، والمفتاح العام في `setup/update_public_key.xml` يُوزّع مع نسخة العميل ويُعد مرجع الثقة.
2. **تعديلات PHP Composer:** أي حزمة تغيّر `composer.json` أو `composer.lock` تُرفض في حزم التحديث لأن العميل لا يملك Composer؛ الحل حزمة عميل كاملة جديدة. هذا قرار صريح موثق.
3. **GitHub:** مسار الفرع يعتمد على HTTPS مع التحقق من كل ملف، ويُفضّل وجود `update_manifest.json` موقّع داخل الفرع؛ في غيابه يُبنى Manifest مؤقت في الذاكرة ويتطلب وجود ملف `VERSION` صالح لمنع التخمين.
4. **Migrations:** عند فشل Migration تُستعاد الملفات فقط ويبقى النظام في وضع الصيانة، ولا تُستعاد قاعدة البيانات تلقائياً (منع فقدان معاملات أحدث). الاستعادة اليدوية تحتاج `-ConfirmDatabaseRestore`.
5. **الاحتفاظ بالنسخ:** `RetentionDays=30` و`MaxBackups=10` قابلان للضبط في `setup/backup_config.ini`، ولا يُحذف أبداً آخر نسخة سليمة موثقة.
6. **XAMPP/MySQL مشترك:** Launcher يوقف خادم PHP الخاص بالمشروع فقط ولا يوقف خدمة MySQL المشتركة (قد تستخدمها برامج أخرى). إذا كانت قاعدة البيانات متوقفة يحاول تشغيلها.
7. **Windows المدعوم:** الاختبار الفعلي أُجري على Windows 10 x64 (Build 19041). لم يُختبر Windows 11 في هذه الجلسة، لذلك لا يُعلن دعمه رسمياً قبل اختباره؛ وبالمثل لا يُدعم Windows 7/8.

---

## 6. مخرجات هذه المرحلة
- هذا الملف: `SETUP_CURRENT_STATE_AUDIT.md`.
- بعده تُسلَّم الملفات النهائية: `SETUP_ENGINEERING_FINAL_REPORT.md`، `SETUP_USER_GUIDE.md`، `SETUP_DEVELOPER_GUIDE.md`، `SETUP_TEST_RESULTS.md`.
