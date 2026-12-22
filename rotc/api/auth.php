<?php
require __DIR__ . '/config.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($method === 'GET' && $action === 'health') {
    db()->query('SELECT 1');
    respond(['success' => true, 'message' => 'Database connected']);
}

if ($method === 'GET' && $action === 'me') {
    respond([
        'success' => true,
        'user' => isset($_SESSION['user']) ? $_SESSION['user'] : null,
        'csrf_token' => $_SESSION['csrf_token'],
    ]);
}

if ($method === 'POST' && $action === 'logout') {
    // Rotate the session and issue a fresh CSRF token so a user can sign in
    // again without needing to reload the browser tab after logging out.
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    respond(['success' => true, 'csrf_token' => $_SESSION['csrf_token']]);
}

if ($method === 'POST' && $action === 'change-password') {
    // Any signed-in user may change only their own password.
    $user = require_login(null, true);
    $b = body();
    $currentPassword = isset($b['current_password']) ? (string)$b['current_password'] : '';
    $newPassword = isset($b['new_password']) ? (string)$b['new_password'] : '';
    $confirmPassword = isset($b['confirm_password']) ? (string)$b['confirm_password'] : '';

    if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
        fail('Enter your current password, new password, and confirmation.');
    }
    if (strlen($newPassword) < 8) {
        fail('Your new password must be at least 8 characters long.');
    }
    // PASSWORD_DEFAULT may use bcrypt, which safely handles at most 72 input bytes.
    if (strlen($newPassword) > 72) {
        fail('Your new password must not exceed 72 bytes.');
    }
    if (!hash_equals($newPassword, $confirmPassword)) {
        fail('The new password and confirmation do not match.');
    }

    $st = db()->prepare(
        'SELECT username, password_hash, role FROM users WHERE user_id = :uid LIMIT 1'
    );
    $st->execute([':uid' => (int)$user['user_id']]);
    $account = $st->fetch();
    if (!$account) {
        fail('Cadet account not found. Please sign in again.', 401);
    }

    // Older seeded cadet accounts may not have a hash until their first login.
    $hasPasswordHash = !empty($account['password_hash']);
    $currentPasswordIsValid = $hasPasswordHash
        ? password_verify($currentPassword, $account['password_hash'])
        : hash_equals((string)$account['username'], $currentPassword);
    if (!$currentPasswordIsValid) {
        fail('Your current password is incorrect.', 403);
    }

    if (hash_equals((string)$account['username'], $newPassword) || hash_equals('admin123', $newPassword)) {
        fail('Choose a password that is not your username or the default password.');
    }
    $newPasswordIsSame = $hasPasswordHash
        ? password_verify($newPassword, $account['password_hash'])
        : hash_equals((string)$account['username'], $newPassword);
    if ($newPasswordIsSame) {
        fail('Your new password must be different from your current password.');
    }

    $up = db()->prepare(
        'UPDATE users SET password_hash = :hash, must_change_password = 0 WHERE user_id = :uid'
    );
    $up->execute([
        ':hash' => password_hash($newPassword, PASSWORD_DEFAULT),
        ':uid' => (int)$user['user_id'],
    ]);

    // Rotate the session identifier after a credential change and unlock the account UI.
    session_regenerate_id(true);
    $_SESSION['user']['must_change_password'] = false;
    audit_event('password_changed', 'user', (int)$user['user_id']);
    respond(['success' => true, 'message' => 'Your password was changed successfully.']);
}

