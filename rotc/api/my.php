<?php
require __DIR__ . '/config.php';
$user = require_login('cadet');
$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'PUT') {
    $b = body();
    $contact = trim(isset($b['contact_no']) ? (string)$b['contact_no'] : '');
    $address = trim(isset($b['address']) ? (string)$b['address'] : '');
    $email = trim(isset($b['email']) ? (string)$b['email'] : '');
    $facebook = normalize_facebook_profile(trim(isset($b['facebook']) ? (string)$b['facebook'] : ''));
    $photoData = isset($b['photo_data']) ? (string)$b['photo_data'] : '';

    if ($contact !== '' && !preg_match('/^[0-9+\-\s]{7,20}$/', $contact)) {
        fail('Contact number is not valid.');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail('Email address is not valid.');
    }
    if (strlen($address) > 255 || strlen($email) > 120 || strlen((string)$facebook) > 255) {
        fail('Address, email, or Facebook field is too long.');
    }

    $cadetId = (int)$user['cadet_id'];
    $st = $pdo->prepare('UPDATE cadets SET contact_no = :ct, address = :ad, email = :em, facebook = :fb WHERE cadet_id = :id');
    $st->execute([
        ':ct' => $contact === '' ? null : $contact,
        ':ad' => $address === '' ? null : $address,
        ':em' => $email === '' ? null : $email,
        ':fb' => $facebook,
        ':id' => $cadetId,
    ]);

    if ($photoData !== '') {
        // The helper safely replaces the old file only after the new path
        // has been committed and the new image has been verified.
        replace_cadet_photo($pdo, $cadetId, $photoData);
    }
}

if ($method !== 'GET' && $method !== 'PUT') {
    fail('Unsupported request.', 405);
}

$st = $pdo->prepare(
    'SELECT c.cadet_id, c.student_id, c.first_name, c.last_name, c.course, c.year_level,
            c.contact_no, c.address, c.email, c.facebook, c.photo_path, c.platoon_id, c.qr_code, p.platoon_name
     FROM cadets c LEFT JOIN platoons p ON p.platoon_id = c.platoon_id WHERE c.cadet_id = :id AND c.is_archived=0'
);
$st->execute([':id' => $user['cadet_id']]);
$cadet = $st->fetch();
if (!$cadet) {
    fail('Cadet record not found.', 404);
}

$sc = $pdo->prepare(
    "SELECT s.schedule_id, s.activity_name, s.activity_type, s.training_date, s.start_time, s.end_time,
            s.location, s.session_status, s.roster_is_complete, s.attendance_open_time, s.attendance_close_time, s.grace_minutes,
            p.platoon_name AS platoon_name_at_session,
            a.status, a.time_recorded, a.first_in_at, a.last_out_at,
            (SELECT MAX(l.recorded_at) FROM attendance_logs l WHERE l.schedule_id = s.schedule_id AND l.cadet_id = :cid_in AND l.event_type = 'IN') AS last_in_at,
            (SELECT MAX(l.recorded_at) FROM attendance_logs l WHERE l.schedule_id = s.schedule_id AND l.cadet_id = :cid_out AND l.event_type = 'OUT') AS last_out_at,
            (SELECT COUNT(*) FROM attendance_logs l WHERE l.schedule_id = s.schedule_id AND l.cadet_id = :cid_count) AS event_count
     FROM training_schedules s
     JOIN session_roster sr ON sr.schedule_id = s.schedule_id AND sr.cadet_id = :cid_roster
     LEFT JOIN platoons p ON p.platoon_id = sr.platoon_id_at_session
     LEFT JOIN attendance a ON a.schedule_id = s.schedule_id AND a.cadet_id = :cid
     WHERE s.session_status <> 'Cancelled'
     ORDER BY s.training_date DESC, s.start_time DESC"
);
$sc->execute([
    ':cid' => $cadet['cadet_id'], ':cid_roster' => $cadet['cadet_id'],
    ':cid_in' => $cadet['cadet_id'], ':cid_out' => $cadet['cadet_id'], ':cid_count' => $cadet['cadet_id'],
]);
$schedules = $sc->fetchAll();

$summary = ['Present' => 0, 'Late' => 0, 'Absent' => 0, 'Excused' => 0];
$completedSessions = 0;
$verifiedAttended = 0;
$verifiedExcused = 0;
foreach ($schedules as $row) {
    if ($row['status'] !== null) $summary[$row['status']]++;
    if ($row['session_status'] === 'Closed' && (int)$row['roster_is_complete'] === 1) {
        $completedSessions++;
        if (in_array($row['status'], ['Present', 'Late'], true)) $verifiedAttended++;
        if ($row['status'] === 'Excused') $verifiedExcused++;
    }
}
$eligible = max(0, $completedSessions - $verifiedExcused);
$attendancePercentage = $eligible > 0 ? (int)round(($verifiedAttended / $eligible) * 100) : null;
$unread = $pdo->prepare(
    "SELECT COUNT(*) FROM announcements a
     WHERE a.status='Published' AND (a.publish_at IS NULL OR a.publish_at<=NOW())
       AND (a.expires_at IS NULL OR a.expires_at>NOW())
       AND (a.audience_type='all'
         OR (a.audience_type='platoons' AND EXISTS (SELECT 1 FROM announcement_platoons ap WHERE ap.announcement_id=a.announcement_id AND ap.platoon_id=:pid))
         OR (a.audience_type='cadets' AND EXISTS (SELECT 1 FROM announcement_cadets ac WHERE ac.announcement_id=a.announcement_id AND ac.cadet_id=:cid))
       )
       AND NOT EXISTS (SELECT 1 FROM announcement_reads ar WHERE ar.announcement_id=a.announcement_id AND ar.cadet_id=:cid2)"
);
$unread->execute([':pid'=>$cadet['platoon_id'],':cid'=>$cadet['cadet_id'],':cid2'=>$cadet['cadet_id']]);
$announcementUnread = (int)$unread->fetchColumn();

$summary['attendance_percentage'] = $attendancePercentage;
$summary['completed_sessions'] = $completedSessions;
$summary['unread_announcements'] = $announcementUnread;
respond(['success' => true, 'message' => $method === 'PUT' ? 'Your ID details were updated.' : null, 'cadet' => $cadet, 'schedules' => $schedules, 'summary' => $summary]);
