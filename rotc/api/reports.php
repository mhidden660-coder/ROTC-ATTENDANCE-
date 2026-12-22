<?php
require __DIR__ . '/config.php';
require_once __DIR__ . '/search.php';
$user=require_login('admin');
$pdo=db();
$from=trim((string)($_GET['from']??''));
$to=trim((string)($_GET['to']??''));
$scheduleId=(int)($_GET['schedule_id']??0);
$platoonId=(int)($_GET['platoon_id']??0);
$status=trim((string)($_GET['status']??''));
$q=trim((string)($_GET['q']??''));
if ($from!=='' && !valid_date($from)) fail('Start date is invalid.');
if ($to!=='' && !valid_date($to)) fail('End date is invalid.');
if ($from!=='' && $to!=='' && $to<$from) fail('End date must not be earlier than start date.');
if ($status!=='' && !in_array($status,['Present','Late','Absent','Excused'],true)) fail('Invalid attendance status.');

$sql="SELECT a.attendance_id,a.schedule_id,a.cadet_id,a.status,a.method,a.time_recorded,a.first_in_at,a.last_out_at,
             a.correction_reason,a.corrected_at,c.student_id,c.first_name,c.last_name,c.course,c.year_level,
             p.platoon_name,s.activity_name,s.activity_type,s.training_date,s.start_time,s.end_time,s.session_status
      FROM attendance a JOIN cadets c ON c.cadet_id=a.cadet_id
      JOIN training_schedules s ON s.schedule_id=a.schedule_id
      LEFT JOIN session_roster sr ON sr.schedule_id=a.schedule_id AND sr.cadet_id=a.cadet_id
      LEFT JOIN platoons p ON p.platoon_id=sr.platoon_id_at_session WHERE 1=1";
$params=[];
if ($from!=='') {$sql.=' AND s.training_date>=:from_date';$params[':from_date']=$from;}
if ($to!=='') {$sql.=' AND s.training_date<=:to_date';$params[':to_date']=$to;}
if ($scheduleId>0) {$sql.=' AND s.schedule_id=:sid';$params[':sid']=$scheduleId;}
if ($platoonId>0) {$sql.=' AND sr.platoon_id_at_session=:pid';$params[':pid']=$platoonId;}
if ($status!=='') {$sql.=' AND a.status=:status';$params[':status']=$status;}
if ($q!=='') {$sql.=' AND (c.student_id LIKE :q1 OR c.first_name LIKE :q2 OR c.last_name LIKE :q3)';$like='%'.$q.'%';$params[':q1']=$like;$params[':q2']=$like;$params[':q3']=$like;}
$sql.=' ORDER BY s.training_date DESC,s.start_time DESC,c.last_name,c.first_name LIMIT 10000';
$st=$pdo->prepare($sql);$st->execute($params);$rows=$st->fetchAll();
if (($_GET['action']??'')==='xls') {
    audit_event('report_excel_exported','report',null,['rows'=>count($rows)]);
    $escape = static function ($value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    };
    $columns = [
        'Training date' => 'training_date', 'Activity' => 'activity_name',
        'Student ID' => 'student_id', 'Cadet name' => null,
        'Course' => 'course', 'Year level' => 'year_level',
        'Platoon' => 'platoon_name', 'Status' => 'status',
        'Method' => 'method', 'First IN' => 'first_in_at',
        'Last OUT' => 'last_out_at', 'Correction reason' => 'correction_reason',
        'Corrected at' => 'corrected_at',
    ];
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<?mso-application progid="Excel.Sheet"?>' . "\n";
    $xml .= '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">';
    $xml .= '<Styles><Style ss:ID="title"><Font ss:Bold="1" ss:Size="14" ss:Color="#FFFFFF"/><Interior ss:Color="#244A35" ss:Pattern="Solid"/></Style><Style ss:ID="header"><Font ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#4D713B" ss:Pattern="Solid"/></Style></Styles>';
    $xml .= '<Worksheet ss:Name="Attendance Report"><Table>';
    $xml .= '<Row><Cell ss:MergeAcross="' . (count($columns)-1) . '" ss:StyleID="title"><Data ss:Type="String">ADSSU ROTC ATTENDANCE REPORT</Data></Cell></Row>';
    $xml .= '<Row><Cell><Data ss:Type="String">Generated (Asia/Manila)</Data></Cell><Cell ss:MergeAcross="' . (count($columns)-2) . '"><Data ss:Type="String">' . $escape(date('Y-m-d h:i A')) . '</Data></Cell></Row>';
    $xml .= '<Row>';
    foreach (array_keys($columns) as $label) $xml .= '<Cell ss:StyleID="header"><Data ss:Type="String">' . $escape($label) . '</Data></Cell>';
    $xml .= '</Row>';
    foreach ($rows as $row) {
        $xml .= '<Row>';
        foreach ($columns as $key => $field) {
            if ($field === null) $value = trim((string)$row['last_name'] . ', ' . (string)$row['first_name']);
            else $value = $row[$field] ?? '';
            $xml .= '<Cell><Data ss:Type="String">' . $escape($value) . '</Data></Cell>';
        }
        $xml .= '</Row>';
    }
    $xml .= '</Table></Worksheet></Workbook>';
    while (ob_get_level()>0) ob_end_clean();
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="ADSSU-ROTC-Filtered-Report-' . date('Ymd-His') . '.xls"');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $xml; exit;
}

if (($_GET['action']??'')==='csv') {
    audit_event('report_csv_exported','report',null,['rows'=>count($rows)]);
    while (ob_get_level()>0) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ADSSU-ROTC-Attendance-Report-'.date('Ymd-His').'.csv"');
    $out=fopen('php://output','w');
    fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['Training date','Activity','Student ID','Cadet name','Course','Year','Platoon','Status','Method','First IN','Last OUT','Corrected at']);
    foreach ($rows as $r) {
        $fields=[$r['training_date'],$r['activity_name'],$r['student_id'],$r['last_name'].', '.$r['first_name'],$r['course'],$r['year_level'],$r['platoon_name'],$r['status'],$r['method'],$r['first_in_at'],$r['last_out_at'],$r['corrected_at']];
        foreach ($fields as &$v) { $v=(string)($v??''); if ($v!=='' && preg_match('/^[=+@\-]/',$v)) $v="'".$v; } unset($v);
        fputcsv($out,$fields);
    }
    fclose($out); exit;
}
$totals=['Present'=>0,'Late'=>0,'Absent'=>0,'Excused'=>0];
foreach ($rows as $r) if (isset($totals[$r['status']])) $totals[$r['status']]++;
respond(['success'=>true,'data'=>$rows,'totals'=>$totals,'row_count'=>count($rows),'filters'=>['from'=>$from,'to'=>$to,'schedule_id'=>$scheduleId,'platoon_id'=>$platoonId,'status'=>$status,'q'=>$q]]);
