<?php
require __DIR__ . '/config.php';
$user = require_login('admin');
$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$id = (int)($_GET['id'] ?? 0);
$action = (string)($_GET['action'] ?? '');

function schedule_fields_v21(array $b): array {
    $f = [];
    $f['activity_name'] = trim((string)($b['activity_name'] ?? ''));
    $f['activity_type'] = trim((string)($b['activity_type'] ?? 'Regular ROTC Training'));
    $f['training_date'] = trim((string)($b['training_date'] ?? ''));
    $f['start_time'] = trim((string)($b['start_time'] ?? ''));
    $f['end_time'] = trim((string)($b['end_time'] ?? ''));
    $f['attendance_open_time'] = trim((string)($b['attendance_open_time'] ?? ''));
    $f['attendance_close_time'] = trim((string)($b['attendance_close_time'] ?? ''));
    $f['location'] = trim((string)($b['location'] ?? ''));
    $f['grace_minutes'] = (int)($b['grace_minutes'] ?? 15);
    $f['platoon_ids'] = array_values(array_unique(array_filter(array_map('intval', (array)($b['platoon_ids'] ?? [])), fn($v) => $v > 0)));

    if ($f['activity_name']==='' || mb_strlen($f['activity_name'])>100) fail('Enter an activity name up to 100 characters.');
    $allowedTypes=['Regular ROTC Training','Drill and Ceremony','Physical Training','Lecture','Formation','Assessment','Special Activity','Other'];
    if (!in_array($f['activity_type'],$allowedTypes,true)) fail('Choose a valid activity type.');
    if (!valid_date($f['training_date']) || !valid_time($f['start_time']) || !valid_time($f['end_time'])) fail('Check the training date and start/end times.');
    if (substr($f['end_time'],0,5)<=substr($f['start_time'],0,5)) fail('End time must be later than start time.');
    if ($f['attendance_open_time']==='') $f['attendance_open_time']=$f['start_time'];
    if ($f['attendance_close_time']==='') $f['attendance_close_time']=$f['end_time'];
    if (!valid_time($f['attendance_open_time']) || !valid_time($f['attendance_close_time'])) fail('Attendance opening or closing time is invalid.');
    if (substr($f['attendance_close_time'],0,5)<=substr($f['attendance_open_time'],0,5)) fail('Attendance closing time must be later than opening time.');
    if ($f['grace_minutes']<0 || $f['grace_minutes']>120) fail('Grace period must be between 0 and 120 minutes.');
    if (mb_strlen($f['location'])>100) fail('Location is too long.');
    if ($f['platoon_ids']) {
        $marks=implode(',',array_fill(0,count($f['platoon_ids']),'?'));
        $check=db()->prepare("SELECT COUNT(*) FROM platoons WHERE is_active=1 AND platoon_id IN ($marks)");
        $check->execute($f['platoon_ids']);
        if ((int)$check->fetchColumn()!==count($f['platoon_ids'])) fail('One or more selected platoons are unavailable.');
    }
    return $f;
}

function save_session_audience(PDO $pdo, int $scheduleId, array $platoonIds): void {
    $pdo->prepare('DELETE FROM schedule_platoons WHERE schedule_id=:sid')->execute([':sid'=>$scheduleId]);
    $pdo->prepare('DELETE FROM session_roster WHERE schedule_id=:sid')->execute([':sid'=>$scheduleId]);
    if ($platoonIds) {
        $ins=$pdo->prepare('INSERT INTO schedule_platoons (schedule_id,platoon_id) VALUES (:sid,:pid)');
        foreach ($platoonIds as $pid) $ins->execute([':sid'=>$scheduleId,':pid'=>$pid]);
        $marks=implode(',',array_fill(0,count($platoonIds),'?'));
        $sql="INSERT INTO session_roster (schedule_id,cadet_id,platoon_id_at_session)
              SELECT ?,c.cadet_id,c.platoon_id FROM cadets c WHERE c.is_archived=0 AND c.platoon_id IN ($marks)";
        $st=$pdo->prepare($sql); $st->execute(array_merge([$scheduleId],$platoonIds));
    } else {
        $st=$pdo->prepare("INSERT INTO session_roster (schedule_id,cadet_id,platoon_id_at_session) SELECT ?,c.cadet_id,c.platoon_id FROM cadets c WHERE c.is_archived=0");
        $st->execute([$scheduleId]);
    }
}

