<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/study-material-service.php';
require_once __DIR__ . '/../services/student-portal-service.php';

require_http_methods(['GET','HEAD']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
if ($context === null) {
    http_response_code(403);
    exit('Student access is unavailable.');
}
if (!study_material_schema_ready($db)) {
    http_response_code(503);
    exit('Study materials are not available until the migration is applied.');
}
$placement = $context['placement'];
if (!is_array($placement)) {
    $placement = study_material_student_placement(
        $db,
        (int) $context['institution_id'],
        (int) $context['student_id']
    );
    if (is_array($placement)) {
        $context['placement'] = $placement;
    }
}
$filters = [
    'search' => (string) ($_GET['search'] ?? ''),
    'subject_id' => $_GET['subject_id'] ?? null,
    'type' => (string) ($_GET['type'] ?? ''),
];
$materials = study_material_student_list(
    $db,
    (int) $context['institution_id'],
    (int) $context['student_id'],
    $filters
);
$hasActiveFilters = trim($filters['search']) !== ''
    || ($filters['subject_id'] ?? '') !== ''
    || $filters['type'] !== '';
$hasPlacement = is_array($placement);
$subjects = student_portal_get_subjects($db, $context);
$types = [
    'pdf' => 'PDF',
    'documents' => 'Documents (DOC, DOCX, TXT)',
    'presentations' => 'Presentations (PPT, PPTX)',
    'images' => 'Images',
];

render_app_page_start(
    'Study Materials',
    'Browse and open learning resources assigned to your placement.',
    'student',
    ['admin-dashboard.css', 'student-portal.css', 'student-study-materials.css']
);
?>
<section class="dashboard-panel mb-4">
    <form method="get" class="row g-3">
        <div class="col-md-5"><label class="form-label">Search title<input class="form-control" name="search" value="<?php echo e($filters['search']); ?>" maxlength="220"></label></div>
        <div class="col-md-3"><label class="form-label">Subject<select class="form-select" name="subject_id"><option value="">All subjects</option><?php foreach ($subjects as $subject): ?><option value="<?php echo (int) $subject['id']; ?>"<?php echo (string) ($filters['subject_id'] ?? '') === (string) $subject['id'] ? ' selected' : ''; ?>><?php echo e($subject['name']); ?></option><?php endforeach; ?></select></label></div>
        <div class="col-md-2"><label class="form-label">Type<select class="form-select" name="type"><option value="">All types</option><?php foreach ($types as $typeValue => $typeLabel): ?><option value="<?php echo e($typeValue); ?>"<?php echo $filters['type'] === $typeValue ? ' selected' : ''; ?>><?php echo e($typeLabel); ?></option><?php endforeach; ?></select></label></div>
        <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100" type="submit">Filter</button></div>
    </form>
</section>
<section class="dashboard-panel">
    <?php if ($materials === []): ?>
        <div class="study-materials-empty">
            <span><i class="bi bi-journal-x" aria-hidden="true"></i></span>
            <strong><?php echo $hasActiveFilters
                ? 'No materials match these filters'
                : ($hasPlacement ? 'No materials available yet' : 'Academic placement needed'); ?></strong>
            <p><?php echo $hasActiveFilters
                ? 'Try another search or remove a filter to see more resources.'
                : ($hasPlacement
                    ? 'Published materials assigned to your current class, section, course or batch will appear here.'
                    : 'Your current academic year and class, section, course or batch are not assigned. Contact your institution to update your placement.'); ?></p>
            <?php if ($hasActiveFilters): ?><a class="btn btn-sm btn-outline-primary mt-2" href="<?php echo e(route_url('/student/study-materials')); ?>">Clear filters</a><?php endif; ?>
        </div>
    <?php else: ?><div class="row g-3">
        <?php foreach ($materials as $material): ?>
        <?php $publishedTimestamp = is_string($material['published_at']) ? strtotime($material['published_at']) : false; ?>
        <?php $lastAccessedTimestamp = is_string($material['last_accessed']) ? strtotime($material['last_accessed']) : false; ?>
        <?php $readingSeconds = (int) $material['active_seconds']; ?>
        <article class="col-lg-6">
            <div class="student-study-material-card">
                <div class="d-flex justify-content-between gap-3"><h2 class="h6 mb-1"><?php echo e($material['title']); ?></h2><span class="badge text-bg-light"><?php echo e(strtoupper((string) $material['file_extension'])); ?></span></div>
                <?php if ($material['description'] !== null): ?><p class="text-muted small"><?php echo nl2br(e($material['description'])); ?></p><?php endif; ?>
                <div class="student-study-material-meta mb-3">
                    <span><i class="bi bi-journal-bookmark" aria-hidden="true"></i><?php echo e($material['subject_name'] ?: 'General'); ?></span>
                    <span><i class="bi bi-tag" aria-hidden="true"></i><?php echo e($material['category'] ?: 'Document'); ?></span>
                    <span><i class="bi bi-person" aria-hidden="true"></i><?php echo e($material['uploader_name'] ?: 'Institution'); ?></span>
                    <span><i class="bi bi-calendar3" aria-hidden="true"></i><?php echo $publishedTimestamp !== false ? e(date('j M Y', $publishedTimestamp)) : 'Date unavailable'; ?></span>
                </div>
                <?php if ((int) $material['session_count'] > 0): ?>
                    <p class="small text-muted">
                        Your reading: <?php echo e(sprintf('%02d:%02d:%02d', intdiv($readingSeconds, 3600), intdiv($readingSeconds % 3600, 60), $readingSeconds % 60)); ?>
                        · Sessions: <?php echo e((string) $material['session_count']); ?>
                        · Last opened: <?php echo $lastAccessedTimestamp !== false ? e(date('j M Y, g:i a', $lastAccessedTimestamp)) : 'Not available'; ?>
                    </p>
                <?php endif; ?>
                <div class="d-flex gap-2">
                    <?php if ($material['file_extension'] === 'pdf'): ?><a class="btn btn-sm btn-primary" href="<?php echo e(route_url('/student/study-material-preview?id=' . (int) $material['id'])); ?>"><i class="bi bi-book"></i> Open</a><?php endif; ?>
                    <a class="btn btn-sm btn-outline-primary" href="<?php echo e(route_url('/student/study-material-download?id=' . (int) $material['id'])); ?>"><i class="bi bi-download"></i> Download</a>
                </div>
            </div>
        </article>
        <?php endforeach; ?>
    </div><?php endif; ?>
</section>
<?php render_app_page_end('student'); ?>
