<?php
/** Load the saved session roster so exports preserve historical platoon assignment. */
function attendance_export_load_session_data(PDO $pdo, int $scheduleId): array {
    $scheduleStmt = $pdo->prepare(
        "SELECT s.schedule_id, s.activity_name, s.activity_type, s.training_date,
                s.start_time, s.end_time, s.location, s.platoon_id,
                GROUP_CONCAT(DISTINCT p.platoon_name ORDER BY p.platoon_name SEPARATOR ', ') AS selected_platoon_names,
                COUNT(DISTINCT sp.platoon_id) AS selected_platoon_count
         FROM training_schedules s
         LEFT JOIN schedule_platoons sp ON sp.schedule_id=s.schedule_id
         LEFT JOIN platoons p ON p.platoon_id=sp.platoon_id
         WHERE s.schedule_id=:sid GROUP BY s.schedule_id"
    );
    $scheduleStmt->execute([':sid' => $scheduleId]);
    $schedule = $scheduleStmt->fetch();
    if (!$schedule) fail('The selected training session could not be found.', 404);

    if ((int)$schedule['selected_platoon_count'] > 0) {
        $schedule['export_scope_label'] = 'Selected platoons: ' . (string)$schedule['selected_platoon_names'];
        // Presentation-only sentinel for older document templates. Never persisted.
        $schedule['platoon_id'] = -1;
        $schedule['scheduled_platoon_name'] = (string)$schedule['selected_platoon_names'];
    } else {
        $schedule['export_scope_label'] = 'All active cadets at session creation';
        $schedule['platoon_id'] = null;
        $schedule['scheduled_platoon_name'] = null;
    }

    $cadetStmt = $pdo->prepare(
        "SELECT sr.cadet_id, sr.platoon_id_at_session,
                c.student_id, c.first_name, c.last_name, c.course, c.year_level,
                p.platoon_name, a.status, a.method, a.time_recorded,
                a.first_in_at AS first_in, a.last_out_at AS last_out,
                (SELECT MIN(l.recorded_at) FROM attendance_logs l
                 WHERE l.schedule_id=:sid_qr AND l.cadet_id=sr.cadet_id AND l.event_type='IN' AND l.source='QR') AS first_qr_in,
                (SELECT COUNT(*) FROM attendance_logs l
                 WHERE l.schedule_id=:sid_in AND l.cadet_id=sr.cadet_id AND l.event_type='IN') AS in_count,
                (SELECT COUNT(*) FROM attendance_logs l
                 WHERE l.schedule_id=:sid_out AND l.cadet_id=sr.cadet_id AND l.event_type='OUT') AS out_count
         FROM session_roster sr
         JOIN cadets c ON c.cadet_id=sr.cadet_id
         LEFT JOIN platoons p ON p.platoon_id=sr.platoon_id_at_session
         LEFT JOIN attendance a ON a.schedule_id=sr.schedule_id AND a.cadet_id=sr.cadet_id
         WHERE sr.schedule_id=:sid_roster
         ORDER BY p.platoon_name, c.last_name, c.first_name, c.student_id"
    );
    $cadetStmt->execute([
        ':sid_qr' => $scheduleId,
        ':sid_in' => $scheduleId,
        ':sid_out' => $scheduleId,
        ':sid_roster' => $scheduleId,
    ]);

    $groups = [];
    foreach ($cadetStmt->fetchAll() as $cadet) {
        $key = $cadet['platoon_id_at_session'] === null ? 'unassigned' : (string)$cadet['platoon_id_at_session'];
        $groupName = $cadet['platoon_name'] ?: 'Unassigned Cadets';
        if (!isset($groups[$key])) $groups[$key] = ['name' => $groupName, 'rows' => []];
        $cadet['export_status'] = $cadet['status'] ?: 'Not Recorded';
        $groups[$key]['rows'][] = $cadet;
    }

    $eventStmt = $pdo->prepare(
        "SELECT p.platoon_name, c.student_id, c.first_name, c.last_name,
                l.event_type, l.recorded_at, l.source
         FROM attendance_logs l
         JOIN session_roster sr ON sr.schedule_id=l.schedule_id AND sr.cadet_id=l.cadet_id
         JOIN cadets c ON c.cadet_id=l.cadet_id
         LEFT JOIN platoons p ON p.platoon_id=sr.platoon_id_at_session
         WHERE l.schedule_id=:sid ORDER BY l.recorded_at, l.log_id"
    );
    $eventStmt->execute([':sid' => $scheduleId]);

    return ['schedule' => $schedule, 'groups' => array_values($groups), 'events' => $eventStmt->fetchAll()];
}
