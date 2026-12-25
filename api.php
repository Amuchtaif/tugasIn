<?php
/**
 * TugasIn - MySQL Backend REST API (PHP PDO)
 * Provides real-time persistence, relational integrity, and Telegram proxy
 */

// Matikan display_errors HTML agar respon API selalu berupa JSON murni tanpa tercampur pesan error/warning PHP
@ini_set('display_errors', '0');
error_reporting(0);
$action = $_GET['action'] ?? '';
$isBinaryAction = in_array($action, ['view_attachment', 'backup_sql'], true);

if (!$isBinaryAction && !ob_get_level()) {
    if (extension_loaded('zlib') && !ini_get('zlib.output_compression') && strpos($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') !== false) {
        @ob_start('ob_gzhandler');
    } else {
        @ob_start();
    }
} elseif (!ob_get_level()) {
    @ob_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/config.php';

// Helper to read incoming JSON
function getJsonInput() {
    $raw = file_get_contents('php://input');
    if (empty($raw)) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

// Helper to communicate with Telegram Bot API
function callTelegramApi($token, $method, $params = []) {
    $url = "https://api.telegram.org/bot{$token}/{$method}";
    $response = false;
    $err = '';

    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        if (defined('CURL_IPRESOLVE_V4')) {
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        }
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 6);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (compatible; TugasInBot/2.2)');

        if (!empty($params)) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($params));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        $response = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
    }

    // Fallback using stream context if cURL returned false or timed out
    if ($response === false) {
        $options = [
            'http' => [
                'method' => !empty($params) ? 'POST' : 'GET',
                'header' => "Content-Type: application/json\r\nUser-Agent: Mozilla/5.0 (compatible; TugasInBot/2.2)\r\n",
                'content' => !empty($params) ? json_encode($params) : '',
                'timeout' => 8,
                'ignore_errors' => true
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false
            ]
        ];
        $context = stream_context_create($options);
        $response = @file_get_contents($url, false, $context);
    }

    if ($response === false) {
        return [
            'ok' => false,
            'error' => $err ?: 'Server hosting gagal terhubung ke api.telegram.org (Koneksi keluar mungkin diblokir oleh firewall hosting Anda).'
        ];
    }

    $data = json_decode($response, true);
    return $data ?: ['ok' => false, 'error' => 'Respon Telegram tidak dapat dibaca.', 'raw' => $response];
}

// Helper to detect current public base URL when accessed via HTTP
function detectCurrentAppUrl() {
    if (empty($_SERVER['HTTP_HOST'])) {
        return '';
    }
    $host = $_SERVER['HTTP_HOST'];
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) ||
        (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0])) === 'https')
    );
    $scheme = $isHttps ? 'https' : 'http';
    $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    return "{$scheme}://{$host}{$scriptDir}/";
}

function isLocalUrl($url) {
    if (empty($url)) return true;
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host) return true;
    $hostLower = strtolower($host);
    return ($hostLower === 'localhost' || $hostLower === '127.0.0.1' || $hostLower === '::1');
}

function resolveAppUrl($settingsRaw = []) {
    $configured = trim((string)($settingsRaw['app_url'] ?? ''));
    if ($configured !== '' && preg_match('#^https?://#i', $configured)) {
        return rtrim($configured, '/') . '/';
    }
    $detected = detectCurrentAppUrl();
    if ($detected !== '') {
        return $detected;
    }
    return 'http://localhost/tugasIn/';
}

// Helper to remove physical attachment and thumbnail files from disk
function deletePhysicalAttachmentFiles($storagePath, $id) {
    $baseUploadDir = __DIR__ . '/uploads/attachments/';
    if (!empty($storagePath) && file_exists($baseUploadDir . $storagePath)) {
        @unlink($baseUploadDir . $storagePath);
    }
    $thumbPath = $baseUploadDir . 'thumbnails/' . $id . '_thumb.webp';
    if (file_exists($thumbPath)) {
        @unlink($thumbPath);
    }
}

