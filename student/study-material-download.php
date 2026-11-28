<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/study-material-service.php';
require_once __DIR__ . '/../services/student-portal-service.php';

require_http_methods(['GET','HEAD']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
$materialId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($context === null || $materialId === false) {
    http_response_code(404);
    exit('Not found.');
}
$material = study_material_authorized_for_student($db, (int) $context['institution_id'], (int) $context['student_id'], (int) $materialId);
$file = $material !== null ? study_material_resolve_file($material) : null;
if ($material === null || $file === null) {
    http_response_code(404);
    exit('The study material is unavailable.');
}
study_material_record_download($db, (int) $context['institution_id'], (int) $context['student_id'], (int) $materialId);
header('Content-Type: application/octet-stream');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: attachment; filename="' . str_replace(['"',"\r","\n"], '_', (string) $material['original_filename']) . '"');
header('Cache-Control: private, no-store');
header('Content-Length: ' . (string) filesize($file['path']));
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    readfile($file['path']);
}
