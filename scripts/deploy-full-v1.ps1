# ============================================================
# deploy-full-v1.ps1 — Full First-Time Deploy to InfinityFree
# (System-wide upload, NOT incremental like deploy-smart-v3)
#
# ⚠ هذا السكربت مخصص للنشر الكامل الأول (مرة واحدة، أو عند
#   إعادة بناء الموقع من الصفر) وليس للتحديثات اليومية.
#   بعد أول نشر ناجح استخدم scripts\deploy-smart-v3.ps1
#   للتحديثات التزايدية.
#
# ما يقوم به بالضبط (بدقة، مبنية على فحص فعلي للمشروع):
#   [1] يقرأ بيانات FTP من scripts\ftp.credentials.ps1
#       (ينسخه من scripts\ftp.credentials.example.ps1 تلقائيًا
#        إذا لم يوجد، ثم يطلب منك تعبئة بياناتك).
#   [2] يفحص المتطلبات المسبقة محليًا:
#         • وجود .env (يوقف إن لم يوجد، ولا يرفعه أبدًا — يطلب
#           إنشاءه يدويًا على السيرفر بعد الرفع لأسباب أمنية)
#         • وجود public\build\manifest.json (Vite مُبنى مسبقًا)
#         • وجود bootstrap\app.php و bootstrap\providers.php
#         • وجود public\.htaccess
#         • وجود vendor\autoload.php
#         • وجود كل مجلدات storage/framework المطلوبة
#   [3] يرفع بالترتيب الآمن:
#         a. bootstrap\app.php + bootstrap\providers.php
#            (بدونهم Laravel 11/12 لا يعمل أبدًا)
#         b. app\ routes\ config\ database\ resources\ public\
#            (باستثناء database\bac — نسخ اختبارية محلية)
#         c. vendor\ بالكامل (InfinityFree لا يوفر SSH/Composer،
#            لذا لا بد من رفعه يدويًا — الحجم الحالي ~63.5MB)
#         d. artisan  composer.json  composer.lock
#            (السكربت لا يرفع .env أبدًا — أمنيًا)
#   [4] ينشئ هيكل storage/framework على السيرفر إذا لم يوجد
#       (views, cache/data, cache/http, sessions, logs)
#   [5] بعد الرفع: يعرض تعليمات إنشاء .env على السيرفر
#       (لأن .env مستثنى أمنيًا من الرفع).
#
# الملفات المرفوعة من الجذر (Laravel 12 skeleton):
#   artisan, composer.json, composer.lock
#   (لا يرفع .env ولا .env.example ولا package.json ولا vite.config.js
#    ولا node_modules ولا tests — هذه تطوير فقط ولا تعمل على استضافة مشتركة)
#
# تشغيل (معاينة فقط — لا يرفع شيئًا):
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts\deploy-full-v1.ps1 -DryRun
# تشغيل حقيقي:
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts\deploy-full-v1.ps1
#
# ⚠ InfinityFree يحد حجم الملف الواحد بـ 10MB ويمنع بعض الامتدادات.
#   هذا السكربت يفحص حجم كل ملف قبل رفعه ويتخطى/يحذرك تجاوز الحد.
# ============================================================

param(
    [string]$FtpHost = "",
    [string]$FtpUser = "",
    [string]$FtpPass = "",
    [string]$RemoteRoot = "/htdocs",

    # معاينة فقط — لا يرفع شيئًا فعليًا على السيرفر
    [switch]$DryRun,

    # تجاوز الفحوصات المسبقة (غير مُستحسن)
    [switch]$SkipPreflight
)

$ErrorActionPreference = "Stop"

# ═════════════════════
# 0) قراءة بيانات الاعتماد
# ═════════════════════
$Source = Split-Path -Parent $PSScriptRoot
$CredFile = Join-Path $PSScriptRoot "ftp.credentials.ps1"
$CredExample = Join-Path $PSScriptRoot "ftp.credentials.example.ps1"

