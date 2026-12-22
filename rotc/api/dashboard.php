<?php
require __DIR__ . '/config.php';
require_login('admin');
$pdo=db();
$today=date('Y-m-d');
$selectedId=(int)($_GET['schedule_id']??0);
$counts=[
  'cadets'=>(int)$pdo->query('SELECT COUNT(*) FROM cadets WHERE is_archived=0')->fetchColumn(),
  'platoons'=>(int)$pdo->query('SELECT COUNT(*) FROM platoons WHERE is_active=1')->fetchColumn(),
  'schedules'=>(int)$pdo->query('SELECT COUNT(*) FROM training_schedules')->fetchColumn(),
  'records'=>(int)$pdo->query('SELECT COUNT(*) FROM attendance')->fetchColumn(),
  'pending_requests'=>(int)$pdo->query("SELECT COUNT(*) FROM attendance_correction_requests WHERE status='Pending'")->fetchColumn(),
];
$todayStmt=$pdo->prepare("SELECT s.schedule_id,s.activity_name,s.activity_type,s.training_date,s.start_time,s.end_time,s.location,s.session_status,s.grace_minutes,
                                 (SELECT GROUP_CONCAT(p.platoon_name ORDER BY p.platoon_name SEPARATOR ', ') FROM schedule_platoons sp JOIN platoons p ON p.platoon_id=sp.platoon_id WHERE sp.schedule_id=s.schedule_id) AS platoon_names,
                                 (SELECT COUNT(*) FROM session_roster sr WHERE sr.schedule_id=s.schedule_id) AS roster_count
                          FROM training_schedules s WHERE s.training_date=:today ORDER BY FIELD(s.session_status,'Open','Scheduled','Closed','Cancelled'),s.start_time");
$todayStmt->execute([':today'=>$today]);
$sessionsToday=$todayStmt->fetchAll();
if ($selectedId<=0 && $sessionsToday) $selectedId=(int)$sessionsToday[0]['schedule_id'];
$selected=null;
$totals=['Present'=>0,'Late'=>0,'Absent'=>0,'Excused'=>0,'NotRecorded'=>0];
$platoonStats=[];
if ($selectedId>0) {
  $s=$pdo->prepare('SELECT schedule_id,activity_name,activity_type,training_date,start_time,end_time,location,session_status,grace_minutes FROM training_schedules WHERE schedule_id=:id');
  $s->execute([':id'=>$selectedId]); $selected=$s->fetch();
  if ($selected) {
    $t=$pdo->prepare("SELECT COALESCE(a.status,'NotRecorded') AS status,COUNT(*) AS n
                      FROM session_roster sr LEFT JOIN attendance a ON a.schedule_id=sr.schedule_id AND a.cadet_id=sr.cadet_id
                      WHERE sr.schedule_id=:id GROUP BY COALESCE(a.status,'NotRecorded')");
    $t->execute([':id'=>$selectedId]);
    foreach($t->fetchAll() as $r) if(array_key_exists($r['status'],$totals)) $totals[$r['status']]=(int)$r['n'];
    $ps=$pdo->prepare("SELECT COALESCE(p.platoon_name,'Unassigned') AS platoon_name,COUNT(*) AS cadets,
                              SUM(CASE WHEN a.status='Present' THEN 1 ELSE 0 END) AS present,
                              SUM(CASE WHEN a.status='Late' THEN 1 ELSE 0 END) AS late,
                              SUM(CASE WHEN a.status='Absent' THEN 1 ELSE 0 END) AS absent,
                              SUM(CASE WHEN a.status='Excused' THEN 1 ELSE 0 END) AS excused,
                              SUM(CASE WHEN a.attendance_id IS NULL THEN 1 ELSE 0 END) AS not_recorded
                       FROM session_roster sr LEFT JOIN platoons p ON p.platoon_id=sr.platoon_id_at_session
                       LEFT JOIN attendance a ON a.schedule_id=sr.schedule_id AND a.cadet_id=sr.cadet_id
                       WHERE sr.schedule_id=:id GROUP BY sr.platoon_id_at_session,p.platoon_name ORDER BY p.platoon_name");
    $ps->execute([':id'=>$selectedId]); $platoonStats=$ps->fetchAll();
  }
}
$upcoming=$pdo->prepare("SELECT s.schedule_id,s.activity_name,s.activity_type,s.training_date,s.start_time,s.end_time,s.location,s.session_status,
                                (SELECT GROUP_CONCAT(p.platoon_name ORDER BY p.platoon_name SEPARATOR ', ') FROM schedule_platoons sp JOIN platoons p ON p.platoon_id=sp.platoon_id WHERE sp.schedule_id=s.schedule_id) AS platoon_names,
                                (SELECT COUNT(*) FROM session_roster sr WHERE sr.schedule_id=s.schedule_id) AS roster_count
                         FROM training_schedules s WHERE s.training_date>=:today AND s.session_status<>'Cancelled' ORDER BY s.training_date,s.start_time LIMIT 6");
$upcoming->execute([':today'=>$today]);
$recent=$pdo->query("SELECT l.log_id,l.event_type,l.source,l.recorded_at,c.first_name,c.last_name,c.student_id,s.activity_name,s.training_date,p.platoon_name
                     FROM attendance_logs l JOIN cadets c ON c.cadet_id=l.cadet_id JOIN training_schedules s ON s.schedule_id=l.schedule_id
                     LEFT JOIN session_roster sr ON sr.schedule_id=l.schedule_id AND sr.cadet_id=l.cadet_id
                     LEFT JOIN platoons p ON p.platoon_id=sr.platoon_id_at_session ORDER BY l.recorded_at DESC,l.log_id DESC LIMIT 8")->fetchAll();
$totals['session_roster']=$selected?(int)($selected['schedule_id']>0?$pdo->query('SELECT COUNT(*) FROM session_roster WHERE schedule_id='.(int)$selected['schedule_id'])->fetchColumn():0):0;
respond(['success'=>true,'today'=>$today,'counts'=>$counts,'totals'=>$totals,'selected_session'=>$selected,'sessions_today'=>$sessionsToday,'upcoming'=>$upcoming->fetchAll(),'platoons'=>$platoonStats,'recent'=>$recent]);
