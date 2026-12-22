<?php
// Keep PHP notices/warnings out of API response bodies. Errors remain in the
// Apache/PHP log, while clients receive valid JSON diagnostics.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
if (ob_get_level() === 0) {
    ob_start();
}
// Shared settings and helper functions for every API file.
date_default_timezone_set('Asia/Manila');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
// Harden session cookies. Secure is enabled automatically when HTTPS is active.
$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
// All state-changing requests require the per-session CSRF token, including login.
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    $sentToken = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $knownToken = (string)($_SESSION['csrf_token'] ?? '');
    if ($sentToken === '' || $knownToken === '' || !hash_equals($knownToken, $sentToken)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Your session token expired. Refresh the page and try again.']);
        exit;
    }
}

// XAMPP-compatible defaults; production installs should supply ROTC_DB_* environment variables.
define('DB_HOST', getenv('ROTC_DB_HOST') ?: 'localhost');
define('DB_NAME', getenv('ROTC_DB_NAME') ?: 'rotc_attendance');
define('DB_USER', getenv('ROTC_DB_USER') ?: 'root');
define('DB_PASS', getenv('ROTC_DB_PASS') !== false ? getenv('ROTC_DB_PASS') : '');
const QR_PREFIX = 'ADSSU-ROTC-';
const GRACE_MINUTES = 15;    // scanning after start time + grace = Late

function db() {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => true,
            ]
        );
        // Use Philippine Standard Time consistently for NOW(), session windows, and audit timestamps.
        $pdo->exec("SET time_zone = '+08:00'");
    }
    return $pdo;
}

function respond($data, $code = 200) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail($message, $code = 400) {
    respond(['success' => false, 'message' => $message], $code);
}