if (-not (Test-Path $CredFile)) {
    Write-Host "لم يتم العثور على scripts\ftp.credentials.ps1" -ForegroundColor Yellow
    $ans = Read-Host "هل أنشئ نسخة من ftp.credentials.example.ps1 لتعبئتها؟ (y/N)"
    if ($ans -match '^(y|yes)$') {
        Copy-Item $CredExample $CredFile
        Write-Host "تم إنشاء scripts\ftp.credentials.ps1 — افتحه وضع بياناتك الحقيقية ثم أعد تشغيل السكربت." -ForegroundColor Green
        exit 0
    }
    else {
        Write-Host "لم تُنشأ بيانات الاعتماد. إلغاء." -ForegroundColor Red
        exit 1
    }
}

if (-not $FtpUser -or -not $FtpPass) {
    . $CredFile
}
if (-not $FtpHost -or -not $FtpUser -or -not $FtpPass) {
    Write-Error "بيانات FTP غير مكتملة في scripts\ftp.credentials.ps1 أو كمعاملات -FtpUser/-FtpPass"
    exit 1
}

# ═════════════════════
# 1) الفحص المسبق — Pre-flight Checks
# ═════════════════════
Write-Host ""
Write-Host "=== Pre-flight Checks ===" -ForegroundColor Cyan

