<?php
require __DIR__ . '/config.php';
$user = require_login(null);
$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$id = (int)($_GET['id'] ?? 0);
$isAdmin = $user['role'] === 'admin';

// Publish scheduled notices lazily on each authenticated request, without requiring cron.
$pdo->exec("UPDATE announcements SET status='Published', updated_at=NOW() WHERE status='Scheduled' AND publish_at IS NOT NULL AND publish_at <= NOW()");

function announcement_datetime($value, $fieldName) {
    $value = trim((string)$value);
    if ($value === '') return null;
    $value = str_replace('T', ' ', $value);
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) $value .= ':00';
    $dt = DateTime::createFromFormat('Y-m-d H:i:s', $value, new DateTimeZone('Asia/Manila'));
    if (!$dt || $dt->format('Y-m-d H:i:s') !== $value) fail($fieldName . ' is not a valid date and time.');
    return $dt->format('Y-m-d H:i:s');
}

if ($method === 'GET' && !$isAdmin) {
    $cadetId = (int)$user['cadet_id'];
    $st = $pdo->prepare(
        "SELECT a.announcement_id, a.title, a.message, a.priority, a.publish_at, a.expires_at, a.created_at,
                u.username AS author,
                CASE WHEN ar.announcement_id IS NULL THEN 0 ELSE 1 END AS is_read,
                ar.read_at,
                CASE WHEN a.audience_type = 'all' THEN 'All cadets'
                     WHEN a.audience_type = 'platoons' THEN 'Your platoon'
                     ELSE 'For you' END AS audience_label
         FROM announcements a
         LEFT JOIN users u ON u.user_id = a.created_by
         LEFT JOIN announcement_reads ar ON ar.announcement_id = a.announcement_id AND ar.cadet_id = :cadet_read
         JOIN cadets c ON c.cadet_id = :cadet_join
         WHERE a.status = 'Published'
           AND (a.publish_at IS NULL OR a.publish_at <= NOW())
           AND (a.expires_at IS NULL OR a.expires_at > NOW())
           AND c.is_archived = 0
           AND (a.audience_type = 'all'
                OR (a.audience_type = 'platoons' AND EXISTS (
                    SELECT 1 FROM announcement_platoons ap WHERE ap.announcement_id = a.announcement_id AND ap.platoon_id = c.platoon_id
                ))
                OR (a.audience_type = 'cadets' AND EXISTS (
                    SELECT 1 FROM announcement_cadets ac WHERE ac.announcement_id = a.announcement_id AND ac.cadet_id = c.cadet_id
                )))
         ORDER BY FIELD(a.priority, 'Urgent','Important','Normal'), a.publish_at DESC, a.created_at DESC"
    );
    $st->execute([':cadet_read' => $cadetId, ':cadet_join' => $cadetId]);
    respond(['success' => true, 'data' => $st->fetchAll()]);
}

if ($method === 'POST' && !$isAdmin && ($_GET['action'] ?? '') === 'read') {
    if ($id <= 0) fail('Missing announcement ID.');
    $cadetId = (int)$user['cadet_id'];
    $check = $pdo->prepare(
        "SELECT a.announcement_id FROM announcements a JOIN cadets c ON c.cadet_id = :cid
         WHERE a.announcement_id = :aid AND a.status = 'Published'
           AND (a.publish_at IS NULL OR a.publish_at <= NOW()) AND (a.expires_at IS NULL OR a.expires_at > NOW())
           AND (a.audience_type = 'all'
             OR (a.audience_type = 'platoons' AND EXISTS (SELECT 1 FROM announcement_platoons ap WHERE ap.announcement_id=a.announcement_id AND ap.platoon_id=c.platoon_id))
             OR (a.audience_type = 'cadets' AND EXISTS (SELECT 1 FROM announcement_cadets ac WHERE ac.announcement_id=a.announcement_id AND ac.cadet_id=c.cadet_id)))"
    );
    $check->execute([':cid' => $cadetId, ':aid' => $id]);
    if (!$check->fetchColumn()) fail('Announcement is not available to this account.', 404);
    $pdo->prepare('INSERT IGNORE INTO announcement_reads (announcement_id, cadet_id) VALUES (:aid, :cid)')->execute([':aid' => $id, ':cid' => $cadetId]);
    respond(['success' => true, 'message' => 'Announcement marked as read.']);
}

