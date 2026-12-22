<?php
require __DIR__ . '/config.php';
require __DIR__ . '/attendance-flow.php';
require_once __DIR__ . '/search.php';
$user = require_login('admin');

$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$statuses = ['Present', 'Late', 'Absent', 'Excused'];

function get_schedule($pdo, $sid) {
    $st = $pdo->prepare('SELECT * FROM training_schedules WHERE schedule_id = :id');
    $st->execute([':id' => $sid]);
    $s = $st->fetch();
    if (!$s) fail('Training schedule not found.', 404);
    return $s;
}

// Present on time, Late after the grace period (only judged on the training date).
function auto_status($s) {
    $now = new DateTime('now');
    if ($now->format('Y-m-d') !== $s['training_date']) return 'Present';
    $limit = new DateTime($s['training_date'] . ' ' . $s['start_time']);
    $grace = max(0, min(120, (int)($s['grace_minutes'] ?? GRACE_MINUTES)));
    $limit->modify('+' . $grace . ' minutes');
    return $now > $limit ? 'Late' : 'Present';
}

function save_record($pdo, $sid, $cid, $status, $method) {
    $st = $pdo->prepare('SELECT attendance_id FROM attendance WHERE schedule_id = :s AND cadet_id = :c');
    $st->execute([':s' => $sid, ':c' => $cid]);
    $existing = $st->fetch();
    if ($existing) {
        $pdo->prepare('UPDATE attendance SET status = :st, method = :m, time_recorded = NOW() WHERE attendance_id = :id')
            ->execute([':st' => $status, ':m' => $method, ':id' => $existing['attendance_id']]);
    } else {
        $pdo->prepare('INSERT INTO attendance (schedule_id, cadet_id, status, method, time_recorded) VALUES (:s, :c, :st, :m, NOW())')
            ->execute([':s' => $sid, ':c' => $cid, ':st' => $status, ':m' => $method]);
    }
}

const ROSTER_SQL = 'SELECT c.cadet_id, c.student_id, c.first_name, c.last_name, p.platoon_name,
                           a.attendance_id, a.status, a.method, a.time_recorded,
                           (SELECT l.event_type FROM attendance_logs l WHERE l.cadet_id = c.cadet_id AND l.schedule_id = s.schedule_id ORDER BY l.log_id DESC LIMIT 1) AS last_event,
                           (SELECT l.recorded_at FROM attendance_logs l WHERE l.cadet_id = c.cadet_id AND l.schedule_id = s.schedule_id ORDER BY l.log_id DESC LIMIT 1) AS last_event_at,
                           (SELECT COUNT(*) FROM attendance_logs l WHERE l.cadet_id = c.cadet_id AND l.schedule_id = s.schedule_id) AS event_count
                    FROM training_schedules s
                    JOIN session_roster sr ON sr.schedule_id = s.schedule_id
                    JOIN cadets c ON c.cadet_id = sr.cadet_id
                    LEFT JOIN platoons p ON p.platoon_id = sr.platoon_id_at_session
                    LEFT JOIN attendance a ON a.cadet_id = c.cadet_id AND a.schedule_id = s.schedule_id
                    WHERE s.schedule_id = :sid
                    ORDER BY c.last_name, c.first_name';

/**
 * Append one IN/OUT event while serializing changes for the same cadet.
 * Automatic mode alternates IN -> OUT -> IN -> OUT. A brief QR cooldown
 * absorbs repeated camera frames without creating an accidental second event.
 */
