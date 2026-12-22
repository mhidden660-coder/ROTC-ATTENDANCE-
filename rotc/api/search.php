<?php
/**
 * Add a robust cadet identity search to an existing SQL query.
 * Every typed word must match the same cadet's Student ID, first name,
 * last name, or either full-name order. Commas are treated as separators,
 * so both "First Last" and "Last, First" work.
 */
function append_cadet_search_filter($sql, $params, $query, $alias = 'c') {
    $alias = preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', (string)$alias) ? $alias : 'c';
    $query = trim(str_replace("\xC2\xA0", ' ', (string)$query));
    if ($query === '') return [$sql, $params];

    $normalized = preg_replace('/[,;]+/u', ' ', $query);
    $tokens = preg_split('/\s+/u', trim((string)$normalized), -1, PREG_SPLIT_NO_EMPTY);
    if (!$tokens) return [$sql, $params];

    // A generous limit prevents pathological URLs while supporting full names.
    $tokens = array_slice($tokens, 0, 8);
    $identityFields = [
        $alias . '.student_id',
        $alias . '.first_name',
        $alias . '.last_name',
        "CONCAT_WS(' ', {$alias}.first_name, {$alias}.last_name)",
        "CONCAT_WS(' ', {$alias}.last_name, {$alias}.first_name)",
    ];

    foreach ($tokens as $index => $token) {
        $token = trim((string)$token);
        if ($token === '') continue;
        $escaped = strtr($token, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $conditions = [];
        foreach ($identityFields as $fieldIndex => $field) {
            $placeholder = ':cadet_search_' . $index . '_' . $fieldIndex;
            $conditions[] = $field . ' LIKE ' . $placeholder . " ESCAPE '!'";
            $params[$placeholder] = '%' . $escaped . '%';
        }
        if ($conditions) $sql .= ' AND (' . implode(' OR ', $conditions) . ')';
    }

    return [$sql, $params];
}
