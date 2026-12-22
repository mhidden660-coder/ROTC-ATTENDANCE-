<?php
require __DIR__ . '/config.php';
$user=require_login('admin');
$pdo=db();
$action=(string)($_GET['action']??'');

if ($action==='audit' && $_SERVER['REQUEST_METHOD']==='GET') {
    $rows=$pdo->query("SELECT a.audit_id,a.action,a.entity_type,a.entity_id,a.details_json,a.ip_address,a.created_at,u.username
                       FROM audit_logs a LEFT JOIN users u ON u.user_id=a.user_id ORDER BY a.created_at DESC,a.audit_id DESC LIMIT 500")->fetchAll();
    respond(['success'=>true,'data'=>$rows]);
}
if ($action==='backups' && $_SERVER['REQUEST_METHOD']==='GET') {
    $rows=$pdo->query('SELECT b.backup_id,b.backup_type,b.file_name,b.created_at,u.username FROM backup_events b LEFT JOIN users u ON u.user_id=b.created_by ORDER BY b.created_at DESC LIMIT 100')->fetchAll();
    respond(['success'=>true,'data'=>$rows]);
}
if ($action==='backup' && $_SERVER['REQUEST_METHOD']==='GET') {
    $tables=[
      'platoons','cadets','users','training_schedules','attendance','attendance_logs','login_attempts','audit_logs',
      'schema_migrations','schedule_platoons','session_roster','cadet_platoon_history','announcements',
      'announcement_platoons','announcement_cadets','announcement_reads','attendance_correction_requests','backup_events'
    ];
    $file='ADSSU-ROTC-backup-'.date('Ymd-His').'.sql';
    $pdo->prepare("INSERT INTO backup_events (created_by,backup_type,file_name) VALUES (:uid,'SQL',:file)")->execute([':uid'=>$user['user_id'],':file'=>$file]);
    audit_event('database_backup_created','database',null,['file_name'=>$file]);
    $sql="-- ADSSU ROTC V2.1 database backup\n-- Created in Asia/Manila: ".date('Y-m-d H:i:s')."\n-- Contains credentials hashes and cadet records. Store securely.\nSET FOREIGN_KEY_CHECKS=0;\n";
    foreach ($tables as $table) {
        $exists=$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=:t');
        $exists->execute([':t'=>$table]);
        if (!(int)$exists->fetchColumn()) continue;
        $create=$pdo->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM);
        if (!$create || empty($create[1])) continue;
        $sql.="\nDROP TABLE IF EXISTS `{$table}`;\n".$create[1].";\n";
        $rows=$pdo->query('SELECT * FROM `'.$table.'`');
        while ($row=$rows->fetch(PDO::FETCH_NUM)) {
            $values=[];
            foreach ($row as $value) $values[]=$value===null?'NULL':$pdo->quote((string)$value);
            $sql.='INSERT INTO `'.$table.'` VALUES ('.implode(',',$values).");\n";
        }
    }
    $sql.="\nSET FOREIGN_KEY_CHECKS=1;\n";
    while (ob_get_level()>0) ob_end_clean();
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$file.'"');
    header('Content-Length: '.strlen($sql));
    echo $sql; exit;
}
fail('Unsupported system action.',404);
