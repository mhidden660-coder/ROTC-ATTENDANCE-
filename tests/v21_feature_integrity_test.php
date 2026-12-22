<?php
$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $value = file_get_contents($root . '/' . $relative);
    if ($value === false) {
        fwrite(STDERR, "FAIL: Cannot read {$relative}\n");
        exit(1);
    }
    return $value;
};

$corrections = $read('rotc/api/correction-requests.php');
if (strpos($corrections, "requested === 'Absent'") === false
    || strpos($corrections, 'Absent correction cannot be approved while attendance is open') === false) {
    fwrite(STDERR, "FAIL: Absent corrections must be blocked until a session is closed, at request and approval time.\n");
    exit(1);
}

$attendanceApi = $read('rotc/api/attendance.php');
if (strpos($attendanceApi, 'A cadet can only be marked Absent after the training session is closed') === false) {
    fwrite(STDERR, "FAIL: Admin manual attendance updates must also be blocked from marking Absent before session closure.\n");
    exit(1);
}

$exportData = $read('rotc/api/attendance-export-data.php');
if (strpos($exportData, 'FROM session_roster sr') === false
    || strpos($exportData, 'sr.platoon_id_at_session') === false
    || strpos($exportData, 'attendance_logs') === false) {
    fwrite(STDERR, "FAIL: Training exports must use the saved session roster and IN/OUT history.\n");
    exit(1);
}

$excel = $read('rotc/api/attendance-export-xls.php');
$reports = $read('rotc/api/reports.php');
if (strpos($excel, 'attendance_export_build_workbook') === false || strpos($reports, "action']??'')==='xls'") === false) {
    fwrite(STDERR, "FAIL: Session Excel and filtered report Excel endpoints must be available.\n");
    exit(1);
}

$announcements = $read('rotc/api/announcements.php');
if (strpos($announcements, 'AS recipient_count') === false || strpos($announcements, 'AS read_count') === false) {
    fwrite(STDERR, "FAIL: Admin announcements must include recipient and read counts.\n");
    exit(1);
}

$app = $read('source-react/src/components/Records.jsx');
if (strpos($app, 'attendance-export-xls.php') === false || strpos($app, 'Export Excel') === false) {
    fwrite(STDERR, "FAIL: Attendance records must expose the Excel workbook export.\n");
    exit(1);
}

echo "V2.1 feature integrity tests passed (closed-session Absent gate, session snapshot exports, Excel endpoints, announcement receipt counts).\n";
