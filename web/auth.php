<?php
// CATio — система авторизации
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/security.php';

// PHP-сессия (CSRF) живёт 30 дней — клиент не будет слетать при каждом запуске
// Не трогаем cookie/ini/session после того, как уже ушли headers (иначе Warning на XAMPP)
$sessionLifetime = 60 * 60 * 24 * 30;
if (session_status() === PHP_SESSION_NONE) {
    // XAMPP на Windows часто не даёт писать в C:\xampp\tmp → Permission denied.
    // Кладём файлы сессий в папку проекта (web/tmp/sessions).
    $sessDir = __DIR__ . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'sessions';
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0700, true);
    }
    // fallback: web/tmp
    if (!is_dir($sessDir) || !is_writable($sessDir)) {
        $sessDir = __DIR__ . DIRECTORY_SEPARATOR . 'tmp';
        if (!is_dir($sessDir)) {
            @mkdir($sessDir, 0700, true);
        }
    }
    if (is_dir($sessDir) && is_writable($sessDir)) {
        session_save_path($sessDir);
    }

    if (!headers_sent()) {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_set_cookie_params([
            'lifetime' => $sessionLifetime,
            'path' => '/',
            'httponly' => true,
            'secure' => $secure,
            'samesite' => 'Lax',
        ]);
        @ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
        @session_start();
    } else {
        // headers уже ушли — пробуем стартовать без смены cookie params
        @session_start();
    }
}

// ========== CSRF ==========
function generateCsrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

// ========== ВАЛИДАЦИЯ ==========
function validateUsername($username) {
    // 2-32 символа, буквы/цифры/подчёркивание/дефис
    if (empty($username) || strlen($username) < 2 || strlen($username) > 32) {
        return 'Имя должно быть от 2 до 32 символов';
    }
    if (!preg_match('/^[\p{L}\p{N}_\-]+$/u', $username)) {
        return 'Имя может содержать только буквы, цифры, _ и -';
    }
    return null;
}

function validateEmail($email) {
    if (empty($email) || strlen($email) > 255) {
        return 'Email обязателен (макс. 255 символов)';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'Некорректный email';
    }
    return null;
}

function validatePassword($password) {
    if (empty($password) || strlen($password) < 8) {
        return 'Пароль должен быть минимум 8 символов';
    }
    if (strlen($password) > 72) {
        return 'Пароль слишком длинный (макс. 72)';
    }
    return null;
}

// ========== СЕССИИ ==========
function createSession($userId) {
    $db = getDB();
    $token = bin2hex(random_bytes(32));
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

    $stmt = $db->prepare("INSERT INTO sessions (id, user_id, ip, user_agent, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))");
    $stmt->execute([$token, $userId, $ip, $ua]);

    // Проверяем, что строка реально появилась в базе — иначе кука будет «мёртвой»:
    // браузер её шлёт, а сессии в таблице нет
    $check = $db->prepare("SELECT COUNT(*) FROM sessions WHERE id = ?");
    $check->execute([$token]);
    if ($check->fetchColumn() == 0) {
        throw new RuntimeException('Сессия не сохранилась в базе — проверь таблицу sessions в phpMyAdmin');
    }

    // Зачищаем «зомби»-куки прошлых версий: куки с разными path сосуществуют,
    // и старая (без явного path браузер прибивал её к /itch-steam-like/api)
    // перекрывала новую — сервер видел дохлый токен и не пускал.
    clearAuthCookies();

    // HttpOnly cookie, 30 дней. Имя catio_sid — НОВОЕ, чтобы застрявшая
    // зомби-кука catio_session больше не участвовала в авторизации вообще.
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    setcookie('catio_sid', $token, [
        'expires' => time() + 30 * 24 * 3600,
        'path' => '/',
        'httponly' => true,
        'secure' => $secure,
        'samesite' => 'Lax',
    ]);

    return $token;
}

// Удаляет auth-куки (старые и новые имена) на всех путях, где они могли застрять
function clearAuthCookies() {
    $paths = ['/', '/itch-steam-like/', '/itch-steam-like/api', '/itch-steam-like/api/'];
    foreach ($paths as $path) {
        setcookie('catio_session', '', ['expires' => 1, 'path' => $path]);
        setcookie('catio_sid', '', ['expires' => 1, 'path' => $path]);
    }
}

function destroySession($token) {
    $db = getDB();
    $stmt = $db->prepare("DELETE FROM sessions WHERE id = ?");
    $stmt->execute([$token]);
    clearAuthCookies();
}

