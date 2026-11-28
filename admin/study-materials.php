<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/study-material-service.php';

require_http_methods(['GET','POST','HEAD']);
require_placeholder_route_access();
$db = db_connect();
$institutionId = authenticated_institution_id(['super_admin','admin','staff']);
if ($institutionId === null) {
    http_response_code(403);
    exit('Institution access is unavailable.');
}
$user = current_user();
if ($user === null || !study_material_author_can_manage($db, $institutionId)) {
    http_response_code(403);
    exit('Forbidden.');
}
if (!study_material_schema_ready($db)) {
    http_response_code(503);
    exit('Study materials are not available until the migration is applied.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf_token();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'create') {
            $targets = [];
            $submittedTargets = is_array($_POST['targets'] ?? null) ? $_POST['targets'] : [];
            foreach ($submittedTargets as $raw) {
                if (!is_string($raw) || preg_match('/^(\d+):(\d+)$/D', $raw, $match) !== 1) {
                    continue;
                }
                $targets[] = [
                    'academic_year_id' => (int) $match[1],
                    'academic_group_id' => (int) $match[2],
                    'subject_id' => null,
                ];
            }
            $materialId = study_material_create($db, $institutionId, $_POST, $_FILES['attachment'] ?? [], $targets);
            set_flash('success', 'Study material saved.');
            safe_redirect('/admin/study-materials', 303);
        }
        if (in_array($action, ['publish','unpublish','archive','draft'], true)) {
            $materialId = filter_var($_POST['material_id'] ?? null, FILTER_VALIDATE_INT);
            if ($materialId === false) {
                throw new InvalidArgumentException('Choose a valid material.');
            }
            $status = match ($action) {
                'publish' => 'published',
                'unpublish' => 'unpublished',
                'archive' => 'archived',
                default => 'draft',
            };
            $statement = $db->prepare(
                "UPDATE study_materials
                 SET status = ?, published_at = CASE WHEN ? = 'published' THEN COALESCE(published_at, CURRENT_TIMESTAMP) ELSE published_at END
                 WHERE institution_id = ? AND id = ?"
            );
            $statement->bind_param('ssii', $status, $status, $institutionId, $materialId);
            $statement->execute();
            if ($statement->affected_rows === 0) {
                throw new OutOfBoundsException('The material is unavailable.');
            }
            $statement->close();
            set_flash('success', 'Material status updated.');
            safe_redirect('/admin/study-materials', 303);
        }
    } catch (Throwable $exception) {
        set_flash('danger', $exception->getMessage());
        safe_redirect('/admin/study-materials', 303);
    }
}

$groups = [];
$statement = $db->prepare(
    "SELECT g.id, g.academic_year_id, g.group_type, g.class_id, g.section_id, g.course_id,
            g.academic_term_id, g.batch_id, ay.name AS academic_year_name,
            c.name AS class_name, s.name AS section_name, co.name AS course_name,
            t.name AS term_name, b.name AS batch_name
     FROM academic_groups g
     JOIN academic_years ay ON ay.institution_id = g.institution_id AND ay.id = g.academic_year_id
     LEFT JOIN classes c ON c.institution_id = g.institution_id AND c.id = g.class_id
     LEFT JOIN sections s ON s.institution_id = g.institution_id AND s.id = g.section_id
     LEFT JOIN courses co ON co.institution_id = g.institution_id AND co.id = g.course_id
     LEFT JOIN academic_terms t ON t.institution_id = g.institution_id AND t.id = g.academic_term_id
     LEFT JOIN batches b ON b.institution_id = g.institution_id AND b.id = g.batch_id
     WHERE g.institution_id = ?
     ORDER BY ay.start_date DESC, g.group_type, g.id"
);
$statement->bind_param('i', $institutionId);
$statement->execute();
$groups = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$statement->close();

$subjects = [];
$statement = $db->prepare(
    'SELECT id, name FROM subjects WHERE institution_id = ? AND status = \'active\' ORDER BY name'
);
$statement->bind_param('i', $institutionId);
$statement->execute();
$subjects = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$statement->close();

$statement = $db->prepare(
    "SELECT m.*, u.full_name AS uploader_name,
            COUNT(DISTINCT rs.student_id) AS accessed_students,
            COALESCE(SUM(rs.active_seconds), 0) AS total_reading_seconds
     FROM study_materials m
     LEFT JOIN users u ON u.institution_id = m.institution_id AND u.id = m.uploaded_by
     LEFT JOIN study_material_reading_sessions rs
       ON rs.institution_id = m.institution_id AND rs.material_id = m.id
     WHERE m.institution_id = ?
     GROUP BY m.id
     ORDER BY m.updated_at DESC, m.id DESC"
);
$statement->bind_param('i', $institutionId);
$statement->execute();
$materials = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$statement->close();

