<?php
require __DIR__ . '/config.php';
require_login('admin');

$rows = db()->query(
    "SELECT s.schedule_id, s.activity_name, s.training_date, s.start_time, s.end_time, s.location,
            COALESCE(p.platoon_name, 'All platoons') AS platoon_name,
            (SELECT COUNT(*) FROM attendance a WHERE a.schedule_id = s.schedule_id) AS attendance_records
     FROM training_schedules s
     LEFT JOIN platoons p ON p.platoon_id = s.platoon_id
     ORDER BY s.training_date ASC, s.start_time ASC, s.schedule_id ASC"
)->fetchAll();

function xml_value($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_XML1 | ENT_QUOTES, 'UTF-8');
}
function excel_cell($value, $type = 'String', $style = '') {
    $styleAttr = $style !== '' ? ' ss:StyleID="' . $style . '"' : '';
    return '<Cell' . $styleAttr . '><Data ss:Type="' . $type . '">' . xml_value($value) . '</Data></Cell>';
}

$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
$xml .= '<?mso-application progid="Excel.Sheet"?>' . "\n";
$xml .= '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">';
$xml .= '<Styles>';
$xml .= '<Style ss:ID="title"><Font ss:Bold="1" ss:Size="16" ss:Color="#FFFFFF"/><Interior ss:Color="#244A35" ss:Pattern="Solid"/><Alignment ss:Vertical="Center"/></Style>';
$xml .= '<Style ss:ID="meta"><Font ss:Italic="1" ss:Color="#53645A"/><Alignment ss:Vertical="Center"/></Style>';
$xml .= '<Style ss:ID="header"><Font ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#4D713B" ss:Pattern="Solid"/><Alignment ss:Horizontal="Center" ss:Vertical="Center"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#25382A"/></Borders></Style>';
$xml .= '<Style ss:ID="date"><NumberFormat ss:Format="yyyy-mm-dd"/></Style>';
$xml .= '<Style ss:ID="time"><NumberFormat ss:Format="hh:mm"/></Style>';
$xml .= '</Styles><Worksheet ss:Name="Training Schedules"><Table>';
foreach ([58,190,82,75,75,180,110,95] as $width) $xml .= '<Column ss:Width="' . $width . '"/>';
$xml .= '<Row ss:Height="30"><Cell ss:MergeAcross="7" ss:StyleID="title"><Data ss:Type="String">ADSSU ROTC TRAINING SCHEDULES</Data></Cell></Row>';
$xml .= '<Row ss:Height="20">' . excel_cell('Exported: ' . date('Y-m-d H:i:s') . ' Asia/Manila', 'String', 'meta') . '<Cell ss:MergeAcross="6" ss:StyleID="meta"><Data ss:Type="String">All training schedules in the database, not only the current search results.</Data></Cell></Row>';
$headers = ['Schedule ID','Activity','Training Date','Start Time','End Time','Location','Platoon','Attendance Records'];
$xml .= '<Row ss:Height="24">';
foreach ($headers as $header) $xml .= excel_cell($header, 'String', 'header');
$xml .= '</Row>';
foreach ($rows as $row) {
    $xml .= '<Row>';
    $xml .= excel_cell($row['schedule_id'], 'Number');
    $xml .= excel_cell($row['activity_name']);
    $xml .= excel_cell(substr((string)$row['training_date'], 0, 10) . 'T00:00:00.000', 'DateTime', 'date');
    $xml .= excel_cell('1899-12-31T' . substr((string)$row['start_time'], 0, 8), 'DateTime', 'time');
    $xml .= excel_cell('1899-12-31T' . substr((string)$row['end_time'], 0, 8), 'DateTime', 'time');
    $xml .= excel_cell($row['location'] ?? '');
    $xml .= excel_cell($row['platoon_name']);
    $xml .= excel_cell($row['attendance_records'], 'Number');
    $xml .= '</Row>';
}
$xml .= '</Table><WorksheetOptions xmlns="urn:schemas-microsoft-com:office:excel"><FreezePanes/><FrozenNoSplit/><SplitHorizontal>3</SplitHorizontal><TopRowBottomPane>3</TopRowBottomPane><ProtectObjects>False</ProtectObjects><ProtectScenarios>False</ProtectScenarios></WorksheetOptions></Worksheet></Workbook>';

while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: application/vnd.ms-excel; charset=utf-8');
header('Content-Disposition: attachment; filename="ADSSU-ROTC-Training-Schedules.xls"');
header('Content-Length: ' . strlen($xml));
echo $xml;
exit;