function record_attendance_event(PDO $pdo, array $schedule, int $cadetId, string $direction, string $source, ?int $userId, array $cadetInfo = []) {
    $sid = (int)$schedule['schedule_id'];
    if (($schedule['session_status'] ?? 'Scheduled') !== 'Open') {
        fail('Attendance is not open for this training session. Ask Admin / S1 Personnel to open it.', 409);
    }
    $member = $pdo->prepare('SELECT 1 FROM session_roster WHERE schedule_id=:sid AND cadet_id=:cid');
    $member->execute([':sid'=>$sid, ':cid'=>$cadetId]);
    if (!$member->fetchColumn()) fail(($cadetInfo['name'] ?? 'This cadet') . ' is not included in the saved roster for this training session.', 422);
    $now = new DateTime('now', new DateTimeZone('Asia/Manila'));
    $openTime = (string)($schedule['attendance_open_time'] ?? $schedule['start_time']);
    $closeTime = (string)($schedule['attendance_close_time'] ?? $schedule['end_time']);
    $openAt = new DateTime($schedule['training_date'] . ' ' . $openTime, new DateTimeZone('Asia/Manila'));
    $closeAt = new DateTime($schedule['training_date'] . ' ' . $closeTime, new DateTimeZone('Asia/Manila'));
    if ($now < $openAt || $now > $closeAt) fail('The attendance window is closed at this time.', 409);
    $pdo->beginTransaction();
    try {
        // Lock the cadet row so concurrent readers cannot append conflicting events.
        $lock = $pdo->prepare('SELECT cadet_id FROM cadets WHERE cadet_id = :cid FOR UPDATE');
        $lock->execute([':cid' => $cadetId]);
        if (!$lock->fetchColumn()) {
            $pdo->rollBack();
            fail('Cadet not found.', 404);
        }

        $lastStmt = $pdo->prepare(
            'SELECT log_id, event_type, recorded_at, TIMESTAMPDIFF(SECOND, recorded_at, NOW()) AS age_seconds FROM attendance_logs
             WHERE schedule_id = :sid AND cadet_id = :cid ORDER BY log_id DESC LIMIT 1'
        );
        $lastStmt->execute([':sid' => $sid, ':cid' => $cadetId]);
        $last = $lastStmt->fetch();

        // Repeated webcam frames / scanner key repeats in a 4-second window are one scan.
        if ($source === 'QR' && $last && (int)$last['age_seconds'] >= 0 && (int)$last['age_seconds'] <= 4) {
            $pdo->commit();
            return [
                'duplicate' => true,
                'event_type' => $last['event_type'],
                'recorded_at' => $last['recorded_at'],
                'status' => null,
                'message' => ($cadetInfo['name'] ?? 'Cadet') . ' was just recorded as ' . $last['event_type'] . '. Duplicate scan ignored.',
            ];
        }

        $lastType = $last ? $last['event_type'] : null;
        try {
            $direction = resolve_attendance_direction($lastType, $direction);
        } catch (AttendanceTransitionException $transitionError) {
            $pdo->rollBack();
            fail($transitionError->getMessage(), $transitionError->httpStatus);
        }

        $attendanceStatus = null;
        if ($direction === 'IN') {
            $attendanceStatus = auto_status($schedule);
            $existing = $pdo->prepare('SELECT attendance_id, status FROM attendance WHERE schedule_id = :sid AND cadet_id = :cid');
            $existing->execute([':sid' => $sid, ':cid' => $cadetId]);
            $summary = $existing->fetch();
            if (!$summary) {
                $pdo->prepare('INSERT INTO attendance (schedule_id, cadet_id, status, method, time_recorded, first_in_at) VALUES (:sid, :cid, :status, :method, NOW(), NOW())')
                    ->execute([':sid' => $sid, ':cid' => $cadetId, ':status' => $attendanceStatus, ':method' => $source]);
            } elseif (in_array($summary['status'], ['Absent', 'Excused'], true)) {
                $pdo->prepare('UPDATE attendance SET status = :status, method = :method, time_recorded = NOW(), first_in_at = COALESCE(first_in_at,NOW()) WHERE attendance_id = :id')
                    ->execute([':status' => $attendanceStatus, ':method' => $source, ':id' => $summary['attendance_id']]);
            }
        }

        $insert = $pdo->prepare(
            'INSERT INTO attendance_logs (schedule_id, cadet_id, event_type, source, recorded_at, recorded_by)
             VALUES (:sid, :cid, :event, :source, NOW(), :user_id)'
        );
        $insert->execute([
            ':sid' => $sid,
            ':cid' => $cadetId,
            ':event' => $direction,
            ':source' => $source,
            ':user_id' => $userId,
        ]);
        $logId = (int)$pdo->lastInsertId();
        $timeStmt = $pdo->prepare('SELECT recorded_at FROM attendance_logs WHERE log_id = :id');
        $timeStmt->execute([':id' => $logId]);
        $recordedAt = $timeStmt->fetchColumn();
        if ($direction === 'OUT') {
            $pdo->prepare('UPDATE attendance SET last_out_at=:at WHERE schedule_id=:sid AND cadet_id=:cid')->execute([':at'=>$recordedAt,':sid'=>$sid,':cid'=>$cadetId]);
        } elseif ($direction === 'IN') {
            $pdo->prepare('UPDATE attendance SET first_in_at=COALESCE(first_in_at,:at) WHERE schedule_id=:sid AND cadet_id=:cid')->execute([':at'=>$recordedAt,':sid'=>$sid,':cid'=>$cadetId]);
        }
        $pdo->commit();

        if (function_exists('audit_event')) {
            audit_event('attendance_' . strtolower($direction), 'attendance_log', $logId, [
                'schedule_id' => $sid,
                'cadet_id' => $cadetId,
                'source' => $source,
            ]);
        }
        return [
            'duplicate' => false,
            'event_type' => $direction,
            'recorded_at' => $recordedAt,
            'status' => $attendanceStatus,
            'message' => ($cadetInfo['name'] ?? 'Cadet') . ' checked ' . $direction . ' successfully.',
        ];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

if ($method === 'GET' && $action === 'roster') {
    $sid = (int)(isset($_GET['schedule_id']) ? $_GET['schedule_id'] : 0);
    get_schedule($pdo, $sid);
    $st = $pdo->prepare(ROSTER_SQL);
    $st->execute([':sid' => $sid]);
    respond(['success' => true, 'data' => $st->fetchAll()]);
}

if ($method === 'GET' && $action === 'events') {
    $sql = 'SELECT l.log_id, l.schedule_id, l.cadet_id, l.event_type, l.source, l.recorded_at,
                   c.student_id, c.first_name, c.last_name, p.platoon_name,
                   s.activity_name, s.training_date, a.status
            FROM attendance_logs l
            JOIN cadets c ON c.cadet_id = l.cadet_id
            JOIN training_schedules s ON s.schedule_id = l.schedule_id
            LEFT JOIN session_roster sr ON sr.schedule_id = l.schedule_id AND sr.cadet_id = l.cadet_id
            LEFT JOIN platoons p ON p.platoon_id = sr.platoon_id_at_session
            LEFT JOIN attendance a ON a.schedule_id = l.schedule_id AND a.cadet_id = l.cadet_id
            WHERE 1 = 1';
    $params = [];
    if (!empty($_GET['schedule_id'])) { $sql .= ' AND l.schedule_id = :sid'; $params[':sid'] = (int)$_GET['schedule_id']; }
    if (!empty($_GET['platoon_id'])) { $sql .= ' AND sr.platoon_id_at_session = :pid'; $params[':pid'] = (int)$_GET['platoon_id']; }
    if (!empty($_GET['date']) && valid_date($_GET['date'])) { $sql .= ' AND s.training_date = :d'; $params[':d'] = $_GET['date']; }
    if (!empty($_GET['event_type']) && in_array($_GET['event_type'], ['IN', 'OUT'], true)) { $sql .= ' AND l.event_type = :event'; $params[':event'] = $_GET['event_type']; }
    [$sql, $params] = append_cadet_search_filter($sql, $params, $_GET['q'] ?? '');
    $sql .= ' ORDER BY l.recorded_at DESC, l.log_id DESC LIMIT 1000';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    respond(['success' => true, 'data' => $st->fetchAll()]);
}

if ($method === 'GET') {
    $sql = 'SELECT a.attendance_id, a.schedule_id, a.cadet_id, a.status, a.method, a.time_recorded,
                   c.student_id, c.first_name, c.last_name, p.platoon_name, a.first_in_at, a.last_out_at, a.correction_reason, a.corrected_at,
                   s.activity_name, s.training_date, s.start_time
            FROM attendance a
            JOIN cadets c ON c.cadet_id = a.cadet_id
            JOIN training_schedules s ON s.schedule_id = a.schedule_id
            LEFT JOIN session_roster sr ON sr.schedule_id = a.schedule_id AND sr.cadet_id = a.cadet_id
            LEFT JOIN platoons p ON p.platoon_id = sr.platoon_id_at_session
            WHERE 1 = 1';
    $params = [];
    if (!empty($_GET['schedule_id'])) { $sql .= ' AND a.schedule_id = :sid'; $params[':sid'] = (int)$_GET['schedule_id']; }
    if (!empty($_GET['platoon_id'])) { $sql .= ' AND sr.platoon_id_at_session = :pid'; $params[':pid'] = (int)$_GET['platoon_id']; }
    if (!empty($_GET['status']) && in_array($_GET['status'], $statuses, true)) { $sql .= ' AND a.status = :status'; $params[':status'] = $_GET['status']; }
    if (!empty($_GET['date']) && valid_date($_GET['date'])) { $sql .= ' AND s.training_date = :d'; $params[':d'] = $_GET['date']; }
    [$sql, $params] = append_cadet_search_filter($sql, $params, $_GET['q'] ?? '');
    $sql .= ' ORDER BY s.training_date DESC, s.start_time DESC, c.last_name, c.first_name';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    respond(['success' => true, 'data' => $st->fetchAll()]);
}

if ($method === 'POST' && ($action === 'scan' || $action === 'event')) {
    $b = body();
    $sid = (int)(isset($b['schedule_id']) ? $b['schedule_id'] : 0);
    $schedule = get_schedule($pdo, $sid);
    $source = $action === 'scan' ? 'QR' : 'Manual';
    $direction = trim((string)(isset($b['direction']) ? $b['direction'] : (isset($b['mode']) ? $b['mode'] : 'AUTO')));

    if ($action === 'scan') {
        $code = trim(isset($b['qr_code']) ? (string)$b['qr_code'] : '');
        if ($code === '') fail('No QR code received.');
        $st = $pdo->prepare('SELECT c.cadet_id, c.student_id, c.first_name, c.last_name, c.platoon_id, p.platoon_name FROM cadets c LEFT JOIN platoons p ON p.platoon_id = c.platoon_id WHERE c.qr_code = :q AND c.is_archived=0');
        $st->execute([':q' => $code]);
        $cadet = $st->fetch();
        if (!$cadet) fail('QR code not recognized. It is not registered to any cadet.', 404);
    } else {
        $cid = (int)(isset($b['cadet_id']) ? $b['cadet_id'] : 0);
        $st = $pdo->prepare('SELECT c.cadet_id, c.student_id, c.first_name, c.last_name, c.platoon_id, p.platoon_name FROM cadets c LEFT JOIN platoons p ON p.platoon_id = c.platoon_id WHERE c.cadet_id = :id AND c.is_archived=0');
        $st->execute([':id' => $cid]);
        $cadet = $st->fetch();
        if (!$cadet) fail('Cadet not found.', 404);
    }

    $name = $cadet['first_name'] . ' ' . $cadet['last_name'];
    $info = ['name' => $name, 'student_id' => $cadet['student_id'], 'platoon_name' => $cadet['platoon_name']];
    $result = record_attendance_event($pdo, $schedule, (int)$cadet['cadet_id'], $direction, $source, isset($user['user_id']) ? (int)$user['user_id'] : null, $info);
    $result['cadet'] = $info;
    respond(['success' => true] + $result);
}

if ($method === 'POST' && $action === 'mark') {
    $b = body();
    $sid = (int)($b['schedule_id'] ?? 0);
    $cid = (int)($b['cadet_id'] ?? 0);
    $status = (string)($b['status'] ?? '');
    $reason = trim((string)($b['reason'] ?? ''));
    if (!in_array($status, $statuses, true)) fail('Invalid attendance status.');
    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) fail('Enter a correction reason of 5 to 500 characters.');
    $schedule = get_schedule($pdo, $sid);
    if ($status === 'Absent' && ($schedule['session_status'] ?? '') !== 'Closed') fail('A cadet can only be marked Absent after the training session is closed.', 409);
    $member = $pdo->prepare('SELECT 1 FROM session_roster WHERE schedule_id=:sid AND cadet_id=:cid');
    $member->execute([':sid'=>$sid, ':cid'=>$cid]);
    if (!$member->fetchColumn()) fail('Cadet is not part of this training session roster.', 422);
    $existing = $pdo->prepare('SELECT attendance_id,status FROM attendance WHERE schedule_id=:sid AND cadet_id=:cid');
    $existing->execute([':sid'=>$sid, ':cid'=>$cid]);
    $old = $existing->fetch();
    $attendanceId = $old ? (int)$old['attendance_id'] : null;
    if ($old) {
        $pdo->prepare("UPDATE attendance SET status=:status,method='Manual',correction_reason=:reason,corrected_by=:uid,corrected_at=NOW(),time_recorded=NOW() WHERE attendance_id=:id")
            ->execute([':status'=>$status,':reason'=>$reason,':uid'=>$user['user_id'],':id'=>$attendanceId]);
    } else {
        $pdo->prepare("INSERT INTO attendance (schedule_id,cadet_id,status,method,time_recorded,correction_reason,corrected_by,corrected_at) VALUES (:sid,:cid,:status,'Manual',NOW(),:reason,:uid,NOW())")
            ->execute([':sid'=>$sid,':cid'=>$cid,':status'=>$status,':reason'=>$reason,':uid'=>$user['user_id']]);
        $attendanceId=(int)$pdo->lastInsertId();
    }
    audit_event('attendance_manually_corrected','attendance',$attendanceId,['schedule_id'=>$sid,'cadet_id'=>$cid,'old_status'=>$old['status']??null,'new_status'=>$status,'reason'=>$reason]);
    respond(['success' => true, 'message' => 'Attendance saved as ' . $status . ' with a correction note.']);
}

if ($method === 'POST' && $action === 'mark_absent') {
    $b = body();
    $sid = (int)(isset($b['schedule_id']) ? $b['schedule_id'] : 0);
    $session = get_schedule($pdo, $sid);
    if (($session['session_status'] ?? '') !== 'Closed') fail('Close the training session before finalizing absent cadets.', 409);
    $st = $pdo->prepare(ROSTER_SQL);
    $st->execute([':sid' => $sid]);
    $count = 0;
    foreach ($st->fetchAll() as $r) {
        if ($r['attendance_id'] === null) {
            save_record($pdo, $sid, (int)$r['cadet_id'], 'Absent', 'Manual');
            $count++;
        }
    }
    respond(['success' => true, 'message' => $count . ' cadet(s) without an attendance summary were marked Absent.']);
}

if ($method === 'PUT') {
    if ($id <= 0) fail('Missing attendance id.');
    $b = body();
    $status = (string)($b['status'] ?? '');
    $reason = trim((string)($b['reason'] ?? ''));
    if (!in_array($status, $statuses, true)) fail('Invalid attendance status.');
    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) fail('Enter a correction reason of 5 to 500 characters.');
    $current=$pdo->prepare('SELECT attendance_id,schedule_id,cadet_id,status FROM attendance WHERE attendance_id=:id');
    $current->execute([':id'=>$id]);
    $old=$current->fetch();
    if (!$old) fail('Attendance record not found.',404);
    if ($status === 'Absent') {
        $session = get_schedule($pdo, (int)$old['schedule_id']);
        if (($session['session_status'] ?? '') !== 'Closed') fail('A cadet can only be marked Absent after the training session is closed.', 409);
    }
    $pdo->prepare("UPDATE attendance SET status=:s,method='Manual',correction_reason=:reason,corrected_by=:uid,corrected_at=NOW() WHERE attendance_id=:id")
        ->execute([':s'=>$status,':reason'=>$reason,':uid'=>$user['user_id'],':id'=>$id]);
    audit_event('attendance_manually_corrected','attendance',$id,['schedule_id'=>(int)$old['schedule_id'],'cadet_id'=>(int)$old['cadet_id'],'old_status'=>$old['status'],'new_status'=>$status,'reason'=>$reason]);
    respond(['success' => true, 'message' => 'Attendance record updated with a correction reason.']);
}

if ($method === 'DELETE') fail('Attendance history cannot be deleted. Use a correction with a reason instead.',405);

fail('Unsupported request.', 405);