if (!$isAdmin) fail('You do not have access to announcement management.', 403);

if ($method === 'GET') {
    if ($id > 0) {
        $st = $pdo->prepare(
            "SELECT a.*,
                    (SELECT COUNT(DISTINCT c.cadet_id) FROM cadets c
                     WHERE c.is_archived=0 AND (
                       a.audience_type='all'
                       OR (a.audience_type='platoons' AND EXISTS (SELECT 1 FROM announcement_platoons ap WHERE ap.announcement_id=a.announcement_id AND ap.platoon_id=c.platoon_id))
                       OR (a.audience_type='cadets' AND EXISTS (SELECT 1 FROM announcement_cadets ac WHERE ac.announcement_id=a.announcement_id AND ac.cadet_id=c.cadet_id))
                     )) AS recipient_count,
                    (SELECT COUNT(DISTINCT r.cadet_id) FROM announcement_reads r JOIN cadets c ON c.cadet_id=r.cadet_id
                     WHERE r.announcement_id=a.announcement_id AND c.is_archived=0 AND (
                       a.audience_type='all'
                       OR (a.audience_type='platoons' AND EXISTS (SELECT 1 FROM announcement_platoons ap WHERE ap.announcement_id=a.announcement_id AND ap.platoon_id=c.platoon_id))
                       OR (a.audience_type='cadets' AND EXISTS (SELECT 1 FROM announcement_cadets ac WHERE ac.announcement_id=a.announcement_id AND ac.cadet_id=c.cadet_id))
                     )) AS read_count,
                    (SELECT COUNT(*) FROM announcement_cadets ac WHERE ac.announcement_id = a.announcement_id) AS individual_count,
                    (SELECT COUNT(*) FROM announcement_platoons ap WHERE ap.announcement_id = a.announcement_id) AS platoon_count
             FROM announcements a WHERE a.announcement_id = :id"
        );
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        if (!$row) fail('Announcement not found.', 404);
        $p = $pdo->prepare('SELECT platoon_id FROM announcement_platoons WHERE announcement_id = :id');
        $p->execute([':id' => $id]);
        $c = $pdo->prepare('SELECT cadet_id FROM announcement_cadets WHERE announcement_id = :id');
        $c->execute([':id' => $id]);
        $row['platoon_ids'] = array_map('intval', array_column($p->fetchAll(), 'platoon_id'));
        $row['cadet_ids'] = array_map('intval', array_column($c->fetchAll(), 'cadet_id'));
        $reads = $pdo->prepare("SELECT r.read_at, c.student_id, c.first_name, c.last_name, p.platoon_name
                                FROM announcement_reads r
                                JOIN announcements a ON a.announcement_id=r.announcement_id
                                JOIN cadets c ON c.cadet_id=r.cadet_id
                                LEFT JOIN platoons p ON p.platoon_id=c.platoon_id
                                WHERE r.announcement_id=:id AND c.is_archived=0
                                  AND (a.audience_type='all'
                                    OR (a.audience_type='platoons' AND EXISTS (SELECT 1 FROM announcement_platoons ap WHERE ap.announcement_id=a.announcement_id AND ap.platoon_id=c.platoon_id))
                                    OR (a.audience_type='cadets' AND EXISTS (SELECT 1 FROM announcement_cadets ac WHERE ac.announcement_id=a.announcement_id AND ac.cadet_id=c.cadet_id)))
                                ORDER BY r.read_at DESC");
        $reads->execute([':id' => $id]);
        $row['readers'] = $reads->fetchAll();
        respond(['success' => true, 'data' => $row]);
    }
    $rows = $pdo->query(
        "SELECT a.announcement_id, a.title, a.priority, a.audience_type, a.status, a.publish_at, a.expires_at, a.created_at,
                (SELECT COUNT(DISTINCT c.cadet_id) FROM cadets c WHERE c.is_archived=0 AND (
                   a.audience_type='all'
                   OR (a.audience_type='platoons' AND EXISTS (SELECT 1 FROM announcement_platoons ap WHERE ap.announcement_id=a.announcement_id AND ap.platoon_id=c.platoon_id))
                   OR (a.audience_type='cadets' AND EXISTS (SELECT 1 FROM announcement_cadets ac WHERE ac.announcement_id=a.announcement_id AND ac.cadet_id=c.cadet_id))
                )) AS recipient_count,
                (SELECT COUNT(DISTINCT r.cadet_id) FROM announcement_reads r JOIN cadets c ON c.cadet_id=r.cadet_id WHERE r.announcement_id=a.announcement_id AND c.is_archived=0 AND (
                   a.audience_type='all'
                   OR (a.audience_type='platoons' AND EXISTS (SELECT 1 FROM announcement_platoons ap WHERE ap.announcement_id=a.announcement_id AND ap.platoon_id=c.platoon_id))
                   OR (a.audience_type='cadets' AND EXISTS (SELECT 1 FROM announcement_cadets ac WHERE ac.announcement_id=a.announcement_id AND ac.cadet_id=c.cadet_id))
                )) AS read_count,
                (SELECT COUNT(*) FROM announcement_cadets ac WHERE ac.announcement_id=a.announcement_id) AS individual_count,
                (SELECT COUNT(*) FROM announcement_platoons ap WHERE ap.announcement_id=a.announcement_id) AS platoon_count
         FROM announcements a ORDER BY a.created_at DESC LIMIT 250"
    )->fetchAll();
    respond(['success' => true, 'data' => $rows]);
}

if ($method === 'POST' && ($_GET['action'] ?? '') === 'archive') {
    if ($id <= 0) fail('Missing announcement ID.');
    $pdo->prepare("UPDATE announcements SET status='Archived', updated_by=:uid, updated_at=NOW() WHERE announcement_id=:id")
        ->execute([':uid'=>$user['user_id'], ':id'=>$id]);
    audit_event('announcement_archived', 'announcement', $id);
    respond(['success'=>true,'message'=>'Announcement archived.']);
}

if ($method === 'POST' || $method === 'PUT') {
    $b = body();
    $title = trim((string)($b['title'] ?? ''));
    $message = trim((string)($b['message'] ?? ''));
    $priority = (string)($b['priority'] ?? 'Normal');
    $audience = (string)($b['audience_type'] ?? 'all');
    $status = (string)($b['status'] ?? 'Published');
    $platoonIds = array_values(array_unique(array_filter(array_map('intval', (array)($b['platoon_ids'] ?? [])), fn($v) => $v > 0)));
    $cadetIds = array_values(array_unique(array_filter(array_map('intval', (array)($b['cadet_ids'] ?? [])), fn($v) => $v > 0)));
    $publishAt = announcement_datetime($b['publish_at'] ?? '', 'Publication date');
    $expiresAt = announcement_datetime($b['expires_at'] ?? '', 'Expiration date');

    if ($title === '' || mb_strlen($title) > 160) fail('Enter an announcement title up to 160 characters.');
    if ($message === '' || mb_strlen($message) > 10000) fail('Enter an announcement message up to 10,000 characters.');
    if (!in_array($priority, ['Normal','Important','Urgent'], true)) fail('Select a valid priority.');
    if (!in_array($audience, ['all','platoons','cadets'], true)) fail('Select a valid audience.');
    if (!in_array($status, ['Draft','Scheduled','Published'], true)) fail('Select Draft, Scheduled, or Published.');
    if ($audience === 'platoons' && !$platoonIds) fail('Select at least one platoon.');
    if ($audience === 'cadets' && !$cadetIds) fail('Select at least one cadet.');
    if ($publishAt && $expiresAt && $expiresAt <= $publishAt) fail('Expiration must be later than publication.');
    if ($status === 'Scheduled' && !$publishAt) fail('Set a publication date for a scheduled announcement.');
    if ($status === 'Published' && $publishAt && $publishAt > date('Y-m-d H:i:s')) fail('The publication date is in the future. Choose Scheduled instead.');

    if ($platoonIds) {
        $placeholders = implode(',', array_fill(0, count($platoonIds), '?'));
        $check = $pdo->prepare("SELECT COUNT(*) FROM platoons WHERE is_active=1 AND platoon_id IN ($placeholders)");
        $check->execute($platoonIds);
        if ((int)$check->fetchColumn() !== count($platoonIds)) fail('One or more selected platoons are inactive or unavailable.');
    }
    if ($cadetIds) {
        $placeholders = implode(',', array_fill(0, count($cadetIds), '?'));
        $check = $pdo->prepare("SELECT COUNT(*) FROM cadets WHERE is_archived=0 AND cadet_id IN ($placeholders)");
        $check->execute($cadetIds);
        if ((int)$check->fetchColumn() !== count($cadetIds)) fail('One or more selected cadets are inactive or unavailable.');
    }

    $pdo->beginTransaction();
    try {
        if ($method === 'POST') {
            $ins = $pdo->prepare('INSERT INTO announcements (title,message,priority,audience_type,status,publish_at,expires_at,created_by,updated_by) VALUES (:t,:m,:p,:a,:s,:pub,:exp,:uid,:uid2)');
            $ins->execute([':t'=>$title, ':m'=>$message, ':p'=>$priority, ':a'=>$audience, ':s'=>$status, ':pub'=>$publishAt, ':exp'=>$expiresAt, ':uid'=>$user['user_id'], ':uid2'=>$user['user_id']]);
            $newId = (int)$pdo->lastInsertId();
        } else {
            if ($id <= 0) fail('Missing announcement ID.');
            $exists = $pdo->prepare('SELECT status FROM announcements WHERE announcement_id=:id');
            $exists->execute([':id'=>$id]);
            if (!$exists->fetch()) fail('Announcement not found.', 404);
            $pdo->prepare('UPDATE announcements SET title=:t,message=:m,priority=:p,audience_type=:a,status=:s,publish_at=:pub,expires_at=:exp,updated_by=:uid,updated_at=NOW() WHERE announcement_id=:id')
                ->execute([':t'=>$title, ':m'=>$message, ':p'=>$priority, ':a'=>$audience, ':s'=>$status, ':pub'=>$publishAt, ':exp'=>$expiresAt, ':uid'=>$user['user_id'], ':id'=>$id]);
            $newId = $id;
            $pdo->prepare('DELETE FROM announcement_platoons WHERE announcement_id=:id')->execute([':id'=>$newId]);
            $pdo->prepare('DELETE FROM announcement_cadets WHERE announcement_id=:id')->execute([':id'=>$newId]);
        }
        if ($audience === 'platoons') {
            $ins = $pdo->prepare('INSERT INTO announcement_platoons (announcement_id,platoon_id) VALUES (:aid,:pid)');
            foreach ($platoonIds as $pid) $ins->execute([':aid'=>$newId, ':pid'=>$pid]);
        } elseif ($audience === 'cadets') {
            $ins = $pdo->prepare('INSERT INTO announcement_cadets (announcement_id,cadet_id) VALUES (:aid,:cid)');
            foreach ($cadetIds as $cid) $ins->execute([':aid'=>$newId, ':cid'=>$cid]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit_event($method === 'POST' ? 'announcement_created' : 'announcement_updated', 'announcement', $newId, ['title'=>$title,'audience'=>$audience,'priority'=>$priority]);
    respond(['success'=>true,'message'=>$method === 'POST' ? 'Announcement saved.' : 'Announcement updated.','announcement_id'=>$newId]);
}

fail('Unsupported request.', 405);