if ($method === 'POST' && $action === 'login') {
    $b = body();
    $username = trim(isset($b['username']) ? (string)$b['username'] : '');
    $password = isset($b['password']) ? (string)$b['password'] : '';
    if ($username === '' || $password === '') {
        fail('Enter your username and password.');
    }

    $clientIp = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    db()->exec('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');
    $recent = db()->prepare(
        'SELECT COUNT(*) FROM login_attempts WHERE username = :u AND ip_address = :ip
         AND success = 0 AND attempted_at >= (NOW() - INTERVAL 15 MINUTE)'
    );
    $recent->execute([':u' => $username, ':ip' => $clientIp]);
    if ((int)$recent->fetchColumn() >= 5) {
        fail('Too many failed sign-in attempts. Please wait 15 minutes before trying again.', 429);
    }

    $st = db()->prepare(
        'SELECT u.user_id, u.username, u.password_hash, u.role, u.cadet_id, u.must_change_password, u.is_active, u.locked_until, c.first_name, c.last_name
         FROM users u LEFT JOIN cadets c ON c.cadet_id = u.cadet_id
         WHERE u.username = :u'
    );
    $st->execute([':u' => $username]);
    $row = $st->fetch();
    if (!$row) {
        $log = db()->prepare('INSERT INTO login_attempts (username, ip_address, success) VALUES (:u, :ip, 0)');
        $log->execute([':u' => $username, ':ip' => $clientIp]);
        fail('Incorrect username or password.', 401);
    }
    if (!(int)$row['is_active']) {
        fail('This account is inactive. Contact Admin / S1 Personnel.', 403);
    }
    if (!empty($row['locked_until']) && strtotime($row['locked_until']) > time()) {
        fail('This account is temporarily locked. Please try again after the lockout period.', 423);
    }

    if ($row['password_hash'] === null || $row['password_hash'] === '') {
        // First login of a seeded account: accept the default password, then store a secure hash.
        $default = $row['role'] === 'admin' ? 'admin123' : $row['username'];
        if (!hash_equals($default, $password)) {
            $log = db()->prepare('INSERT INTO login_attempts (username, ip_address, success) VALUES (:u, :ip, 0)');
            $log->execute([':u' => $username, ':ip' => $clientIp]);
            $failures = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = :u AND ip_address = :ip AND success = 0 AND attempted_at >= (NOW() - INTERVAL 15 MINUTE)');
            $failures->execute([':u' => $username, ':ip' => $clientIp]);
            if ((int)$failures->fetchColumn() >= 5) {
                db()->prepare('UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE user_id = :uid')->execute([':uid' => (int)$row['user_id']]);
            }
            fail('Incorrect username or password.', 401);
        }
        $up = db()->prepare('UPDATE users SET password_hash = :h WHERE user_id = :id');
        $up->execute([':h' => password_hash($password, PASSWORD_DEFAULT), ':id' => $row['user_id']]);
    } elseif (!password_verify($password, $row['password_hash'])) {
        $log = db()->prepare('INSERT INTO login_attempts (username, ip_address, success) VALUES (:u, :ip, 0)');
        $log->execute([':u' => $username, ':ip' => $clientIp]);
        $failures = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = :u AND ip_address = :ip AND success = 0 AND attempted_at >= (NOW() - INTERVAL 15 MINUTE)');
        $failures->execute([':u' => $username, ':ip' => $clientIp]);
        if ((int)$failures->fetchColumn() >= 5) {
            db()->prepare('UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE user_id = :uid')->execute([':uid' => (int)$row['user_id']]);
        }
        fail('Incorrect username or password.', 401);
    }
    // The selected sign-in portal is checked on the server; hiding a link in the
    // interface is not an access-control boundary. The database role remains
    // the source of truth: admin means Admin / S1 Personnel, and cadet means Cadet.
    $expectedRole = strtolower(trim((string)($b['expected_role'] ?? '')));
    if ($expectedRole !== '' && !in_array($expectedRole, ['admin', 'cadet'], true)) {
        fail('Choose a valid sign-in portal.');
    }
    if ($expectedRole !== '' && $expectedRole !== $row['role']) {
        fail($row['role'] === 'admin'
            ? 'This account belongs to the Admin / S1 Personnel portal. Switch to that sign-in option.'
            : 'This account belongs to the Cadet portal. Switch to Cadet / User sign in.');
    }

    $logSuccess = db()->prepare('INSERT INTO login_attempts (username, ip_address, success) VALUES (:u, :ip, 1)');
    $logSuccess->execute([':u' => $username, ':ip' => $clientIp]);
    db()->prepare('UPDATE users SET locked_until = NULL WHERE user_id = :uid')->execute([':uid' => (int)$row['user_id']]);
    $clearRecent = db()->prepare('DELETE FROM login_attempts WHERE username = :u AND ip_address = :ip AND success = 0');
    $clearRecent->execute([':u' => $username, ':ip' => $clientIp]);

    session_regenerate_id(true);
    $_SESSION['user'] = [
        'user_id' => (int)$row['user_id'],
        'username' => $row['username'],
        'role' => $row['role'],
        'cadet_id' => $row['cadet_id'] === null ? null : (int)$row['cadet_id'],
        'name' => $row['role'] === 'admin' ? 'Admin / S1 Personnel' : $row['first_name'] . ' ' . $row['last_name'],
        'must_change_password' => !empty($row['must_change_password']),
    ];
    audit_event('login_success', 'user', (int)$row['user_id']);
    respond(['success' => true, 'user' => $_SESSION['user']]);
}

fail('Unknown request.', 404);
