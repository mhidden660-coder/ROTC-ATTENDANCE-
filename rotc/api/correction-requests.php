<?php
require __DIR__ . '/config.php';
$user = require_login(null);
$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$isAdmin = $user['role'] === 'admin';
$id = (int)($_GET['id'] ?? 0);
$statuses = ['Present','Late','Absent','Excused'];

if ($method === 'GET') {
    if ($isAdmin) {
        $filter = trim((string)($_GET['status'] ?? ''));
        $sql = "SELECT r.*, c.student_id, c.first_name, c.last_name, p.platoon_name,
                       s.activity_name, s.training_date, u.username AS reviewer
                FROM attendance_correction_requests r
                JOIN cadets c ON c.cadet_id=r.cadet_id
                JOIN training_schedules s ON s.schedule_id=r.schedule_id
                LEFT JOIN session_roster sr ON sr.schedule_id=r.schedule_id AND sr.cadet_id=r.cadet_id
                LEFT JOIN platoons p ON p.platoon_id=sr.platoon_id_at_session
                LEFT JOIN users u ON u.user_id=r.reviewed_by WHERE 1=1";
        $params = [];
        if (in_array($filter, ['Pending','Approved','Rejected'], true)) { $sql .= ' AND r.status=:status'; $params[':status']=$filter; }
        $sql .= ' ORDER BY FIELD(r.status,\'Pending\',\'Approved\',\'Rejected\'), r.created_at DESC LIMIT 500';
        $st=$pdo->prepare($sql); $st->execute($params);
    } else {
        $st=$pdo->prepare(
            "SELECT r.*, s.activity_name, s.training_date, u.username AS reviewer
             FROM attendance_correction_requests r JOIN training_schedules s ON s.schedule_id=r.schedule_id
             LEFT JOIN users u ON u.user_id=r.reviewed_by WHERE r.cadet_id=:cid ORDER BY r.created_at DESC LIMIT 100"
        );
        $st->execute([':cid'=>(int)$user['cadet_id']]);
    }
    respond(['success'=>true,'data'=>$st->fetchAll()]);
}