if ($method==='GET') {
    $q=trim((string)($_GET['q']??''));
    $sql="SELECT s.schedule_id,s.activity_name,s.activity_type,s.training_date,s.start_time,s.end_time,
                 s.attendance_open_time,s.attendance_close_time,s.grace_minutes,s.location,s.platoon_id,s.session_status,s.roster_is_complete,
                 GROUP_CONCAT(DISTINCT sp.platoon_id ORDER BY sp.platoon_id) AS platoon_ids,
                 GROUP_CONCAT(DISTINCT p.platoon_name ORDER BY p.platoon_name SEPARATOR ', ') AS platoon_names,
                 (SELECT COUNT(*) FROM attendance a WHERE a.schedule_id=s.schedule_id) AS recorded,
                 (SELECT COUNT(*) FROM session_roster sr WHERE sr.schedule_id=s.schedule_id) AS roster_count
          FROM training_schedules s
          LEFT JOIN schedule_platoons sp ON sp.schedule_id=s.schedule_id
          LEFT JOIN platoons p ON p.platoon_id=sp.platoon_id
          WHERE 1=1";
    $params=[];
    if ($q!=='') {$sql.=' AND (s.activity_name LIKE :q1 OR s.location LIKE :q2 OR s.activity_type LIKE :q3)';$like='%'.$q.'%';$params=[':q1'=>$like,':q2'=>$like,':q3'=>$like];}
    $sql.=' GROUP BY s.schedule_id ORDER BY s.training_date DESC,s.start_time DESC';
    $st=$pdo->prepare($sql);$st->execute($params);$rows=$st->fetchAll();
    foreach ($rows as &$r) {
        $r['platoon_ids']=$r['platoon_ids']===null?[]:array_map('intval',explode(',',$r['platoon_ids']));
        if (!$r['platoon_ids'] && $r['platoon_id']!==null) $r['platoon_ids']=[(int)$r['platoon_id']];
        $r['platoon_label']=count($r['platoon_ids'])===0?'All active cadets':(count($r['platoon_ids'])===1?($r['platoon_names']?:'Selected platoon'):$r['platoon_names']);
    }
    unset($r);
    respond(['success'=>true,'data'=>$rows]);
}

