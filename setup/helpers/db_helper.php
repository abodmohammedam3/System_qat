<?php
/**
 * System_qat - Unified PHP Helper (db_helper.php)
 * Safely parses .env without exposing secrets to cmd.exe or logs,
 * validates PHP & extensions, tests MySQL PDO connections, inspects DB state,
 * creates databases (in new-install mode), and runs mysqldump securely
 * via a temporary --defaults-extra-file deleted immediately after use.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$cmd = $argv[1] ?? '';
$projectDir = $argv[2] ?? '';

if ($cmd === '' || $projectDir === '') {
    fwrite(STDERR, "Usage: php db_helper.php <command> <project_dir> [extra_args...]\n");
    exit(2);
}

$projectDir = rtrim($projectDir, "\\/");

function parseEnvFile(string $envPath): array
{
    if (!is_file($envPath)) {
        return [];
    }
    $lines = file($envPath, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return [];
    }
    $vars = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        if (str_starts_with($trimmed, 'export ')) {
            $trimmed = trim(substr($trimmed, 7));
        }
        $pos = strpos($trimmed, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($trimmed, 0, $pos));
        $val = trim(substr($trimmed, $pos + 1));

        if ($val !== '' && (($val[0] === '"' && str_ends_with($val, '"')) || ($val[0] === "'" && str_ends_with($val, "'")))) {
            $quote = $val[0];
            $val = substr($val, 1, -1);
            if ($quote === '"') {
                $val = str_replace(['\\n', '\\r', '\\"', '\\\\'], ["\n", "\r", '"', '\\'], $val);
            }
        } else {
            // Strip inline comments for unquoted values
            $hashPos = strpos($val, ' #');
            if ($hashPos !== false) {
                $val = trim(substr($val, 0, $hashPos));
            }
        }
        $vars[$key] = $val;
    }
    return $vars;
}

function getDbConfig(string $projectDir): array
{
    $env = parseEnvFile($projectDir . DIRECTORY_SEPARATOR . '.env');
    return [
        'host' => $env['DB_HOST'] ?? '127.0.0.1',
        'port' => $env['DB_PORT'] ?? '3306',
        'database' => $env['DB_DATABASE'] ?? '',
        'username' => ($env['DB_USERNAME'] ?? '') !== '' ? $env['DB_USERNAME'] : 'root',
        'password' => $env['DB_PASSWORD'] ?? '',
        'app_url' => $env['APP_URL'] ?? 'http://127.0.0.1:8000',
        'app_key' => $env['APP_KEY'] ?? '',
    ];
}

function createPdo(array $cfg, bool $withDb = true): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $cfg['host'], $cfg['port']);
    if ($withDb && $cfg['database'] !== '') {
        $dsn .= ';dbname=' . $cfg['database'];
    }
    return new PDO($dsn, $cfg['username'], $cfg['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
}

switch ($cmd) {
    case 'check-php':
        if (version_compare(PHP_VERSION, '8.2.0', '<')) {
            fwrite(STDERR, 'PHP 8.2+ required. Found: ' . PHP_VERSION . "\n");
            exit(10);
        }
        $required = ['pdo_mysql', 'mbstring', 'openssl', 'tokenizer', 'xml', 'ctype', 'json', 'bcmath', 'fileinfo'];
        $missing = [];
        foreach ($required as $ext) {
            if (!extension_loaded($ext)) {
                $missing[] = $ext;
            }
        }
        if ($missing !== []) {
            fwrite(STDERR, 'Missing required PHP extensions: ' . implode(', ', $missing) . "\n");
            exit(11);
        }
        echo 'PHP_VERSION=' . PHP_VERSION . "\n";
        exit(0);

    case 'init-local-env':
        $envPath = $projectDir . DIRECTORY_SEPARATOR . '.env';
        if (!is_file($envPath)) {
            fwrite(STDERR, ".env not found in $projectDir\n");
            exit(15);
        }
        // Arg order: <project> <user> <port> <password>
        // Port comes BEFORE password so an empty password (dropped by cmd.exe as "")
        // can never shift the port into the password slot.
        $dbUser = ($argv[3] ?? '') !== '' ? $argv[3] : 'root';
        $appPort = ($argv[4] ?? '') !== '' ? $argv[4] : '8000';
        $dbPass = $argv[5] ?? '';

        $formatEnvVal = static function (string $val): string {
            if ($val === '') {
                return '';
            }
            if (preg_match('/[\s#"\'\\\\$]/', $val)) {
                return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $val) . '"';
            }
            return $val;
        };

        $updates = [
            'APP_URL' => 'http://127.0.0.1:' . $appPort,
            'APP_FORCE_HTTPS' => 'false',
            'SESSION_SECURE_COOKIE' => 'false',
            'DB_USERNAME' => $dbUser,
            'DB_PASSWORD' => $dbPass,
        ];

        $lines = file($envPath, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            fwrite(STDERR, "Failed to read .env\n");
            exit(16);
        }
        $seen = [];
        foreach ($lines as $idx => $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $eqPos = strpos($trimmed, '=');
            if ($eqPos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $eqPos));
            if (array_key_exists($key, $updates)) {
                $lines[$idx] = $key . '=' . $formatEnvVal($updates[$key]);
                $seen[$key] = true;
            }
        }
        foreach ($updates as $key => $val) {
            if (!isset($seen[$key])) {
                $lines[] = $key . '=' . $formatEnvVal($val);
            }
        }
        file_put_contents($envPath, implode("\n", $lines) . "\n");
        echo "LOCAL_ENV_INITIALIZED\n";
        exit(0);

    case 'get-safe-info':
        // Outputs ONLY non-secret metadata safe for Batch/Logs
        $cfg = getDbConfig($projectDir);
        echo 'DB_HOST=' . $cfg['host'] . "\n";
        echo 'DB_PORT=' . $cfg['port'] . "\n";
        echo 'DB_DATABASE=' . $cfg['database'] . "\n";
        echo 'DB_USERNAME=' . $cfg['username'] . "\n";
        echo 'APP_URL=' . $cfg['app_url'] . "\n";
        echo 'HAS_APP_KEY=' . ($cfg['app_key'] !== '' ? '1' : '0') . "\n";
        exit(0);

    case 'test-db-server':
        $cfg = getDbConfig($projectDir);
        if ($cfg['database'] === '') {
            fwrite(STDERR, "DB_DATABASE is empty in .env\n");
            exit(20);
        }
        try {
            createPdo($cfg, false);
            echo "MYSQL_AUTH_OK\n";
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, 'MySQL connection/auth error: ' . $e->getMessage() . "\n");
            exit(21);
        }

    case 'inspect-db':
        $cfg = getDbConfig($projectDir);
        if ($cfg['database'] === '') {
            fwrite(STDERR, "DB_DATABASE is empty in .env\n");
            exit(20);
        }
        try {
            $pdo = createPdo($cfg, false);
            $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $stmt->execute([$cfg['database']]);
            $exists = (bool)$stmt->fetchColumn();
            if (!$exists) {
                echo "DB_STATE=NOT_EXISTS\n";
                echo "TABLE_COUNT=0\n";
                echo "HAS_MIGRATIONS=0\n";
                exit(0);
            }
            $stmtCount = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
            $stmtCount->execute([$cfg['database']]);
            $tableCount = (int)$stmtCount->fetchColumn();

            $stmtMig = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'migrations'");
            $stmtMig->execute([$cfg['database']]);
            $hasMig = ((int)$stmtMig->fetchColumn()) > 0 ? '1' : '0';

            echo 'DB_STATE=' . ($tableCount === 0 ? 'EMPTY' : 'HAS_TABLES') . "\n";
            echo 'TABLE_COUNT=' . $tableCount . "\n";
            echo 'HAS_MIGRATIONS=' . $hasMig . "\n";
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Database inspection failed: ' . $e->getMessage() . "\n");
            exit(22);
        }

    case 'needs-seed':
        $cfg = getDbConfig($projectDir);
        if ($cfg['database'] === '') {
            fwrite(STDERR, "DB_DATABASE is empty in .env\n");
            exit(20);
        }
        try {
            $pdo = createPdo($cfg, true);
            $needsSeed = false;
            foreach (['characcount', 'roles'] as $tbl) {
                $stmtTbl = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
                $stmtTbl->execute([$cfg['database'], $tbl]);
                if ((int)$stmtTbl->fetchColumn() === 0) {
                    $needsSeed = true;
                    break;
                }
                $cnt = (int)$pdo->query('SELECT COUNT(*) FROM `' . $tbl . '`')->fetchColumn();
                if ($cnt === 0) {
                    $needsSeed = true;
                    break;
                }
            }
            echo 'NEEDS_SEED=' . ($needsSeed ? '1' : '0') . "\n";
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Seed check failed: ' . $e->getMessage() . "\n");
            exit(25);
        }

    case 'create-db':
        $cfg = getDbConfig($projectDir);
        if ($cfg['database'] === '') {
            fwrite(STDERR, "DB_DATABASE is empty in .env\n");
            exit(20);
        }
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $cfg['database'])) {
            fwrite(STDERR, "Invalid DB_DATABASE name characters.\n");
            exit(23);
        }
        try {
            $pdo = createPdo($cfg, false);
            $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $cfg['database'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            echo "DB_CREATED_OK\n";
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Failed to create database (check privileges): ' . $e->getMessage() . "\n");
            exit(24);
        }

    case 'backup-db':
        $mysqldumpExe = $argv[3] ?? '';
        $outFile = $argv[4] ?? '';
        if ($mysqldumpExe === '' || $outFile === '' || !is_file($mysqldumpExe)) {
            fwrite(STDERR, "mysqldump executable or output path invalid.\n");
            exit(30);
        }
        $cfg = getDbConfig($projectDir);
        if ($cfg['database'] === '') {
            fwrite(STDERR, "DB_DATABASE is empty in .env\n");
            exit(20);
        }
        // Verify connection first
        try {
            createPdo($cfg, true);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Cannot connect to target database before backup: ' . $e->getMessage() . "\n");
            exit(31);
        }

        // Write secure temporary defaults-extra-file (never pass password on CLI)
        $tmpCnf = tempnam(sys_get_temp_dir(), 'sq_my_');
        if ($tmpCnf === false) {
            fwrite(STDERR, "Could not create temporary MySQL config file.\n");
            exit(32);
        }
        $cnfContent = "[client]\n"
            . 'host=' . $cfg['host'] . "\n"
            . 'port=' . $cfg['port'] . "\n"
            . 'user=' . $cfg['username'] . "\n"
            . 'password="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $cfg['password']) . "\"\n";
        file_put_contents($tmpCnf, $cnfContent);

        // Restrict permissions on Windows if icacls is available
        if (DIRECTORY_SEPARATOR === '\\') {
            $user = getenv('USERNAME') ?: '';
            if ($user !== '') {
                @exec('icacls ' . escapeshellarg($tmpCnf) . ' /inheritance:r /grant:r ' . escapeshellarg($user . ':F') . ' >NUL 2>&1');
            }
        } else {
            @chmod($tmpCnf, 0600);
        }

        $cmdLine = escapeshellarg($mysqldumpExe)
            . ' --defaults-extra-file=' . escapeshellarg($tmpCnf)
            . ' --single-transaction --routines --triggers --quick --hex-blob '
            . escapeshellarg($cfg['database']);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $outFile, 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmdLine, $descriptors, $pipes);
        $exitCode = 1;
        $errOut = '';
        if (is_resource($proc)) {
            fclose($pipes[0]);
            $errOut = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);
        }
        @unlink($tmpCnf);

        if ($exitCode !== 0 || !is_file($outFile) || filesize($outFile) < 64) {
            @unlink($outFile);
            fwrite(STDERR, "mysqldump failed (code $exitCode): " . trim($errOut) . "\n");
            exit(33);
        }
        echo 'BACKUP_SIZE=' . filesize($outFile) . "\n";
        exit(0);

    case 'db-info':
        $cfg = getDbConfig($projectDir);
        try {
            $pdo = createPdo($cfg, true);
            $serverVersion = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
            $stmtTables = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
            $stmtTables->execute([$cfg['database']]);
            $tableCount = (int)$stmtTables->fetchColumn();
            $migrationCount = 0;
            $stmtMig = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'migrations'");
            $stmtMig->execute([$cfg['database']]);
            if ((int)$stmtMig->fetchColumn() > 0) {
                $migrationCount = (int)$pdo->query('SELECT COUNT(*) FROM `migrations`')->fetchColumn();
            }
            echo 'DB_CONNECTED=1' . "\n";
            echo 'DB_SERVER_VERSION=' . $serverVersion . "\n";
            echo 'DB_NAME=' . $cfg['database'] . "\n";
            echo 'TABLE_COUNT=' . $tableCount . "\n";
            echo 'MIGRATION_COUNT=' . $migrationCount . "\n";
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Database info failed: ' . $e->getMessage() . "\n");
            exit(25);
        }

    case 'create-db-named':
        $name = $argv[3] ?? '';
        if ($name === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            fwrite(STDERR, "Invalid database name.\n");
            exit(23);
        }
        $cfg = getDbConfig($projectDir);
        try {
            $pdo = createPdo($cfg, false);
            $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            echo "DB_CREATED=$name\n";
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Failed to create test database: ' . $e->getMessage() . "\n");
            exit(24);
        }

    case 'drop-db-confirm':
        $confirm = $argv[3] ?? '';
        if ($confirm !== 'CONFIRM_DROP') {
            fwrite(STDERR, "Refusing to drop database without CONFIRM_DROP argument.\n");
            exit(26);
        }
        $cfg = getDbConfig($projectDir);
        if ($cfg['database'] === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $cfg['database'])) {
            fwrite(STDERR, "Invalid or empty DB_DATABASE in .env.\n");
            exit(23);
        }
        try {
            $pdo = createPdo($cfg, false);
            $pdo->exec('DROP DATABASE IF EXISTS `' . $cfg['database'] . '`');
            echo 'DB_DROPPED=' . $cfg['database'] . "\n";
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Failed to drop database: ' . $e->getMessage() . "\n");
            exit(27);
        }

    case 'drop-db-named':
        $name = $argv[3] ?? '';
        if ($name === '' || !preg_match('/^sq_restore_test_[a-zA-Z0-9_]+$/', $name)) {
            fwrite(STDERR, "Refusing to drop database: only sq_restore_test_* names are allowed.\n");
            exit(26);
        }
        $cfg = getDbConfig($projectDir);
        try {
            $pdo = createPdo($cfg, false);
            $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`');
            echo "DB_DROPPED=$name\n";
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Failed to drop test database: ' . $e->getMessage() . "\n");
            exit(27);
        }

    case 'table-count-named':
        $name = $argv[3] ?? '';
        if ($name === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            fwrite(STDERR, "Invalid database name.\n");
            exit(23);
        }
        $cfg = getDbConfig($projectDir);
        try {
            $pdo = createPdo($cfg, false);
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
            $stmt->execute([$name]);
            echo 'TABLE_COUNT=' . (int)$stmt->fetchColumn() . "\n";
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Table count failed: ' . $e->getMessage() . "\n");
            exit(28);
        }

    case 'restore-db':
        $mysqlExe = $argv[3] ?? '';
        $sqlFile = $argv[4] ?? '';
        $targetDb = $argv[5] ?? '';
        if ($mysqlExe === '' || !is_file($mysqlExe)) {
            fwrite(STDERR, "mysql.exe path invalid.\n");
            exit(30);
        }
        if ($sqlFile === '' || !is_file($sqlFile)) {
            fwrite(STDERR, "SQL backup file not found.\n");
            exit(30);
        }
        $cfg = getDbConfig($projectDir);
        if ($targetDb !== '') {
            if (!preg_match('/^sq_restore_test_[a-zA-Z0-9_]+$/', $targetDb)) {
                fwrite(STDERR, "Target database must start with sq_restore_test_ for restore tests.\n");
                exit(26);
            }
            $cfg['database'] = $targetDb;
        }
        if ($cfg['database'] === '') {
            fwrite(STDERR, "DB_DATABASE is empty in .env\n");
            exit(20);
        }
        $tmpCnf = tempnam(sys_get_temp_dir(), 'sq_my_');
        if ($tmpCnf === false) {
            fwrite(STDERR, "Could not create temporary MySQL config file.\n");
            exit(32);
        }
        $cnfContent = "[client]\n"
            . 'host=' . $cfg['host'] . "\n"
            . 'port=' . $cfg['port'] . "\n"
            . 'user=' . $cfg['username'] . "\n"
            . 'password="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $cfg['password']) . "\"\n";
        file_put_contents($tmpCnf, $cnfContent);
        if (DIRECTORY_SEPARATOR === '\\') {
            $user = getenv('USERNAME') ?: '';
            if ($user !== '') {
                @exec('icacls ' . escapeshellarg($tmpCnf) . ' /inheritance:r /grant:r ' . escapeshellarg($user . ':F') . ' >NUL 2>&1');
            }
        } else {
            @chmod($tmpCnf, 0600);
        }
        $cmdLine = escapeshellarg($mysqlExe)
            . ' --defaults-extra-file=' . escapeshellarg($tmpCnf)
            . ' --default-character-set=utf8mb4 '
            . escapeshellarg($cfg['database']);
        $descriptors = [
            0 => ['file', $sqlFile, 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmdLine, $descriptors, $pipes);
        $exitCode = 1;
        $outText = '';
        $errText = '';
        if (is_resource($proc)) {
            $outText = stream_get_contents($pipes[1]);
            $errText = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);
        }
        @unlink($tmpCnf);
        if ($exitCode !== 0) {
            fwrite(STDERR, "mysql import failed (code $exitCode): " . trim($errText . ' ' . $outText) . "\n");
            exit(34);
        }
        try {
            $pdo = createPdo($cfg, true);
            $pdo->query('SELECT 1');
        } catch (Throwable $e) {
            fwrite(STDERR, 'Restore verification failed: ' . $e->getMessage() . "\n");
            exit(35);
        }
        echo "RESTORE_OK\n";
        if (trim($errText) !== '') {
            echo 'RESTORE_NOTES=' . trim($errText) . "\n";
        }
        exit(0);

    case 'health-check':
        // Verify Laravel DB connection + Vite manifest
        $manifest = $projectDir . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'manifest.json';
        if (!is_file($manifest)) {
            fwrite(STDERR, "Missing public/build/manifest.json (Vite assets).\n");
            exit(40);
        }
        $cfg = getDbConfig($projectDir);
        try {
            $pdo = createPdo($cfg, true);
            $pdo->query('SELECT 1');
        } catch (Throwable $e) {
            fwrite(STDERR, 'Post-update DB health check failed: ' . $e->getMessage() . "\n");
            exit(41);
        }
        echo "HEALTH_CHECK_OK\n";
        exit(0);

    default:
        fwrite(STDERR, "Unknown command: $cmd\n");
        exit(3);
}