function body() {
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

// Store only validated raster images for cadet ID cards. Files are written
// outside the API directory and never accept executable or SVG uploads.
function store_cadet_photo($cadetId, $dataUrl) {
    if (!is_string($dataUrl) || $dataUrl === '') {
        return null;
    }
    if (strlen($dataUrl) > 6500000 || !preg_match('/^data:image\/(jpeg|png|webp);base64,([A-Za-z0-9+\/\r\n=]+)$/', $dataUrl, $matches)) {
        fail('Please upload a JPG, PNG, or WEBP photo under 4 MB. Any image size is accepted; the app creates the square crop.');
    }
    $binary = base64_decode($matches[2], true);
    if ($binary === false || strlen($binary) > 4 * 1024 * 1024) {
        fail('The photo is too large. Please use an image under 4 MB.');
    }
    $imageInfo = @getimagesizefromstring($binary);
    if (!$imageInfo || !isset($imageInfo['mime']) || !in_array($imageInfo['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
        fail('The uploaded file is not a supported image.');
    }
    $width = (int)$imageInfo[0];
    $height = (int)$imageInfo[1];
    if ($width < 100 || $height < 100 || $width > 6000 || $height > 6000 || ($width * $height) > 20000000) {
        fail('The photo dimensions are not supported. Choose a JPG, PNG, or WEBP image within the supported size limits.');
    }
    $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$imageInfo['mime']];
    // Resolve from this API folder so the same path works in XAMPP and in a
    // project installed under a subfolder such as /rotc.
    $uploadDir = __DIR__ . '/../uploads/cadet-photos';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        fail('Could not create rotc/uploads/cadet-photos. Make sure the Apache user can write to the rotc/uploads folder.');
    }
    if (!is_writable($uploadDir)) {
        fail('The folder rotc/uploads/cadet-photos is not writable by Apache. In Windows, check the folder Security permissions and allow Modify for your Windows user / Apache process.');
    }
    $filename = 'cadet_' . (int)$cadetId . '_' . bin2hex(random_bytes(6)) . '.' . $extension;
    $target = $uploadDir . '/' . $filename;
    $written = @file_put_contents($target, $binary, LOCK_EX);
    clearstatcache(true, $target);
    if ($written === false || !is_file($target) || (int)filesize($target) !== strlen($binary)) {
        fail('The server could not finish writing the ID photo into rotc/uploads/cadet-photos. Check disk space and folder permissions.');
    }
    $savedInfo = @getimagesize($target);
    if (!$savedInfo || !in_array($savedInfo['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
        @unlink($target);
        fail('The server wrote a file, but it could not verify it as a valid JPG, PNG, or WEBP image. Please choose another photo.');
    }
    // Do not remove the previous photo here. The database must point to the
    // new verified file first. replace_cadet_photo() performs cleanup only
    // after the database update has committed successfully.
    return 'uploads/cadet-photos/' . $filename;
}

/**
 * Delete one photo only when its relative path belongs to this cadet and
 * resolves directly inside uploads/cadet-photos.
 */
function delete_cadet_photo_file($cadetId, $relativePath) {
    $cadetId = (int)$cadetId;
    if ($cadetId <= 0 || !is_string($relativePath)) {
        return false;
    }

    $pattern = '#^uploads/cadet-photos/cadet_' . preg_quote((string)$cadetId, '#') . '(?:_[a-f0-9]{12})?\.(?:jpg|png|webp)$#i';
    $relativePath = str_replace('\\', '/', $relativePath);
    if (!preg_match($pattern, $relativePath)) {
        return false;
    }

    $uploadDir = realpath(__DIR__ . '/../uploads/cadet-photos');
    if ($uploadDir === false) {
        return false;
    }

    $diskPath = realpath($uploadDir . DIRECTORY_SEPARATOR . basename($relativePath));
    if ($diskPath === false || dirname($diskPath) !== $uploadDir || !is_file($diskPath)) {
        return false;
    }

    return @unlink($diskPath);
}

/**
 * Remove obsolete current/legacy/orphaned files for one cadet while keeping
 * the path that is currently saved in MySQL.
 */
function delete_obsolete_cadet_photos($cadetId, $keepRelativePath = null) {
    $cadetId = (int)$cadetId;
    if ($cadetId <= 0) {
        return;
    }

    $uploadDir = __DIR__ . '/../uploads/cadet-photos';
    if (!is_dir($uploadDir)) {
        return;
    }

    $keepRelativePath = is_string($keepRelativePath)
        ? str_replace('\\', '/', $keepRelativePath)
        : '';

    $files = [];
    foreach (['jpg', 'png', 'webp'] as $extension) {
        $files = array_merge(
            $files,
            glob($uploadDir . '/cadet_' . $cadetId . '.' . $extension) ?: [],
            glob($uploadDir . '/cadet_' . $cadetId . '_*.' . $extension) ?: []
        );
    }

    foreach (array_unique($files) as $file) {
        $relative = 'uploads/cadet-photos/' . basename($file);
        if ($relative !== $keepRelativePath) {
            delete_cadet_photo_file($cadetId, $relative);
        }
    }
}

/**
 * Replace a cadet photo safely. The new unique file is written and verified,
 * the database path is updated in a transaction, and only then are all old
 * photos for that cadet deleted. Failed updates keep the previous photo.
 */
function replace_cadet_photo(PDO $pdo, $cadetId, $dataUrl) {
    $cadetId = (int)$cadetId;
    if ($cadetId <= 0) {
        fail('Invalid cadet ID.', 400);
    }

    $exists = $pdo->prepare('SELECT photo_path FROM cadets WHERE cadet_id = :id LIMIT 1');
    $exists->execute([':id' => $cadetId]);
    $oldPath = $exists->fetchColumn();
    if ($oldPath === false) {
        fail('Cadet record not found.', 404);
    }

    $newPath = store_cadet_photo($cadetId, $dataUrl);
    if (!is_string($newPath) || $newPath === '') {
        fail('The server did not create a new ID photo. Please try again.', 500);
    }

    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE cadets SET photo_path = :photo WHERE cadet_id = :id');
        $update->execute([':photo' => $newPath, ':id' => $cadetId]);

        $verify = $pdo->prepare('SELECT photo_path FROM cadets WHERE cadet_id = :id LIMIT 1');
        $verify->execute([':id' => $cadetId]);
        $savedPath = $verify->fetchColumn();
        if (!is_string($savedPath) || !hash_equals($newPath, $savedPath)) {
            throw new RuntimeException('MySQL did not save the new ID photo path. The previous photo was kept.');
        }

        $diskPath = __DIR__ . '/../' . $newPath;
        clearstatcache(true, $diskPath);
        if (!is_file($diskPath) || !is_readable($diskPath) || (int)filesize($diskPath) < 100) {
            throw new RuntimeException('The new ID photo could not be read from the server. The previous photo was kept.');
        }

        $imageInfo = @getimagesize($diskPath);
        if (!$imageInfo || !in_array($imageInfo['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new RuntimeException('The new ID photo failed image verification. The previous photo was kept.');
        }

        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        delete_cadet_photo_file($cadetId, $newPath);
        throw $error;
    }

    // Cleanup happens only after the new path is committed and verified.
    // This removes older unique filenames left behind by previous versions.
    delete_obsolete_cadet_photos($cadetId, $newPath);

    return $newPath;
}

function require_login($role = null, $allowPasswordChange = false) {
    if (empty($_SESSION['user'])) {
        fail('Please log in first.', 401);
    }
    // Re-check the account on every authenticated API request so an Admin
    // deactivation or temporary lock takes effect without waiting for logout.
    $accountCheck = db()->prepare('SELECT is_active, locked_until FROM users WHERE user_id = :uid LIMIT 1');
    $accountCheck->execute([':uid' => (int)$_SESSION['user']['user_id']]);
    $account = $accountCheck->fetch();
    if (!$account || !(int)$account['is_active']) {
        $_SESSION = [];
        session_regenerate_id(true);
        fail('This account is inactive. Contact Admin / S1 Personnel.', 403);
    }
    if (!empty($account['locked_until']) && strtotime($account['locked_until']) > time()) {
        fail('This account is temporarily locked after unsuccessful sign-in attempts. Please try again later.', 423);
    }
    if ($role !== null && $_SESSION['user']['role'] !== $role) {
        fail('You do not have access to this page.', 403);
    }
    if (!empty($_SESSION['user']['must_change_password']) && !$allowPasswordChange) {
        fail('Change your temporary password before using the system.', 403);
    }
    return $_SESSION['user'];
}

function normalize_facebook_profile($value) {
    $value = trim((string)$value);
    if ($value === '') return null;
    if (preg_match('/\s/', $value)) {
        fail('Enter a Facebook profile URL or username without spaces.');
    }
    if (!preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $value)) {
        if (preg_match('/^(?:www\.|m\.)?(?:facebook\.com|fb\.com|fb\.me)\//i', $value)) {
            $value = 'https://' . $value;
        } elseif (preg_match('/^[A-Za-z0-9.]{3,100}$/', $value)) {
            $value = 'https://www.facebook.com/' . rawurlencode($value);
        } else {
            fail('Enter a valid Facebook profile URL or username.');
        }
    }
    $parts = parse_url($value);
    $host = strtolower((string)($parts['host'] ?? ''));
    $allowedHosts = ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.com', 'www.fb.com', 'fb.me'];
    if (!in_array($host, $allowedHosts, true) || empty($parts['path']) || isset($parts['user']) || isset($parts['pass'])) {
        fail('Facebook must be a valid facebook.com, fb.com, or fb.me profile link.');
    }
    $path = '/' . ltrim((string)$parts['path'], '/');
    if (strlen($path) > 200) fail('Facebook profile link is too long.');
    $query = '';
    if (strtolower($path) === '/profile.php' && !empty($parts['query'])) {
        parse_str($parts['query'], $params);
        if (!empty($params['id']) && preg_match('/^[0-9]{5,30}$/', (string)$params['id'])) {
            $query = '?id=' . rawurlencode((string)$params['id']);
        }
    }
    return 'https://www.facebook.com' . $path . $query;
}

function audit_event($action, $entityType, $entityId = null, $details = []) {
    try {
        $userId = isset($_SESSION['user']['user_id']) ? (int)$_SESSION['user']['user_id'] : null;
        $statement = db()->prepare(
            'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details_json, ip_address)
             VALUES (:uid, :action, :entity, :eid, :details, :ip)'
        );
        $statement->execute([
            ':uid' => $userId,
            ':action' => substr((string)$action, 0, 40),
            ':entity' => substr((string)$entityType, 0, 40),
            ':eid' => $entityId === null ? null : (int)$entityId,
            ':details' => json_encode($details, JSON_UNESCAPED_UNICODE),
            ':ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        ]);
    } catch (Throwable $e) {
        error_log('ROTC audit log failed: ' . $e->getMessage());
    }
}

function valid_date($d) {
    return is_string($d) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

function valid_time($t) {
    return is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $t);
}

set_exception_handler(function ($e) {
    if ($e instanceof PDOException) {
        $databaseMessage = $e->getMessage();
        if (stripos($databaseMessage, 'training_schedules') !== false
            && (stripos($databaseMessage, '42S02') !== false || stripos($databaseMessage, '1146') !== false)) {
            fail('The rotc_attendance database is missing the training_schedules table. The final database.sql contains the complete schema but is for fresh installations only and will recreate application tables. Do not import it over existing records. Back up the database and have the schema repaired safely before continuing.', 500);
        }
        fail('Database error. Check that MySQL is running in XAMPP and that the final database.sql schema has been installed. (' . $databaseMessage . ')', 500);
    }
    fail('Server error: ' . $e->getMessage(), 500);
});


// Convert runtime fatal errors into a controlled JSON response for the browser.
register_shutdown_function(function () {
    $error = error_get_last();
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!$error || !in_array($error['type'], $fatalTypes, true)) {
        return;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'success' => false,
            'message' => 'A PHP fatal error interrupted this request. Check the Apache error log in XAMPP for the exact file and line.'
        ], JSON_UNESCAPED_UNICODE);
    }
});
