<?php
require_once __DIR__ . '/../rotc/api/search.php';

$base = 'SELECT c.cadet_id FROM cadets c WHERE 1 = 1';
[$sql, $params] = append_cadet_search_filter($base, [], 'Dela Cruz, Juan');
if (substr_count($sql, " ESCAPE '!'") !== 15 || substr_count($sql, ' AND (') !== 3) {
    fwrite(STDERR, "FAIL: every name token must be applied as a required identity match\n");
    exit(1);
}
if (($params[':cadet_search_0_0'] ?? '') !== '%Dela%' || ($params[':cadet_search_1_0'] ?? '') !== '%Cruz%' || ($params[':cadet_search_2_0'] ?? '') !== '%Juan%') {
    fwrite(STDERR, "FAIL: comma-separated full-name tokens were not normalized\n");
    exit(1);
}
[$idSql, $idParams] = append_cadet_search_filter($base, [], '2024-0001');
if (strpos($idSql, 'c.student_id LIKE :cadet_search_0_0') === false || ($idParams[':cadet_search_0_0'] ?? '') !== '%2024-0001%') {
    fwrite(STDERR, "FAIL: Student ID lookup was not included\n");
    exit(1);
}
[, $wildcardParams] = append_cadet_search_filter($base, [], 'A%_B');
if (($wildcardParams[':cadet_search_0_0'] ?? '') !== '%A!%!_B%') {
    fwrite(STDERR, "FAIL: LIKE wildcard characters were not escaped\n");
    exit(1);
}
[$emptySql, $emptyParams] = append_cadet_search_filter($base, [], '   ');
if ($emptySql !== $base || $emptyParams !== []) {
    fwrite(STDERR, "FAIL: empty search should not add a filter\n");
    exit(1);
}

echo "Cadet name and Student ID search tests passed.\n";
