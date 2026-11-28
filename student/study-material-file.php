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
if ($material === null || $material['file_extension'] !== 'pdf' || $file === null) {
    http_response_code(404);
    exit('The PDF is unavailable.');
}
$size = filesize($file['path']);
if (!is_int($size) || $size < 1) {
    http_response_code(404);
    exit('The PDF is unavailable.');
}
$start = 0;
$end = $size - 1;
$partial = false;
$range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
if ($range !== '') {
    if (preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $matches) !== 1
        || ($matches[1] === '' && $matches[2] === '')) {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }
    if ($matches[1] === '') {
        $suffixLength = filter_var($matches[2], FILTER_VALIDATE_INT);
        if ($suffixLength === false || $suffixLength < 1) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $start = max(0, $size - $suffixLength);
    } else {
        $rangeStart = filter_var($matches[1], FILTER_VALIDATE_INT);
        $rangeEnd = $matches[2] === '' ? $size - 1 : filter_var($matches[2], FILTER_VALIDATE_INT);
        if ($rangeStart === false || $rangeEnd === false || $rangeStart >= $size || $rangeEnd < $rangeStart) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $start = (int) $rangeStart;
        $end = min((int) $rangeEnd, $size - 1);
    }
    $partial = true;
}
$handle = fopen($file['path'], 'rb');
if ($handle === false) {
    http_response_code(500);
    exit('The PDF could not be opened.');
}
if ($start > 0 && fseek($handle, $start) !== 0) {
    fclose($handle);
    http_response_code(500);
    exit('The PDF could not be opened.');
}
header('Content-Type: application/pdf');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="study-material.pdf"');
header('Cache-Control: private, no-store');
header('Accept-Ranges: bytes');
if ($partial) {
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}
$remaining = $end - $start + 1;
header('Content-Length: ' . $remaining);
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    while ($remaining > 0 && !feof($handle)) {
        $chunk = fread($handle, min(65536, $remaining));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        $remaining -= strlen($chunk);
    }
}
fclose($handle);