if ($method==='POST' && in_array($action,['open','close','cancel'],true)) {
    if ($id<=0) fail('Missing training session ID.');
    $st=$pdo->prepare('SELECT * FROM training_schedules WHERE schedule_id=:id FOR UPDATE');
    $pdo->beginTransaction();
    try {
        $st->execute([':id'=>$id]);$session=$st->fetch();
        if (!$session) fail('Training session not found.',404);
        if ($action==='open') {
            if ($session['session_status']==='Cancelled' || $session['session_status']==='Closed') fail('A cancelled or closed session cannot be opened again.',409);
            $pdo->prepare("UPDATE training_schedules SET session_status='Open',updated_at=NOW() WHERE schedule_id=:id")->execute([':id'=>$id]);
        } elseif ($action==='close') {
            if ($session['session_status']!=='Open') fail('Only an open session can be closed.',409);
            $pdo->prepare("INSERT INTO attendance (schedule_id,cadet_id,status,method,time_recorded)
                           SELECT sr.schedule_id,sr.cadet_id,'Absent','Manual',NOW()
                           FROM session_roster sr LEFT JOIN attendance a ON a.schedule_id=sr.schedule_id AND a.cadet_id=sr.cadet_id
                           WHERE sr.schedule_id=:sid AND a.attendance_id IS NULL")->execute([':sid'=>$id]);
            $pdo->prepare("UPDATE training_schedules SET session_status='Closed',updated_at=NOW() WHERE schedule_id=:id")->execute([':id'=>$id]);
        } else {
            if ($session['session_status']!=='Scheduled') fail('Only a scheduled session can be cancelled. Attendance history is preserved.',409);
            $pdo->prepare("UPDATE training_schedules SET session_status='Cancelled',updated_at=NOW() WHERE schedule_id=:id")->execute([':id'=>$id]);
        }
        $pdo->commit();
    } catch (Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
    audit_event('training_session_'.$action,'training_session',$id);
    respond(['success'=>true,'message'=>$action==='open'?'Attendance is now open.':($action==='close'?'Session closed. Missing roster records were finalized as Absent.':'Training session cancelled. Existing records were preserved.')]);
}

if ($method==='POST' || $method==='PUT') {
    $f=schedule_fields_v21(body());
    $legacyPlatoonId=count($f['platoon_ids'])===1?$f['platoon_ids'][0]:null;
    $pdo->beginTransaction();
    try {
        if ($method==='POST') {
            $pdo->prepare('INSERT INTO training_schedules (activity_name,activity_type,training_date,start_time,attendance_open_time,grace_minutes,end_time,attendance_close_time,location,platoon_id,created_by,session_status,roster_is_complete) VALUES (:name,:type,:date,:start,:open,:grace,:end,:close,:loc,:pid,:uid,\'Scheduled\',1)')
                ->execute([':name'=>$f['activity_name'],':type'=>$f['activity_type'],':date'=>$f['training_date'],':start'=>$f['start_time'],':open'=>$f['attendance_open_time'],':grace'=>$f['grace_minutes'],':end'=>$f['end_time'],':close'=>$f['attendance_close_time'],':loc'=>$f['location']===''?null:$f['location'],':pid'=>$legacyPlatoonId,':uid'=>$user['user_id']]);
            $newId=(int)$pdo->lastInsertId();
            save_session_audience($pdo,$newId,$f['platoon_ids']);
        } else {
            if ($id<=0) fail('Missing training session ID.');
            $check=$pdo->prepare('SELECT session_status FROM training_schedules WHERE schedule_id=:id FOR UPDATE');$check->execute([':id'=>$id]);$old=$check->fetch();
            if (!$old) fail('Training session not found.',404);
            if ($old['session_status']!=='Scheduled') fail('Only a scheduled session can be edited. Opened or completed session history is locked.',409);
            $count=$pdo->prepare('SELECT (SELECT COUNT(*) FROM attendance_logs WHERE schedule_id=:id1) + (SELECT COUNT(*) FROM attendance WHERE schedule_id=:id2)');$count->execute([':id1'=>$id,':id2'=>$id]);
            if ((int)$count->fetchColumn()>0) fail('This session already has attendance records and cannot be reconfigured. Cancel it and create a new session to preserve its history.',409);
            $pdo->prepare('UPDATE training_schedules SET activity_name=:name,activity_type=:type,training_date=:date,start_time=:start,attendance_open_time=:open,grace_minutes=:grace,end_time=:end,attendance_close_time=:close,location=:loc,platoon_id=:pid,roster_is_complete=1,updated_at=NOW() WHERE schedule_id=:id')
                ->execute([':name'=>$f['activity_name'],':type'=>$f['activity_type'],':date'=>$f['training_date'],':start'=>$f['start_time'],':open'=>$f['attendance_open_time'],':grace'=>$f['grace_minutes'],':end'=>$f['end_time'],':close'=>$f['attendance_close_time'],':loc'=>$f['location']===''?null:$f['location'],':pid'=>$legacyPlatoonId,':id'=>$id]);
            $newId=$id;
            save_session_audience($pdo,$newId,$f['platoon_ids']);
        }
        $pdo->commit();
    } catch (Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
    audit_event($method==='POST'?'training_session_created':'training_session_updated','training_session',$newId,['activity_name'=>$f['activity_name'],'platoon_ids'=>$f['platoon_ids']]);
    respond(['success'=>true,'message'=>$method==='POST'?'Training session created with a saved roster.':'Training session updated.','schedule_id'=>$newId]);
}

if ($method==='DELETE') fail('Training sessions cannot be deleted because attendance history must be preserved. Cancel a scheduled session instead.',405);
fail('Unsupported request.',405);
