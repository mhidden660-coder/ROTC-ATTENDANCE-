<?php
require __DIR__ . '/config.php';
require_once __DIR__ . '/search.php';
$user = require_login('admin');

$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

function text_field($b, $key) {
    return trim(isset($b[$key]) ? (string)$b[$key] : '');
}

function cadet_fields($b, $creating) {
    $f = [];
    $f['student_id'] = text_field($b, 'student_id');
    $f['first_name'] = text_field($b, 'first_name');
    $f['last_name'] = text_field($b, 'last_name');
    $f['course'] = text_field($b, 'course');
    $f['contact_no'] = text_field($b, 'contact_no');
    $f['address'] = text_field($b, 'address');
    $f['email'] = text_field($b, 'email');
    $f['facebook'] = normalize_facebook_profile(text_field($b, 'facebook'));
    $f['photo_data'] = isset($b['photo_data']) ? (string)$b['photo_data'] : '';
    $f['year_level'] = (int)(isset($b['year_level']) ? $b['year_level'] : 0);

    if ($f['first_name'] === '' || $f['last_name'] === '' || $f['course'] === '') {
        fail('Please fill in all required fields.');
    }
    if ($creating && !preg_match('/^[A-Za-z0-9\-]{3,30}$/', $f['student_id'])) {
        fail('Student ID may only contain letters, numbers and dashes (3 to 30 characters).');
    }
    if ($f['year_level'] < 1 || $f['year_level'] > 6) {
        fail('Year level must be from 1 to 6.');
    }
    if ($f['contact_no'] !== '' && !preg_match('/^[0-9+\-\s]{7,20}$/', $f['contact_no'])) {
        fail('Contact number is not valid.');
    }
    if ($f['email'] !== '' && !filter_var($f['email'], FILTER_VALIDATE_EMAIL)) {
        fail('Email address is not valid.');
    }
    if (strlen($f['address']) > 255 || strlen($f['email']) > 120 || strlen((string)$f['facebook']) > 255) {
        fail('Address, email, or Facebook field is too long.');
    }
    $pid = isset($b['platoon_id']) ? $b['platoon_id'] : '';
    $f['platoon_id'] = ($pid === '' || $pid === null) ? null : (int)$pid;
    if ($f['platoon_id'] !== null) {
        $chk = db()->prepare('SELECT 1 FROM platoons WHERE platoon_id = :p AND is_active=1');
        $chk->execute([':p' => $f['platoon_id']]);
        if (!$chk->fetch()) {
            fail('Selected platoon does not exist.');
        }
    }
    $f['contact_no'] = $f['contact_no'] === '' ? null : $f['contact_no'];
    $f['address'] = $f['address'] === '' ? null : $f['address'];
    $f['email'] = $f['email'] === '' ? null : $f['email'];
    $f['facebook'] = $f['facebook'] === '' ? null : $f['facebook'];
    return $f;
}

if ($method === 'POST' && ($_GET['action'] ?? '') === 'reset-login') {
    if ($id <= 0) {
        fail('Missing cadet id.');
    }
    $account = $pdo->prepare(
        "SELECT c.cadet_id, c.student_id, u.user_id
         FROM cadets c INNER JOIN users u ON u.cadet_id = c.cadet_id AND u.role = 'cadet'
         WHERE c.cadet_id = :id LIMIT 1"
    );
    $account->execute([':id' => $id]);
    $row = $account->fetch();
    if (!$row) {
        fail('The cadet login account could not be found.', 404);
    }

    $temporaryPassword = 'ROTC-' . strtoupper(bin2hex(random_bytes(4)));
    $pdo->prepare(
        "UPDATE users SET password_hash = :hash, must_change_password = 1, locked_until = NULL WHERE user_id = :uid AND role = 'cadet'"
    )->execute([
        ':hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
        ':uid' => (int)$row['user_id'],
    ]);
    audit_event('cadet_login_reset', 'user', (int)$row['user_id'], ['cadet_id' => $id]);
    respond([
        'success' => true,
        'message' => 'Login reset. Give the temporary password to the cadet through a private channel. It must be changed at first sign in.',
        'temporary_password' => $temporaryPassword,
    ]);
}