function ensureScheduleTablesExist($db) {
    static $ensured = false;
    if ($ensured) return;
    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS `schedules` (
              `id` VARCHAR(64) NOT NULL,
              `course_id` VARCHAR(64) NOT NULL,
              `hari` VARCHAR(20) NOT NULL,
              `jam_mulai` TIME NOT NULL,
              `jam_selesai` TIME NOT NULL,
              `ruangan` VARCHAR(100) DEFAULT '',
              `dosen` VARCHAR(255) DEFAULT '',
              `jenis` VARCHAR(64) DEFAULT 'Kuliah',
              `warna` VARCHAR(32) DEFAULT NULL,
              `keterangan` TEXT NULL,
              `pengingat_aktif` TINYINT(1) NOT NULL DEFAULT 1,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_schedules_course` (`course_id`),
              KEY `idx_schedules_hari` (`hari`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS `schedule_reminder_logs` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `schedule_id` VARCHAR(64) NOT NULL,
              `reminder_type` VARCHAR(20) NOT NULL,
              `tanggal` DATE NOT NULL,
              `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY `idx_sched_rem_unique` (`schedule_id`, `reminder_type`, `tanggal`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // Seed initial schedules if empty
        $count = $db->query("SELECT count(*) FROM `schedules`")->fetchColumn();
        if ((int)$count === 0) {
            $db->exec("
                INSERT IGNORE INTO `schedules` (`id`, `course_id`, `hari`, `jam_mulai`, `jam_selesai`, `ruangan`, `dosen`, `jenis`, `warna`, `keterangan`, `pengingat_aktif`) VALUES
                ('sch_1', 'crs_web', 'Senin', '08:00:00', '10:30:00', 'Lab Komputer 3', 'Dr. Ir. Budi Santoso', 'Praktikum', '#0284C7', 'Modul 5: REST API & Autentikasi', 1),
                ('sch_2', 'crs_db', 'Selasa', '10:00:00', '12:30:00', 'Gedung D Ruang 301', 'Siti Rahma, M.Kom', 'Kuliah', '#D97706', 'Materi Normalisasi BCNF & Indeks', 1),
                ('sch_3', 'crs_ai', 'Rabu', '13:00:00', '15:30:00', 'Lab AI & Robotika', 'Hendra Wijaya, Ph.D', 'Praktikum', '#2563EB', 'Hands-on PyTorch CNN', 1),
                ('sch_4', 'crs_uiux', 'Kamis', '08:00:00', '10:00:00', 'Studio Desain 2', 'Diana Lestari, M.Ds', 'Kuliah', '#DB2777', 'Presentasi Prototype Figma', 1),
                ('sch_5', 'crs_dist', 'Jumat', '09:00:00', '11:30:00', 'Gedung E Ruang 204', 'Agus Pratama, M.T', 'Kuliah', '#7C3AED', 'Diskusi Konsensus Raft', 1);
            ");
        }

        $ensured = true;
    } catch (Exception $e) {
        // Proceed silently
    }
}

// ---------------------------------------------------------
// AUTHENTICATION & ACCESS VERIFICATION HELPERS (PIN / Password)
// ---------------------------------------------------------
function isHttpsRequest() {
    if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') return true;
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') return true;
    if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) return true;
    return false;
}

function startAuthSession() {
    if (session_status() === PHP_SESSION_NONE) {
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @session_name('tugasin_sess');
        $secure = isHttpsRequest();
        @session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        @session_start();
    }
}

function getClientIpKey() {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return substr(hash('sha256', 'tugasin_ip:' . $ip), 0, 16);
}

function isProtectedSettingKey($key) {
    return strpos((string)$key, 'app_auth_') === 0;
}

function saveAuthSetting($db, $key, $value) {
    $stmt = $db->prepare("
        INSERT INTO settings (kunci, nilai)
        VALUES (:kunci, :nilai)
        ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)
    ");
    $stmt->execute([':kunci' => $key, ':nilai' => (string)$value]);
}

function setRememberCookieRaw($token, $expiresAt) {
    $secure = isHttpsRequest();
    @setcookie('tugasin_remember', $token, [
        'expires' => $expiresAt,
        'path' => '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

function getEnvAuthFallback() {
    if (defined('APP_ACCESS_PIN') && APP_ACCESS_PIN !== '') {
        $val = (string)APP_ACCESS_PIN;
        return ['mode' => 'pin', 'secret' => $val, 'pin_length' => in_array(strlen($val), [4, 6, 8], true) ? strlen($val) : 6];
    }
    $envPin = getenv('TUGASIN_ACCESS_PIN');
    if ($envPin !== false && $envPin !== '') {
        $val = (string)$envPin;
        return ['mode' => 'pin', 'secret' => $val, 'pin_length' => in_array(strlen($val), [4, 6, 8], true) ? strlen($val) : 6];
    }
    if (defined('APP_ACCESS_PASSWORD') && APP_ACCESS_PASSWORD !== '') {
        return ['mode' => 'password', 'secret' => (string)APP_ACCESS_PASSWORD, 'pin_length' => 6];
    }
    $envPass = getenv('TUGASIN_ACCESS_PASSWORD');
    if ($envPass !== false && $envPass !== '') {
        return ['mode' => 'password', 'secret' => (string)$envPass, 'pin_length' => 6];
    }
    return null;
}

function loadAuthConfig($db) {
    $keys = ['app_auth_hash', 'app_auth_mode', 'app_auth_enabled', 'app_auth_pin_length', 'app_auth_tokens', 'app_auth_rate'];
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $raw = [];
    try {
        $stmt = $db->prepare("SELECT kunci, nilai FROM settings WHERE kunci IN ($placeholders)");
        $stmt->execute($keys);
        $raw = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    } catch (Exception $e) {
        $raw = [];
    }

    $hash = (string)($raw['app_auth_hash'] ?? '');
    $envFallback = ($hash === '') ? getEnvAuthFallback() : null;
    $configured = ($hash !== '') || ($envFallback !== null);

    if ($hash !== '') {
        $enabled = isset($raw['app_auth_enabled']) ? ($raw['app_auth_enabled'] === '1' || $raw['app_auth_enabled'] === 'true') : true;
        $mode = (($raw['app_auth_mode'] ?? 'pin') === 'password') ? 'password' : 'pin';
        $pinLen = (int)($raw['app_auth_pin_length'] ?? 6);
        if (!in_array($pinLen, [4, 6, 8], true)) $pinLen = 6;
    } elseif ($envFallback !== null) {
        $enabled = true;
        $mode = $envFallback['mode'];
        $pinLen = $envFallback['pin_length'];
    } else {
        // Belum dikonfigurasi: paksa halaman setup PIN/Password pertama kali
        $enabled = true;
        $mode = 'pin';
        $pinLen = 6;
    }

    $now = time();
    $tokens = [];
    if (!empty($raw['app_auth_tokens'])) {
        $decoded = json_decode($raw['app_auth_tokens'], true);
        if (is_array($decoded)) {
            foreach ($decoded as $t) {
                if (is_array($t) && !empty($t['hash']) && isset($t['exp']) && (int)$t['exp'] > $now) {
                    $tokens[] = ['hash' => (string)$t['hash'], 'exp' => (int)$t['exp'], 'created' => (int)($t['created'] ?? $now)];
                }
            }
        }
    }

    $rate = [];
    if (!empty($raw['app_auth_rate'])) {
        $decoded = json_decode($raw['app_auth_rate'], true);
        if (is_array($decoded)) {
            foreach ($decoded as $ipKey => $entry) {
                if (!is_array($entry)) continue;
                $last = (int)($entry['last'] ?? 0);
                $lockUntil = (int)($entry['lock_until'] ?? 0);
                if ($lockUntil > $now || ($now - $last) < 86400) {
                    $rate[$ipKey] = [
                        'attempts' => (int)($entry['attempts'] ?? 0),
                        'lock_until' => $lockUntil,
                        'lock_level' => (int)($entry['lock_level'] ?? 0),
                        'last' => $last
                    ];
                }
            }
        }
    }

    return [
        'configured' => $configured,
        'enabled' => $enabled,
        'mode' => $mode,
        'pin_length' => $pinLen,
        'hash' => $hash,
        'env_secret' => $envFallback ? $envFallback['secret'] : null,
        'from_env' => ($envFallback !== null),
        'tokens' => $tokens,
        'rate' => $rate
    ];
}

function isAuthSessionValid($db, &$cfg) {
    if (!$cfg['configured']) return false;
    if (!empty($_SESSION['tugasin_auth']) && $_SESSION['tugasin_auth'] === true) {
        return true;
    }

    $rawToken = $_COOKIE['tugasin_remember'] ?? '';
    if ($rawToken !== '' && is_string($rawToken) && strlen($rawToken) >= 32 && !empty($cfg['tokens'])) {
        $tokenHash = hash('sha256', $rawToken);
        $now = time();
        foreach ($cfg['tokens'] as $t) {
            if ((int)$t['exp'] > $now && hash_equals($t['hash'], $tokenHash)) {
                @session_regenerate_id(true);
                $_SESSION['tugasin_auth'] = true;
                $_SESSION['tugasin_auth_at'] = $now;
                return true;
            }
        }
        // Token tidak valid atau kadaluarsa -> hapus cookie browser
        setRememberCookieRaw('', time() - 3600);
    }

    return false;
}

function verifySecretAgainstConfig($secret, $cfg) {
    if (!is_string($secret) || $secret === '') return false;
    if ($cfg['hash'] !== '') {
        return password_verify($secret, $cfg['hash']);
    }
    if ($cfg['env_secret'] !== null && $cfg['env_secret'] !== '') {
        return hash_equals($cfg['env_secret'], $secret);
    }
    return false;
}

function validateNewSecretInput($mode, $secret, $pinLength = 6) {
    $secret = is_string($secret) ? $secret : '';
    if ($mode === 'pin') {
        $len = strlen($secret);
        if (!preg_match('/^\d+$/', $secret)) {
            return ['ok' => false, 'error' => 'PIN hanya boleh berisi angka (0–9).'];
        }
        if (!in_array($len, [4, 6, 8], true)) {
            return ['ok' => false, 'error' => 'Panjang PIN harus 4, 6, atau 8 digit angka.'];
        }
        if ($pinLength && in_array((int)$pinLength, [4, 6, 8], true) && $len !== (int)$pinLength) {
            return ['ok' => false, 'error' => "PIN harus terdiri dari {$pinLength} digit angka."];
        }
        return ['ok' => true, 'mode' => 'pin', 'pin_length' => $len, 'secret' => $secret];
    }

    $len = function_exists('mb_strlen') ? mb_strlen($secret, 'UTF-8') : strlen($secret);
    if ($len < 4) {
        return ['ok' => false, 'error' => 'Password minimal 4 karakter.'];
    }
    if (strlen($secret) > 128) {
        return ['ok' => false, 'error' => 'Password terlalu panjang (maksimal 128 karakter).'];
    }
    return ['ok' => true, 'mode' => 'password', 'pin_length' => 6, 'secret' => $secret];
}

function issueRememberToken($db, &$cfg) {
    $rawToken = bin2hex(random_bytes(32));
    $exp = time() + (7 * 86400); // 7 hari
    $now = time();
    $cfg['tokens'][] = [
        'hash' => hash('sha256', $rawToken),
        'exp' => $exp,
        'created' => $now
    ];
    // Batasi maksimal 10 perangkat aktif
    if (count($cfg['tokens']) > 10) {
        $cfg['tokens'] = array_slice($cfg['tokens'], -10);
    }
    saveAuthSetting($db, 'app_auth_tokens', json_encode(array_values($cfg['tokens'])));
    setRememberCookieRaw($rawToken, $exp);
}

function revokeRememberToken($db, &$cfg, $revokeAll = false) {
    if ($revokeAll) {
        $cfg['tokens'] = [];
    } else {
        $rawToken = $_COOKIE['tugasin_remember'] ?? '';
        if ($rawToken !== '' && is_string($rawToken)) {
            $targetHash = hash('sha256', $rawToken);
            $cfg['tokens'] = array_values(array_filter($cfg['tokens'], function($t) use ($targetHash) {
                return !hash_equals($t['hash'], $targetHash);
            }));
        }
    }
    saveAuthSetting($db, 'app_auth_tokens', json_encode(array_values($cfg['tokens'])));
    setRememberCookieRaw('', time() - 3600);
}

function getRateLimitStatus($cfg, $ipKey) {
    $maxAttempts = 5;
    $now = time();
    $entry = $cfg['rate'][$ipKey] ?? ['attempts' => 0, 'lock_until' => 0, 'lock_level' => 0, 'last' => 0];
    $lockUntil = (int)$entry['lock_until'];
    if ($lockUntil > $now) {
        return [
            'locked' => true,
            'retry_after' => $lockUntil - $now,
            'remaining_attempts' => 0
        ];
    }
    return [
        'locked' => false,
        'retry_after' => 0,
        'remaining_attempts' => max(1, $maxAttempts - (int)$entry['attempts'])
    ];
}

function recordFailedAuthAttempt($db, &$cfg, $ipKey) {
    $maxAttempts = 5;
    $cooldowns = [60, 300, 900]; // 1 menit, 5 menit, 15 menit
    $now = time();
    $entry = $cfg['rate'][$ipKey] ?? ['attempts' => 0, 'lock_until' => 0, 'lock_level' => 0, 'last' => 0];
    $entry['attempts'] = (int)$entry['attempts'] + 1;
    $entry['last'] = $now;

    if ($entry['attempts'] >= $maxAttempts) {
        $level = (int)$entry['lock_level'];
        $cooldown = $cooldowns[min($level, count($cooldowns) - 1)];
        $entry['lock_until'] = $now + $cooldown;
        $entry['lock_level'] = $level + 1;
        $entry['attempts'] = 0;
    }

    $cfg['rate'][$ipKey] = $entry;
    saveAuthSetting($db, 'app_auth_rate', json_encode($cfg['rate']));
    return getRateLimitStatus($cfg, $ipKey);
}

function clearFailedAuthAttempts($db, &$cfg, $ipKey) {
    if (isset($cfg['rate'][$ipKey])) {
        unset($cfg['rate'][$ipKey]);
        saveAuthSetting($db, 'app_auth_rate', json_encode($cfg['rate']));
    }
}

try {
    $db = getDbConnection();
    startAuthSession();

    $authCfg = loadAuthConfig($db);
    $isAuthenticated = isAuthSessionValid($db, $authCfg);
    $ipKey = getClientIpKey();

    // ---------------------------------------------------------
    // 0. AUTHENTICATION ENDPOINTS (PUBLIC / CONTROLLED)
    // ---------------------------------------------------------
    if ($action === 'auth_status') {
        $rateStatus = getRateLimitStatus($authCfg, $ipKey);
        echo json_encode([
            'ok' => true,
            'configured' => $authCfg['configured'],
            'enabled' => $authCfg['enabled'],
            'authenticated' => (!$authCfg['enabled'] && $authCfg['configured']) ? true : $isAuthenticated,
            'session_authenticated' => $isAuthenticated,
            'mode' => $authCfg['mode'],
            'pin_length' => $authCfg['pin_length'],
            'from_env' => $authCfg['from_env'],
            'active_devices' => count($authCfg['tokens']),
            'locked' => $rateStatus['locked'],
            'retry_after' => $rateStatus['retry_after'],
            'remaining_attempts' => $rateStatus['remaining_attempts']
        ]);
        exit;
    }

    if ($action === 'auth_setup') {
        if ($authCfg['configured']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'PIN/Password sudah dikonfigurasi. Silakan masuk atau ubah melalui menu Pengaturan.']);
            exit;
        }
        $input = getJsonInput();
        $mode = (($input['mode'] ?? 'pin') === 'password') ? 'password' : 'pin';
        $secret = (string)($input['secret'] ?? '');
        $confirm = (string)($input['confirm'] ?? '');
        $pinLength = (int)($input['pin_length'] ?? 6);
        $remember = !empty($input['remember']);

        if ($secret !== $confirm) {
            echo json_encode(['ok' => false, 'error' => 'Konfirmasi PIN/Password tidak cocok.']);
            exit;
        }

        $validation = validateNewSecretInput($mode, $secret, $pinLength);
        if (!$validation['ok']) {
            echo json_encode(['ok' => false, 'error' => $validation['error']]);
            exit;
        }

        $hash = password_hash($validation['secret'], PASSWORD_BCRYPT);
        saveAuthSetting($db, 'app_auth_hash', $hash);
        saveAuthSetting($db, 'app_auth_mode', $validation['mode']);
        saveAuthSetting($db, 'app_auth_pin_length', (string)$validation['pin_length']);
        saveAuthSetting($db, 'app_auth_enabled', '1');
        saveAuthSetting($db, 'app_auth_updated_at', date('Y-m-d H:i:s'));

        $authCfg = loadAuthConfig($db);
        @session_regenerate_id(true);
        $_SESSION['tugasin_auth'] = true;
        $_SESSION['tugasin_auth_at'] = time();
        if ($remember) {
            issueRememberToken($db, $authCfg);
        }

        echo json_encode([
            'ok' => true,
            'message' => 'Verifikasi akses berhasil dibuat dan diaktifkan.',
            'mode' => $validation['mode'],
            'pin_length' => $validation['pin_length']
        ]);
        exit;
    }

    if ($action === 'auth_verify') {
        if (!$authCfg['configured']) {
            echo json_encode(['ok' => false, 'setup_required' => true, 'error' => 'Belum ada PIN/Password yang diatur. Silakan buat terlebih dahulu.']);
            exit;
        }

        $rateStatus = getRateLimitStatus($authCfg, $ipKey);
        if ($rateStatus['locked']) {
            http_response_code(429);
            echo json_encode([
                'ok' => false,
                'locked' => true,
                'retry_after' => $rateStatus['retry_after'],
                'remaining_attempts' => 0,
                'error' => "Terlalu banyak percobaan gagal. Silakan coba lagi dalam {$rateStatus['retry_after']} detik."
            ]);
            exit;
        }

        $input = getJsonInput();
        $secret = (string)($input['secret'] ?? '');
        $remember = !empty($input['remember']);

        if (verifySecretAgainstConfig($secret, $authCfg)) {
            clearFailedAuthAttempts($db, $authCfg, $ipKey);
            @session_regenerate_id(true);
            $_SESSION['tugasin_auth'] = true;
            $_SESSION['tugasin_auth_at'] = time();
            if ($remember) {
                issueRememberToken($db, $authCfg);
            }
            echo json_encode([
                'ok' => true,
                'authenticated' => true,
                'message' => 'Verifikasi berhasil. Membuka TugasIn...'
            ]);
            exit;
        }

        $newRate = recordFailedAuthAttempt($db, $authCfg, $ipKey);
        $label = ($authCfg['mode'] === 'pin') ? 'PIN' : 'Password';
        if ($newRate['locked']) {
            http_response_code(429);
            echo json_encode([
                'ok' => false,
                'locked' => true,
                'retry_after' => $newRate['retry_after'],
                'remaining_attempts' => 0,
                'error' => "{$label} salah terlalu sering. Akses dikunci sementara selama {$newRate['retry_after']} detik."
            ]);
        } else {
            http_response_code(401);
            echo json_encode([
                'ok' => false,
                'locked' => false,
                'retry_after' => 0,
                'remaining_attempts' => $newRate['remaining_attempts'],
                'error' => "{$label} salah. Sisa percobaan: {$newRate['remaining_attempts']} kali."
            ]);
        }
        exit;
    }

    if ($action === 'auth_logout') {
        $input = getJsonInput();
        $revokeAll = !empty($input['revoke_all']);
        if ($revokeAll && !$isAuthenticated && $authCfg['enabled']) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'auth_required' => true, 'error' => 'Akses ditolak.']);
            exit;
        }
        revokeRememberToken($db, $authCfg, $revokeAll);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            @setcookie(session_name(), '', [
                'expires' => time() - 3600,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'] ?: '',
                'secure' => (bool)$params['secure'],
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
        }
        @session_destroy();
        echo json_encode(['ok' => true, 'message' => $revokeAll ? 'Semua perangkat telah diputuskan.' : 'TugasIn berhasil dikunci.']);
        exit;
    }

    if ($action === 'auth_update') {
        if ($authCfg['enabled'] && !$isAuthenticated) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'auth_required' => true, 'error' => 'Silakan verifikasi PIN/Password terlebih dahulu.']);
            exit;
        }
        $input = getJsonInput();
        $subAction = $input['sub_action'] ?? 'change_secret';
        $currentSecret = (string)($input['current_secret'] ?? '');

        if ($authCfg['configured'] && !verifySecretAgainstConfig($currentSecret, $authCfg)) {
            $label = ($authCfg['mode'] === 'pin') ? 'PIN' : 'Password';
            echo json_encode(['ok' => false, 'error' => "{$label} saat ini tidak sesuai."]);
            exit;
        }

        if ($subAction === 'revoke_devices') {
            revokeRememberToken($db, $authCfg, true);
            echo json_encode(['ok' => true, 'active_devices' => 0, 'message' => 'Semua perangkat yang diingat telah diputuskan.']);
            exit;
        }

        if ($subAction === 'toggle_enabled') {
            if ($authCfg['from_env']) {
                echo json_encode(['ok' => false, 'error' => 'PIN/Password dikelola melalui konfigurasi server (env/config.php).']);
                exit;
            }
            $newEnabled = !empty($input['enabled']);
            saveAuthSetting($db, 'app_auth_enabled', $newEnabled ? '1' : '0');
            if (!$newEnabled) {
                revokeRememberToken($db, $authCfg, true);
            }
            echo json_encode([
                'ok' => true,
                'enabled' => $newEnabled,
                'message' => $newEnabled ? 'Verifikasi akses diaktifkan.' : 'Verifikasi akses dinonaktifkan.'
            ]);
            exit;
        }

        // Default: change_secret
        $newMode = (($input['mode'] ?? 'pin') === 'password') ? 'password' : 'pin';
        $newSecret = (string)($input['new_secret'] ?? '');
        $confirmSecret = (string)($input['confirm_secret'] ?? '');
        $newPinLength = (int)($input['pin_length'] ?? 6);
        $enableAfter = array_key_exists('enabled', $input) ? !empty($input['enabled']) : true;

        if ($newSecret !== $confirmSecret) {
            echo json_encode(['ok' => false, 'error' => 'Konfirmasi PIN/Password baru tidak cocok.']);
            exit;
        }

        $validation = validateNewSecretInput($newMode, $newSecret, $newPinLength);
        if (!$validation['ok']) {
            echo json_encode(['ok' => false, 'error' => $validation['error']]);
            exit;
        }

        $hash = password_hash($validation['secret'], PASSWORD_BCRYPT);
        saveAuthSetting($db, 'app_auth_hash', $hash);
        saveAuthSetting($db, 'app_auth_mode', $validation['mode']);
        saveAuthSetting($db, 'app_auth_pin_length', (string)$validation['pin_length']);
        saveAuthSetting($db, 'app_auth_enabled', $enableAfter ? '1' : '0');
        saveAuthSetting($db, 'app_auth_updated_at', date('Y-m-d H:i:s'));

        // Putuskan token remember lama demi keamanan & jaga sesi aktif saat ini
        revokeRememberToken($db, $authCfg, true);
        @session_regenerate_id(true);
        $_SESSION['tugasin_auth'] = true;
        $_SESSION['tugasin_auth_at'] = time();

        echo json_encode([
            'ok' => true,
            'mode' => $validation['mode'],
            'pin_length' => $validation['pin_length'],
            'enabled' => $enableAfter,
            'active_devices' => 0,
            'message' => ($validation['mode'] === 'pin' ? "PIN {$validation['pin_length']} digit" : 'Password') . ' berhasil diperbarui.'
        ]);
        exit;
    }

    // ---------------------------------------------------------
    // 1. PING & HEALTH CHECK
    // ---------------------------------------------------------
    if ($action === 'ping') {
        if ($authCfg['enabled'] && !$isAuthenticated) {
            echo json_encode([
                'ok' => true,
                'database' => 'MySQL (tugasin_db)',
                'connected' => true,
                'auth_required' => true,
                'timestamp' => time()
            ]);
            exit;
        }
        $taskCount = $db->query("SELECT count(*) FROM `tasks` WHERE `dihapus_pada` IS NULL")->fetchColumn();
        echo json_encode([
            'ok' => true,
            'database' => 'MySQL (tugasin_db)',
            'connected' => true,
            'active_tasks' => (int)$taskCount,
            'timestamp' => time()
        ]);
        exit;
    }

    // ---------------------------------------------------------
    // GLOBAL AUTH GUARD FOR ALL DATA & MUTATION ENDPOINTS
    // ---------------------------------------------------------
    if ($authCfg['enabled'] && !$isAuthenticated) {
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'auth_required' => true,
            'configured' => $authCfg['configured'],
            'error' => 'Akses ditolak. Silakan verifikasi PIN/Password terlebih dahulu.'
        ]);
        exit;
    }

    // ---------------------------------------------------------
    // 2. GET ALL DATA (Complete Store Payload)
    // ---------------------------------------------------------
    if ($action === 'get_all') {
        // Semesters
        $semestersStmt = $db->query("SELECT id, nama, tanggal_mulai, tanggal_selesai, warna, ikon, (diarsipkan = 1) AS diarsipkan FROM semesters ORDER BY created_at ASC");
        $semesters = array_map(function($s) {
            $s['diarsipkan'] = (bool)$s['diarsipkan'];
            return $s;
        }, $semestersStmt->fetchAll());

        // Courses
        $coursesStmt = $db->query("SELECT id, semester_id, nama, kode, dosen, sks, warna, ikon, urutan FROM courses ORDER BY urutan ASC, created_at ASC");
        $courses = $coursesStmt->fetchAll();

        // Statuses (Global Statuses)
        $statusesStmt = $db->query("SELECT id, nama, urutan, (apakah_selesai = 1) AS apakah_selesai FROM statuses ORDER BY urutan ASC");
        $statuses = array_map(function($st) {
            $st['apakah_selesai'] = (bool)$st['apakah_selesai'];
            $st['urutan'] = (int)$st['urutan'];
            return $st;
        }, $statusesStmt->fetchAll());

        // Projects
        $projectsStmt = $db->query("SELECT id, user_id, nama, deskripsi, deadline, status FROM projects ORDER BY created_at ASC");
        $projects = $projectsStmt->fetchAll();

        // Subtasks indexed by task_id
        $subtasksStmt = $db->query("SELECT id, task_id, judul, (selesai = 1) AS selesai, urutan FROM subtasks ORDER BY urutan ASC, created_at ASC");
        $allSubtasks = $subtasksStmt->fetchAll();
        $subtasksByTask = [];
        foreach ($allSubtasks as $sub) {
            $tId = $sub['task_id'];
            if (!isset($subtasksByTask[$tId])) {
                $subtasksByTask[$tId] = [];
            }
            $subtasksByTask[$tId][] = [
                'id' => $sub['id'],
                'judul' => $sub['judul'],
                'selesai' => (bool)$sub['selesai'],
                'urutan' => (int)$sub['urutan']
            ];
        }

        // Attachments indexed by task_id
        $attachmentsStmt = $db->query("SELECT id, task_id, storage_path, file_name, mime_type, size_bytes, width, height, caption, urutan, created_at FROM task_attachments ORDER BY urutan ASC, created_at ASC");
        $allAttachments = $attachmentsStmt->fetchAll();
        $attachmentsByTask = [];
        foreach ($allAttachments as $att) {
            $tId = $att['task_id'];
            if (!isset($attachmentsByTask[$tId])) {
                $attachmentsByTask[$tId] = [];
            }
            $attachmentsByTask[$tId][] = [
                'id' => $att['id'],
                'task_id' => $att['task_id'],
                'file_name' => $att['file_name'],
                'storage_path' => $att['storage_path'],
                'url' => 'api.php?action=view_attachment&id=' . urlencode($att['id']),
                'thumb_url' => 'api.php?action=view_attachment&id=' . urlencode($att['id']) . '&thumb=1',
                'mime_type' => $att['mime_type'],
                'size_bytes' => (int)$att['size_bytes'],
                'width' => $att['width'] ? (int)$att['width'] : null,
                'height' => $att['height'] ? (int)$att['height'] : null,
                'caption' => $att['caption'] ?: '',
                'urutan' => (int)$att['urutan'],
                'created_at' => $att['created_at']
            ];
        }

        // Tasks
        $tasksStmt = $db->query("SELECT id, course_id, project_id, status_id, judul, deskripsi, prioritas, deadline, urutan, tags, custom_url, dihapus_pada FROM tasks ORDER BY urutan ASC, created_at DESC");
        $rawTasks = $tasksStmt->fetchAll();
        $tasks = [];
        foreach ($rawTasks as $t) {
            $tagsArr = [];
            if (!empty($t['tags'])) {
                $decoded = json_decode($t['tags'], true);
                $tagsArr = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $t['tags'])));
            }

            // format deadline to ISO string if exists
            $deadline = null;
            if (!empty($t['deadline'])) {
                $deadline = date('c', strtotime($t['deadline']));
            }

            $dihapusPada = null;
            if (!empty($t['dihapus_pada'])) {
                $dihapusPada = date('c', strtotime($t['dihapus_pada']));
            }

            $tasks[] = [
                'id' => $t['id'],
                'course_id' => $t['course_id'] ?: '',
                'project_id' => $t['project_id'] ?: null,
                'status_id' => $t['status_id'],
                'judul' => $t['judul'],
                'deskripsi' => $t['deskripsi'] ?: '',
                'prioritas' => $t['prioritas'] ?: 'Sedang',
                'deadline' => $deadline,
                'urutan' => (int)$t['urutan'],
                'tags' => $tagsArr,
                'custom_values' => $t['custom_url'] ? ['url' => $t['custom_url']] : new stdClass(),
                'subtasks' => $subtasksByTask[$t['id']] ?? [],
                'attachments' => $attachmentsByTask[$t['id']] ?? [],
                'dihapus_pada' => $dihapusPada
            ];
        }

        // Settings
        $settingsStmt = $db->query("SELECT kunci, nilai FROM settings");
        $rawSettings = $settingsStmt->fetchAll();
        $settings = [
            'theme' => 'light',
            'telegram_bot_token' => '',
            'telegram_chat_id' => '',
            'telegram_enabled' => false,
            'app_url' => '',
            'default_reminder_hours' => [72, 24, 2],
            'snooze_minutes' => 15,
            'timezone' => 'Asia/Jakarta'
        ];
        foreach ($rawSettings as $s) {
            $key = $s['kunci'];
            $val = $s['nilai'];
            if (isProtectedSettingKey($key)) {
                continue;
            }
            if ($key === 'telegram_enabled') {
                $settings[$key] = ($val === '1' || $val === 'true');
            } elseif ($key === 'default_reminder_hours') {
                $decoded = json_decode($val, true);
                if (is_array($decoded)) $settings[$key] = $decoded;
            } elseif ($key === 'snooze_minutes') {
                $settings[$key] = (int)$val;
            } else {
                $settings[$key] = $val;
            }
        }
        $detectedAppUrl = detectCurrentAppUrl();
        if (!empty($detectedAppUrl) && !isLocalUrl($detectedAppUrl) && isLocalUrl($settings['app_url'])) {
            $settings['app_url'] = $detectedAppUrl;
            try {
                $saveUrlStmt = $db->prepare("INSERT INTO settings (kunci, nilai) VALUES ('app_url', :nilai) ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)");
                $saveUrlStmt->execute([':nilai' => $detectedAppUrl]);
            } catch (Exception $e) {}
        } elseif (empty($settings['app_url']) && !empty($detectedAppUrl)) {
            $settings['app_url'] = $detectedAppUrl;
        }
        $settings['app_auth_configured'] = $authCfg['configured'];
        $settings['app_auth_enabled'] = $authCfg['enabled'];
        $settings['app_auth_mode'] = $authCfg['mode'];
        $settings['app_auth_pin_length'] = $authCfg['pin_length'];
        $settings['app_auth_active_devices'] = count($authCfg['tokens']);
        $settings['app_auth_from_env'] = $authCfg['from_env'];

        // Schedules (Jadwal Kuliah Mingguan) — skip DDL on hot path; create only if table is missing
        $schedules = [];
        $loadSchedulesSql = "
            SELECT s.id, s.course_id, s.hari, s.jam_mulai, s.jam_selesai, s.ruangan, s.dosen, s.jenis, s.warna, s.keterangan,
                   (s.pengingat_aktif = 1) AS pengingat_aktif,
                   c.nama AS course_nama, c.kode AS course_kode, c.dosen AS course_dosen, c.ikon AS course_ikon, c.warna AS course_warna, c.sks, c.semester_id
            FROM schedules s
            LEFT JOIN courses c ON s.course_id = c.id
            ORDER BY FIELD(s.hari, 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'), s.jam_mulai ASC
        ";
        try {
            $schedulesStmt = $db->query($loadSchedulesSql);
        } catch (Exception $e) {
            ensureScheduleTablesExist($db);
            try {
                $schedulesStmt = $db->query($loadSchedulesSql);
            } catch (Exception $inner) {
                $schedulesStmt = null;
            }
        }
        if ($schedulesStmt) {
            $schedules = array_map(function($sch) {
                $sch['pengingat_aktif'] = (bool)$sch['pengingat_aktif'];
                $sch['jam_mulai_formatted'] = !empty($sch['jam_mulai']) ? substr($sch['jam_mulai'], 0, 5) : '';
                $sch['jam_selesai_formatted'] = !empty($sch['jam_selesai']) ? substr($sch['jam_selesai'], 0, 5) : '';
                return $sch;
            }, $schedulesStmt->fetchAll());
        }

        echo json_encode([
            'ok' => true,
            'source' => 'mysql',
            'data' => [
                'semesters' => $semesters,
                'courses' => $courses,
                'schedules' => $schedules,
                'statuses' => $statuses,
                'projects' => $projects,
                'tasks' => $tasks,
                'settings' => $settings
            ]
        ]);
        exit;
    }

    // ---------------------------------------------------------
    // 3. TASK MUTATIONS (Add, Update, Delete, Toggle)
    // ---------------------------------------------------------
    if ($action === 'save_task') {
        $task = getJsonInput();
        if (empty($task['id']) || empty($task['judul'])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Data task tidak lengkap (id & judul wajib).']);
            exit;
        }

        $db->beginTransaction();

        $deadline = !empty($task['deadline']) ? date('Y-m-d H:i:s', strtotime($task['deadline'])) : null;
        $dihapusPada = !empty($task['dihapus_pada']) ? date('Y-m-d H:i:s', strtotime($task['dihapus_pada'])) : null;
        $tags = isset($task['tags']) ? json_encode(array_values($task['tags'])) : '[]';
        $customUrl = isset($task['custom_values']['url']) ? $task['custom_values']['url'] : null;
        $courseId = !empty($task['course_id']) ? $task['course_id'] : null;
        $projectId = !empty($task['project_id']) ? $task['project_id'] : null;

        // TASK 4.1: Tolak jika mengirim course_id DAN project_id bersamaan, atau tidak mengirim keduanya
        if (($courseId !== null && $projectId !== null) || ($courseId === null && $projectId === null)) {
            http_response_code(400);
            echo json_encode([
                'ok' => false,
                'error' => 'Task hanya boleh dimiliki satu mata kuliah atau satu project (tidak boleh keduanya atau kosong).'
            ]);
            exit;
        }

        // Validasi status_id global
        $stCheck = $db->prepare("SELECT id FROM statuses WHERE id = :status_id");
        $stCheck->execute([':status_id' => $task['status_id'] ?? '']);
        $validStatus = $stCheck->fetchColumn();

        if (!$validStatus) {
            $defaultStStmt = $db->query("SELECT id FROM statuses ORDER BY urutan ASC LIMIT 1");
            $fallbackStatus = $defaultStStmt->fetchColumn();
            if ($fallbackStatus) {
                $task['status_id'] = $fallbackStatus;
            } else {
                http_response_code(400);
                echo json_encode([
                    'ok' => false,
                    'error' => 'Status tidak valid.'
                ]);
                exit;
            }
        }

        $stmt = $db->prepare("
            INSERT INTO tasks (id, course_id, project_id, status_id, judul, deskripsi, prioritas, deadline, urutan, tags, custom_url, dihapus_pada)
            VALUES (:id, :course_id, :project_id, :status_id, :judul, :deskripsi, :prioritas, :deadline, :urutan, :tags, :custom_url, :dihapus_pada)
            ON DUPLICATE KEY UPDATE
                course_id = VALUES(course_id),
                project_id = VALUES(project_id),
                status_id = VALUES(status_id),
                judul = VALUES(judul),
                deskripsi = VALUES(deskripsi),
                prioritas = VALUES(prioritas),
                deadline = VALUES(deadline),
                urutan = VALUES(urutan),
                tags = VALUES(tags),
                custom_url = VALUES(custom_url),
                dihapus_pada = VALUES(dihapus_pada)
        ");

        $stmt->execute([
            ':id' => $task['id'],
            ':course_id' => $courseId,
            ':project_id' => $projectId,
            ':status_id' => $task['status_id'],
            ':judul' => $task['judul'],
            ':deskripsi' => $task['deskripsi'] ?? '',
            ':prioritas' => $task['prioritas'] ?? 'Sedang',
            ':deadline' => $deadline,
            ':urutan' => (int)($task['urutan'] ?? 0),
            ':tags' => $tags,
            ':custom_url' => $customUrl,
            ':dihapus_pada' => $dihapusPada
        ]);

        // Replace subtasks
        if (isset($task['subtasks']) && is_array($task['subtasks'])) {
            $delSub = $db->prepare("DELETE FROM subtasks WHERE task_id = :task_id");
            $delSub->execute([':task_id' => $task['id']]);

            $subStmt = $db->prepare("
                INSERT INTO subtasks (id, task_id, judul, selesai, urutan)
                VALUES (:id, :task_id, :judul, :selesai, :urutan)
            ");

            foreach ($task['subtasks'] as $i => $sub) {
                $subId = !empty($sub['id']) ? $sub['id'] : ('sub_' . $task['id'] . '_' . $i);
                $subStmt->execute([
                    ':id' => $subId,
                    ':task_id' => $task['id'],
                    ':judul' => $sub['judul'] ?? '',
                    ':selesai' => !empty($sub['selesai']) ? 1 : 0,
                    ':urutan' => $i
                ]);
            }
        }

        $db->commit();
        echo json_encode(['ok' => true, 'id' => $task['id']]);
        exit;
    }

    if ($action === 'delete_task') {
        $input = getJsonInput();
        $id = $input['id'] ?? ($_GET['id'] ?? '');
        $permanent = !empty($input['permanent']);

        if (empty($id)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'ID task wajib diisi.']);
            exit;
        }

        if ($permanent) {
            // Remove physical attachment and thumbnail files from disk
            $attStmt = $db->prepare("SELECT id, storage_path FROM task_attachments WHERE task_id = :id");
            $attStmt->execute([':id' => $id]);
            $atts = $attStmt->fetchAll();
            foreach ($atts as $a) {
                deletePhysicalAttachmentFiles($a['storage_path'], $a['id']);
            }

            $stmt = $db->prepare("DELETE FROM tasks WHERE id = :id");
            $stmt->execute([':id' => $id]);
        } else {
            $stmt = $db->prepare("UPDATE tasks SET dihapus_pada = NOW() WHERE id = :id");
            $stmt->execute([':id' => $id]);
        }

        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'restore_task') {
        $input = getJsonInput();
        $id = $input['id'] ?? ($_GET['id'] ?? '');
        $stmt = $db->prepare("UPDATE tasks SET dihapus_pada = NULL WHERE id = :id");
        $stmt->execute([':id' => $id]);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'empty_trash') {
        // Remove physical files for all attachments belonging to trashed tasks
        $attStmt = $db->query("
            SELECT ta.id, ta.storage_path 
            FROM task_attachments ta 
            JOIN tasks t ON ta.task_id = t.id 
            WHERE t.dihapus_pada IS NOT NULL
        ");
        $trashedAtts = $attStmt->fetchAll();
        foreach ($trashedAtts as $a) {
            deletePhysicalAttachmentFiles($a['storage_path'], $a['id']);
        }

        $db->exec("DELETE FROM tasks WHERE dihapus_pada IS NOT NULL");
        echo json_encode(['ok' => true]);
        exit;
    }

    // ---------------------------------------------------------
    // 4. SEMESTER MUTATIONS
    // ---------------------------------------------------------
    if ($action === 'save_semester') {
        $sem = getJsonInput();
        if (empty($sem['id']) || empty($sem['nama'])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Data semester tidak lengkap.']);
            exit;
        }

        $stmt = $db->prepare("
            INSERT INTO semesters (id, nama, tanggal_mulai, tanggal_selesai, warna, ikon, diarsipkan)
            VALUES (:id, :nama, :tanggal_mulai, :tanggal_selesai, :warna, :ikon, :diarsipkan)
            ON DUPLICATE KEY UPDATE
                nama = VALUES(nama),
                tanggal_mulai = VALUES(tanggal_mulai),
                tanggal_selesai = VALUES(tanggal_selesai),
                warna = VALUES(warna),
                ikon = VALUES(ikon),
                diarsipkan = VALUES(diarsipkan)
        ");

        $stmt->execute([
            ':id' => $sem['id'],
            ':nama' => $sem['nama'],
            ':tanggal_mulai' => !empty($sem['tanggal_mulai']) ? $sem['tanggal_mulai'] : null,
            ':tanggal_selesai' => !empty($sem['tanggal_selesai']) ? $sem['tanggal_selesai'] : null,
            ':warna' => $sem['warna'] ?? '#2C5EF5',
            ':ikon' => $sem['ikon'] ?? 'book-open',
            ':diarsipkan' => !empty($sem['diarsipkan']) ? 1 : 0
        ]);

        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'delete_semester') {
        $input = getJsonInput();
        $id = $input['id'] ?? ($_GET['id'] ?? '');
        $stmt = $db->prepare("DELETE FROM semesters WHERE id = :id");
        $stmt->execute([':id' => $id]);
        echo json_encode(['ok' => true]);
        exit;
    }

    // ---------------------------------------------------------
    // 5. COURSE MUTATIONS
    // ---------------------------------------------------------
    if ($action === 'save_course') {
        $crs = getJsonInput();
        if (empty($crs['id']) || empty($crs['nama']) || empty($crs['semester_id'])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Data mata kuliah tidak lengkap.']);
            exit;
        }

        $stmt = $db->prepare("
            INSERT INTO courses (id, semester_id, nama, kode, dosen, sks, warna, ikon, urutan)
            VALUES (:id, :semester_id, :nama, :kode, :dosen, :sks, :warna, :ikon, :urutan)
            ON DUPLICATE KEY UPDATE
                semester_id = VALUES(semester_id),
                nama = VALUES(nama),
                kode = VALUES(kode),
                dosen = VALUES(dosen),
                sks = VALUES(sks),
                warna = VALUES(warna),
                ikon = VALUES(ikon),
                urutan = VALUES(urutan)
        ");

        $stmt->execute([
            ':id' => $crs['id'],
            ':semester_id' => $crs['semester_id'],
            ':nama' => $crs['nama'],
            ':kode' => $crs['kode'] ?? '',
            ':dosen' => $crs['dosen'] ?? '',
            ':sks' => (int)($crs['sks'] ?? 3),
            ':warna' => $crs['warna'] ?? '#2C5EF5',
            ':ikon' => $crs['ikon'] ?? 'book',
            ':urutan' => (int)($crs['urutan'] ?? 1)
        ]);

        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'delete_course') {
        $input = getJsonInput();
        $id = $input['id'] ?? ($_GET['id'] ?? '');
        $stmt = $db->prepare("DELETE FROM courses WHERE id = :id");
        $stmt->execute([':id' => $id]);
        // Cascade delete related schedules
        $stmtSch = $db->prepare("DELETE FROM schedules WHERE course_id = :id");
        $stmtSch->execute([':id' => $id]);
        echo json_encode(['ok' => true]);
        exit;
    }

    // ---------------------------------------------------------
    // 6. PROJECT MUTATIONS
    // ---------------------------------------------------------
    if ($action === 'save_project') {
        $prj = getJsonInput();
        if (empty($prj['id']) || empty($prj['nama'])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Data proyek tidak lengkap.']);
            exit;
        }

        $deadline = !empty($prj['deadline']) ? date('Y-m-d H:i:s', strtotime($prj['deadline'])) : null;

        $stmt = $db->prepare("
            INSERT INTO projects (id, user_id, nama, deskripsi, deadline, status)
            VALUES (:id, :user_id, :nama, :deskripsi, :deadline, :status)
            ON DUPLICATE KEY UPDATE
                nama = VALUES(nama),
                deskripsi = VALUES(deskripsi),
                deadline = VALUES(deadline),
                status = VALUES(status)
        ");

        $stmt->execute([
            ':id' => $prj['id'],
            ':user_id' => $prj['user_id'] ?? 'usr_me',
            ':nama' => $prj['nama'],
            ':deskripsi' => $prj['deskripsi'] ?? '',
            ':deadline' => $deadline,
            ':status' => $prj['status'] ?? 'Perencanaan'
        ]);

        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'delete_project') {
        $input = getJsonInput();
        $id = $input['id'] ?? ($_GET['id'] ?? '');
        $stmt = $db->prepare("DELETE FROM projects WHERE id = :id");
        $stmt->execute([':id' => $id]);
        echo json_encode(['ok' => true]);
        exit;
    }

    // ---------------------------------------------------------
    // 7. STATUS MUTATIONS (Global Statuses)
    // ---------------------------------------------------------
    if ($action === 'save_status') {
        $st = getJsonInput();
        if (empty($st['id']) || empty($st['nama'])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Data status tidak lengkap.']);
            exit;
        }

        $stmt = $db->prepare("
            INSERT INTO statuses (id, nama, urutan, apakah_selesai)
            VALUES (:id, :nama, :urutan, :apakah_selesai)
            ON DUPLICATE KEY UPDATE
                nama = VALUES(nama),
                urutan = VALUES(urutan),
                apakah_selesai = VALUES(apakah_selesai)
        ");

        $stmt->execute([
            ':id' => $st['id'],
            ':nama' => $st['nama'],
            ':urutan' => (int)($st['urutan'] ?? 0),
            ':apakah_selesai' => !empty($st['apakah_selesai']) ? 1 : 0
        ]);

        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'delete_status') {
        $input = getJsonInput();
        $id = $input['id'] ?? ($_GET['id'] ?? '');

        // Validasi minimal harus ada 1 status tersisa di sistem global
        $countStmt = $db->query("SELECT COUNT(*) FROM statuses");
        if ((int)$countStmt->fetchColumn() <= 1) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Kolom status minimal harus tersisa satu.']);
            exit;
        }

        $stmt = $db->prepare("DELETE FROM statuses WHERE id = :id");
        $stmt->execute([':id' => $id]);
        echo json_encode(['ok' => true]);
        exit;
    }

    // ---------------------------------------------------------
    // 7.5 SCHEDULE MUTATIONS (Jadwal Kuliah Mingguan)
    // ---------------------------------------------------------
    if ($action === 'save_schedule') {
        ensureScheduleTablesExist($db);
        $sch = getJsonInput();
        if (empty($sch['id']) || empty($sch['course_id']) || empty($sch['hari']) || empty($sch['jam_mulai'])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Data jadwal kuliah tidak lengkap.']);
            exit;
        }

        $stmt = $db->prepare("
            INSERT INTO schedules (id, course_id, hari, jam_mulai, jam_selesai, ruangan, dosen, jenis, warna, keterangan, pengingat_aktif)
            VALUES (:id, :course_id, :hari, :jam_mulai, :jam_selesai, :ruangan, :dosen, :jenis, :warna, :keterangan, :pengingat_aktif)
            ON DUPLICATE KEY UPDATE
                course_id = VALUES(course_id),
                hari = VALUES(hari),
                jam_mulai = VALUES(jam_mulai),
                jam_selesai = VALUES(jam_selesai),
                ruangan = VALUES(ruangan),
                dosen = VALUES(dosen),
                jenis = VALUES(jenis),
                warna = VALUES(warna),
                keterangan = VALUES(keterangan),
                pengingat_aktif = VALUES(pengingat_aktif)
        ");

        $stmt->execute([
            ':id' => $sch['id'],
            ':course_id' => $sch['course_id'],
            ':hari' => $sch['hari'],
            ':jam_mulai' => $sch['jam_mulai'],
            ':jam_selesai' => !empty($sch['jam_selesai']) ? $sch['jam_selesai'] : $sch['jam_mulai'],
            ':ruangan' => $sch['ruangan'] ?? '',
            ':dosen' => $sch['dosen'] ?? '',
            ':jenis' => $sch['jenis'] ?? 'Kuliah',
            ':warna' => !empty($sch['warna']) ? $sch['warna'] : null,
            ':keterangan' => $sch['keterangan'] ?? '',
            ':pengingat_aktif' => isset($sch['pengingat_aktif']) ? ($sch['pengingat_aktif'] ? 1 : 0) : 1
        ]);

        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'delete_schedule') {
        ensureScheduleTablesExist($db);
        $input = getJsonInput();
        $id = $input['id'] ?? ($_GET['id'] ?? '');
        $stmt = $db->prepare("DELETE FROM schedules WHERE id = :id");
        $stmt->execute([':id' => $id]);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'test_schedule_reminder') {
        ensureScheduleTablesExist($db);
        $input = getJsonInput();
        $scheduleId = $input['schedule_id'] ?? ($_GET['schedule_id'] ?? '');
        $reminderType = $input['type'] ?? '60m';

        $stmt = $db->prepare("
            SELECT s.*, c.nama AS course_nama, c.kode AS course_kode, c.dosen AS course_dosen, c.sks, c.ikon AS course_ikon
            FROM schedules s
            LEFT JOIN courses c ON s.course_id = c.id
            WHERE s.id = :id
        ");
        $stmt->execute([':id' => $scheduleId]);
        $sch = $stmt->fetch();

        if (!$sch) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Jadwal kuliah tidak ditemukan.']);
            exit;
        }

        $settingsStmt = $db->query("SELECT kunci, nilai FROM settings WHERE kunci IN ('telegram_bot_token', 'telegram_chat_id', 'telegram_enabled', 'app_url')");
        $settingsRaw = $settingsStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $token = $settingsRaw['telegram_bot_token'] ?? '';
        $chatId = $settingsRaw['telegram_chat_id'] ?? '';
        $appUrl = resolveAppUrl($settingsRaw);

        if (empty($token) || empty($chatId)) {
            echo json_encode(['ok' => false, 'error' => 'Bot Token atau Chat ID Telegram belum disetel di Pengaturan TugasIn.']);
            exit;
        }

        $typeLabel = ($reminderType === '30m') ? '⏰ 30 MENIT SEBELUM KULIAH' : '🔔 1 JAM SEBELUM KULIAH';
        $durLabel = ($reminderType === '30m') ? '30 menit lagi' : '1 jam (60 menit) lagi';
        $startTime = substr($sch['jam_mulai'], 0, 5);
        $endTime = substr($sch['jam_selesai'], 0, 5);
        $dosen = !empty($sch['dosen']) ? $sch['dosen'] : (!empty($sch['course_dosen']) ? $sch['course_dosen'] : '-');
        $ruangan = !empty($sch['ruangan']) ? $sch['ruangan'] : 'Ruang Kelas / Daring';
        $jenis = !empty($sch['jenis']) ? $sch['jenis'] : 'Kuliah';

        $msg = "<b>{$typeLabel} - PENGINGAT JADWAL KULIAH</b>\n\n"
             . "📌 <b>Mata Kuliah:</b> " . htmlspecialchars("{$sch['course_kode']} - {$sch['course_nama']}", ENT_QUOTES, 'UTF-8') . "\n"
             . "🗓️ <b>Hari & Jam:</b> {$sch['hari']}, {$startTime} - {$endTime} WIB\n"
             . "📍 <b>Ruangan:</b> " . htmlspecialchars($ruangan, ENT_QUOTES, 'UTF-8') . "\n"
             . "👨‍🏫 <b>Dosen:</b> " . htmlspecialchars($dosen, ENT_QUOTES, 'UTF-8') . "\n"
             . "🏷️ <b>Jenis:</b> " . htmlspecialchars($jenis, ENT_QUOTES, 'UTF-8') . "\n";

        if (!empty($sch['keterangan'])) {
            $msg .= "📝 <b>Catatan:</b> " . htmlspecialchars($sch['keterangan'], ENT_QUOTES, 'UTF-8') . "\n";
        }

        $msg .= "\n⏳ <i>Perkuliahan akan dimulai dalam {$durLabel} ({$startTime} WIB). Segera siapkan materi & kehadiran Anda!</i>\n\n"
             . "Buka TugasIn: {$appUrl}";

        $result = callTelegramApi($token, 'sendMessage', [
            'chat_id' => $chatId,
            'text' => $msg,
            'parse_mode' => 'HTML'
        ]);

        echo json_encode($result);
        exit;
    }

    // ---------------------------------------------------------
    // 8. SETTINGS MUTATIONS
    // ---------------------------------------------------------
    if ($action === 'save_settings') {
        $input = getJsonInput();
        if (!empty($input) && is_array($input)) {
            $stmt = $db->prepare("
                INSERT INTO settings (kunci, nilai)
                VALUES (:kunci, :nilai)
                ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)
            ");

            foreach ($input as $k => $v) {
                if (isProtectedSettingKey($k)) {
                    continue;
                }
                if (is_array($v) || is_object($v)) {
                    $valStr = json_encode($v);
                } elseif (is_bool($v)) {
                    $valStr = $v ? '1' : '0';
                } else {
                    $valStr = (string)$v;
                }

                $stmt->execute([
                    ':kunci' => $k,
                    ':nilai' => $valStr
                ]);
            }
            echo json_encode(['ok' => true]);
            exit;
        } else {
            echo json_encode(['ok' => false, 'error' => 'Data pengaturan kosong atau tidak valid.']);
            exit;
        }
    }

    // ---------------------------------------------------------
    // 8.1 TELEGRAM BOT PROXY & CHAT ID DETECTION
    // ---------------------------------------------------------
    if ($action === 'send_telegram') {
        $input = getJsonInput();
        $token = $input['token'] ?? '';
        $chatId = $input['chat_id'] ?? '';
        $text = $input['text'] ?? '';
        $parseMode = $input['parse_mode'] ?? 'HTML';

        if (empty($token) || empty($chatId) || empty($text)) {
            echo json_encode(['ok' => false, 'error' => 'Bot Token, Chat ID, dan teks pesan wajib diisi.']);
            exit;
        }

        $res = callTelegramApi($token, 'sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode
        ]);

        echo json_encode($res);
        exit;
    }

    if ($action === 'get_telegram_updates') {
        $input = getJsonInput();
        $token = $input['token'] ?? ($_GET['token'] ?? '');
        if (empty($token)) {
            echo json_encode(['ok' => false, 'error' => 'Bot Token wajib diisi.']);
            exit;
        }

        $res = callTelegramApi($token, 'getUpdates');
        if (!empty($res['ok']) && !empty($res['result']) && is_array($res['result'])) {
            $latest = null;
            // Iterate from newest updates backward
            for ($i = count($res['result']) - 1; $i >= 0; $i--) {
                $u = $res['result'][$i];
                if (!empty($u['message']['chat']['id'])) {
                    $latest = $u['message'];
                    break;
                }
            }

            if ($latest) {
                echo json_encode([
                    'ok' => true,
                    'chat_id' => (string)$latest['chat']['id'],
                    'first_name' => $latest['from']['first_name'] ?? '',
                    'username' => $latest['from']['username'] ?? '',
                    'text' => $latest['text'] ?? '',
                    'date' => $latest['date'] ?? null
                ]);
                exit;
            } else {
                echo json_encode([
                    'ok' => false,
                    'error' => 'Belum ada pesan yang masuk. Buka bot Telegram Anda, klik tombol START (atau kirim /start) lalu coba deteksi kembali!'
                ]);
                exit;
            }
        } else {
            echo json_encode($res);
            exit;
        }
    }

    if ($action === 'check_telegram_bot') {
        $input = getJsonInput();
        $token = $input['token'] ?? ($_GET['token'] ?? '');
        if (empty($token)) {
            echo json_encode(['ok' => false, 'error' => 'Bot Token wajib diisi.']);
            exit;
        }

        $res = callTelegramApi($token, 'getMe');
        echo json_encode($res);
        exit;
    }

    if ($action === 'get_cron_status') {
        $stmt = $db->prepare("SELECT nilai FROM settings WHERE kunci = 'cron_last_run'");
        $stmt->execute();
        $lastRun = $stmt->fetchColumn() ?: null;

        $diffSec = $lastRun ? (time() - strtotime($lastRun)) : null;
        $isAlive = ($diffSec !== null && $diffSec <= 180);

        $cronInstalled = $isAlive;
        if (!$cronInstalled && function_exists('shell_exec')) {
            $crontab = @shell_exec('crontab -l 2>/dev/null') ?: '';
            $cronInstalled = (strpos($crontab, 'cron_reminders.php') !== false);
        }

        $taskLogCount = 0;
        $schedLogCount = 0;
        try {
            $taskLogCount = (int)$db->query("SELECT COUNT(*) FROM task_reminder_logs")->fetchColumn();
            $schedLogCount = (int)$db->query("SELECT COUNT(*) FROM schedule_reminder_logs")->fetchColumn();
        } catch (Exception $e) {}

        echo json_encode([
            'ok' => true,
            'cron_last_run' => $lastRun,
            'seconds_ago' => $diffSec,
            'is_alive' => $isAlive,
            'cron_installed' => $cronInstalled,
            'total_task_logs' => $taskLogCount,
            'total_schedule_logs' => $schedLogCount
        ]);
        exit;
    }

    if ($action === 'run_cron') {
        $output = '';
        if (function_exists('shell_exec')) {
            $phpBin = PHP_BINARY ?: '/usr/bin/php';
            $output = @shell_exec("{$phpBin} " . escapeshellarg(__DIR__ . '/cron_reminders.php') . " 2>&1");
        }
        if (empty($output)) {
            $url = 'http://127.0.0.1/tugasIn/cron_reminders.php';
            $output = @file_get_contents($url);
        }
        $json = json_decode($output, true);
        if ($json) {
            echo json_encode($json);
        } else {
            echo json_encode(['ok' => true, 'raw_output' => $output]);
        }
        exit;
    }

    if ($action === 'setup_cron') {
        $success = false;
        $message = '';
        if (function_exists('shell_exec')) {
            $crontab = @shell_exec('crontab -l 2>/dev/null') ?: '';
            if (strpos($crontab, 'cron_reminders.php') === false) {
                $phpBin = PHP_BINARY ?: '/usr/bin/php';
                $line = "* * * * * {$phpBin} " . __DIR__ . "/cron_reminders.php >> " . __DIR__ . "/cron.log 2>&1\n";
                $newCrontab = trim($crontab) . "\n" . $line;
                $cmd = "echo " . escapeshellarg($newCrontab) . " | crontab -";
                @shell_exec($cmd);
                $crontabCheck = @shell_exec('crontab -l 2>/dev/null') ?: '';
                $success = (strpos($crontabCheck, 'cron_reminders.php') !== false);
                $message = $success ? 'Cron job berhasil dipasang ke sistem Linux!' : 'Gagal memasang cron job.';
            } else {
                $success = true;
                $message = 'Cron job sudah terpasang dan aktif di sistem Linux.';
            }
        } else {
            $message = 'Fungsi shell_exec dinonaktifkan di server PHP.';
        }
        echo json_encode(['ok' => $success, 'message' => $message]);
        exit;
    }

    // ---------------------------------------------------------
    // 8.1.1 SINKRONISASI SKEMA DATABASE (ALTER SCHEMA RUNNER)
    // ---------------------------------------------------------
    if ($action === 'sync_schema') {
        try {
            $db = getDbConnection();
            $sqlFile = __DIR__ . '/alter_schema.sql';
            if (!file_exists($sqlFile)) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Berkas alter_schema.sql tidak ditemukan di server.']);
                exit;
            }
            $sql = file_get_contents($sqlFile);
            $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
            $db->exec($sql);

            $tCount = (int)$db->query("SELECT COUNT(*) FROM tasks")->fetchColumn();
            $cCount = (int)$db->query("SELECT COUNT(*) FROM courses")->fetchColumn();
            $sCount = (int)$db->query("SELECT COUNT(*) FROM statuses")->fetchColumn();
            $schCount = (int)$db->query("SELECT COUNT(*) FROM schedules")->fetchColumn();

            echo json_encode([
                'ok' => true,
                'message' => 'Skema database berhasil disinkronkan secara aman tanpa mengubah atau menghapus data!',
                'stats' => [
                    'tasks' => $tCount,
                    'courses' => $cCount,
                    'statuses' => $sCount,
                    'schedules' => $schCount
                ]
            ]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Gagal sinkronisasi skema: ' . $e->getMessage()]);
        }
        exit;
    }

    // ---------------------------------------------------------
    // 8.2 TASK ATTACHMENTS (Gambar Pendukung)
    // ---------------------------------------------------------
    if ($action === 'upload_attachment') {
        $taskId = $_POST['task_id'] ?? '';
        $caption = trim($_POST['caption'] ?? '');

        if (empty($taskId)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'ID task wajib diisi.']);
            exit;
        }

        // Verify task exists
        $checkTask = $db->prepare("SELECT id FROM tasks WHERE id = :id");
        $checkTask->execute([':id' => $taskId]);
        if (!$checkTask->fetch()) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Task tidak ditemukan.']);
            exit;
        }

        // Verify current attachment count (max 10)
        $countStmt = $db->prepare("SELECT COUNT(*) FROM task_attachments WHERE task_id = :task_id");
        $countStmt->execute([':task_id' => $taskId]);
        $currentCount = (int)$countStmt->fetchColumn();

        if ($currentCount >= 10) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Maksimal 10 gambar per task telah tercapai.']);
            exit;
        }

        // Handle uploaded file (support either $_FILES['file'] or multiple $_FILES['files'])
        $uploadedFiles = [];
        if (isset($_FILES['file']) && is_array($_FILES['file']['name'])) {
            $f = $_FILES['file'];
            for ($i = 0; $i < count($f['name']); $i++) {
                if ($f['error'][$i] === UPLOAD_ERR_OK) {
                    $uploadedFiles[] = [
                        'name' => $f['name'][$i],
                        'type' => $f['type'][$i],
                        'tmp_name' => $f['tmp_name'][$i],
                        'error' => $f['error'][$i],
                        'size' => $f['size'][$i]
                    ];
                }
            }
        } elseif (isset($_FILES['file']) && !empty($_FILES['file']['tmp_name'])) {
            $uploadedFiles[] = $_FILES['file'];
        } elseif (isset($_FILES['files']) && is_array($_FILES['files']['name'])) {
            $f = $_FILES['files'];
            for ($i = 0; $i < count($f['name']); $i++) {
                if ($f['error'][$i] === UPLOAD_ERR_OK) {
                    $uploadedFiles[] = [
                        'name' => $f['name'][$i],
                        'type' => $f['type'][$i],
                        'tmp_name' => $f['tmp_name'][$i],
                        'error' => $f['error'][$i],
                        'size' => $f['size'][$i]
                    ];
                }
            }
        }

        if (empty($uploadedFiles)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Tidak ada file gambar yang diunggah atau file mengalami error saat dikirim.']);
            exit;
        }

        if ($currentCount + count($uploadedFiles) > 10) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Maksimal 10 gambar per task telah tercapai (saat ini sudah ada ' . $currentCount . ' gambar).']);
            exit;
        }

        $baseUploadDir = __DIR__ . '/uploads/attachments/';
        $thumbDir = $baseUploadDir . 'thumbnails/';
        if (!is_dir($baseUploadDir)) @mkdir($baseUploadDir, 0777, true);
        if (!is_dir($thumbDir)) @mkdir($thumbDir, 0777, true);

        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        $createdAttachments = [];

        $db->beginTransaction();

        try {
            foreach ($uploadedFiles as $idx => $file) {
                // Check size (5 MB max)
                if ($file['size'] > 5 * 1024 * 1024) {
                    throw new Exception('Ukuran gambar "' . htmlspecialchars($file['name']) . '" melebihi batas maksimal 5 MB.');
                }

                // Check actual MIME
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_file($finfo, $file['tmp_name']);
                finfo_close($finfo);

                if (!in_array($mime, $allowedMimes)) {
                    throw new Exception('Format file "' . htmlspecialchars($file['name']) . '" tidak didukung. Harap unggah gambar JPG, PNG, WebP, atau GIF.');
                }

                // Generate secure random ID and filename
                $attId = 'att_' . bin2hex(random_bytes(10));
                $extMap = [
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    'image/gif' => 'gif'
                ];
                $ext = $extMap[$mime] ?? 'jpg';
                $destFilename = $attId . '.' . $ext;
                $destPath = $baseUploadDir . $destFilename;
                $thumbFilename = $attId . '_thumb.webp';
                $thumbPath = $thumbDir . $thumbFilename;

                // Load image into GD to strip EXIF and get dimensions
                $srcImg = null;
                switch ($mime) {
                    case 'image/jpeg':
                        $srcImg = @imagecreatefromjpeg($file['tmp_name']);
                        break;
                    case 'image/png':
                        $srcImg = @imagecreatefrompng($file['tmp_name']);
                        break;
                    case 'image/webp':
                        $srcImg = @imagecreatefromwebp($file['tmp_name']);
                        break;
                    case 'image/gif':
                        $srcImg = @imagecreatefromgif($file['tmp_name']);
                        break;
                }

                if (!$srcImg) {
                    // Fallback to move_uploaded_file if GD load failed
                    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
                        throw new Exception('Gagal menyimpan file gambar ke server.');
                    }
                    $imgSize = @getimagesize($destPath);
                    $width = $imgSize ? $imgSize[0] : null;
                    $height = $imgSize ? $imgSize[1] : null;
                } else {
                    $width = imagesx($srcImg);
                    $height = imagesy($srcImg);

                    // Re-encode cleaned without EXIF metadata
                    if ($mime === 'image/jpeg') {
                        imagejpeg($srcImg, $destPath, 92);
                    } elseif ($mime === 'image/png') {
                        imagealphablending($srcImg, false);
                        imagesavealpha($srcImg, true);
                        imagepng($srcImg, $destPath, 8);
                    } elseif ($mime === 'image/webp') {
                        imagewebp($srcImg, $destPath, 90);
                    } else {
                        imagegif($srcImg, $destPath);
                    }

                    // Generate Thumbnail (max dimension 320px)
                    $thumbW = min(320, $width);
                    $thumbH = round(($height / max(1, $width)) * $thumbW);
                    $thumbImg = imagecreatetruecolor($thumbW, $thumbH);
                    imagealphablending($thumbImg, false);
                    imagesavealpha($thumbImg, true);
                    $transparent = imagecolorallocatealpha($thumbImg, 255, 255, 255, 127);
                    imagefilledrectangle($thumbImg, 0, 0, $thumbW, $thumbH, $transparent);

                    imagecopyresampled($thumbImg, $srcImg, 0, 0, 0, 0, $thumbW, $thumbH, $width, $height);
                    imagewebp($thumbImg, $thumbPath, 85);

                    imagedestroy($thumbImg);
                    imagedestroy($srcImg);
                }

                $urutan = $currentCount + $idx;
                $originalName = htmlspecialchars(basename($file['name']), ENT_QUOTES, 'UTF-8');
                $actualSize = file_exists($destPath) ? filesize($destPath) : $file['size'];

                $insStmt = $db->prepare("
                    INSERT INTO task_attachments (id, task_id, storage_path, file_name, mime_type, size_bytes, width, height, caption, urutan)
                    VALUES (:id, :task_id, :storage_path, :file_name, :mime_type, :size_bytes, :width, :height, :caption, :urutan)
                ");
                $insStmt->execute([
                    ':id' => $attId,
                    ':task_id' => $taskId,
                    ':storage_path' => $destFilename,
                    ':file_name' => $originalName,
                    ':mime_type' => $mime,
                    ':size_bytes' => $actualSize,
                    ':width' => $width,
                    ':height' => $height,
                    ':caption' => $caption ?: null,
                    ':urutan' => $urutan
                ]);

                $createdAttachments[] = [
                    'id' => $attId,
                    'task_id' => $taskId,
                    'file_name' => $originalName,
                    'storage_path' => $destFilename,
                    'url' => 'api.php?action=view_attachment&id=' . urlencode($attId),
                    'thumb_url' => 'api.php?action=view_attachment&id=' . urlencode($attId) . '&thumb=1',
                    'mime_type' => $mime,
                    'size_bytes' => (int)$actualSize,
                    'width' => $width,
                    'height' => $height,
                    'caption' => $caption ?: '',
                    'urutan' => $urutan,
                    'created_at' => date('Y-m-d H:i:s')
                ];
            }

            $db->commit();
            echo json_encode([
                'ok' => true,
                'count' => count($createdAttachments),
                'attachments' => $createdAttachments
            ]);
            exit;

        } catch (Exception $e) {
            $db->rollBack();
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            exit;
        }
    }

    if ($action === 'delete_attachment') {
        $input = getJsonInput();
        $id = $input['id'] ?? ($_GET['id'] ?? '');

        if (empty($id)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'ID attachment wajib diisi.']);
            exit;
        }

        $stmt = $db->prepare("SELECT id, task_id, storage_path FROM task_attachments WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $att = $stmt->fetch();

        if ($att) {
            deletePhysicalAttachmentFiles($att['storage_path'], $att['id']);
            $delStmt = $db->prepare("DELETE FROM task_attachments WHERE id = :id");
            $delStmt->execute([':id' => $id]);
        }

        echo json_encode(['ok' => true, 'id' => $id, 'task_id' => $att['task_id'] ?? null]);
        exit;
    }

    if ($action === 'update_attachment_caption') {
        $input = getJsonInput();
        $id = $input['id'] ?? '';
        $caption = trim($input['caption'] ?? '');

        if (empty($id)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'ID attachment wajib diisi.']);
            exit;
        }

        $stmt = $db->prepare("UPDATE task_attachments SET caption = :caption WHERE id = :id");
        $stmt->execute([':id' => $id, ':caption' => $caption ?: null]);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'reorder_attachments') {
        $input = getJsonInput();
        $attachmentIds = $input['attachment_ids'] ?? [];

        if (is_array($attachmentIds)) {
            $stmt = $db->prepare("UPDATE task_attachments SET urutan = :urutan WHERE id = :id");
            foreach ($attachmentIds as $idx => $attId) {
                $stmt->execute([':urutan' => $idx, ':id' => $attId]);
            }
        }

        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'view_attachment') {
        $id = $_GET['id'] ?? '';
        $isThumb = !empty($_GET['thumb']);
        $isDownload = !empty($_GET['download']);

        if (empty($id)) {
            http_response_code(400);
            exit('ID attachment tidak valid.');
        }

        $stmt = $db->prepare("SELECT id, storage_path, file_name, mime_type FROM task_attachments WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $att = $stmt->fetch();

        if (!$att) {
            http_response_code(404);
            exit('Lampiran tidak ditemukan.');
        }

        $baseDir = __DIR__ . '/uploads/attachments/';
        $filePath = $baseDir . $att['storage_path'];
        $contentType = $att['mime_type'];

        if ($isThumb) {
            $thumbPath = $baseDir . 'thumbnails/' . $att['id'] . '_thumb.webp';
            if (file_exists($thumbPath)) {
                $filePath = $thumbPath;
                $contentType = 'image/webp';
            }
        }

        if (!file_exists($filePath)) {
            http_response_code(404);
            exit('File fisik tidak ditemukan pada server.');
        }

        header('Content-Type: ' . $contentType);
        header('Content-Length: ' . filesize($filePath));
        header('Cache-Control: public, max-age=604800, immutable');

        if ($isDownload) {
            header('Content-Disposition: attachment; filename="' . addslashes($att['file_name']) . '"');
        } else {
            header('Content-Disposition: inline; filename="' . addslashes($att['file_name']) . '"');
        }

        readfile($filePath);
        exit;
    }

    // ---------------------------------------------------------
    // 9. BATCH SYNC ALL (Migrasi / Impor dari JSON ke MySQL)
    // ---------------------------------------------------------
    if ($action === 'sync_all' || $action === 'migrate_from_json') {
        $payload = getJsonInput();
        if (empty($payload) || !is_array($payload)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Format payload tidak valid.']);
            exit;
        }

        $db->beginTransaction();

        // 1. Semesters
        if (!empty($payload['semesters'])) {
            $semStmt = $db->prepare("
                INSERT INTO semesters (id, nama, tanggal_mulai, tanggal_selesai, warna, ikon, diarsipkan)
                VALUES (:id, :nama, :tanggal_mulai, :tanggal_selesai, :warna, :ikon, :diarsipkan)
                ON DUPLICATE KEY UPDATE
                    nama = VALUES(nama),
                    tanggal_mulai = VALUES(tanggal_mulai),
                    tanggal_selesai = VALUES(tanggal_selesai),
                    warna = VALUES(warna),
                    ikon = VALUES(ikon),
                    diarsipkan = VALUES(diarsipkan)
            ");
            foreach ($payload['semesters'] as $sem) {
                $semStmt->execute([
                    ':id' => $sem['id'],
                    ':nama' => $sem['nama'],
                    ':tanggal_mulai' => !empty($sem['tanggal_mulai']) ? $sem['tanggal_mulai'] : null,
                    ':tanggal_selesai' => !empty($sem['tanggal_selesai']) ? $sem['tanggal_selesai'] : null,
                    ':warna' => $sem['warna'] ?? '#2C5EF5',
                    ':ikon' => $sem['ikon'] ?? 'book-open',
                    ':diarsipkan' => !empty($sem['diarsipkan']) ? 1 : 0
                ]);
            }
        }

        // 2. Courses
        if (!empty($payload['courses'])) {
            $crsStmt = $db->prepare("
                INSERT INTO courses (id, semester_id, nama, kode, dosen, sks, warna, ikon, urutan)
                VALUES (:id, :semester_id, :nama, :kode, :dosen, :sks, :warna, :ikon, :urutan)
                ON DUPLICATE KEY UPDATE
                    semester_id = VALUES(semester_id),
                    nama = VALUES(nama),
                    kode = VALUES(kode),
                    dosen = VALUES(dosen),
                    sks = VALUES(sks),
                    warna = VALUES(warna),
                    ikon = VALUES(ikon),
                    urutan = VALUES(urutan)
            ");
            foreach ($payload['courses'] as $crs) {
                $crsStmt->execute([
                    ':id' => $crs['id'],
                    ':semester_id' => $crs['semester_id'],
                    ':nama' => $crs['nama'],
                    ':kode' => $crs['kode'] ?? '',
                    ':dosen' => $crs['dosen'] ?? '',
                    ':sks' => (int)($crs['sks'] ?? 3),
                    ':warna' => $crs['warna'] ?? '#2C5EF5',
                    ':ikon' => $crs['ikon'] ?? 'book',
                    ':urutan' => (int)($crs['urutan'] ?? 1)
                ]);
            }
        }

        // 3. Statuses (Global Statuses)
        if (!empty($payload['statuses'])) {
            $stStmt = $db->prepare("
                INSERT INTO statuses (id, nama, urutan, apakah_selesai)
                VALUES (:id, :nama, :urutan, :apakah_selesai)
                ON DUPLICATE KEY UPDATE
                    nama = VALUES(nama),
                    urutan = VALUES(urutan),
                    apakah_selesai = VALUES(apakah_selesai)
            ");
            foreach ($payload['statuses'] as $st) {
                $stStmt->execute([
                    ':id' => $st['id'],
                    ':nama' => $st['nama'],
                    ':urutan' => (int)($st['urutan'] ?? 0),
                    ':apakah_selesai' => !empty($st['apakah_selesai']) ? 1 : 0
                ]);
            }
        }

        // 4. Projects
        if (!empty($payload['projects'])) {
            $prjStmt = $db->prepare("
                INSERT INTO projects (id, user_id, nama, deskripsi, deadline, status)
                VALUES (:id, :user_id, :nama, :deskripsi, :deadline, :status)
                ON DUPLICATE KEY UPDATE
                    nama = VALUES(nama),
                    deskripsi = VALUES(deskripsi),
                    deadline = VALUES(deadline),
                    status = VALUES(status)
            ");
            foreach ($payload['projects'] as $prj) {
                $prjDeadline = !empty($prj['deadline']) ? date('Y-m-d H:i:s', strtotime($prj['deadline'])) : null;
                $prjStmt->execute([
                    ':id' => $prj['id'],
                    ':user_id' => $prj['user_id'] ?? 'usr_me',
                    ':nama' => $prj['nama'],
                    ':deskripsi' => $prj['deskripsi'] ?? '',
                    ':deadline' => $prjDeadline,
                    ':status' => $prj['status'] ?? 'Perencanaan'
                ]);
            }
        }

        // 5. Tasks & Subtasks
        if (!empty($payload['tasks'])) {
            $tskStmt = $db->prepare("
                INSERT INTO tasks (id, course_id, project_id, status_id, judul, deskripsi, prioritas, deadline, urutan, tags, custom_url, dihapus_pada)
                VALUES (:id, :course_id, :project_id, :status_id, :judul, :deskripsi, :prioritas, :deadline, :urutan, :tags, :custom_url, :dihapus_pada)
                ON DUPLICATE KEY UPDATE
                    course_id = VALUES(course_id),
                    project_id = VALUES(project_id),
                    status_id = VALUES(status_id),
                    judul = VALUES(judul),
                    deskripsi = VALUES(deskripsi),
                    prioritas = VALUES(prioritas),
                    deadline = VALUES(deadline),
                    urutan = VALUES(urutan),
                    tags = VALUES(tags),
                    custom_url = VALUES(custom_url),
                    dihapus_pada = VALUES(dihapus_pada)
            ");

            $subStmt = $db->prepare("
                INSERT INTO subtasks (id, task_id, judul, selesai, urutan)
                VALUES (:id, :task_id, :judul, :selesai, :urutan)
                ON DUPLICATE KEY UPDATE
                    judul = VALUES(judul),
                    selesai = VALUES(selesai),
                    urutan = VALUES(urutan)
            ");

            foreach ($payload['tasks'] as $t) {
                $deadline = !empty($t['deadline']) ? date('Y-m-d H:i:s', strtotime($t['deadline'])) : null;
                $dihapus = !empty($t['dihapus_pada']) ? date('Y-m-d H:i:s', strtotime($t['dihapus_pada'])) : null;
                $tags = isset($t['tags']) ? json_encode(array_values($t['tags'])) : '[]';
                $customUrl = isset($t['custom_values']['url']) ? $t['custom_values']['url'] : null;

                $tskStmt->execute([
                    ':id' => $t['id'],
                    ':course_id' => !empty($t['course_id']) ? $t['course_id'] : null,
                    ':project_id' => !empty($t['project_id']) ? $t['project_id'] : null,
                    ':status_id' => !empty($t['status_id']) ? $t['status_id'] : 'st_todo',
                    ':judul' => $t['judul'] ?? 'Task',
                    ':deskripsi' => $t['deskripsi'] ?? '',
                    ':prioritas' => $t['prioritas'] ?? 'Sedang',
                    ':deadline' => $deadline,
                    ':urutan' => (int)($t['urutan'] ?? 0),
                    ':tags' => $tags,
                    ':custom_url' => $customUrl,
                    ':dihapus_pada' => $dihapus
                ]);

                if (!empty($t['subtasks']) && is_array($t['subtasks'])) {
                    foreach ($t['subtasks'] as $idx => $sb) {
                        $sbId = !empty($sb['id']) ? $sb['id'] : ('sub_' . $t['id'] . '_' . $idx);
                        $subStmt->execute([
                            ':id' => $sbId,
                            ':task_id' => $t['id'],
                            ':judul' => $sb['judul'] ?? '',
                            ':selesai' => !empty($sb['selesai']) ? 1 : 0,
                            ':urutan' => $idx
                        ]);
                    }
                }
            }
        }

        // 6. Settings
        if (!empty($payload['settings']) && is_array($payload['settings'])) {
            $setStmt = $db->prepare("
                INSERT INTO settings (kunci, nilai)
                VALUES (:kunci, :nilai)
                ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)
            ");
            foreach ($payload['settings'] as $k => $v) {
                if (isProtectedSettingKey($k)) {
                    continue;
                }
                $valStr = (is_array($v) || is_object($v)) ? json_encode($v) : (is_bool($v) ? ($v ? '1' : '0') : (string)$v);
                $setStmt->execute([':kunci' => $k, ':nilai' => $valStr]);
            }
        }

        $db->commit();
        echo json_encode(['ok' => true, 'message' => 'Migrasi seluruh data ke MySQL berhasil.']);
        exit;
    }

    // ---------------------------------------------------------
    // 10. RESET DATABASE (Ke Null Data / Kosongkan Semua)
    // ---------------------------------------------------------
    if ($action === 'clear_all_data') {
        // Pertahankan pengaturan keamanan PIN/Password agar pengguna tidak terkunci keluar
        $savedAuthRows = [];
        try {
            $authRowsStmt = $db->query("SELECT kunci, nilai FROM `settings` WHERE kunci LIKE 'app_auth_%'");
            $savedAuthRows = $authRowsStmt->fetchAll() ?: [];
        } catch (Exception $e) {}

        // Hapus berkas fisik lampiran dari disk
        $attStmt = $db->query("SELECT id, storage_path FROM task_attachments");
        $atts = $attStmt->fetchAll();
        foreach ($atts as $a) {
            deletePhysicalAttachmentFiles($a['storage_path'], $a['id']);
        }

        $db->exec("SET FOREIGN_KEY_CHECKS = 0;");
        $db->exec("DELETE FROM `task_attachments`;");
        $db->exec("DELETE FROM `subtasks`;");
        $db->exec("DELETE FROM `tasks`;");
        $db->exec("DELETE FROM `projects`;");
        $db->exec("DELETE FROM `courses`;");
        $db->exec("DELETE FROM `semesters`;");
        $db->exec("DELETE FROM `schedules`;");
        $db->exec("DELETE FROM `schedule_reminder_logs`;");
        
        // Statuses akan dibuat otomatis saat mata kuliah atau proyek baru dibuat
        $db->exec("DELETE FROM `statuses`;");

        // Reset settings ke nilai default bawaan
        $db->exec("DELETE FROM `settings`;");
        $db->exec("
            INSERT INTO `settings` (`kunci`, `nilai`) VALUES
            ('theme', 'light'),
            ('telegram_bot_token', ''),
            ('telegram_chat_id', ''),
            ('telegram_enabled', '0'),
            ('default_reminder_hours', '[72, 24, 2]'),
            ('snooze_minutes', '15'),
            ('timezone', 'Asia/Jakarta');
        ");
        foreach ($savedAuthRows as $row) {
            saveAuthSetting($db, $row['kunci'], $row['nilai']);
        }
        $db->exec("SET FOREIGN_KEY_CHECKS = 1;");

        echo json_encode(['ok' => true, 'message' => 'Seluruh data tugas, matakuliah, semester, dan proyek berhasil dikosongkan (null data).']);
        exit;
    }

    // ---------------------------------------------------------
    // 10.1 RESET DATABASE KE SEED DEMO (database.sql)
    // ---------------------------------------------------------
    if ($action === 'reset_database') {
        $sqlFile = __DIR__ . '/database.sql';
        if (file_exists($sqlFile)) {
            // Pertahankan pengaturan keamanan PIN/Password
            $savedAuthRows = [];
            try {
                $authRowsStmt = $db->query("SELECT kunci, nilai FROM `settings` WHERE kunci LIKE 'app_auth_%'");
                $savedAuthRows = $authRowsStmt->fetchAll() ?: [];
            } catch (Exception $e) {}

            // Hapus berkas fisik lampiran lama
            $attStmt = $db->query("SELECT id, storage_path FROM task_attachments");
            $atts = $attStmt->fetchAll();
            foreach ($atts as $a) {
                deletePhysicalAttachmentFiles($a['storage_path'], $a['id']);
            }

            $db->exec("SET FOREIGN_KEY_CHECKS = 0;");
            $db->exec("DELETE FROM `task_attachments`;");
            $db->exec("DELETE FROM `subtasks`;");
            $db->exec("DELETE FROM `tasks`;");
            $db->exec("DELETE FROM `projects`;");
            $db->exec("DELETE FROM `courses`;");
            $db->exec("DELETE FROM `semesters`;");
            $db->exec("DELETE FROM `statuses`;");
            $db->exec("DELETE FROM `settings`;");
            $db->exec("DELETE FROM `schedules`;");
            $db->exec("DELETE FROM `schedule_reminder_logs`;");
            $db->exec("SET FOREIGN_KEY_CHECKS = 1;");

            $sql = file_get_contents($sqlFile);
            $db->exec($sql);
            foreach ($savedAuthRows as $row) {
                saveAuthSetting($db, $row['kunci'], $row['nilai']);
            }
            echo json_encode(['ok' => true, 'message' => 'Database MySQL berhasil diatur ulang ke data demo bawaan.']);
            exit;
        } else {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Berkas database.sql tidak ditemukan.']);
            exit;
        }
    }

    // ---------------------------------------------------------
    // 10.2 BACKUP DATABASE KE BERKAS SQL (.sql)
    // ---------------------------------------------------------
    if ($action === 'backup_sql') {
        ensureScheduleTablesExist($db);

        $tables = [
            'semesters',
            'courses',
            'statuses',
            'projects',
            'tasks',
            'subtasks',
            'task_attachments',
            'schedules',
            'schedule_reminder_logs',
            'settings'
        ];

        $out = "-- ========================================================\n";
        $out .= "-- TugasIn Database Backup (MySQL / MariaDB Dump)\n";
        $out .= "-- Versi Generator: TugasIn Pure PHP PDO Engine\n";
        $out .= "-- Waktu Pembuatan: " . date('Y-m-d H:i:s') . "\n";
        $out .= "-- Nama Database  : " . DB_NAME . "\n";
        $out .= "-- ========================================================\n\n";
        $out .= "SET NAMES utf8mb4;\n";
        $out .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

        foreach ($tables as $table) {
            $chk = $db->query("SHOW TABLES LIKE " . $db->quote($table))->fetch();
            if (!$chk) continue;

            $out .= "-- --------------------------------------------------------\n";
            $out .= "-- Struktur & Data Tabel `{$table}`\n";
            $out .= "-- --------------------------------------------------------\n";
            $out .= "DROP TABLE IF EXISTS `{$table}`;\n";

            $createRow = $db->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
            if ($createRow && isset($createRow[1])) {
                $out .= $createRow[1] . ";\n\n";
            }

            $rows = $db->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $cols = array_keys($rows[0]);
                $colList = implode('`, `', $cols);

                $chunkSize = 50;
                $chunks = array_chunk($rows, $chunkSize);
                foreach ($chunks as $chunk) {
                    $valueRows = [];
                    foreach ($chunk as $row) {
                        $vals = [];
                        foreach ($cols as $col) {
                            $val = $row[$col];
                            if ($val === null) {
                                $vals[] = "NULL";
                            } else {
                                $vals[] = $db->quote((string)$val);
                            }
                        }
                        $valueRows[] = "(" . implode(', ', $vals) . ")";
                    }
                    $out .= "INSERT INTO `{$table}` (`{$colList}`) VALUES\n" . implode(",\n", $valueRows) . ";\n\n";
                }
            } else {
                $out .= "-- Tabel `{$table}` kosong.\n\n";
            }
        }

        $out .= "SET FOREIGN_KEY_CHECKS = 1;\n";
        $out .= "-- Selesai menghasilkan berkas backup TugasIn.\n";

        while (ob_get_level()) {
            @ob_end_clean();
        }

        $filename = 'tugasin_backup_' . date('Y-m-d_His') . '.sql';
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($out));
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo $out;
        exit;
    }

    // ---------------------------------------------------------
    // 10.3 RESTORE DATABASE DARI BERKAS SQL (.sql)
    // ---------------------------------------------------------
    if ($action === 'restore_sql') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Metode HTTP tidak diizinkan. Gunakan POST.']);
            exit;
        }

        if (!isset($_FILES['sql_file']) || $_FILES['sql_file']['error'] !== UPLOAD_ERR_OK) {
            $errMap = [
                UPLOAD_ERR_INI_SIZE => 'Ukuran berkas melebihi batas upload_max_filesize di php.ini.',
                UPLOAD_ERR_FORM_SIZE => 'Ukuran berkas melebihi batas MAX_FILE_SIZE formulir.',
                UPLOAD_ERR_PARTIAL => 'Berkas hanya terunggah sebagian.',
                UPLOAD_ERR_NO_FILE => 'Tidak ada berkas yang dipilih untuk diunggah.',
                UPLOAD_ERR_NO_TMP_DIR => 'Folder temporary server tidak ditemukan.',
                UPLOAD_ERR_CANT_WRITE => 'Gagal menulis berkas ke penyimpanan server.',
                UPLOAD_ERR_EXTENSION => 'Upload dihentikan oleh ekstensi PHP.'
            ];
            $errCode = $_FILES['sql_file']['error'] ?? UPLOAD_ERR_NO_FILE;
            $msg = $errMap[$errCode] ?? 'Gagal mengunggah berkas SQL.';
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $msg]);
            exit;
        }

        $uploadedFile = $_FILES['sql_file']['tmp_name'];
        $fileName = $_FILES['sql_file']['name'];
        $fileSize = $_FILES['sql_file']['size'];

        // Validasi ekstensi
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if ($ext !== 'sql') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Format berkas tidak valid. Hanya berkas .sql yang diizinkan.']);
            exit;
        }

        $sqlContent = file_get_contents($uploadedFile);
        if ($sqlContent === false || strlen(trim($sqlContent)) < 10) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Berkas SQL kosong atau tidak dapat dibaca.']);
            exit;
        }

        try {
            $db->exec("SET FOREIGN_KEY_CHECKS = 0;");
            $db->exec($sqlContent);
            $db->exec("SET FOREIGN_KEY_CHECKS = 1;");

            ensureScheduleTablesExist($db);

            $formattedSize = number_format($fileSize / 1024, 1) . ' KB';
            echo json_encode([
                'ok' => true,
                'message' => "Database TugasIn berhasil dipulihkan dari berkas '{$fileName}' ({$formattedSize})."
            ]);
            exit;
        } catch (PDOException $e) {
            $db->exec("SET FOREIGN_KEY_CHECKS = 1;");
            http_response_code(500);
            echo json_encode([
                'ok' => false,
                'error' => 'Gagal mengeksekusi script SQL: ' . $e->getMessage()
            ]);
            exit;
        }
    }

    // ---------------------------------------------------------
    // 11. TELEGRAM PROXY (Preserved for reminders)
    // ---------------------------------------------------------
    if ($action === 'send_telegram') {
        $input = getJsonInput();
        $token = $input['token'] ?? '';
        $chatId = $input['chat_id'] ?? '';
        $text = $input['text'] ?? '';

        if (empty($token) || empty($chatId) || empty($text)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Parameter token, chat_id, dan text wajib diisi.']);
            exit;
        }

        $url = "https://api.telegram.org/bot{$token}/sendMessage";
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $curlError]);
            exit;
        }

        http_response_code($httpCode);
        echo $response;
        exit;
    }

} catch (Exception $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    if (ob_get_length()) {
        @ob_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
    }
    echo json_encode([
        'ok' => false,
        'error' => 'Server database error: ' . $e->getMessage()
    ]);
    exit;
}

if (ob_get_length()) {
    @ob_clean();
}
if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}
echo json_encode(['ok' => false, 'error' => 'Aksi endpoint tidak ditemukan.']);
