<?php
require __DIR__ . '/config.php';
$user = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Use POST to upload an ID photo.', 405);
}

$payload = body();
$photoData = isset($payload['photo_data']) ? (string)$payload['photo_data'] : '';
if ($photoData === '') {
    fail('No photo data was received. Choose a photo and try again.');
}

// A cadet can only ever change their own photo: the cadet id comes from the
// login session and any cadet_id in the request is ignored. An administrator
// must say which cadet the photo belongs to (ID Cards screen).
$isAdmin = $user['role'] === 'admin';
if ($isAdmin) {
    $cadetId = isset($payload['cadet_id']) ? (int)$payload['cadet_id'] : 0;
    if ($cadetId <= 0) {
        fail('Choose which cadet this photo belongs to.');
    }
} else {
    $cadetId = (int)$user['cadet_id'];
}

$pdo = db();
$exists = $pdo->prepare('SELECT cadet_id FROM cadets WHERE cadet_id = :id LIMIT 1');
$exists->execute([':id' => $cadetId]);
if (!$exists->fetchColumn()) {
    fail($isAdmin
        ? 'That cadet record was not found.'
        : 'Your cadet account is not linked to a cadet record. Please contact the ROTC administrator.', 404);
}

// Save a fresh unique file, commit its path, then remove the previous
// photo and any older leftovers for this cadet. Failed updates keep the old file.
$photoPath = replace_cadet_photo($pdo, $cadetId, $photoData);

$select = $pdo->prepare(
    'SELECT c.cadet_id, c.student_id, c.first_name, c.last_name, c.course, c.year_level,
            c.contact_no, c.address, c.email, c.facebook, c.photo_path, c.platoon_id, c.qr_code,
            p.platoon_name
     FROM cadets c LEFT JOIN platoons p ON p.platoon_id = c.platoon_id
     WHERE c.cadet_id = :id LIMIT 1'
);
$select->execute([':id' => $cadetId]);
$cadet = $select->fetch();
if (!$cadet || !hash_equals($photoPath, (string)($cadet['photo_path'] ?? ''))) {
    fail('The photo file was written, but MySQL did not keep its photo path. Check the cadets.photo_path column and try again.', 500);
}

$diskPath = __DIR__ . '/../' . $photoPath;
clearstatcache(true, $diskPath);
if (!is_file($diskPath) || !is_readable($diskPath) || (int)filesize($diskPath) < 100) {
    fail('MySQL saved the photo path, but Apache cannot read the file from rotc/' . $photoPath . '. Check folder permissions.', 500);
}
$verified = @getimagesize($diskPath);
if (!$verified || !in_array($verified['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
    fail('The saved photo file is present, but the server cannot decode it as a supported image.', 500);
}

respond([
    'success' => true,
    'message' => $isAdmin ? 'The ID photo was saved and verified on the server.' : 'Your ID photo was saved and verified on the server.',
    'photo_path' => $photoPath,
    'photo_size' => (int)filesize($diskPath),
    'photo_mime' => $verified['mime'],
    'file_verified' => true,
    'cadet' => $cadet,
]);