if ($method === 'POST' && in_array(($_GET['action'] ?? ''), ['restore','account-status'], true)) {
    if ($id <= 0) fail('Missing cadet ID.');
    $action = (string)$_GET['action'];
    if ($action === 'restore') {
        $exists=$pdo->prepare('SELECT cadet_id FROM cadets WHERE cadet_id=:id'); $exists->execute([':id'=>$id]);
        if (!$exists->fetchColumn()) fail('Cadet record not found.',404);
        $pdo->prepare('UPDATE cadets SET is_archived=0,archived_at=NULL,archive_reason=NULL WHERE cadet_id=:id')->execute([':id'=>$id]);
        $pdo->prepare("UPDATE users SET is_active=1 WHERE cadet_id=:id AND role='cadet'")->execute([':id'=>$id]);
        audit_event('cadet_restored','cadet',$id);
        respond(['success'=>true,'message'=>'Cadet record and linked login restored.']);
    }
    $b=body();
    $active=!empty($b['is_active'])?1:0;
    $eligible=$pdo->prepare('SELECT cadet_id FROM cadets WHERE cadet_id=:id AND is_archived=0'); $eligible->execute([':id'=>$id]);
    if (!$eligible->fetchColumn()) fail('Restore this cadet before changing login access.',409);
    $pdo->prepare("UPDATE users SET is_active=:active,locked_until=NULL WHERE cadet_id=:id AND role='cadet'")->execute([':active'=>$active,':id'=>$id]);
    audit_event($active?'cadet_account_activated':'cadet_account_deactivated','cadet',$id);
    respond(['success'=>true,'message'=>$active?'Cadet login activated.':'Cadet login deactivated.']);
}

if ($method === 'GET') {
    $sql = "SELECT c.cadet_id, c.student_id, c.first_name, c.last_name, c.course, c.year_level, c.contact_no,
                   c.address, c.email, c.facebook, c.photo_path, c.platoon_id, c.qr_code, c.is_archived, c.archived_at, c.archive_reason, p.platoon_name, u.is_active
            FROM cadets c LEFT JOIN platoons p ON p.platoon_id = c.platoon_id LEFT JOIN users u ON u.cadet_id=c.cadet_id AND u.role='cadet' WHERE 1 = 1";
    $params = [];
    if (empty($_GET['include_archived']) || $_GET['include_archived'] !== '1') $sql .= ' AND c.is_archived=0';
    [$sql, $params] = append_cadet_search_filter($sql, $params, $_GET['q'] ?? '');
    if (!empty($_GET['platoon_id'])) {
        $sql .= ' AND c.platoon_id = :pid';
        $params[':pid'] = (int)$_GET['platoon_id'];
    }
    $sql .= ' ORDER BY c.last_name, c.first_name';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    respond(['success' => true, 'data' => $st->fetchAll()]);
}

