<?php

/*
|--------------------------------------------------------------------------
| إعدادات مزامنة البيانات (محلي ↔ استضافة InfinityFree)
|--------------------------------------------------------------------------
|
| القيود المؤكدة للاستضافة المجانية InfinityFree:
|  - قاعدة البيانات لا تُفتح من خارج حساب الاستضافة (لا اتصال MySQL مباشر).
|  - حد رفع الملفات 10MB.
|  - لا توجد Cron Jobs، وزمن تنفيذ PHP محدود لكل طلب.
|
| لذلك المزامنة تعمل عبر نقاط HTTP داخل التطبيق نفسه (PHP scripts):
|  - رفع البيانات على أجزاء صغيرة (chunk_mb تحت سقف 10MB).
|  - استيراد متدرّج (جدول/خطوة لكل طلب) لتفادي انقطاع زمن التنفيذ.
|  - بدون أي اعتماد على mysqldump/mysql binary أو SSH أو Cron.
|
| الحماية: كل نقاط /sync تتطلب ترويسة X-Sync-Token مطابقة لـ SYNC_TOKEN.
| فعّلها على النسخة السحابية فقط: SYNC_ENABLE=true + SYNC_TOKEN=<سر قوي>.
*/

return [
    'enable' => (bool) env('SYNC_ENABLE', false),
    'token'  => env('SYNC_TOKEN'),

    // عنوان النسخة السحابية المستهدفة من الجهاز المحلي (sync:push / sync:pull).
    // يمكن تمريره بدلاً منه في كل مرة عبر --host
    'push_host' => env('SYNC_HOST'),

    // حجم الجزء الواحد بالبايت (4MB آمن تحت حد 10MB)
    'part_bytes' => (int) env('SYNC_PART_MB', 4) * 1024 * 1024,

    // عدد الصفوف في كل سطر JSONL داخل ملف المزامنة
    'rows_per_line' => 500,

    // ميزانية الزمن لكل طلب تصدير/استيراد على الاستضافة (ثوانٍ)
    'export_time_budget' => (int) env('SYNC_EXPORT_TIME_BUDGET', 20),
    'import_time_budget' => (int) env('SYNC_IMPORT_TIME_BUDGET', 20),

    // مجلد العمل (ملفات مؤقتة — تُحذف بعد اكتمال المزامنة)
    'disk' => storage_path('app/private/sync'),

    /*
    | الجداول النظامية غير المزامَنة (مثل قائمة النسخ الاحتياطي + سجل المزامنة نفسه).
    | ملاحظة: document_counters مُزامَنة عمداً — لضمان استمرار ترقيم
    | المستندات عبر النسختين دون تكرار أرقام.
    */
    'excluded_tables' => [
        'users',
        'password_reset_tokens',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'migrations',
        'backup_logs',
        'backup_operations',
        'sync_logs',
        'sync_outbox',
    ],

    // اسم النسخة (يظهر في التحقق والتقارير)
    'instance_label' => env('SYNC_INSTANCE_LABEL', 'local'),
];
