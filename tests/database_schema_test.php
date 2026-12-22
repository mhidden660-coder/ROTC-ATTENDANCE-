<?php
$root = dirname(__DIR__);
$sqlPath = $root . '/database.sql';
$sql = file_get_contents($sqlPath);
if ($sql === false) {
    fwrite(STDERR, "FAIL: Could not read the consolidated fresh-install database.sql file.\n");
    exit(1);
}

$requiredTables = [
    'platoons', 'cadets', 'users', 'training_schedules',
    'attendance', 'attendance_logs', 'login_attempts', 'audit_logs',
    'schema_migrations', 'schedule_platoons', 'session_roster',
    'cadet_platoon_history', 'announcements', 'announcement_platoons',
    'announcement_cadets', 'announcement_reads',
    'attendance_correction_requests', 'backup_events',
];
foreach ($requiredTables as $table) {
    if (!preg_match('/CREATE\\s+TABLE\\s+(?:IF\\s+NOT\\s+EXISTS\\s+)?`?' . preg_quote($table, '/') . '`?\\s*\\(/i', $sql)) {
        fwrite(STDERR, "FAIL: Fresh-install SQL is missing required table {$table}.\n");
        exit(1);
    }
}

foreach (['platoons', 'cadets', 'users', 'training_schedules', 'attendance', 'attendance_logs', 'login_attempts', 'audit_logs'] as $table) {
    if (!preg_match('/DROP\\s+TABLE\\s+IF\\s+EXISTS\\s+`?' . preg_quote($table, '/') . '`?\\s*;/i', $sql)) {
        fwrite(STDERR, "FAIL: Fresh-install SQL does not clear old {$table} table before rebuilding.\n");
        exit(1);
    }
}

$requiredColumns = [
    'student_id', 'first_name', 'last_name', 'course', 'year_level',
    'contact_no', 'address', 'email', 'facebook', 'photo_path', 'qr_code',
    'password_hash', 'must_change_password', 'event_type', 'recorded_by',
    'ip_address', 'details_json', 'is_archived', 'locked_until',
    'session_status', 'grace_minutes', 'roster_is_complete', 'first_in_at',
    'last_out_at', 'correction_reason', 'platoon_id_at_session',
];
foreach ($requiredColumns as $column) {
    if (stripos($sql, $column) === false) {
        fwrite(STDERR, "FAIL: Fresh-install SQL is missing required column {$column}.\n");
        exit(1);
    }
}

if (stripos($sql, "ENUM('admin','cadet')") === false) {
    fwrite(STDERR, "FAIL: Database roles must be exactly admin and cadet.\n");
    exit(1);
}
if (preg_match("/ENUM\\s*\\([^)]*['\"]s1['\"]/i", $sql)) {
    fwrite(STDERR, "FAIL: A separate S1 role must not be defined.\n");
    exit(1);
}
if (stripos($sql, 'DROP TABLE IF EXISTS') === false || stripos($sql, 'FRESH INSTALL ONLY') === false) {
    fwrite(STDERR, "FAIL: database.sql must clearly identify its fresh-install/destructive behavior.\n");
    exit(1);
}

$migrationPath = $root . '/migrations/upgrade_v1_1_to_v2_1.sql';
$migration = file_get_contents($migrationPath);
if ($migration === false) {
    fwrite(STDERR, "FAIL: Missing V1.1 -> V2.1 migration SQL.\n");
    exit(1);
}
if (preg_match('/\\b(DROP\\s+TABLE|TRUNCATE\\s+TABLE|DELETE\\s+FROM|DROP\\s+DATABASE)\\b/i', $migration)) {
    fwrite(STDERR, "FAIL: Upgrade migration contains a destructive table/data statement.\n");
    exit(1);
}
foreach (['session_roster', 'schedule_platoons', 'announcements', 'announcement_reads', 'attendance_correction_requests', 'backup_events', 'roster_is_complete', 'Excused'] as $required) {
    if (stripos($migration, $required) === false) {
        fwrite(STDERR, "FAIL: Upgrade migration is missing {$required}.\n");
        exit(1);
    }
}
if (stripos($migration, '20261222_v1_1_to_v2_1') === false || stripos($migration, 'USE rotc_attendance') === false) {
    fwrite(STDERR, "FAIL: Upgrade migration is missing its database selection or migration marker.\n");
    exit(1);
}

$extraSqlFiles = glob($root . '/*.sql') ?: [];
if (count($extraSqlFiles) !== 1 || basename($extraSqlFiles[0]) !== 'database.sql') {
    fwrite(STDERR, "FAIL: Project root must contain database.sql as its only SQL file.\n");
    exit(1);
}

$apiConfig = file_get_contents($root . '/rotc/api/config.php');
if ($apiConfig === false || strpos($apiConfig, 'migration_repair_training_schedules.sql') !== false) {
    fwrite(STDERR, "FAIL: API configuration refers to an obsolete migration file.\n");
    exit(1);
}

echo "Database tests passed (fresh schema, additive upgrade migration, V2.1 tables/columns, and exactly two roles).\n";
