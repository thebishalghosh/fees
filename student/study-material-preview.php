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
$material = study_material_authorized_for_student(
    $db,
    (int) $context['institution_id'],
    (int) $context['student_id'],
    (int) $materialId
);
if ($material === null || $material['file_extension'] !== 'pdf') {
    http_response_code(404);
    exit('The PDF is unavailable.');
}
$file = study_material_resolve_file($material);
if ($file === null) {
    http_response_code(404);
    exit('The PDF is unavailable.');
}

render_app_page_start(
    (string) $material['title'],
    'Secure full-screen PDF reader.',
    'student',
    ['pdf-reader.css'],
    'study-material-reader'
);
?>
<main class="pdf-reader" id="pdf-reader">
    <header class="pdf-reader-toolbar">
        <a class="pdf-reader-back" href="<?php echo e(route_url('/student/study-materials')); ?>">
            <i class="bi bi-arrow-left" aria-hidden="true"></i><span>Back to materials</span>
        </a>
        <div class="pdf-reader-heading">
            <strong title="<?php echo e($material['title']); ?>"><?php echo e($material['title']); ?></strong>
            <span id="pdf-reader-status" role="status" aria-live="polite">Loading PDF…</span>
        </div>
        <div class="pdf-reader-pages" aria-label="PDF page navigation">
            <button class="btn btn-sm btn-light" id="pdf-page-previous" type="button" aria-label="Previous page" disabled><i class="bi bi-chevron-left"></i></button>
            <label class="visually-hidden" for="pdf-current-page">Current page</label>
            <input id="pdf-current-page" type="number" min="1" value="1" inputmode="numeric" disabled>
            <span>/ <span id="pdf-total-pages">—</span></span>
            <button class="btn btn-sm btn-light" id="pdf-page-next" type="button" aria-label="Next page" disabled><i class="bi bi-chevron-right"></i></button>
        </div>
        <div class="pdf-reader-zoom" aria-label="Zoom controls">
            <button class="btn btn-sm btn-light" id="pdf-zoom-out" type="button" aria-label="Zoom out" disabled><i class="bi bi-dash-lg"></i></button>
            <span id="pdf-zoom-label">Fit</span>
            <button class="btn btn-sm btn-light" id="pdf-zoom-in" type="button" aria-label="Zoom in" disabled><i class="bi bi-plus-lg"></i></button>
        </div>
        <div class="pdf-reader-timers" aria-label="Reading time">
            <span><small>Session</small><time id="pdf-session-time">00:00:00</time></span>
            <span><small>This PDF</small><time id="pdf-material-time">00:00:00</time></span>
            <span><small>Today</small><time id="pdf-today-time">00:00:00</time></span>
            <span><small>All materials</small><time id="pdf-all-time">00:00:00</time></span>
            <span><small>Sessions</small><time id="pdf-session-count">0</time></span>
            <span><small>Last read</small><time id="pdf-last-accessed">—</time></span>
        </div>
        <a class="pdf-reader-download" href="<?php echo e(route_url('/student/study-material-download?id=' . (int) $material['id'])); ?>" aria-label="Download PDF" title="Download PDF">
            <i class="bi bi-download" aria-hidden="true"></i>
        </a>
        <button class="btn btn-sm btn-light pdf-reader-fullscreen" id="pdf-fullscreen" type="button" aria-label="Enter fullscreen" title="Enter fullscreen">
            <i class="bi bi-fullscreen" aria-hidden="true"></i>
        </button>
    </header>
    <div class="pdf-reader-notice" id="pdf-reader-notice" role="status" aria-live="polite" hidden></div>
    <section class="pdf-reader-stage" id="pdf-reader-stage" aria-label="PDF pages" tabindex="0">
        <div class="pdf-reader-loading" id="pdf-reader-loading">
            <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
            <span>Preparing your PDF…</span>
        </div>
        <div class="pdf-reader-error" id="pdf-reader-error" role="alert" hidden>
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
            <strong>We couldn’t open this PDF.</strong>
            <p id="pdf-reader-error-message">Check your connection and try again.</p>
            <button class="btn btn-sm btn-primary" id="pdf-reader-retry" type="button">Retry</button>
        </div>
        <div class="pdf-reader-pages-list" id="pdf-reader-pages-list"></div>
    </section>
</main>
<script>
window.studyMaterial = {
    id: <?php echo (int) $material['id']; ?>,
    csrfToken: <?php echo json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
    trackingUrl: <?php echo json_encode(route_url('/student/study-material-tracking'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
    fileUrl: <?php echo json_encode(route_url('/student/study-material-file?id=' . (int) $material['id']), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
    workerUrl: <?php echo json_encode(route_url('/public/assets/vendor/pdfjs/pdf.worker.min.mjs'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
    cMapUrl: <?php echo json_encode(route_url('/public/assets/vendor/pdfjs/cmaps/'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
    standardFontDataUrl: <?php echo json_encode(route_url('/public/assets/vendor/pdfjs/standard_fonts/'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
    wasmUrl: <?php echo json_encode(route_url('/public/assets/vendor/pdfjs/image_decoders/'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>
};
</script>
<script type="module" src="<?php echo e(route_url('/public/study-material-reading.js')); ?>"></script>
<?php render_app_page_end('student'); ?>