if ($method === 'POST' && !$isAdmin) {
    $b=body();
    $scheduleId=(int)($b['schedule_id']??0);
    $requested=(string)($b['requested_status']??'');
    $reason=trim((string)($b['reason']??''));
    if ($scheduleId<=0 || !in_array($requested,$statuses,true)) fail('Choose a training session and the correct attendance status.');
    if (mb_strlen($reason)<12 || mb_strlen($reason)>1000) fail('Explain the correction in at least 12 characters and no more than 1,000 characters.');
    $cadetId=(int)$user['cadet_id'];
    $check=$pdo->prepare("SELECT s.session_status, sr.schedule_id, a.attendance_id, a.status
                          FROM training_schedules s JOIN session_roster sr ON sr.schedule_id=s.schedule_id AND sr.cadet_id=:cid
                          LEFT JOIN attendance a ON a.schedule_id=s.schedule_id AND a.cadet_id=:cid2
                          WHERE s.schedule_id=:sid AND s.session_status IN ('Closed','Open')");
    $check->execute([':cid'=>$cadetId,':cid2'=>$cadetId,':sid'=>$scheduleId]);
    $row=$check->fetch();
    if (!$row) fail('This training session is not available for a correction request.', 404);
    if ($requested === 'Absent' && $row['session_status'] !== 'Closed') fail('Absent can only be requested after Admin / S1 has closed the training session.', 409);
    if ($row['status'] !== null && $row['status'] === $requested) fail('Your current attendance already has that status. Choose a different status or contact Admin / S1.', 409);
    $pending=$pdo->prepare("SELECT request_id FROM attendance_correction_requests WHERE schedule_id=:sid AND cadet_id=:cid AND status='Pending' LIMIT 1");
    $pending->execute([':sid'=>$scheduleId,':cid'=>$cadetId]);
    if ($pending->fetch()) fail('You already have a pending request for this training session.', 409);
    $pdo->prepare('INSERT INTO attendance_correction_requests (schedule_id,cadet_id,attendance_id,original_status,requested_status,reason) VALUES (:sid,:cid,:aid,:original,:requested,:reason)')
        ->execute([':sid'=>$scheduleId,':cid'=>$cadetId,':aid'=>$row['attendance_id'],':original'=>$row['status'],':requested'=>$requested,':reason'=>$reason]);
    $newId=(int)$pdo->lastInsertId();
    audit_event('attendance_correction_requested','attendance_correction_request',$newId,['schedule_id'=>$scheduleId,'requested_status'=>$requested]);
    respond(['success'=>true,'message'=>'Your correction request was sent to Admin / S1 Personnel.']);
}

if ($method === 'PUT' && $isAdmin) {
    if ($id<=0) fail('Missing request ID.');
    $b=body();
    $decision=(string)($b['decision']??'');
    $note=trim((string)($b['admin_note']??''));
    if (!in_array($decision,['Approved','Rejected'],true)) fail('Choose Approve or Reject.');
    if ($decision==='Rejected' && mb_strlen($note)<5) fail('Provide a short reason when rejecting a request.');
    $pdo->beginTransaction();
    try {
        $st=$pdo->prepare('SELECT * FROM attendance_correction_requests WHERE request_id=:id FOR UPDATE');
        $st->execute([':id'=>$id]); $request=$st->fetch();
        if (!$request) fail('Correction request not found.',404);
        if ($request['status']!=='Pending') fail('This request has already been reviewed.',409);
        if ($decision==='Approved') {
            if ($request['requested_status'] === 'Absent') {
                $sessionState = $pdo->prepare('SELECT session_status FROM training_schedules WHERE schedule_id=:sid FOR UPDATE');
                $sessionState->execute([':sid'=>$request['schedule_id']]);
                if ($sessionState->fetchColumn() !== 'Closed') fail('This session is no longer closed. An Absent correction cannot be approved while attendance is open.',409);
            }
            $existing=$pdo->prepare('SELECT attendance_id,status FROM attendance WHERE schedule_id=:sid AND cadet_id=:cid FOR UPDATE');
            $existing->execute([':sid'=>$request['schedule_id'],':cid'=>$request['cadet_id']]);
            $currentAttendance=$existing->fetch();
            if ($request['original_status'] === null && $currentAttendance) {
                fail('The attendance record changed after this request was submitted. Review the current record before deciding.',409);
            }
            if ($request['original_status'] !== null && (!$currentAttendance || $currentAttendance['status'] !== $request['original_status'])) {
                fail('The attendance record changed after this request was submitted. Review the current record before deciding.',409);
            }
            $attendanceId=$currentAttendance ? (int)$currentAttendance['attendance_id'] : null;
            if ($attendanceId) {
                $pdo->prepare("UPDATE attendance SET status=:status, method='Manual', correction_reason=:reason, corrected_by=:uid, corrected_at=NOW() WHERE attendance_id=:id")
                    ->execute([':status'=>$request['requested_status'],':reason'=>'Cadet request: '.$request['reason'],':uid'=>$user['user_id'],':id'=>$attendanceId]);
            } else {
                $pdo->prepare("INSERT INTO attendance (schedule_id,cadet_id,status,method,time_recorded,correction_reason,corrected_by,corrected_at) VALUES (:sid,:cid,:status,'Manual',NOW(),:reason,:uid,NOW())")
                    ->execute([':sid'=>$request['schedule_id'],':cid'=>$request['cadet_id'],':status'=>$request['requested_status'],':reason'=>'Cadet request: '.$request['reason'],':uid'=>$user['user_id']]);
                $attendanceId=(int)$pdo->lastInsertId();
            }
            $pdo->prepare("UPDATE attendance_correction_requests SET attendance_id=:aid,status='Approved',admin_note=:note,reviewed_by=:uid,reviewed_at=NOW(),updated_at=NOW() WHERE request_id=:id")
                ->execute([':aid'=>$attendanceId,':note'=>$note===''?null:$note,':uid'=>$user['user_id'],':id'=>$id]);
        } else {
            $pdo->prepare("UPDATE attendance_correction_requests SET status='Rejected',admin_note=:note,reviewed_by=:uid,reviewed_at=NOW(),updated_at=NOW() WHERE request_id=:id")
                ->execute([':note'=>$note,':uid'=>$user['user_id'],':id'=>$id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit_event('attendance_correction_'.$decision,'attendance_correction_request',$id,['admin_note'=>$note]);
    respond(['success'=>true,'message'=>'Correction request '.$decision.'.']);
}

fail('Unsupported request.',405);
