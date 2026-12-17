# حزمة إدارة وتحديث نظام System_qat — الإصدار 3.1.0

أدوات التثبيت والتشغيل والتحديث والنسخ الاحتياطي والتشخيص والتعافي لنظام **System_qat** (Laravel 12 / PHP 8.2+ / MySQL) على Windows 10 x64.

> الأدلة الرسمية الكاملة موجودة في جذر المشروع:
> - `SETUP_USER_GUIDE.md` — دليل المستخدم النهائي.
> - `SETUP_DEVELOPER_GUIDE.md` — دليل المطور.
> - `SETUP_CURRENT_STATE_AUDIT.md` — تقرير فحص الحالة.
> - `SETUP_ENGINEERING_FINAL_REPORT.md` — التقرير الهندسي النهائي.
> - `SETUP_TEST_RESULTS.md` — نتائج الاختبارات الفعلية.

## الأدوات الأساسية

| الأداة | الوظيفة |
|---|---|
| `0_install_and_run.bat` | تثبيت كامل بضغطة واحدة. لا يحتاج العميل إلى Composer أو Node أو Git عند اكتمال الحزمة |
| `System_qat_Launcher.bat` | تشغيل يومي سريع (أو `status` لعرض الحالة) |
| `System_qat_Stop.bat` | إيقاف خادم PHP الخاص بالنظام فقط |
| `System_qat_Restart.bat` | إعادة التشغيل |
| `3_setup_and_launch.bat` | تهيئة بيئة قائمة وتشغيلها عبر Launcher |
| `1_update_patch_dynamic.bat` | تطبيق حزمة تحديث محلية موقعة (`update_manifest.json`) |
| `4_update_from_github.bat` | تحديث من فرع GitHub بلا Git ولا Composer ولا Node |
| `2_github_smart_update.bat` | غلاف متوافق يستدعي نفس محرك التحديث |
| `Create_Diagnostics_Report.bat` | تقرير تشخيصي مع حجب الأسرار |
| `System_qat_Recovery.bat` | قائمة الإصلاح الآمن والاستعادة |
| `make_patch.bat` + `helpers\make_patch.ps1` | للمطور: بناء حزمة تحديث موقعة |
| `make_client_package.ps1` | للمطور: بناء حزمة عميل مستقلة والتحقق منها |

## الأدوات المساعدة (`helpers\`)

| الملف | الوظيفة |
|---|---|
| `common_lib.ps1` | مكتبة مشتركة: سجل، JSON/INI، SHA-256، أمان مسارات، توقيع، تشغيل خارجي |
| `backup_lib.ps1` | نسخ احتياطي موثق وتحقق واستعادة وتقليم واختبار استعادة |
| `backup_manager.ps1` | واجهة النسخ الاحتياطي |
| `update_engine.ps1` | محرك التحديث الموحد (ZIP + GitHub) |
| `launcher.ps1` | start / stop / restart / status |
| `diagnostics.ps1` | تقرير تشخيصي مع Redaction |
| `recovery.ps1` | repair / status / restore |
| `install_helper.ps1` | تثبيت XAMPP، تهيئة PHP، Composer، Node، MySQL، المهام، الاختصار، preflight |
| `patch_helper.ps1` | اكتشاف الأدوات والمشروع |
| `db_helper.php` | إعداد `.env` الآمن، قاعدة البيانات، النسخ والاستيراد والفحص الصحي |
| `generate_signing_keys.ps1` | توليد مفاتيح RSA للتوقيع |
| `github_update.ps1` | غلاف قديم يحوّل إلى محرك التحديث الموحد |

## الإعدادات

- `release_config.ini`: الإصدار `Version=3.1.0`، الأدنى `MinVersion=2.0.0`، `Build=1`.
- `backup_config.ini`: `RetentionDays=30`، `MaxBackups=10`.
- `update_config.ini`: `Repo=abodmohammedam3/System_qat`، `Branch=update`.
- `update_public_key.xml`: المفتاح العام للتوقيع (يُوزّع).
- `keys\update_private_key.xml`: المفتاح الخاص (سري، مستثنى من Git ومن حزم العملاء).
- `update_token.txt`: رمز GitHub للمستودع الخاص (اختياري، سري).
- `update_files.txt`: قائمة سماح اختيارية لمسار GitHub.

## التثبيت عند العميل

1. ضع مثبّت XAMPP في `installers\` (مطلوب للتثبيت بدون إنترنت).
2. اضغط ضغطتين على `0_install_and_run.bat` ووافق على UAC.
3. بعد التثبيت استخدم اختصار `System_qat` على سطح المكتب.

## الاختبارات

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File setup\tests\run_setup_tests.ps1
```
تفاصيل النتائج الفعلية في `SETUP_TEST_RESULTS.md`.
