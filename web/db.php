<?php
// CATio — подключение к БД + автосоздание таблиц
define('DB_HOST', 'localhost');
define('DB_NAME', 'itch_steam_local');
define('DB_USER', 'root');
define('DB_PASS', '');

// Добавляет колонку в таблицу, если её ещё нет (авто-миграция старых БД)
function ensureColumn(PDO $pdo, string $table, string $column, string $definition) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([DB_NAME, $table, $column]);
    if ($stmt->fetchColumn() == 0) {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
}

function getDB() {
    static $pdo = null;
    if ($pdo) return $pdo;

    try {
        // Подключаемся без выбора БД сначала
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';charset=utf8mb4',
            DB_USER, DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );

        // Создаём БД если нет
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `" . DB_NAME . "`");

        // Версия схемы: при совпадении пропускаем десятки ensureColumn / INFORMATION_SCHEMA
        // (на каждый новый PHP-воркер это экономит сотни мс). Бамп при новых миграциях.
        if (!defined('CATIO_SCHEMA_VERSION')) {
            define('CATIO_SCHEMA_VERSION', 5);
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS catio_meta (
                k VARCHAR(64) NOT NULL PRIMARY KEY,
                v VARCHAR(255) NOT NULL DEFAULT '',
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $curVer = $pdo->query("SELECT v FROM catio_meta WHERE k = 'schema_version' LIMIT 1")->fetchColumn();
            if ($curVer !== false && (int)$curVer >= (int)CATIO_SCHEMA_VERSION) {
                return $pdo;
            }
        } catch (Throwable $e) {
            // таблица meta ещё не доступна — идём полным путём миграций
        }

        // === АВТОСОЗДАНИЕ ТАБЛИЦ ===

        // Пользователи
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(32) NOT NULL UNIQUE,
            email VARCHAR(255) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role ENUM('admin','developer','user') NOT NULL DEFAULT 'user',
            balance INT NOT NULL DEFAULT 0,
            avatar VARCHAR(10) NOT NULL DEFAULT '',
            avatar_color VARCHAR(7) NOT NULL DEFAULT 'var(--rust)',
            banner_url VARCHAR(512) NOT NULL DEFAULT '',
            karma INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_email (email),
            INDEX idx_username (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Авто-миграция новых полей профиля
        ensureColumn($pdo, 'users', 'banner_url', "VARCHAR(512) NOT NULL DEFAULT ''");
        ensureColumn($pdo, 'users', 'karma', "INT NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'users', 'avatar_url', "VARCHAR(512) NOT NULL DEFAULT ''");
        ensureColumn($pdo, 'users', 'banner_pos', "VARCHAR(32) NOT NULL DEFAULT '50% 50%'");
        ensureColumn($pdo, 'users', 'banner_zoom', "DECIMAL(4,2) NOT NULL DEFAULT 1.00");
        ensureColumn($pdo, 'users', 'friend_code', "VARCHAR(8) NOT NULL DEFAULT ''");
        try {
            $pdo->exec("CREATE UNIQUE INDEX idx_users_friend_code ON users (friend_code)");
        } catch (Throwable $e) { /* already exists or empty duplicates */ }

        // Сессии
        // ВАЖНО: expires_at — TIMESTAMP NULL. Явный NOT NULL без DEFAULT даёт
        // неявный дефолт '0000-00-00 00:00:00', который запрещён NO_ZERO_DATE (ERROR 1067).
        $createSessions = function () use ($pdo) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS sessions (
                id VARCHAR(64) PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                ip VARCHAR(45) NOT NULL,
                user_agent VARCHAR(255) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                expires_at TIMESTAMP NULL DEFAULT NULL,
                INDEX idx_user_id (user_id),
                INDEX idx_expires (expires_at),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        };
        $createSessions();

        // Если таблица досталась от старой схемы и id не VARCHAR(64) — токен сессии
        // записывается обрезанным/не тем, и вход «не держится»: кука есть, а строки в базе нет.
        // Пересоздаём таблицу (сессии — расходник, всех просто разлогинит).
        $idCol = $pdo->query("SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sessions' AND COLUMN_NAME = 'id'")->fetch();
        if ($idCol && !(strtolower($idCol['DATA_TYPE']) === 'varchar' && (int)$idCol['CHARACTER_MAXIMUM_LENGTH'] === 64)) {
            $pdo->exec("DROP TABLE sessions");
            $createSessions();
        }

        // Игры и ассет-паки (category: game | asset)
        $pdo->exec("CREATE TABLE IF NOT EXISTS games (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            slug VARCHAR(255) NOT NULL DEFAULT '',
            short_description VARCHAR(512) DEFAULT NULL,
            description TEXT,
            developer VARCHAR(255) NOT NULL DEFAULT '',
            developer_name VARCHAR(128) DEFAULT NULL,
            price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            category ENUM('game','asset') NOT NULL DEFAULT 'game',
            genre VARCHAR(100) NOT NULL DEFAULT '',
            tags VARCHAR(512) DEFAULT NULL,
            cover VARCHAR(255) NOT NULL DEFAULT '',
            cover_url VARCHAR(512) DEFAULT NULL,
            cover_emoji VARCHAR(8) NOT NULL DEFAULT '🎮',
            cover_color VARCHAR(7) NOT NULL DEFAULT 'var(--rust)',
            rating DECIMAL(3,1) NOT NULL DEFAULT 0.0,
            download_count INT UNSIGNED NOT NULL DEFAULT 0,
            is_published TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_genre (genre),
            INDEX idx_price (price),
            INDEX idx_category (category),
            INDEX idx_published (is_published)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Авто-миграция: если таблица users уже существовала в старой схеме
        // (например, из database/schema.sql) — доводим её до актуального набора колонок.
        ensureColumn($pdo, 'users', 'role', "ENUM('admin','developer','user') NOT NULL DEFAULT 'user'");
        ensureColumn($pdo, 'users', 'balance', "INT NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'users', 'avatar', "VARCHAR(10) NOT NULL DEFAULT ''");
        ensureColumn($pdo, 'users', 'avatar_color', "VARCHAR(7) NOT NULL DEFAULT 'var(--rust)'");

        // Сессии: в старой схеме таблицы не было вообще — CREATE выше создаст новую.
        ensureColumn($pdo, 'sessions', 'ip', "VARCHAR(45) NOT NULL DEFAULT ''");
        ensureColumn($pdo, 'sessions', 'user_agent', "VARCHAR(255) NOT NULL DEFAULT ''");
        ensureColumn($pdo, 'sessions', 'expires_at', "TIMESTAMP NULL DEFAULT NULL");

        // Авто-миграция games
        ensureColumn($pdo, 'games', 'slug', "VARCHAR(255) NOT NULL DEFAULT ''");
        ensureColumn($pdo, 'games', 'short_description', "VARCHAR(512) DEFAULT NULL");
        ensureColumn($pdo, 'games', 'developer_name', "VARCHAR(128) DEFAULT NULL");
        ensureColumn($pdo, 'games', 'category', "ENUM('game','asset') NOT NULL DEFAULT 'game'");
        ensureColumn($pdo, 'games', 'tags', "VARCHAR(512) DEFAULT NULL");
        ensureColumn($pdo, 'games', 'cover_url', "VARCHAR(512) DEFAULT NULL");
        ensureColumn($pdo, 'games', 'cover_emoji', "VARCHAR(8) NOT NULL DEFAULT '🎮'");
        ensureColumn($pdo, 'games', 'cover_color', "VARCHAR(7) NOT NULL DEFAULT 'var(--rust)'");
        ensureColumn($pdo, 'games', 'download_count', "INT UNSIGNED NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'games', 'is_published', "TINYINT(1) NOT NULL DEFAULT 1");
        ensureColumn($pdo, 'games', 'updated_at', "TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");

        // Библиотека пользователя (купленные/полученные игры и ассеты)
        $pdo->exec("CREATE TABLE IF NOT EXISTS library (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            game_id INT UNSIGNED NOT NULL,
            added_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            last_played TIMESTAMP NULL DEFAULT NULL,
            playtime_minutes INT UNSIGNED NOT NULL DEFAULT 0,
            is_pinned TINYINT(1) NOT NULL DEFAULT 0,
            pinned_order INT NOT NULL DEFAULT 0,
            UNIQUE KEY uniq_user_game (user_id, game_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        ensureColumn($pdo, 'library', 'last_played', "TIMESTAMP NULL DEFAULT NULL");
        ensureColumn($pdo, 'library', 'playtime_minutes', "INT UNSIGNED NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'library', 'is_pinned', "TINYINT(1) NOT NULL DEFAULT 0");
        
        ensureColumn($pdo, 'library', 'pinned_order', "INT NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'library', 'is_liked', "TINYINT(1) NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'library', 'ach_unlocked', "INT UNSIGNED NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'library', 'ach_total', "INT UNSIGNED NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'games', 'steam_appid', "INT UNSIGNED NULL DEFAULT NULL");
        ensureColumn($pdo, 'games', 'ach_count', "INT UNSIGNED NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'games', 'logo_url', "VARCHAR(512) NULL");
        $pdo->exec("CREATE TABLE IF NOT EXISTS game_achievements (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            game_id INT UNSIGNED NOT NULL,
            api_name VARCHAR(128) NOT NULL,
            display_name VARCHAR(255) NOT NULL DEFAULT '',
            description VARCHAR(512) NOT NULL DEFAULT '',
            icon_url VARCHAR(512) NOT NULL DEFAULT '',
            icon_gray_url VARCHAR(512) NOT NULL DEFAULT '',
            percent DECIMAL(6,2) NOT NULL DEFAULT 0,
            is_hidden TINYINT(1) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_game_api (game_id, api_name),
            KEY idx_ga_game (game_id),
            CONSTRAINT fk_ga_game FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        try { $pdo->exec("CREATE INDEX idx_games_steam_appid ON games (steam_appid)"); } catch (Throwable $e) {}
        ensureColumn($pdo, 'library', 'liked_at', "TIMESTAMP NULL DEFAULT NULL");

        // Ban fields
        ensureColumn($pdo, 'users', 'is_banned', "TINYINT(1) NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'users', 'ban_reason', "VARCHAR(512) NOT NULL DEFAULT ''");
        ensureColumn($pdo, 'users', 'banned_at', "TIMESTAMP NULL DEFAULT NULL");
        ensureColumn($pdo, 'users', 'banned_until', "TIMESTAMP NULL DEFAULT NULL");
        ensureColumn($pdo, 'users', 'banned_by', "INT UNSIGNED NULL DEFAULT NULL");
        ensureColumn($pdo, 'users', 'show_unban_notice', "TINYINT(1) NOT NULL DEFAULT 0");

        // Друзья
        $pdo->exec("CREATE TABLE IF NOT EXISTS friendships (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            friend_id INT UNSIGNED NOT NULL,
            status ENUM('pending','accepted','blocked') NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_pair (user_id, friend_id),
            INDEX idx_friend (friend_id),
            INDEX idx_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");


        // Сборки игр (файлы для скачивания)
        $pdo->exec("CREATE TABLE IF NOT EXISTS game_builds (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            game_id INT UNSIGNED NOT NULL,
            platform ENUM('windows','linux','mac','web') NOT NULL DEFAULT 'windows',
            version VARCHAR(32) NOT NULL DEFAULT '1.0',
            file_url VARCHAR(512) NOT NULL,
            file_size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_game (game_id),
            FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Колонки сборок, которые раньше дописывал api/submit.php
        ensureColumn($pdo, 'game_builds', 'status', "VARCHAR(16) NOT NULL DEFAULT 'published'");
        ensureColumn($pdo, 'game_builds', 'submitted_by', "INT UNSIGNED NULL DEFAULT NULL");
        ensureColumn($pdo, 'game_builds', 'changelog', "TEXT NULL");
        ensureColumn($pdo, 'game_builds', 'file_name', "VARCHAR(255) NOT NULL DEFAULT ''");
        // version в старых схемах мог быть короче — расширяем мягко через ensure не всегда возможно для MODIFY;
        // status/file_name достаточно для publish pipeline.

        // Скриншоты к страницам игр (как на itch.io)
        $pdo->exec("CREATE TABLE IF NOT EXISTS game_screenshots (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            game_id INT UNSIGNED NOT NULL,
            image_url VARCHAR(512) NOT NULL,
            sort INT NOT NULL DEFAULT 0,
            INDEX idx_game (game_id),
            FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Комментарии к играм
        $pdo->exec("CREATE TABLE IF NOT EXISTS comments (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            game_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            body TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_game (game_id),
            FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Оценки игр (1-5, одна на пользователя)
        $pdo->exec("CREATE TABLE IF NOT EXISTS ratings (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            game_id INT UNSIGNED NOT NULL,
            value TINYINT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_user_game (user_id, game_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Покупки (история: сколько и когда заплатил)
        $pdo->exec("CREATE TABLE IF NOT EXISTS purchases (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            game_id INT UNSIGNED NOT NULL,
            price_paid DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user (user_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");


        // Друзья
        $pdo->exec("CREATE TABLE IF NOT EXISTS friendships (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            friend_id INT UNSIGNED NOT NULL,
            status ENUM('pending','accepted','blocked') NOT NULL DEFAULT 'pending',
            requested_by INT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_pair (user_id, friend_id),
            INDEX idx_friend (friend_id),
            INDEX idx_status (status),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (friend_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        ensureColumn($pdo, 'users', 'last_seen', "TIMESTAMP NULL DEFAULT NULL");
        ensureColumn($pdo, 'users', 'is_online', "TINYINT(1) NOT NULL DEFAULT 0");


        // Личные сообщения (только между друзьями)
        $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sender_id INT UNSIGNED NOT NULL,
            receiver_id INT UNSIGNED NOT NULL,
            body TEXT NOT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pair (sender_id, receiver_id),
            INDEX idx_receiver (receiver_id, is_read),
            INDEX idx_created (created_at),
            FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (receiver_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");


        // Уведомления
        $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            type VARCHAR(32) NOT NULL,
            title VARCHAR(255) NOT NULL DEFAULT '',
            body VARCHAR(512) NOT NULL DEFAULT '',
            meta_json TEXT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user_read (user_id, is_read),
            INDEX idx_created (created_at),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        ensureColumn($pdo, 'users', 'lang', "VARCHAR(8) NOT NULL DEFAULT 'ru'");
        ensureColumn($pdo, 'users', 'profile_visibility', "ENUM('public','friends','hidden') NOT NULL DEFAULT 'public'");
        ensureColumn($pdo, 'users', 'media_visibility', "ENUM('public','friends','hidden') NOT NULL DEFAULT 'public'");
        ensureColumn($pdo, 'users', 'allow_friend_requests', "TINYINT(1) NOT NULL DEFAULT 1");
        ensureColumn($pdo, 'users', 'notif_prefs', "TEXT NULL");


        // Модерация и расширенные поля игры
        ensureColumn($pdo, 'games', 'status', "ENUM('draft','pending','published','rejected') NOT NULL DEFAULT 'published'");
        ensureColumn($pdo, 'games', 'submitted_by', "INT UNSIGNED NULL DEFAULT NULL");
        ensureColumn($pdo, 'games', 'banner_url', "VARCHAR(512) DEFAULT NULL");
        ensureColumn($pdo, 'games', 'video_url', "VARCHAR(512) DEFAULT NULL");
        ensureColumn($pdo, 'games', 'sys_req_min', "TEXT NULL");
        ensureColumn($pdo, 'games', 'sys_req_rec', "TEXT NULL");
        ensureColumn($pdo, 'games', 'controllers', "VARCHAR(64) NOT NULL DEFAULT ''");
        ensureColumn($pdo, 'games', 'languages', "TEXT NULL");
        // Было VARCHAR(255) — JSON языков обрезался на середине
        try {
            $pdo->exec("ALTER TABLE `games` MODIFY COLUMN `languages` TEXT NULL");
        } catch (Throwable $e) { /* already TEXT */ }
        ensureColumn($pdo, 'games', 'review_note', "VARCHAR(512) DEFAULT NULL");
        ensureColumn($pdo, 'games', 'is_adult', "TINYINT(1) NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'games', 'discount_percent', "TINYINT UNSIGNED NOT NULL DEFAULT 0");
        ensureColumn($pdo, 'friendships', 'requested_by', "INT UNSIGNED NULL DEFAULT NULL");

        $pdo->exec("CREATE TABLE IF NOT EXISTS game_media (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            game_id INT UNSIGNED NOT NULL,
            kind ENUM('screenshot','video') NOT NULL DEFAULT 'screenshot',
            url VARCHAR(512) NOT NULL,
            thumb_url VARCHAR(512) DEFAULT NULL,
            title VARCHAR(255) DEFAULT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_game (game_id),
            FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Авто-миграция media + иконки
        ensureColumn($pdo, 'game_media', 'thumb_url', "VARCHAR(512) DEFAULT NULL");
        ensureColumn($pdo, 'game_media', 'title', "VARCHAR(255) DEFAULT NULL");
        ensureColumn($pdo, 'games', 'icon_url', "VARCHAR(512) DEFAULT NULL");
        ensureColumn($pdo, 'games', 'video_url', "VARCHAR(512) DEFAULT NULL");

        ensureColumn($pdo, 'comments', 'parent_id', "INT UNSIGNED NULL DEFAULT NULL");
        ensureColumn($pdo, 'comments', 'likes', "INT UNSIGNED NOT NULL DEFAULT 0");

        // ===== Издательства =====
        $pdo->exec("CREATE TABLE IF NOT EXISTS publishers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            slug VARCHAR(140) NOT NULL UNIQUE,
            description TEXT NULL,
            avatar_url VARCHAR(512) NULL,
            banner_url VARCHAR(512) NULL,
            owner_id INT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_owner (owner_id),
            INDEX idx_slug (slug)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS publisher_members (
            publisher_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            role ENUM('owner','member') NOT NULL DEFAULT 'member',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (publisher_id, user_id),
            INDEX idx_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        ensureColumn($pdo, 'games', 'publisher_id', "INT UNSIGNED NULL DEFAULT NULL");
        ensureColumn($pdo, 'users', 'display_publisher_id', "INT NULL DEFAULT NULL");
        try { $pdo->exec("CREATE INDEX idx_games_publisher ON games (publisher_id)"); } catch (Throwable $e) {}

        $pdo->exec("CREATE TABLE IF NOT EXISTS publisher_subscriptions (
            publisher_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (publisher_id, user_id),
            INDEX idx_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // ===== Мастерская (Nexus-like) =====
        $pdo->exec("CREATE TABLE IF NOT EXISTS workshop_mods (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            game_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            title VARCHAR(255) NOT NULL,
            slug VARCHAR(255) NOT NULL DEFAULT '',
            short_description VARCHAR(512) DEFAULT NULL,
            description TEXT,
            about TEXT,
            install_instructions TEXT,
            features TEXT,
            dependencies TEXT,
            install_path VARCHAR(512) DEFAULT NULL,
            cover_url VARCHAR(512) DEFAULT NULL,
            banner_url VARCHAR(512) DEFAULT NULL,
            screenshots TEXT,
            file_url VARCHAR(512) DEFAULT NULL,
            file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            downloads INT UNSIGNED NOT NULL DEFAULT 0,
            likes INT UNSIGNED NOT NULL DEFAULT 0,
            views INT UNSIGNED NOT NULL DEFAULT 0,
            tags VARCHAR(512) NOT NULL DEFAULT '',
            languages VARCHAR(255) NOT NULL DEFAULT '',
            status ENUM('draft','pending','published','rejected') NOT NULL DEFAULT 'pending',
            last_download_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_wm_game (game_id),
            INDEX idx_wm_user (user_id),
            INDEX idx_wm_status_created (status, created_at),
            INDEX idx_wm_downloads (downloads),
            INDEX idx_wm_likes (likes)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // миграции колонок для уже существующих таблиц
        try {
            $cols = [
                'about' => 'TEXT',
                'install_instructions' => 'TEXT',
                'features' => 'TEXT',
                'dependencies' => 'TEXT',
                'install_path' => 'VARCHAR(512) DEFAULT NULL',
                'banner_url' => 'VARCHAR(512) DEFAULT NULL',
                'screenshots' => 'TEXT',
                'views' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            ];
            foreach ($cols as $col => $def) {
                $chk = $pdo->query("SHOW COLUMNS FROM workshop_mods LIKE " . $pdo->quote($col))->fetch();
                if (!$chk) $pdo->exec("ALTER TABLE workshop_mods ADD COLUMN `$col` $def");
            }
        } catch (Throwable $e) {}

        $pdo->exec("CREATE TABLE IF NOT EXISTS workshop_media (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            game_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            title VARCHAR(255) NOT NULL DEFAULT '',
            description TEXT,
            image_url VARCHAR(512) NOT NULL DEFAULT '',
            images TEXT,
            likes INT UNSIGNED NOT NULL DEFAULT 0,
            views INT UNSIGNED NOT NULL DEFAULT 0,
            status ENUM('draft','pending','published','rejected') NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_wmed_game (game_id),
            INDEX idx_wmed_user (user_id),
            INDEX idx_wmed_status_created (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        try {
            $cols = [
                'description' => 'TEXT',
                'images' => 'TEXT',
            ];
            foreach ($cols as $col => $def) {
                $chk = $pdo->query("SHOW COLUMNS FROM workshop_media LIKE " . $pdo->quote($col))->fetch();
                if (!$chk) $pdo->exec("ALTER TABLE workshop_media ADD COLUMN `$col` $def");
            }
        } catch (Throwable $e) {}

        $pdo->exec("CREATE TABLE IF NOT EXISTS workshop_assets (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            game_id INT UNSIGNED DEFAULT NULL,
            user_id INT UNSIGNED NOT NULL,
            title VARCHAR(255) NOT NULL,
            slug VARCHAR(255) NOT NULL DEFAULT '',
            short_description VARCHAR(512) DEFAULT NULL,
            description TEXT,
            cover_url VARCHAR(512) DEFAULT NULL,
            banner_url VARCHAR(512) DEFAULT NULL,
            screenshots TEXT,
            file_url VARCHAR(512) DEFAULT NULL,
            file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            files TEXT,
            downloads INT UNSIGNED NOT NULL DEFAULT 0,
            likes INT UNSIGNED NOT NULL DEFAULT 0,
            views INT UNSIGNED NOT NULL DEFAULT 0,
            tags VARCHAR(512) NOT NULL DEFAULT '',
            status ENUM('draft','pending','published','rejected') NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_wa_game (game_id),
            INDEX idx_wa_user (user_id),
            INDEX idx_wa_status_created (status, created_at),
            INDEX idx_wa_downloads (downloads),
            INDEX idx_wa_likes (likes)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        try {
            $cols = [
                'short_description' => 'VARCHAR(512) DEFAULT NULL',
                'banner_url' => 'VARCHAR(512) DEFAULT NULL',
                'screenshots' => 'TEXT',
                'files' => 'TEXT',
                'views' => 'INT UNSIGNED NOT NULL DEFAULT 0',
                'tags' => "VARCHAR(512) NOT NULL DEFAULT ''",
            ];
            foreach ($cols as $col => $def) {
                $chk = $pdo->query("SHOW COLUMNS FROM workshop_assets LIKE " . $pdo->quote($col))->fetch();
                if (!$chk) $pdo->exec("ALTER TABLE workshop_assets ADD COLUMN `$col` $def");
            }
        } catch (Throwable $e) {}

        $pdo->exec("CREATE TABLE IF NOT EXISTS workshop_likes (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            target_type ENUM('mod','media','asset') NOT NULL,
            target_id INT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ws_like (user_id, target_type, target_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // миграция ENUM likes: добавить asset если таблица уже была
        try {
            $pdo->exec("ALTER TABLE workshop_likes MODIFY COLUMN target_type ENUM('mod','media','asset') NOT NULL");
        } catch (Throwable $e) {}


        // ----- Performance indexes (safe to re-run) -----
        $indexes = [
            ['library', 'idx_library_user', 'user_id'],
            ['library', 'idx_library_user_game', 'user_id, game_id'],
            ['messages', 'idx_messages_receiver_read', 'receiver_id, is_read'],
            ['messages', 'idx_messages_pair', 'sender_id, receiver_id'],
            ['notifications', 'idx_notif_user_read', 'user_id, is_read'],
            ['purchases', 'idx_purchases_user', 'user_id'],
            ['comments', 'idx_comments_game', 'game_id'],
            ['ratings', 'idx_ratings_game', 'game_id'],
            ['sessions', 'idx_sessions_user', 'user_id'],
            ['sessions', 'idx_sessions_expires', 'expires_at'],
            // Очередь модерации / каталог
            ['games', 'idx_games_status', 'status'],
            ['games', 'idx_games_status_created', 'status, created_at'],
            ['game_builds', 'idx_builds_status', 'status'],
            ['game_builds', 'idx_builds_status_game', 'status, game_id'],
            ['game_media', 'idx_media_game', 'game_id'],
        ];
        foreach ($indexes as [$table, $name, $cols]) {
            try {
                $chk = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?");
                $chk->execute([DB_NAME, $table, $name]);
                if ((int)$chk->fetchColumn() === 0) {
                    $pdo->exec("CREATE INDEX `$name` ON `$table` ($cols)");
                }
            } catch (Throwable $e) { /* table may not exist yet */ }
        }

        try {
            if (!defined('CATIO_SCHEMA_VERSION')) {
                define('CATIO_SCHEMA_VERSION', 5);
            }
            $pdo->prepare("INSERT INTO catio_meta (k, v) VALUES ('schema_version', ?)
                ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([(string)(int)CATIO_SCHEMA_VERSION]);
        } catch (Throwable $e) { /* ignore */ }

        return $pdo;
    } catch (PDOException $e) {
        @error_log('CATio DB connection failed: ' . $e->getMessage());
        if (function_exists('catio_render_error')) {
            catio_render_error(503, 'db');
        }
        // fallback если helper ещё не подключён
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $isApi = (
            strpos($script, '/api/') !== false ||
            strpos($accept, 'application/json') !== false ||
            (isset($_GET['format']) && $_GET['format'] === 'json')
        );
        if ($isApi) {
            if (!headers_sent()) {
                http_response_code(503);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
            }
            die(json_encode(['ok' => false, 'error' => 'База данных недоступна'], JSON_UNESCAPED_UNICODE));
        }
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
        }
        $f = __DIR__ . '/offline.html';
        if (is_file($f)) { readfile($f); exit; }
        echo '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8"><title>503</title></head><body style="background:var(--graphite);color:var(--chrome);font-family:Segoe UI,sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;text-align:center"><div><h1 style="color:var(--chrome)">503 — кот без базы</h1><p>MySQL недоступен. Запусти его в XAMPP.</p><a href="javascript:location.reload()" style="color:var(--rust)">Обновить</a></div></body></html>';
        exit;
    }
}

/**
 * Единая точка ошибок: 404 / 503 / 500.
 * API → JSON, браузер → HTML в стиле CATio.
 * $kind: 'db' | 'notfound' | 'server' | null
 */
function catio_render_error(int $code = 500, ?string $kind = null): void {
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $isApi = (
        strpos($script, '/api/') !== false ||
        strpos($accept, 'application/json') !== false ||
        (isset($_GET['format']) && $_GET['format'] === 'json')
    );

    $messages = [
        404 => 'Страница не найдена',
        503 => 'Сервис временно недоступен',
        500 => 'Внутренняя ошибка сервера',
    ];
    if ($kind === 'db') {
        $messages[503] = 'База данных недоступна';
    }
    $msg = $messages[$code] ?? $messages[500];

    if ($isApi) {
        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }

    $map = [
        404 => '404.html',
        503 => 'offline.html',
        500 => '500.html',
    ];
    $file = __DIR__ . '/' . ($map[$code] ?? '500.html');
    if (is_file($file)) {
        readfile($file);
        exit;
    }
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8"><title>' . (int)$code . '</title></head><body style="background:var(--graphite);color:var(--chrome);font-family:Segoe UI,sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;text-align:center"><div><h1 style="color:var(--chrome)">' . (int)$code . '</h1><p>' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p></div></body></html>';
    exit;
}


// Пересчёт среднего рейтинга игры по таблице ratings.
// Если оценок ещё нет — rating в games не трогаем.
function recalcGameRating(PDO $pdo, int $gameId) {
    $stmt = $pdo->prepare("SELECT AVG(value) AS avg_v, COUNT(*) AS cnt FROM ratings WHERE game_id = ?");
    $stmt->execute([$gameId]);
    $row = $stmt->fetch();
    if ($row && (int)$row['cnt'] > 0) {
        $pdo->prepare("UPDATE games SET rating = ? WHERE id = ?")
            ->execute([round((float)$row['avg_v'], 1), $gameId]);
    }
}

