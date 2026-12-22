<?php
require __DIR__ . '/config.php';
require_login('admin');

$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

function platoon_fields($b) {
    $name = trim(isset($b['platoon_name']) ? (string)$b['platoon_name'] : '');
    $desc = trim(isset($b['description']) ? (string)$b['description'] : '');
    if ($name === '') {
        fail('Platoon name is required.');
    }
    if (strlen($name) > 50 || strlen($desc) > 150) {
        fail('Platoon name or description is too long.');
    }
    return [$name, $desc === '' ? null : $desc];
}

if ($method === 'GET') {
    $includeInactive = (($_GET['include_inactive'] ?? '') === '1');
    $st = $pdo->prepare(
        'SELECT p.platoon_id, p.platoon_name, p.description, p.is_active,
                COUNT(CASE WHEN c.is_archived=0 THEN c.cadet_id END) AS cadet_count
         FROM platoons p LEFT JOIN cadets c ON c.platoon_id = p.platoon_id
         WHERE (:include_inactive=1 OR p.is_active=1)
         GROUP BY p.platoon_id, p.platoon_name, p.description, p.is_active ORDER BY p.platoon_name'
    );
    $st->execute([':include_inactive' => $includeInactive ? 1 : 0]);
    $rows = $st->fetchAll();
    respond(['success' => true, 'data' => $rows]);
}

if ($method === 'POST' && ($_GET['action'] ?? '') === 'restore') {
    if ($id <= 0) fail('Missing platoon ID.');
    $pdo->prepare('UPDATE platoons SET is_active=1 WHERE platoon_id=:id')->execute([':id'=>$id]);
    audit_event('platoon_restored','platoon',$id);
    respond(['success'=>true,'message'=>'Platoon restored.']);
}

if ($method === 'POST' || $method === 'PUT') {
    list($name, $desc) = platoon_fields(body());
    $dup = $pdo->prepare('SELECT platoon_id FROM platoons WHERE platoon_name = :n AND platoon_id <> :id');
    $dup->execute([':n' => $name, ':id' => $id]);
    if ($dup->fetch()) {
        fail('A platoon with that name already exists.', 409);
    }
    if ($method === 'POST') {
        $pdo->prepare('INSERT INTO platoons (platoon_name, description) VALUES (:n, :d)')->execute([':n' => $name, ':d' => $desc]);
        respond(['success' => true, 'message' => 'Platoon added.']);
    }
    if ($id <= 0) {
        fail('Missing platoon id.');
    }
    $pdo->prepare('UPDATE platoons SET platoon_name = :n, description = :d WHERE platoon_id = :id')->execute([':n' => $name, ':d' => $desc, ':id' => $id]);
    respond(['success' => true, 'message' => 'Platoon updated.']);
}

if ($method === 'DELETE') {
    if ($id <= 0) fail('Missing platoon ID.');
    $c = $pdo->prepare('SELECT COUNT(*) FROM cadets WHERE platoon_id = :id AND is_archived=0');
    $c->execute([':id' => $id]);
    if ((int)$c->fetchColumn() > 0) {
        fail('This platoon still has active cadets. Transfer or archive them before archiving the platoon.', 409);
    }
    $pdo->prepare('UPDATE platoons SET is_active=0 WHERE platoon_id=:id')->execute([':id'=>$id]);
    audit_event('platoon_archived','platoon',$id);
    respond(['success' => true, 'message' => 'Platoon archived. Existing training and attendance history is preserved.']);
}

fail('Unsupported request.', 405);