function getCurrentUser() {
    if (empty($_COOKIE['catio_sid'])) return null;

    $db = getDB();
    $stmt = $db->prepare("
        SELECT u.id, u.username, u.email, u.role, u.balance, u.avatar, u.avatar_color, u.avatar_url, u.banner_url, u.banner_pos, u.banner_zoom, u.karma, u.last_seen, u.is_online, u.lang, u.profile_visibility, u.media_visibility, u.allow_friend_requests, u.notif_prefs, u.friend_code, u.created_at
        FROM sessions s
        JOIN users u ON u.id = s.user_id
        WHERE s.id = ? AND s.expires_at > NOW()
    ");
    $stmt->execute([$_COOKIE['catio_sid']]);
    $user = $stmt->fetch();
    if (!$user) return null;
    $user = ensureUserFriendCode($user);
    return $user;
}

function isLoggedIn() {
    return getCurrentUser() !== null;
}

function isAdmin($user) {
    return $user && $user['role'] === 'admin';
}


function generateFriendCode(PDO $db = null): string {
    $db = $db ?: getDB();
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $st = $db->prepare("SELECT id FROM users WHERE friend_code = ? LIMIT 1");
        $st->execute([$code]);
        if (!$st->fetch()) return $code;
    }
    // fallback ultra unique
    return substr(bin2hex(random_bytes(6)), 0, 8);
}

function ensureUserFriendCode(array $user): array {
    if (!empty($user['friend_code'])) return $user;
    $db = getDB();
    $code = generateFriendCode($db);
    try {
        $db->prepare("UPDATE users SET friend_code = ? WHERE id = ? AND (friend_code IS NULL OR friend_code = '')")
            ->execute([$code, (int)$user['id']]);
        $user['friend_code'] = $code;
    } catch (Throwable $e) {
        // race: re-read
        $st = $db->prepare("SELECT friend_code FROM users WHERE id = ?");
        $st->execute([(int)$user['id']]);
        $row = $st->fetch();
        if ($row && !empty($row['friend_code'])) $user['friend_code'] = $row['friend_code'];
    }
    return $user;
}

// ========== РЕГИСТРАЦИЯ ==========
function registerUser($username, $email, $password) {
    $db = getDB();

    // Проверяем уникальность
    $stmt = $db->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
    $stmt->execute([$username, $email]);
    if ($stmt->fetch()) {
        return ['success' => false, 'error' => 'Имя или email уже заняты'];
    }

    // Первый пользователь — админ и разработчик
    $stmt = $db->query("SELECT COUNT(*) as cnt FROM users");
    $isFirst = $stmt->fetch()['cnt'] == 0;
    $role = $isFirst ? 'admin' : 'user';

    $hash = password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4]);

    $friendCode = generateFriendCode($db);
    $stmt = $db->prepare("INSERT INTO users (username, email, password_hash, role, balance, friend_code) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([$username, $email, $hash, $role, $isFirst ? 10000 : 0, $friendCode]);

    $userId = $db->lastInsertId();

    // Автоматический вход после регистрации
    if (session_status() === PHP_SESSION_ACTIVE) { @session_regenerate_id(true); }
    createSession($userId);

    return ['success' => true, 'user_id' => $userId, 'role' => $role];
}

// ========== ВХОД ==========
function loginUser($email, $password) {
    $db = getDB();

    $stmt = $db->prepare("SELECT id, password_hash FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        return ['success' => false, 'error' => 'Неверный email или пароль'];
    }

    // Re-hash если нужно
    if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
        $newHash = password_hash($password, PASSWORD_ARGON2ID);
        $stmt = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
        $stmt->execute([$newHash, $user['id']]);
    }

    if (session_status() === PHP_SESSION_ACTIVE) { @session_regenerate_id(true); }
    createSession($user['id']);

    return ['success' => true, 'user_id' => $user['id']];
}

// ========== ВЫХОД ==========
function logoutUser() {
    if (!empty($_COOKIE['catio_sid'])) {
        destroySession($_COOKIE['catio_sid']);
    }
    session_destroy();
}

// ========== ЭКСПОРТ В JS ==========
function getAuthState() {
    $user = getCurrentUser();
    return [
        'authorized' => $user !== null,
        'user' => $user ? [
            'id' => (int)$user['id'],
            'username' => $user['username'],
            'email' => $user['email'],
            'role' => $user['role'],
            'balance' => (int)$user['balance'],
            'avatar' => $user['avatar'],
            'avatar_color' => $user['avatar_color'] ?? 'var(--rust)',
            'avatar_url' => $user['avatar_url'] ?? '',
            'banner_url' => $user['banner_url'] ?? '',
            'banner_pos' => $user['banner_pos'] ?? '50% 50%',
            'banner_zoom' => (float)($user['banner_zoom'] ?? 1),
            'karma' => (int)($user['karma'] ?? 0),
            'lang' => $user['lang'] ?? 'ru',
            'profile_visibility' => $user['profile_visibility'] ?? 'public',
            'media_visibility' => $user['media_visibility'] ?? 'public',
            'allow_friend_requests' => (int)($user['allow_friend_requests'] ?? 1),
            'notif_prefs' => $user['notif_prefs'] ?? null,
            'created_at' => $user['created_at'],
            'friend_code' => $user['friend_code'] ?? '',
        ] : null,
        'csrf_token' => generateCsrfToken(),
    ];
}
