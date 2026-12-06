<?php
// =====================================================
// Bruno TV Control - API Backend (multiusuario)
// Usuarios, listas por usuario y varios players por usuario (MySQL)
// =====================================================

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ── Database Configuration ──────────────────────────
// Las credenciales viven en config.php (no se sube a git). Ver config.sample.php.
if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    echo json_encode(['error' => 'Falta config.php (copia config.sample.php y pon tus datos de MySQL)']);
    exit;
}
require __DIR__ . '/config.php';

// ── Session (cookie segura, solo HTTP) ───────────────
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('brunotv_sid');
session_set_cookie_params([
    'lifetime' => 60 * 60 * 24 * 30, // 30 días
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

// ── Helpers ──────────────────────────────────────────
function respond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function getDB(): mysqli {
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($db->connect_error) {
        respond(['error' => 'Database connection failed'], 500);
    }
    $db->set_charset('utf8mb4');
    return $db;
}

function columnExists(mysqli $db, string $table, string $column): bool {
    $res = $db->query("SHOW COLUMNS FROM `$table` LIKE '" . $db->real_escape_string($column) . "'");
    return $res && $res->num_rows > 0;
}

function indexExists(mysqli $db, string $table, string $index): bool {
    $res = $db->query("SHOW INDEX FROM `$table` WHERE Key_name = '" . $db->real_escape_string($index) . "'");
    return $res && $res->num_rows > 0;
}

function newPlayerKey(): string {
    return bin2hex(random_bytes(16));
}

// ── Auto-create / migrate tables ─────────────────────
function ensureTables(mysqli $db): void {
    $db->query("
        CREATE TABLE IF NOT EXISTS users (
            id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            email         VARCHAR(190) NOT NULL UNIQUE,
            name          VARCHAR(120) NOT NULL DEFAULT '',
            password_hash VARCHAR(255) NOT NULL,
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // Listas predefinidas: solo las ven las cuentas que ya existían antes de
    // este cambio; las cuentas nuevas empiezan sin listas ni cola.
    if (!columnExists($db, 'users', 'show_presets')) {
        $db->query("ALTER TABLE users ADD COLUMN show_presets TINYINT(1) NOT NULL DEFAULT 0");
        $db->query("UPDATE users SET show_presets = 1");
    }

    $db->query("
        CREATE TABLE IF NOT EXISTS playlists (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id     INT UNSIGNED NULL,
            name        VARCHAR(120) NOT NULL,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_user_name (user_id, name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // Migración: bases antiguas tenían playlists.name UNIQUE y sin user_id
    if (!columnExists($db, 'playlists', 'user_id')) {
        $db->query("ALTER TABLE playlists ADD COLUMN user_id INT UNSIGNED NULL AFTER id");
    }
    if (indexExists($db, 'playlists', 'name')) {
        $db->query("ALTER TABLE playlists DROP INDEX `name`");
    }
    if (!indexExists($db, 'playlists', 'uniq_user_name')) {
        $db->query("ALTER TABLE playlists ADD UNIQUE KEY uniq_user_name (user_id, name)");
    }

    $db->query("
        CREATE TABLE IF NOT EXISTS playlist_videos (
            id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            playlist_id  INT UNSIGNED NOT NULL,
            video_id     VARCHAR(20)  NOT NULL,
            title        VARCHAR(300) NOT NULL,
            channel      VARCHAR(200) DEFAULT '',
            thumbnail    VARCHAR(400) DEFAULT '',
            position     SMALLINT UNSIGNED DEFAULT 0,
            added_at     DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (playlist_id) REFERENCES playlists(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // Un player (pantalla/TV) por fila; cada usuario puede tener varios.
    // player_key es el secreto que va en el enlace del visor (player.html?k=...).
    $db->query("
        CREATE TABLE IF NOT EXISTS players (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id     INT UNSIGNED NOT NULL,
            name        VARCHAR(80)  NOT NULL,
            player_key  CHAR(32)     NOT NULL UNIQUE,
            command     VARCHAR(30)  NOT NULL DEFAULT 'IDLE',
            video_id    VARCHAR(20)  NOT NULL DEFAULT '',
            title       VARCHAR(300) NOT NULL DEFAULT '',
            thumbnail   VARCHAR(400) NOT NULL DEFAULT '',
            seek_pct    FLOAT        NOT NULL DEFAULT 0,
            volume      TINYINT      NOT NULL DEFAULT 50,
            command_id  BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status_json TEXT         NULL,
            status_at   DATETIME     NULL,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // Marca de agua (PNG) por player
    $wmColumns = [
        'wm_file'     => "VARCHAR(80) NOT NULL DEFAULT ''",
        'wm_enabled'  => "TINYINT(1) NOT NULL DEFAULT 0",
        'wm_position' => "VARCHAR(12) NOT NULL DEFAULT 'top-right'",
        'wm_size'     => "TINYINT UNSIGNED NOT NULL DEFAULT 15",
        'wm_opacity'  => "TINYINT UNSIGNED NOT NULL DEFAULT 80",
    ];
    foreach ($wmColumns as $col => $def) {
        if (!columnExists($db, 'players', $col)) {
            $db->query("ALTER TABLE players ADD COLUMN `$col` $def");
        }
    }

    // Vinculación de TVs con código corto (app de Android TV / tv.html).
    // La TV pide un código, el dueño lo escribe en el panel y la TV recibe la clave.
    $db->query("
        CREATE TABLE IF NOT EXISTS pair_codes (
            code        CHAR(6)      NOT NULL PRIMARY KEY,
            token       CHAR(32)     NOT NULL UNIQUE,
            player_id   INT UNSIGNED NULL,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
}

// ── Vinculación con código ───────────────────────────
const PAIR_TTL_SECONDS = 15 * 60;
const PAIR_ALPHABET    = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // sin 0/O ni 1/I

function newPairCode(): string {
    $out = '';
    for ($i = 0; $i < 6; $i++) {
        $out .= PAIR_ALPHABET[random_int(0, strlen(PAIR_ALPHABET) - 1)];
    }
    return $out;
}

function purgePairCodes(mysqli $db): void {
    $db->query("DELETE FROM pair_codes WHERE created_at < NOW() - INTERVAL " . PAIR_TTL_SECONDS . " SECOND");
}

// ── Marca de agua ────────────────────────────────────
const WM_DIR       = __DIR__ . '/uploads/watermarks';
const WM_URL       = 'uploads/watermarks';
const WM_MAX_BYTES = 3 * 1024 * 1024;
const WM_POSITIONS = ['top-left', 'top-right', 'bottom-left', 'bottom-right', 'center'];

function watermarkDir(): string {
    if (!is_dir(WM_DIR)) {
        @mkdir(WM_DIR, 0755, true);
    }
    // Nunca ejecutar scripts en la carpeta de subidas
    $ht = dirname(WM_DIR) . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|php[0-9])$\">\n  Require all denied\n</FilesMatch>\n");
    }
    return WM_DIR;
}

function deleteWatermarkFile(string $file): void {
    if ($file !== '' && preg_match('/^[a-f0-9]{24}\.png$/', $file)) {
        @unlink(WM_DIR . '/' . $file);
    }
}

function watermarkInfo(array $row): array {
    $file = $row['wm_file'] ?? '';
    return [
        'enabled'  => (bool)($row['wm_enabled'] ?? 0),
        'url'      => $file !== '' ? WM_URL . '/' . $file : '',
        'position' => in_array($row['wm_position'] ?? '', WM_POSITIONS, true) ? $row['wm_position'] : 'top-right',
        'size'     => (int)($row['wm_size'] ?? 15),
        'opacity'  => (int)($row['wm_opacity'] ?? 80),
    ];
}

/** Player del usuario con sesión (nunca por ?k=, la TV no puede cambiar la marca). */
function ownedPlayer(mysqli $db, int $uid, int $pid): array {
    $stmt = $db->prepare("SELECT * FROM players WHERE id = ? AND user_id = ?");
    $stmt->bind_param('ii', $pid, $uid);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) respond(['error' => 'player_not_found', 'message' => 'Player no encontrado'], 404);
    return $row;
}

// ── Auth helpers ─────────────────────────────────────
function currentUserId(): ?int {
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

function requireUser(): int {
    $uid = currentUserId();
    if (!$uid) respond(['error' => 'auth_required', 'message' => 'Inicia sesión'], 401);
    return $uid;
}

function publicUser(mysqli $db, int $uid): ?array {
    $stmt = $db->prepare("SELECT id, email, name, show_presets FROM users WHERE id = ?");
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    if (!$u) return null;
    return ['id' => (int)$u['id'], 'email' => $u['email'], 'name' => $u['name'],
            'show_presets' => (bool)$u['show_presets']];
}

function listPlayers(mysqli $db, int $uid): array {
    $stmt = $db->prepare("SELECT id, name, player_key, TIMESTAMPDIFF(SECOND, status_at, NOW()) AS ping_age
                          FROM players WHERE user_id = ? ORDER BY created_at ASC, id ASC");
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($p = $res->fetch_assoc()) {
        $out[] = [
            'id'       => (int)$p['id'],
            'name'     => $p['name'],
            'key'      => $p['player_key'],
            'online'   => $p['ping_age'] !== null && (int)$p['ping_age'] < 15,
        ];
    }
    return $out;
}

function createPlayer(mysqli $db, int $uid, string $name): array {
    $key = newPlayerKey();
    $stmt = $db->prepare("INSERT INTO players (user_id, name, player_key) VALUES (?, ?, ?)");
    $stmt->bind_param('iss', $uid, $name, $key);
    $stmt->execute();
    return ['id' => (int)$db->insert_id, 'name' => $name, 'key' => $key, 'online' => false];
}

/**
 * Resuelve el player sobre el que actúa la petición:
 *  - con ?k=CLAVE (el visor/TV, no necesita sesión), o
 *  - con player_id + sesión del dueño (el panel de control).
 */
function resolvePlayerId(mysqli $db, array $body): int {
    $key = trim($_GET['k'] ?? $body['k'] ?? '');
    if ($key !== '') {
        $stmt = $db->prepare("SELECT id FROM players WHERE player_key = ?");
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) respond(['error' => 'invalid_player_key', 'message' => 'Enlace de visor no válido'], 403);
        return (int)$row['id'];
    }

    $uid = requireUser();
    $pid = intval($_GET['player_id'] ?? $body['player_id'] ?? 0);
    $stmt = $db->prepare("SELECT id FROM players WHERE id = ? AND user_id = ?");
    $stmt->bind_param('ii', $pid, $uid);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) respond(['error' => 'player_not_found', 'message' => 'Player no encontrado'], 404);
    return (int)$row['id'];
}

function playlistIdFor(mysqli $db, int $uid, string $name, bool $create): ?int {
    if ($create) {
        $stmt = $db->prepare("INSERT IGNORE INTO playlists (user_id, name) VALUES (?, ?)");
        $stmt->bind_param('is', $uid, $name);
        $stmt->execute();
    }
    $stmt = $db->prepare("SELECT id FROM playlists WHERE user_id = ? AND name = ?");
    $stmt->bind_param('is', $uid, $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (int)$row['id'] : null;
}

// ── Router ───────────────────────────────────────────
$action      = $_GET['action'] ?? $_POST['action'] ?? '';
$requestBody = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input');
    if ($raw) {
        $requestBody = json_decode($raw, true) ?? [];
    }
    if (!$action) {
        $action = $requestBody['action'] ?? '';
    }
}

// Acciones que modifican datos solo por POST
$postOnly = ['register', 'login', 'logout', 'create_player', 'rename_player', 'delete_player',
             'reset_player_key', 'create_playlist', 'delete_playlist', 'add_video', 'remove_video',
             'set_state', 'player_status', 'upload_watermark', 'set_watermark', 'delete_watermark',
             'pair_start', 'pair_claim'];
if (in_array($action, $postOnly, true) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'Method not allowed'], 405);
}

$db = getDB();
ensureTables($db);

switch ($action) {

    // ══ Cuentas ═══════════════════════════════════════

    case 'register':
        $email = strtolower(trim($requestBody['email'] ?? ''));
        $name  = trim($requestBody['name'] ?? '');
        $pass  = (string)($requestBody['password'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) respond(['error' => 'Email no válido'], 400);
        if (strlen($pass) < 8) respond(['error' => 'La contraseña debe tener al menos 8 caracteres'], 400);
        $name = mb_substr($name !== '' ? $name : explode('@', $email)[0], 0, 120);

        $hash = password_hash($pass, PASSWORD_DEFAULT);
        $stmt = $db->prepare("INSERT IGNORE INTO users (email, name, password_hash) VALUES (?, ?, ?)");
        $stmt->bind_param('sss', $email, $name, $hash);
        $stmt->execute();
        if ($stmt->affected_rows === 0) respond(['error' => 'Ya existe una cuenta con ese email'], 409);
        $uid = (int)$db->insert_id;

        // La primera cuenta hereda las listas creadas antes de existir usuarios
        $count = (int)$db->query("SELECT COUNT(*) AS c FROM users")->fetch_assoc()['c'];
        if ($count === 1) {
            $stmt = $db->prepare("UPDATE IGNORE playlists SET user_id = ? WHERE user_id IS NULL");
            $stmt->bind_param('i', $uid);
            $stmt->execute();
        }

        // Cada cuenta empieza con un player
        createPlayer($db, $uid, 'Mi TV');

        session_regenerate_id(true);
        $_SESSION['user_id'] = $uid;
        respond(['success' => true, 'user' => publicUser($db, $uid), 'players' => listPlayers($db, $uid)]);

    case 'login':
        $email = strtolower(trim($requestBody['email'] ?? ''));
        $pass  = (string)($requestBody['password'] ?? '');
        $stmt = $db->prepare("SELECT id, password_hash FROM users WHERE email = ?");
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $u = $stmt->get_result()->fetch_assoc();
        if (!$u || !password_verify($pass, $u['password_hash'])) {
            usleep(300000); // frena intentos por fuerza bruta
            respond(['error' => 'Email o contraseña incorrectos'], 401);
        }
        $uid = (int)$u['id'];
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            $hash = password_hash($pass, PASSWORD_DEFAULT);
            $stmt = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
            $stmt->bind_param('si', $hash, $uid);
            $stmt->execute();
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = $uid;
        respond(['success' => true, 'user' => publicUser($db, $uid), 'players' => listPlayers($db, $uid)]);

    case 'logout':
        $_SESSION = [];
        session_destroy();
        respond(['success' => true]);

    case 'me':
        $uid = currentUserId();
        $user = $uid ? publicUser($db, $uid) : null;
        if (!$user) respond(['success' => true, 'user' => null]);
        respond(['success' => true, 'user' => $user, 'players' => listPlayers($db, $uid)]);

    // ══ Players (pantallas) del usuario ═══════════════

    case 'list_players':
        $uid = requireUser();
        respond(['success' => true, 'players' => listPlayers($db, $uid)]);

    case 'create_player':
        $uid = requireUser();
        $name = mb_substr(trim($requestBody['name'] ?? ''), 0, 80);
        if ($name === '') respond(['error' => 'Name is required'], 400);
        $player = createPlayer($db, $uid, $name);
        respond(['success' => true, 'player' => $player, 'players' => listPlayers($db, $uid)]);

    case 'rename_player':
        $uid = requireUser();
        $pid = intval($requestBody['player_id'] ?? 0);
        $name = mb_substr(trim($requestBody['name'] ?? ''), 0, 80);
        if ($name === '') respond(['error' => 'Name is required'], 400);
        $stmt = $db->prepare("UPDATE players SET name = ? WHERE id = ? AND user_id = ?");
        $stmt->bind_param('sii', $name, $pid, $uid);
        $stmt->execute();
        respond(['success' => true, 'players' => listPlayers($db, $uid)]);

    case 'delete_player':
        $uid = requireUser();
        $pid = intval($requestBody['player_id'] ?? 0);
        $stmt = $db->prepare("SELECT wm_file FROM players WHERE id = ? AND user_id = ?");
        $stmt->bind_param('ii', $pid, $uid);
        $stmt->execute();
        $old = $stmt->get_result()->fetch_assoc();
        if ($old) deleteWatermarkFile($old['wm_file']);
        $stmt = $db->prepare("DELETE FROM players WHERE id = ? AND user_id = ?");
        $stmt->bind_param('ii', $pid, $uid);
        $stmt->execute();
        respond(['success' => true, 'players' => listPlayers($db, $uid)]);

    case 'reset_player_key':
        // Invalida el enlace anterior del visor (por si se compartió)
        $uid = requireUser();
        $pid = intval($requestBody['player_id'] ?? 0);
        $key = newPlayerKey();
        $stmt = $db->prepare("UPDATE players SET player_key = ? WHERE id = ? AND user_id = ?");
        $stmt->bind_param('sii', $key, $pid, $uid);
        $stmt->execute();
        respond(['success' => true, 'players' => listPlayers($db, $uid)]);

    // ══ Vincular una TV con código ════════════════════

    // La TV (sin sesión) pide un código para mostrar en pantalla
    case 'pair_start':
        purgePairCodes($db);
        $token = bin2hex(random_bytes(16));
        for ($i = 0; $i < 10; $i++) {
            $code = newPairCode();
            $stmt = $db->prepare("INSERT IGNORE INTO pair_codes (code, token) VALUES (?, ?)");
            $stmt->bind_param('ss', $code, $token);
            $stmt->execute();
            if ($stmt->affected_rows === 1) {
                respond(['success' => true, 'code' => $code, 'token' => $token, 'expires_in' => PAIR_TTL_SECONDS]);
            }
        }
        respond(['error' => 'No se pudo generar el código, inténtalo de nuevo'], 503);

    // La TV pregunta si ya la vincularon (con el token secreto, no con el código)
    case 'pair_poll':
        $token = preg_replace('/[^a-f0-9]/', '', $_GET['token'] ?? '');
        $stmt = $db->prepare("SELECT code, player_id, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age
                              FROM pair_codes WHERE token = ?");
        $stmt->bind_param('s', $token);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row || (int)$row['age'] > PAIR_TTL_SECONDS) {
            respond(['success' => true, 'status' => 'expired']);
        }
        if ($row['player_id'] === null) {
            respond(['success' => true, 'status' => 'pending', 'expires_in' => PAIR_TTL_SECONDS - (int)$row['age']]);
        }
        $pid = (int)$row['player_id'];
        $stmt = $db->prepare("SELECT player_key, name FROM players WHERE id = ?");
        $stmt->bind_param('i', $pid);
        $stmt->execute();
        $p = $stmt->get_result()->fetch_assoc();
        $stmt = $db->prepare("DELETE FROM pair_codes WHERE token = ?");
        $stmt->bind_param('s', $token);
        $stmt->execute();
        if (!$p) respond(['success' => true, 'status' => 'expired']);
        respond(['success' => true, 'status' => 'linked', 'key' => $p['player_key'], 'name' => $p['name']]);

    // El dueño escribe en el panel el código que ve en la TV
    case 'pair_claim':
        $uid = requireUser();
        $pid = intval($requestBody['player_id'] ?? 0);
        $player = ownedPlayer($db, $uid, $pid);
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $requestBody['code'] ?? ''));
        purgePairCodes($db);
        $stmt = $db->prepare("UPDATE pair_codes SET player_id = ? WHERE code = ? AND player_id IS NULL");
        $stmt->bind_param('is', $pid, $code);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) {
            respond(['error' => 'invalid_code', 'message' => 'Código no válido o caducado. Revisa el que aparece en la TV.'], 404);
        }
        respond(['success' => true, 'player' => ['id' => $pid, 'name' => $player['name']]]);

    // ══ Listas del usuario ════════════════════════════

    case 'get_playlists':
        $uid = requireUser();
        $playlists = [];
        $stmt = $db->prepare("SELECT id, name FROM playlists WHERE user_id = ? ORDER BY created_at ASC, id ASC");
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $vStmt = $db->prepare("SELECT video_id, title, channel, thumbnail
                               FROM playlist_videos WHERE playlist_id = ?
                               ORDER BY position ASC, added_at ASC");
        while ($row = $res->fetch_assoc()) {
            $pid = (int)$row['id'];
            $playlists[$row['name']] = [];
            $vStmt->bind_param('i', $pid);
            $vStmt->execute();
            $vRes = $vStmt->get_result();
            while ($v = $vRes->fetch_assoc()) {
                $playlists[$row['name']][] = [
                    'id'        => $v['video_id'],
                    'title'     => $v['title'],
                    'channel'   => $v['channel'],
                    'thumbnail' => $v['thumbnail'],
                ];
            }
        }
        respond(['success' => true, 'playlists' => (object)$playlists]);

    case 'create_playlist':
        $uid = requireUser();
        $name = mb_substr(trim($requestBody['name'] ?? ''), 0, 120);
        if (!$name) respond(['error' => 'Name is required']);

        $stmt = $db->prepare("INSERT IGNORE INTO playlists (user_id, name) VALUES (?, ?)");
        $stmt->bind_param('is', $uid, $name);
        $stmt->execute();

        if ($stmt->affected_rows === 0) {
            respond(['error' => 'Playlist already exists']);
        }
        respond(['success' => true, 'message' => "Playlist '$name' created"]);

    case 'delete_playlist':
        $uid = requireUser();
        $name = trim($requestBody['name'] ?? '');
        if (!$name) respond(['error' => 'Name is required']);

        $stmt = $db->prepare("DELETE FROM playlists WHERE user_id = ? AND name = ?");
        $stmt->bind_param('is', $uid, $name);
        $stmt->execute();
        respond(['success' => true]);

    case 'add_video':
        $uid = requireUser();
        $playlistName = mb_substr(trim($requestBody['playlist']  ?? ''), 0, 120);
        $videoId      = mb_substr(trim($requestBody['video_id']  ?? ''), 0, 20);
        $title        = mb_substr(trim($requestBody['title']     ?? ''), 0, 300);
        $channel      = mb_substr(trim($requestBody['channel']   ?? ''), 0, 200);
        $thumbnail    = mb_substr(trim($requestBody['thumbnail'] ?? ''), 0, 400);

        if (!$playlistName || !$videoId) {
            respond(['error' => 'playlist and video_id are required']);
        }

        $playlistId = playlistIdFor($db, $uid, $playlistName, true);

        $stmt = $db->prepare("SELECT id FROM playlist_videos WHERE playlist_id = ? AND video_id = ?");
        $stmt->bind_param('is', $playlistId, $videoId);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            respond(['error' => 'Video already in playlist']);
        }

        $stmt = $db->prepare("SELECT COALESCE(MAX(position)+1,0) AS pos FROM playlist_videos WHERE playlist_id = ?");
        $stmt->bind_param('i', $playlistId);
        $stmt->execute();
        $pos = (int)$stmt->get_result()->fetch_assoc()['pos'];

        $stmt = $db->prepare("INSERT INTO playlist_videos (playlist_id, video_id, title, channel, thumbnail, position) VALUES (?,?,?,?,?,?)");
        $stmt->bind_param('issssi', $playlistId, $videoId, $title, $channel, $thumbnail, $pos);
        $stmt->execute();
        respond(['success' => true]);

    case 'remove_video':
        $uid = requireUser();
        $playlistName = trim($requestBody['playlist'] ?? '');
        $videoId      = trim($requestBody['video_id'] ?? '');

        if (!$playlistName || !$videoId) {
            respond(['error' => 'playlist and video_id are required']);
        }

        $stmt = $db->prepare("
            DELETE pv FROM playlist_videos pv
            JOIN playlists p ON p.id = pv.playlist_id
            WHERE p.user_id = ? AND p.name = ? AND pv.video_id = ?
        ");
        $stmt->bind_param('iss', $uid, $playlistName, $videoId);
        $stmt->execute();
        respond(['success' => true]);

    // ══ Estado de reproducción (por player) ═══════════

    // El panel de control envía un comando a uno de SUS players
    case 'set_state':
        requireUser();
        $playerId  = resolvePlayerId($db, ['player_id' => $requestBody['player_id'] ?? null]);
        $command   = mb_substr(trim($requestBody['command'] ?? 'IDLE'), 0, 30);
        $videoId   = mb_substr(trim($requestBody['video_id'] ?? ''), 0, 20);
        $title     = mb_substr(trim($requestBody['title'] ?? ''), 0, 300);
        $thumbnail = mb_substr(trim($requestBody['thumbnail'] ?? ''), 0, 400);
        $seekPct   = floatval($requestBody['seek_pct'] ?? 0);
        $volume    = max(0, min(100, intval($requestBody['volume'] ?? 50)));
        $commandId = intval($requestBody['command_id'] ?? 0);

        if ($videoId) {
            $stmt = $db->prepare("UPDATE players SET command = ?, video_id = ?, title = ?, thumbnail = ?,
                                         seek_pct = ?, volume = ?, command_id = ? WHERE id = ?");
            $stmt->bind_param('ssssdiii', $command, $videoId, $title, $thumbnail, $seekPct, $volume, $commandId, $playerId);
        } else {
            // Sin datos de video: conserva el video actual del player
            $stmt = $db->prepare("UPDATE players SET command = ?, seek_pct = ?, volume = ?, command_id = ? WHERE id = ?");
            $stmt->bind_param('sdiii', $command, $seekPct, $volume, $commandId, $playerId);
        }
        $stmt->execute();
        respond(['success' => true]);

    // El visor (TV) reporta su estado de reproducción; se identifica con ?k=
    case 'player_status':
        $playerId = resolvePlayerId($db, $requestBody);
        $statusJson = json_encode($requestBody['status'] ?? []);
        $stmt = $db->prepare("UPDATE players SET status_json = ?, status_at = NOW() WHERE id = ?");
        $stmt->bind_param('si', $statusJson, $playerId);
        $stmt->execute();
        respond(['success' => true]);

    // Lo consultan el panel (player_id + sesión) y el visor (?k=)
    case 'get_state':
        $playerId = resolvePlayerId($db, $requestBody);
        $stmt = $db->prepare("SELECT *, TIMESTAMPDIFF(SECOND, status_at, NOW()) AS ping_age FROM players WHERE id = ?");
        $stmt->bind_param('i', $playerId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        respond(['success' => true, 'state' => [
            'player_name' => $row['name'],
            'command'     => $row['command'],
            'video_id'    => $row['video_id'],
            'title'       => $row['title'],
            'thumbnail'   => $row['thumbnail'],
            'seek_pct'    => (float)$row['seek_pct'],
            'volume'      => (int)$row['volume'],
            'command_id'  => (int)$row['command_id'],
            'status_json' => $row['status_json'],
            'ping_age'    => $row['ping_age'] === null ? null : (int)$row['ping_age'],
            'watermark'   => watermarkInfo($row),
        ]]);

    // ══ Marca de agua (PNG sobre el video) ════════════

    // Subida multipart: campo "file" + player_id
    case 'upload_watermark':
        $uid = requireUser();
        $row = ownedPlayer($db, $uid, intval($_POST['player_id'] ?? $_GET['player_id'] ?? 0));
        $f = $_FILES['file'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            $tooBig = $f && in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            respond(['error' => $tooBig ? 'La imagen es demasiado grande' : 'No llegó ningún archivo'], 400);
        }
        if ($f['size'] > WM_MAX_BYTES) respond(['error' => 'La imagen no puede pasar de 3 MB'], 400);
        $info = @getimagesize($f['tmp_name']);
        if (!$info || $info[2] !== IMAGETYPE_PNG) respond(['error' => 'El archivo debe ser una imagen PNG'], 400);
        if ($info[0] > 5000 || $info[1] > 5000) respond(['error' => 'La imagen es demasiado grande (máx. 5000 px)'], 400);

        $dir  = watermarkDir();
        $file = bin2hex(random_bytes(12)) . '.png';
        $dest = $dir . '/' . $file;
        $saved = false;
        // Re-codificar con GD (conserva transparencia y descarta cualquier dato extra del archivo)
        if (function_exists('imagecreatefrompng')) {
            $img = @imagecreatefrompng($f['tmp_name']);
            if ($img) {
                imagealphablending($img, false);
                imagesavealpha($img, true);
                $saved = imagepng($img, $dest, 6);
                imagedestroy($img);
            }
        }
        if (!$saved) $saved = move_uploaded_file($f['tmp_name'], $dest);
        if (!$saved) respond(['error' => 'No se pudo guardar la imagen en el servidor'], 500);
        @chmod($dest, 0644);

        deleteWatermarkFile($row['wm_file']);
        $stmt = $db->prepare("UPDATE players SET wm_file = ?, wm_enabled = 1 WHERE id = ?");
        $pid = (int)$row['id'];
        $stmt->bind_param('si', $file, $pid);
        $stmt->execute();
        $row['wm_file'] = $file;
        $row['wm_enabled'] = 1;
        respond(['success' => true, 'watermark' => watermarkInfo($row)]);

    case 'set_watermark':
        $uid = requireUser();
        $row = ownedPlayer($db, $uid, intval($requestBody['player_id'] ?? 0));
        $enabled  = !empty($requestBody['enabled']) ? 1 : 0;
        $position = in_array($requestBody['position'] ?? '', WM_POSITIONS, true) ? $requestBody['position'] : 'top-right';
        $size     = max(3, min(60, intval($requestBody['size'] ?? 15)));
        $opacity  = max(5, min(100, intval($requestBody['opacity'] ?? 80)));
        $pid = (int)$row['id'];
        $stmt = $db->prepare("UPDATE players SET wm_enabled = ?, wm_position = ?, wm_size = ?, wm_opacity = ? WHERE id = ?");
        $stmt->bind_param('isiii', $enabled, $position, $size, $opacity, $pid);
        $stmt->execute();
        $row = array_merge($row, ['wm_enabled' => $enabled, 'wm_position' => $position, 'wm_size' => $size, 'wm_opacity' => $opacity]);
        respond(['success' => true, 'watermark' => watermarkInfo($row)]);

    case 'delete_watermark':
        $uid = requireUser();
        $row = ownedPlayer($db, $uid, intval($requestBody['player_id'] ?? 0));
        deleteWatermarkFile($row['wm_file']);
        $pid = (int)$row['id'];
        $stmt = $db->prepare("UPDATE players SET wm_file = '', wm_enabled = 0 WHERE id = ?");
        $stmt->bind_param('i', $pid);
        $stmt->execute();
        $row['wm_file'] = '';
        $row['wm_enabled'] = 0;
        respond(['success' => true, 'watermark' => watermarkInfo($row)]);

    // ══ Búsqueda en YouTube (requiere sesión o clave de visor) ══

    // ── GET/POST: Server-side YouTube Search Proxy ──
    case 'search_youtube':
        if (!currentUserId()) resolvePlayerId($db, $requestBody);
        $query = urlencode($requestBody['query'] ?? $_GET['query'] ?? '');
        if (!$query) {
            echo json_encode(['success' => false, 'error' => 'Empty query']);
            break;
        }

        // Fetch YouTube search results HTML
        $context = stream_context_create([
            'http' => [
                'header' => "Accept-Language: es-ES,es;q=0.9\r\n" .
                            "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/114.0.0.0 Safari/537.36\r\n"
            ]
        ]);
        $html = @file_get_contents("https://www.youtube.com/results?search_query=$query", false, $context);

        if (!$html) {
            echo json_encode(['success' => false, 'error' => 'No se pudo conectar a YouTube']);
            break;
        }

        // Extract the ytInitialData JSON object from the page
        if (preg_match('/var ytInitialData = ({.*?});<\/script>/', $html, $matches)) {
            $data = json_decode($matches[1], true);
            $videos = [];
            
            $contents = $data['contents']['twoColumnSearchResultsRenderer']['primaryContents']['sectionListRenderer']['contents'] ?? [];
            foreach ($contents as $section) {
                $items = $section['itemSectionRenderer']['contents'] ?? [];
                foreach ($items as $item) {
                    if (isset($item['videoRenderer'])) {
                        $v = $item['videoRenderer'];
                        $videos[] = [
                            'id' => $v['videoId'] ?? '',
                            'title' => $v['title']['runs'][0]['text'] ?? '',
                            'channel' => $v['ownerText']['runs'][0]['text'] ?? '',
                            'thumbnail' => "https://img.youtube.com/vi/" . ($v['videoId'] ?? '') . "/hqdefault.jpg"
                        ];
                        if (count($videos) >= 15) break 2; // Limit to 15 results
                    }
                }
            }
            echo json_encode(['success' => true, 'data' => $videos]);
        } else {
            echo json_encode(['success' => false, 'error' => 'No se pudo leer la respuesta de YouTube']);
        }
        break;
    // ── GET/POST: Related Videos for a given video ID ──
    case 'related_videos':
        if (!currentUserId()) resolvePlayerId($db, $requestBody);
        $videoId = trim($requestBody['video_id'] ?? $_GET['video_id'] ?? '');
        $title = trim($requestBody['title'] ?? $_GET['title'] ?? '');
        
        if (!$videoId && !$title) {
            echo json_encode(['success' => false, 'error' => 'video_id or title is required']);
            break;
        }

        // Buscar en YouTube usando el título del video (o el ID si no hay título)
        $query = urlencode($title ? $title : $videoId);
        $context = stream_context_create([
            'http' => [
                'header' => "Accept-Language: es-ES,es;q=0.9\r\n" .
                            "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/114.0.0.0 Safari/537.36\r\n",
                'timeout' => 8
            ]
        ]);
        
        $html = @file_get_contents("https://www.youtube.com/results?search_query=$query", false, $context);

        if (!$html) {
            echo json_encode(['success' => false, 'error' => 'No se pudo conectar a YouTube']);
            break;
        }

        if (preg_match('/var ytInitialData = ({.*?});<\/script>/', $html, $matches)) {
            $data = json_decode($matches[1], true);
            $videos = [];
            
            $contents = $data['contents']['twoColumnSearchResultsRenderer']['primaryContents']['sectionListRenderer']['contents'] ?? [];
            foreach ($contents as $section) {
                $items = $section['itemSectionRenderer']['contents'] ?? [];
                foreach ($items as $item) {
                    if (isset($item['videoRenderer'])) {
                        $v = $item['videoRenderer'];
                        $vid = $v['videoId'] ?? '';
                        // No incluir el video que ya se está reproduciendo
                        if (!$vid || $vid === $videoId) continue;
                        
                        $videos[] = [
                            'id' => $vid,
                            'title' => $v['title']['runs'][0]['text'] ?? '',
                            'channel' => $v['ownerText']['runs'][0]['text'] ?? '',
                            'thumbnail' => "https://img.youtube.com/vi/" . $vid . "/hqdefault.jpg"
                        ];
                        if (count($videos) >= 12) break 2;
                    }
                }
            }
            echo json_encode(['success' => true, 'data' => $videos]);
        } else {
            echo json_encode(['success' => false, 'error' => 'No se pudo leer la respuesta de búsqueda de YouTube']);
        }
        break;

    default:
        respond(['error' => "Unknown action: '$action'"], 400);
}

$db->close();