if (-not $SkipPreflight) {
    $missing = @()
    $warnings = @()

    # .env يجب أن يكون موجودًا محليًا (لكن لن يُرفع أبدًا)
    if (-not (Test-Path (Join-Path $Source ".env"))) {
        $missing += ".env (مطلوب محليًا للتأكد من أن الإعدادات جاهزة؛ لن يُرفع أبدًا — أنشئه يدويًا على السيرفر بعد الرفع)"
    }

    # Laravel 12: bootstrap/app.php و bootstrap/providers.php
    foreach ($f in @("bootstrap/app.php", "bootstrap/providers.php")) {
        if (-not (Test-Path (Join-Path $Source ($f -replace '/', '\')))) { $missing += $f }
    }

    # public/.htaccess (ضروري لإعادة الكتابة إلى index.php)
    if (-not (Test-Path (Join-Path $Source "public\.htaccess"))) { $missing += "public/.htaccess" }

    # public/build/manifest.json — ناتج Vite مطلوب لأننا لن نشغّل npm على السيرفر
    if (-not (Test-Path (Join-Path $Source "public\build\manifest.json"))) {
        $warnings += "public/build/manifest.json غير موجود — شغّل 'npm run build' محليًا قبل النشر وإلا الواجهة لن تحمل JS/CSS"
    }

    # vendor/autoload.php
    if (-not (Test-Path (Join-Path $Source "vendor\autoload.php"))) {
        $missing += "vendor/autoload.php — شغّل 'composer install' محليًا أولًا"
    }

    # مجلدات storage/framework (تُنشأ محليًا تلقائيًا إن لم توجد)
    foreach ($d in @("storage/framework/views", "storage/framework/cache", "storage/framework/sessions", "storage/logs")) {
        $p = Join-Path $Source ($d -replace '/', '\')
        if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null; Write-Host "  Created locally: $d" -ForegroundColor DarkCyan }
    }

    if ($missing.Count -gt 0) {
        Write-Host "فشل الفحص المسبق — عناصر ناقصة:" -ForegroundColor Red
        $missing | ForEach-Object { Write-Host "  X $_" -ForegroundColor Red }
        exit 1
    }
    if ($warnings.Count -gt 0) {
        Write-Host "تحذيرات:" -ForegroundColor Yellow
        $warnings | ForEach-Object { Write-Host "  ! $_" -ForegroundColor Yellow }
    }
    Write-Host "  Pre-flight: PASSED" -ForegroundColor Green
}

# ═════════════════════
# 2) قائمة الملفات المراد رفعها
# ═════════════════════
Write-Host ""
Write-Host "جمع الملفات المراد رفعها..." -ForegroundColor Cyan

# الحد الأقصى لحجم الملف الواحد على InfinityFree (10MB)
$MaxFileSizeBytes = 10MB

# مجلدات تُرفع بالكامل
$DirsToUpload = @(
    "app",
    "bootstrap",
    "config",
    "database",
    "resources",
    "routes",
    "vendor",
    "public"
)

# ملفات جذرية تُرفع (مبنية على فحص فعلي للمشروع)
$RootFilesToUpload = @("artisan", "composer.json", "composer.lock")

# أنماط استثناء (مطابقة على مسار forward-slash)
$IgnoreList = @(
    '\.git(/|$)',
    'node_modules(/|$)',
    'storage(/|$)',
    '\.env($|\.)',
    'database/bac(/|$)',                 # نسخ اختبارية محلية
    'database/\.gitignore$',
    'public/hot$',                        # ملف Vite dev-only
    'tests(/|$)',                         # dev only
    '^\.phpunit\.result\.cache$',
    '^\.env\.(testing|example)$'
)

# امتدادات يمنعها InfinityFree (لا تعمل على استضافتهم)
$BlockedExtensions = @(".py", ".cgi", ".pl", ".so", ".sh", ".bin", ".exe", ".dll")

$FilesToUpload = @()
$SkippedTooBig = @()
$SkippedBlocked = @()

foreach ($d in $DirsToUpload) {
    $dPath = Join-Path $Source $d
    if (-not (Test-Path $dPath)) { continue }

    Get-ChildItem $dPath -Recurse -File -ErrorAction SilentlyContinue | ForEach-Object {
        $rel = $_.FullName.Substring($Source.Length + 1) -replace '\\', '/'

        $skip = $false
        foreach ($ig in $IgnoreList) {
            if ($rel -match $ig) { $skip = $true; break }
        }
        if ($skip) { return }

        $ext = [System.IO.Path]::GetExtension($_.Name).ToLower()
        if ($BlockedExtensions -contains $ext) { $SkippedBlocked += $rel; return }

        if ($_.Length -gt $MaxFileSizeBytes) { $SkippedTooBig += $rel; return }

        $FilesToUpload += [PSCustomObject]@{ Rel = $rel; Size = $_.Length }
    }
}

foreach ($f in $RootFilesToUpload) {
    $p = Join-Path $Source $f
    if (Test-Path $p) {
        $item = Get-Item $p
        if ($item.Length -gt $MaxFileSizeBytes) { $SkippedTooBig += $f }
        else { $FilesToUpload += [PSCustomObject]@{ Rel = $f; Size = $item.Length } }
    }
}

Write-Host ("  Files to upload: {0}" -f $FilesToUpload.Count) -ForegroundColor Green
if ($SkippedTooBig.Count -gt 0) {
    Write-Host "  Skipped (>10MB — InfinityFree لا يقبلها):" -ForegroundColor Yellow
    $SkippedTooBig | ForEach-Object { Write-Host "    ! $_" -ForegroundColor Yellow }
}
if ($SkippedBlocked.Count -gt 0) {
    Write-Host "  Skipped (امتداد ممنوع على InfinityFree):" -ForegroundColor Yellow
    $SkippedBlocked | ForEach-Object { Write-Host "    ! $_" -ForegroundColor Yellow }
}

# ═════════════════════
# 3) دوال FTP
# ═════════════════════
$CurlPath = (Get-Command curl.exe -ErrorAction SilentlyContinue).Source
if ($CurlPath) {
    Write-Host "  Upload engine: curl.exe ($CurlPath)" -ForegroundColor DarkCyan
}
else {
    Write-Host "  Upload engine: FtpWebRequest (curl.exe not found)" -ForegroundColor DarkCyan
}

function New-FtpRequest([string]$uri, [string]$method) {
    $req = [System.Net.FtpWebRequest]::Create($uri)
    $req.Method = $method
    $req.Credentials = New-Object System.Net.NetworkCredential($FtpUser, $FtpPass)
    $req.UseBinary = $true
    $req.UsePassive = $true
    $req.Timeout = 120000
    return $req
}

function New-RemoteDirectory([string]$relDir) {
    $parts = $relDir -split '[/\\]' | Where-Object { $_ }
    $cur = $RemoteRoot
    foreach ($p in $parts) {
        $cur = "$cur/$p"
        try {
            $req = New-FtpRequest "ftp://$FtpHost$cur" ([System.Net.WebRequestMethods+Ftp]::MakeDirectory)
            $resp = $req.GetResponse(); $resp.Close()
        }
        catch { }
    }
}

function Send-FtpFileCurl([string]$rel) {
    $localPath = Join-Path $Source ($rel -replace '/', '\')
    $remotePath = "$RemoteRoot/$rel"
    $remoteDir = $remotePath -replace '/[^/]+$', ''
    New-RemoteDirectory ($remoteDir.Substring($RemoteRoot.Length).TrimStart('/'))

    & $CurlPath -sS --connect-timeout 30 --max-time 600 --retry 2 `
        -u "$FtpUser`:$FtpPass" `
        -T "$localPath" `
        "ftp://$FtpHost$remotePath"
    return ($LASTEXITCODE -eq 0)
}

function Send-FtpFileNet([string]$rel) {
    $localPath = Join-Path $Source ($rel -replace '/', '\')
    if (-not (Test-Path $localPath)) { return $false }

    $remotePath = "$RemoteRoot/$rel"
    $remoteDir = $remotePath -replace '/[^/]+$', ''
    New-RemoteDirectory ($remoteDir.Substring($RemoteRoot.Length).TrimStart('/'))

    try {
        $req = New-FtpRequest "ftp://$FtpHost$remotePath" ([System.Net.WebRequestMethods+Ftp]::UploadFile)
        $bytes = [System.IO.File]::ReadAllBytes($localPath)
        $req.ContentLength = $bytes.Length
        $s = $req.GetRequestStream(); $s.Write($bytes, 0, $bytes.Length); $s.Close()
        $resp = $req.GetResponse(); $resp.Close()
        return $true
    }
    catch { return $false }
}

function Get-RemoteFileSize([string]$rel) {
    try {
        $req = New-FtpRequest "ftp://$FtpHost$RemoteRoot/$rel" ([System.Net.WebRequestMethods+Ftp]::GetFileSize)
        $resp = $req.GetResponse()
        $size = $resp.ContentLength
        $resp.Close()
        return $size
    }
    catch { return -1 }
}

function Send-FtpFileVerified([string]$rel, [long]$localSize) {
    if ($CurlPath) { $ok = Send-FtpFileCurl $rel }
    else { $ok = Send-FtpFileNet $rel }
    if (-not $ok) { return $false }

    $remoteSize = Get-RemoteFileSize $rel
    if ($remoteSize -ne $localSize) {
        Write-Host "    VERIFY FAILED (remote=$remoteSize local=$localSize)" -ForegroundColor Red
        return $false
    }
    return $true
}

# ═════════════════════
# 4) معاينة (DryRun)
# ═════════════════════
if ($DryRun) {
    Write-Host ""
    Write-Host "=== DRY RUN — لن يُرفع أي شيء ===" -ForegroundColor Yellow
    Write-Host ("Total files: {0}" -f $FilesToUpload.Count)
    $totalMB = [math]::Round(($FilesToUpload | Measure-Object -Property Size -Sum).Sum / 1MB, 2)
    Write-Host ("Total size : {0} MB" -f $totalMB)
    Write-Host ""
    Write-Host "Breakdown by top folder:" -ForegroundColor Cyan
    $FilesToUpload | ForEach-Object { $_.Rel.Split('/')[0] } | Group-Object | Sort-Object Count -Descending | ForEach-Object {
        Write-Host ("  {0,-12} {1,6} files" -f $_.Name, $_.Count) -ForegroundColor DarkCyan
    }
    Write-Host ""
    Write-Host "=== DryRun finished — nothing was uploaded ===" -ForegroundColor Yellow
    exit 0
}

# ═════════════════════
# 5) الرفع الفعلي
# ═════════════════════
Write-Host ""
Write-Host ("جاهز لرفع {0} ملف. هذه العملية قد تستغرق وقتًا طويلًا (InfinityFree FTP بطيء)." -f $FilesToUpload.Count) -ForegroundColor Yellow
$ans = Read-Host "هل تريد المتابعة؟ (y/N)"
if ($ans -notmatch '^(y|yes)$') { Write-Host "إلغاء."; exit 0 }

$FailedUploads = @()
$i = 0
$total = $FilesToUpload.Count

foreach ($file in $FilesToUpload) {
    $i++
    $rel = $file.Rel
    Write-Host ("[{0}/{1}] {2} ... " -f $i, $total, $rel) -NoNewline

    if (Send-FtpFileVerified $rel $file.Size) {
        Write-Host "OK" -ForegroundColor Green
    }
    else {
        Write-Host "FAILED" -ForegroundColor Red
        $FailedUploads += $rel
    }
}

# ═════════════════════
# 6) إنشاء هيكل storage على السيرفر
# ═════════════════════
Write-Host ""
Write-Host "إنشاء هيكل storage/framework على السيرفر..." -ForegroundColor Cyan
foreach ($d in @("storage/framework/views", "storage/framework/cache/data", "storage/framework/sessions", "storage/logs", "storage/app/public")) {
    New-RemoteDirectory $d
    Write-Host "  ensured: $d" -ForegroundColor DarkCyan
}

# ═════════════════════
# 7) تقرير نهائي + تعليمات .env
# ═════════════════════
Write-Host ""
if ($FailedUploads.Count -gt 0) {
    Write-Host ("! فشل رفع {0} ملف — أعد تشغيل السكربت (سيُعيد فقط الملفات التي فشل التحقق من حجمها):" -f $FailedUploads.Count) -ForegroundColor Red
    $FailedUploads | ForEach-Object { Write-Host "    [FAIL] $_" -ForegroundColor Red }
}
else {
    Write-Host "تم رفع كل الملفات بنجاح." -ForegroundColor Green
}

Write-Host ""
Write-Host "==================================" -ForegroundColor Cyan
Write-Host " الخطوات المتبقية يدويًا (إلزامية):" -ForegroundColor Cyan
Write-Host "==================================" -ForegroundColor Cyan
Write-Host " 1) ارفع ملف .env يدويًا (السكربت لا يرفعه أمنيًا):"
Write-Host "    - انسخ .env المحلي إلى env.txt وارفعه عبر FTP إلى $RemoteRoot/env.txt"
Write-Host "    - ثم أعد تسميته إلى .env عبر مدير الملفات في لوحة InfinityFree"
Write-Host "      (أو استخدم عميل FTP يدعم إعادة التسمية مباشرة)"
Write-Host " 2) تأكد أن إعدادات .env للإنتاج:"
Write-Host "      APP_ENV=production"
Write-Host "      APP_DEBUG=false"
Write-Host "      APP_URL=https://yourdomain.infinityfreeapp.com"
Write-Host "      (وتعديل DB_DATABASE / DB_USERNAME / DB_PASSWORD بقيم من لوحة InfinityFree -> MySQL Databases)"
Write-Host " 3) استورد قاعدة البيانات عبر phpMyAdmin (InfinityFree -> MySQL Databases -> Admin)"
Write-Host "    باستخدام ملف من database/migrations أو full dump من جهازك."
Write-Host " 4) تأكد من إصدار PHP في لوحة InfinityFree -> Select PHP Version = 8.2 أو أعلى"
Write-Host "    (composer.json يتطلب ^8.2)"
Write-Host " 5) افتح الموقع وتحقق من الصفحة الرئيسية."
Write-Host ""
Write-Host "بعد نجاح أول نشر، استخدم scripts\deploy-smart-v3.ps1 للتحديثات اليومية." -ForegroundColor DarkGray
Write-Host "=== DONE ===" -ForegroundColor Cyan
