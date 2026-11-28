<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/assignment-workflow-service.php';

require_http_methods(['GET','HEAD']);
require_placeholder_route_access();
$db = db_connect();
$institutionId = authenticated_institution_id(['super_admin','admin','staff']);
if ($institutionId === null || !assignment_author_can_view($db, $institutionId)) {
    http_response_code(403);
    exit('Forbidden.');
}
$fileId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($fileId === false) {
    http_response_code(404);
    exit('File not found.');
}
$statement = $db->prepare(
    'SELECT f.*
     FROM assignment_submission_files f
     JOIN assignment_submissions sub
       ON sub.institution_id = f.institution_id AND sub.id = f.submission_id
     WHERE f.institution_id = ? AND f.id = ? LIMIT 1'
);
$statement->bind_param('ii', $institutionId, $fileId);
$statement->execute();
$file = $statement->get_result()->fetch_assoc();
$statement->close();
$resolved = is_array($file) ? assignment_resolve_file($file, false) : null;
if (!is_array($resolved)) {
    http_response_code(404);
    exit('File not found.');
}
header('Content-Type: ' . $resolved['mime']);
header('Content-Disposition: attachment; filename="' . str_replace(['"',"\r","\n"], '', $resolved['name']) . '"');
header('Content-Length: ' . (string) filesize($resolved['path']));
readfile($resolved['path']);