if ($method === 'POST' && ($_GET['action'] ?? '') === 'bulk-import') {
    $b = body();
    $rows = $b['rows'] ?? [];
    if (!is_array($rows) || count($rows) < 1 || count($rows) > 500) fail('Choose a CSV with 1 to 500 cadet rows.');
    $prepared = [];
    $seen = [];
    foreach ($rows as $index => $row) {
        if (!is_array($row)) fail('CSV row ' . ($index + 2) . ' is invalid.');
        $f = cadet_fields($row, true);
        $sid = strtolower($f['student_id']);
        if (isset($seen[$sid])) fail('Student ID ' . $f['student_id'] . ' appears more than once in the CSV. No rows were imported.');
        $seen[$sid] = true;
        $prepared[] = $f;
    }
    $ids = array_column($prepared, 'student_id');
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $duplicateCheck = $pdo->prepare("SELECT student_id FROM cadets WHERE student_id IN ($marks)");
    $duplicateCheck->execute($ids);
    $existingIds = $duplicateCheck->fetchAll(PDO::FETCH_COLUMN);
    if ($existingIds) fail('These Student IDs are already registered: ' . implode(', ', $existingIds) . '. No rows were imported.');

    $credentials = [];
    $pdo->beginTransaction();
    try {
        foreach ($prepared as $f) {
            $temporaryPassword = 'ROTC-' . strtoupper(bin2hex(random_bytes(4)));
            $pdo->prepare('INSERT INTO cadets (student_id, first_name, last_name, course, year_level, contact_no, address, email, facebook, platoon_id, qr_code) VALUES (:s,:fn,:ln,:co,:yl,:ct,:ad,:em,:fb,:p,:qr)')
                ->execute([':s'=>$f['student_id'],':fn'=>$f['first_name'],':ln'=>$f['last_name'],':co'=>$f['course'],':yl'=>$f['year_level'],':ct'=>$f['contact_no'],':ad'=>$f['address'],':em'=>$f['email'],':fb'=>$f['facebook'],':p'=>$f['platoon_id'],':qr'=>QR_PREFIX.$f['student_id']]);
            $cadetId = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO users (username,password_hash,role,cadet_id,must_change_password,is_active) VALUES (:u,:h,'cadet',:cid,1,1)")
                ->execute([':u'=>$f['student_id'],':h'=>password_hash($temporaryPassword,PASSWORD_DEFAULT),':cid'=>$cadetId]);
            $credentials[] = ['student_id'=>$f['student_id'],'username'=>$f['student_id'],'temporary_password'=>$temporaryPassword];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit_event('cadets_bulk_imported','cadet',null,['count'=>count($credentials)]);
    respond(['success'=>true,'message'=>count($credentials).' cadet(s) imported. Download and securely distribute the one-time login credentials now.','created'=>count($credentials),'credentials'=>$credentials]);
}

if ($method === 'POST') {
    $f = cadet_fields(body(), true);
    $dup = $pdo->prepare('SELECT 1 FROM cadets WHERE student_id = :s');
    $dup->execute([':s' => $f['student_id']]);
    if ($dup->fetch()) {
        fail('That Student ID is already registered.', 409);
    }
    $temporaryPassword = 'ROTC-' . strtoupper(bin2hex(random_bytes(4)));
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'INSERT INTO cadets (student_id, first_name, last_name, course, year_level, contact_no, address, email, facebook, platoon_id, qr_code)
             VALUES (:s, :fn, :ln, :co, :yl, :ct, :ad, :em, :fb, :p, :qr)'
        )->execute([
            ':s' => $f['student_id'], ':fn' => $f['first_name'], ':ln' => $f['last_name'], ':co' => $f['course'],
            ':yl' => $f['year_level'], ':ct' => $f['contact_no'], ':ad' => $f['address'], ':em' => $f['email'],
            ':fb' => $f['facebook'], ':p' => $f['platoon_id'], ':qr' => QR_PREFIX . $f['student_id'],
        ]);
        $cid = (int)$pdo->lastInsertId();
        if ($f['photo_data'] !== '') {
            $photoPath = store_cadet_photo($cid, $f['photo_data']);
            $pdo->prepare('UPDATE cadets SET photo_path = :photo WHERE cadet_id = :id')->execute([':photo' => $photoPath, ':id' => $cid]);
        }
        $pdo->prepare('INSERT INTO users (username, password_hash, role, cadet_id, must_change_password, is_active) VALUES (:u, :h, :r, :c, 1, 1)')->execute([
            ':u' => $f['student_id'], ':h' => password_hash($temporaryPassword, PASSWORD_DEFAULT), ':r' => 'cadet', ':c' => $cid,
        ]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
    audit_event('cadet_created', 'cadet', $cid, ['student_id' => $f['student_id']]);
    respond(['success' => true, 'message' => 'Cadet added. A unique QR code was generated. Give the temporary password privately; it must be changed at first sign in.', 'temporary_password' => $temporaryPassword]);
}

if ($method === 'PUT') {
    if ($id <= 0) {
        fail('Missing cadet id.');
    }
    $b = body();
    $f = cadet_fields($b, false);
    $oldStmt=$pdo->prepare('SELECT platoon_id,is_archived FROM cadets WHERE cadet_id=:id');
    $oldStmt->execute([':id'=>$id]);
    $oldCadet=$oldStmt->fetch();
    if (!$oldCadet) fail('Cadet record not found.',404);
    if ((int)$oldCadet['is_archived']===1) fail('Restore this cadet before editing the active record.',409);
    $newPlatoon=$f['platoon_id'];
    $oldPlatoon=$oldCadet['platoon_id']===null?null:(int)$oldCadet['platoon_id'];
    $transferReason = '';
    if ($oldPlatoon !== $newPlatoon) {
        $transferReason=trim((string)($b['transfer_reason']??''));
        if (mb_strlen($transferReason)<5 || mb_strlen($transferReason)>255) fail('Provide a reason of 5 to 255 characters for the platoon transfer.');
    }
    $pdo->beginTransaction();
    try {
        if ($oldPlatoon !== $newPlatoon) {
            $pdo->prepare('INSERT INTO cadet_platoon_history (cadet_id,from_platoon_id,to_platoon_id,changed_by,reason) VALUES (:cid,:from,:to,:uid,:reason)')
                ->execute([':cid'=>$id,':from'=>$oldPlatoon,':to'=>$newPlatoon,':uid'=>$user['user_id'],':reason'=>$transferReason]);
        }
        $pdo->prepare(
            'UPDATE cadets SET first_name = :fn, last_name = :ln, course = :co, year_level = :yl, contact_no = :ct,
             address = :ad, email = :em, facebook = :fb, platoon_id = :p
             WHERE cadet_id = :id'
        )->execute([
            ':fn' => $f['first_name'], ':ln' => $f['last_name'], ':co' => $f['course'], ':yl' => $f['year_level'],
            ':ct' => $f['contact_no'], ':ad' => $f['address'], ':em' => $f['email'],
            ':fb' => $f['facebook'], ':p' => $f['platoon_id'], ':id' => $id,
        ]);
        if ($f['photo_data'] !== '') replace_cadet_photo($pdo, $id, $f['photo_data']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit_event('cadet_updated', 'cadet', $id, ['student_id' => $f['student_id'] ?? null]);
    respond(['success' => true, 'message' => 'Cadet updated.']);
}

if ($method === 'DELETE') {
    if ($id <= 0) fail('Missing cadet ID.');
    $b=body();
    $reason=trim((string)($b['reason']??''));
    if (mb_strlen($reason)<5 || mb_strlen($reason)>255) fail('Provide an archive reason of 5 to 255 characters.');
    $pdo->beginTransaction();
    try {
        $exists=$pdo->prepare('SELECT cadet_id FROM cadets WHERE cadet_id=:id FOR UPDATE');$exists->execute([':id'=>$id]);
        if (!$exists->fetchColumn()) fail('Cadet record not found.',404);
        $pdo->prepare('UPDATE cadets SET is_archived=1,archived_at=NOW(),archive_reason=:reason WHERE cadet_id=:id')->execute([':reason'=>$reason,':id'=>$id]);
        $pdo->prepare("UPDATE users SET is_active=0 WHERE cadet_id=:id AND role='cadet'")->execute([':id'=>$id]);
        $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
    audit_event('cadet_archived','cadet',$id,['reason'=>$reason]);
    respond(['success'=>true,'message'=>'Cadet archived. Account access is disabled and attendance history is preserved.']);
}

fail('Unsupported request.', 405);