$materialCounts = ['total' => count($materials), 'published' => 0, 'draft' => 0, 'accessed' => 0, 'reading_seconds' => 0];
foreach ($materials as $material) {
    if (isset($materialCounts[$material['status']])) {
        $materialCounts[$material['status']]++;
    }
    $materialCounts['accessed'] += (int) $material['accessed_students'];
    $materialCounts['reading_seconds'] += (int) $material['total_reading_seconds'];
}

render_app_page_start(
    'Study Materials',
    'Share learning resources with your academic groups and follow student engagement.',
    'admin',
    ['admin-dashboard.css', 'admin-study-materials.css']
);
?>
<div class="study-materials-page">
    <?php echo render_flash_messages(); ?>
    <section class="study-materials-overview" aria-label="Study material overview">
        <div class="study-materials-overview-copy">
            <span class="study-materials-overview-icon" aria-hidden="true"><i class="bi bi-journal-richtext"></i></span>
            <div>
                <span class="study-materials-kicker">Learning resources</span>
                <h2>Make great learning material easy to find.</h2>
                <p>Upload once, choose the right academic groups, then track student reading engagement.</p>
            </div>
        </div>
        <a class="btn btn-outline-primary study-materials-analytics-link" href="<?php echo e(route_url('/admin/study-material-analytics')); ?>">
            <i class="bi bi-bar-chart-line" aria-hidden="true"></i> View analytics
        </a>
    </section>

    <section class="study-materials-summary" aria-label="Material summary">
        <article class="study-materials-summary-card">
            <span class="study-materials-summary-icon"><i class="bi bi-files" aria-hidden="true"></i></span>
            <div><span>Total materials</span><strong><?php echo e((string) $materialCounts['total']); ?></strong></div>
        </article>
        <article class="study-materials-summary-card study-materials-summary-published">
            <span class="study-materials-summary-icon"><i class="bi bi-check2-circle" aria-hidden="true"></i></span>
            <div><span>Published</span><strong><?php echo e((string) $materialCounts['published']); ?></strong></div>
        </article>
        <article class="study-materials-summary-card study-materials-summary-drafts">
            <span class="study-materials-summary-icon"><i class="bi bi-pencil-square" aria-hidden="true"></i></span>
            <div><span>Drafts</span><strong><?php echo e((string) $materialCounts['draft']); ?></strong></div>
        </article>
        <article class="study-materials-summary-card study-materials-summary-reading">
            <span class="study-materials-summary-icon"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
            <div><span>Reading time</span><strong><?php echo e(number_format($materialCounts['reading_seconds'] / 3600, 1)); ?><small> hrs</small></strong></div>
        </article>
    </section>

    <section class="dashboard-panel study-materials-create" aria-labelledby="study-material-create-title">
        <div class="study-materials-section-heading">
            <span class="study-materials-step">01</span>
            <div>
                <span class="study-materials-kicker">Create and share</span>
                <h2 id="study-material-create-title">Upload a study material</h2>
                <p>Give students clear context and assign this resource to one or more academic groups.</p>
            </div>
        </div>
        <form method="post" enctype="multipart/form-data" class="study-materials-form">
            <?php echo csrf_field(); ?><input type="hidden" name="action" value="create">
            <div class="study-materials-field study-materials-field-title">
                <label for="study-material-title">Material title <span>Required</span></label>
                <input class="form-control" id="study-material-title" name="title" maxlength="220" required placeholder="e.g. Introduction to algebra">
            </div>
            <div class="study-materials-field">
                <label for="study-material-category">Category</label>
                <input class="form-control" id="study-material-category" name="category" maxlength="80" value="document" placeholder="Document, worksheet…">
            </div>
            <div class="study-materials-field">
                <label for="study-material-status">Publishing status</label>
                <select class="form-select" id="study-material-status" name="status">
                    <option value="draft">Save as draft</option>
                    <option value="published">Publish now</option>
                </select>
            </div>
            <div class="study-materials-field study-materials-field-description">
                <label for="study-material-description">Description <span>Optional</span></label>
                <textarea class="form-control" id="study-material-description" name="description" maxlength="5000" rows="3" placeholder="Add a short note about what students will learn…"></textarea>
            </div>
            <div class="study-materials-field">
                <label for="study-material-subject">Subject <span>Optional</span></label>
                <select class="form-select" id="study-material-subject" name="subject_id">
                    <option value="">General / all subjects</option>
                    <?php foreach ($subjects as $subject): ?><option value="<?php echo (int) $subject['id']; ?>"><?php echo e($subject['name']); ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="study-materials-field">
                <label for="study-material-expiry">Expiry date <span>Optional</span></label>
                <input class="form-control" id="study-material-expiry" type="datetime-local" name="expires_at">
            </div>
            <div class="study-materials-field study-materials-field-file">
                <label for="study-material-attachment">Attachment <span>Required</span></label>
                <input class="form-control" id="study-material-attachment" type="file" name="attachment" accept=".pdf,.doc,.docx,.ppt,.pptx,.jpg,.jpeg,.png,.txt" required>
                <small>PDF, Word, PowerPoint, image or text · up to 25 MB</small>
            </div>

            <fieldset class="study-materials-targets">
                <legend>Choose target groups <span>Required</span></legend>
                <p>Students outside these academic groups will not see this material.</p>
                <?php if ($groups === []): ?>
                    <div class="study-materials-empty-targets"><i class="bi bi-info-circle" aria-hidden="true"></i><span>No academic groups are available yet. Configure an academic year and placement groups before publishing.</span></div>
                <?php else: ?>
                    <div class="study-materials-target-grid">
                        <?php foreach ($groups as $group): ?>
                            <?php $name = $group['class_name'] ?: $group['section_name'] ?: $group['course_name'] ?: $group['term_name'] ?: $group['batch_name'] ?: ucfirst((string) $group['group_type']); ?>
                            <label class="study-material-target">
                                <input type="checkbox" name="targets[]" value="<?php echo (int) $group['academic_year_id']; ?>:<?php echo (int) $group['id']; ?>">
                                <span class="study-material-target-check" aria-hidden="true"><i class="bi bi-check2"></i></span>
                                <span class="study-material-target-copy"><strong><?php echo e($name); ?></strong><small><?php echo e($group['academic_year_name']); ?></small></span>
                                <i class="bi bi-people study-material-target-people" aria-hidden="true"></i>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </fieldset>
            <div class="study-materials-form-footer">
                <span><i class="bi bi-shield-lock" aria-hidden="true"></i> Files are stored privately and only shown to selected groups.</span>
                <button class="btn btn-cobalt" type="submit" <?php echo $groups === [] ? 'disabled' : ''; ?>>
                    <i class="bi bi-cloud-arrow-up" aria-hidden="true"></i> Save material
                </button>
            </div>
        </form>
    </section>

    <section class="dashboard-panel study-materials-library" aria-labelledby="study-material-library-title">
        <div class="study-materials-library-heading">
            <div>
                <span class="study-materials-kicker">Your library</span>
                <h2 id="study-material-library-title">Institution materials</h2>
                <p>Manage publishing status and see engagement at a glance.</p>
            </div>
            <span class="study-materials-library-count"><?php echo e((string) count($materials)); ?> <?php echo count($materials) === 1 ? 'material' : 'materials'; ?></span>
        </div>
        <?php if ($materials === []): ?>
            <div class="study-materials-empty">
                <span><i class="bi bi-journal-plus" aria-hidden="true"></i></span>
                <strong>Your library is ready for its first resource</strong>
                <p>Upload a material above and assign it to the students who need it.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive study-materials-table-wrap">
                <table class="table align-middle study-materials-table">
                    <thead><tr><th>Material</th><th>Status</th><th>Students reached</th><th>Active reading</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($materials as $material): ?>
                        <?php $statusClass = match ($material['status']) { 'published' => 'published', 'draft' => 'draft', 'archived' => 'archived', default => 'unpublished' }; ?>
                        <tr>
                            <td>
                                <div class="study-material-name">
                                    <span class="study-material-file-icon"><i class="bi <?php echo $material['file_extension'] === 'pdf' ? 'bi-file-earmark-pdf' : 'bi-file-earmark-text'; ?>" aria-hidden="true"></i></span>
                                    <span><strong><?php echo e($material['title']); ?></strong><small><?php echo e($material['original_filename']); ?></small></span>
                                </div>
                            </td>
                            <td><span class="study-material-status study-material-status-<?php echo e($statusClass); ?>"><i aria-hidden="true"></i><?php echo e(ucfirst((string) $material['status'])); ?></span></td>
                            <td><span class="study-material-metric"><i class="bi bi-people" aria-hidden="true"></i><?php echo e((string) $material['accessed_students']); ?></span></td>
                            <td><span class="study-material-metric"><i class="bi bi-clock" aria-hidden="true"></i><?php echo e(number_format((int) $material['total_reading_seconds'] / 60, 1)); ?> min</span></td>
                            <td>
                                <form method="post" class="study-material-actions">
                                    <?php echo csrf_field(); ?><input type="hidden" name="material_id" value="<?php echo (int) $material['id']; ?>">
                                    <?php if ($material['status'] !== 'published'): ?><button class="btn btn-sm btn-success" name="action" value="publish"><i class="bi bi-send" aria-hidden="true"></i><span>Publish</span></button>
                                    <?php else: ?><button class="btn btn-sm btn-outline-secondary" name="action" value="unpublish"><i class="bi bi-eye-slash" aria-hidden="true"></i><span>Unpublish</span></button><?php endif; ?>
                                    <?php if ($material['status'] !== 'archived'): ?><button class="btn btn-sm btn-outline-danger" name="action" value="archive" aria-label="Archive <?php echo e($material['title']); ?>" title="Archive"><i class="bi bi-archive" aria-hidden="true"></i></button><?php endif; ?>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
<?php render_app_page_end('admin'); ?>
