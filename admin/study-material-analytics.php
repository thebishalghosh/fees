<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/study-material-service.php';

require_http_methods(['GET','HEAD']);
require_placeholder_route_access();
$db = db_connect();
$institutionId = authenticated_institution_id(['super_admin','admin','staff']);
if ($institutionId === null) {
    http_response_code(403);
    exit('Institution access is unavailable.');
}
if (!study_material_schema_ready($db)) {
    http_response_code(503);
    exit('Study materials are not available until the migration is applied.');
}

$materialId = filter_var($_GET['material_id'] ?? null, FILTER_VALIDATE_INT);
$materialId = $materialId !== false ? (int) $materialId : null;
$instructorId = null;
$user = current_user();
if ($user !== null && !in_array($user['user_type'], ['admin','super_admin'], true)
    && !user_has_permission('study_materials.manage')) {
    $instructorId = study_material_instructor_id($db, $institutionId, (int) $user['id']);
}

$materials = [];
$materialsSql = 'SELECT m.id, m.title,
                        COUNT(DISTINCT rs.student_id) AS accessed_students,
                        COALESCE(SUM(rs.active_seconds), 0) AS active_seconds
                 FROM study_materials m
                 LEFT JOIN study_material_reading_sessions rs
                   ON rs.institution_id = m.institution_id AND rs.material_id = m.id
                 WHERE m.institution_id = ?';
$materialsParams = [$institutionId];
$materialsTypes = 'i';
if ($instructorId !== null) {
    $materialsSql .= ' AND m.uploader_instructor_id = ?';
    $materialsParams[] = $instructorId;
    $materialsTypes .= 'i';
}
if ($materialId !== null) {
    $materialsSql .= ' AND m.id = ?';
    $materialsParams[] = $materialId;
    $materialsTypes .= 'i';
}
$materialsSql .= ' GROUP BY m.id ORDER BY active_seconds DESC, m.title';
$statement = $db->prepare($materialsSql);
$statement->bind_param($materialsTypes, ...$materialsParams);
$statement->execute();
$materials = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$statement->close();

$studentActivity = [];
if ($materialId !== null) {
    $activitySql = "SELECT s.student_code, s.full_name,
                           SUM(rs.active_seconds) AS active_seconds,
                           COUNT(rs.id) AS session_count,
                           MAX(rs.ended_at) AS last_accessed,
                           MAX(rs.max_page) AS max_page,
                           MAX(rs.page_count) AS page_count
                    FROM study_material_reading_sessions rs
                    JOIN students s ON s.institution_id = rs.institution_id AND s.id = rs.student_id
                    JOIN study_materials m ON m.institution_id = rs.institution_id AND m.id = rs.material_id
                    WHERE rs.institution_id = ? AND rs.material_id = ?";
    $activityParams = [$institutionId, $materialId];
    $activityTypes = 'ii';
    if ($instructorId !== null) {
        $activitySql .= ' AND m.uploader_instructor_id = ?';
        $activityParams[] = $instructorId;
        $activityTypes .= 'i';
    }
    $activitySql .= ' GROUP BY s.id, s.student_code, s.full_name ORDER BY active_seconds DESC';
    $statement = $db->prepare($activitySql);
    $statement->bind_param($activityTypes, ...$activityParams);
    $statement->execute();
    $studentActivity = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
}

render_app_page_start('Study Material Analytics', 'Reading engagement for institution study materials.', 'admin', ['admin-dashboard.css']);
?>
<section class="dashboard-panel mb-4">
    <form method="get" class="row g-3">
        <div class="col-md-8"><label class="form-label">Material<select class="form-select" name="material_id"><option value="">Select a material</option><?php foreach ($materials as $material): ?><option value="<?php echo (int) $material['id']; ?>"<?php echo $materialId === (int) $material['id'] ? ' selected' : ''; ?>><?php echo e($material['title']); ?></option><?php endforeach; ?></select></label></div>
        <div class="col-md-4 d-flex align-items-end"><button class="btn btn-primary w-100" type="submit">View activity</button></div>
    </form>
</section>
<section class="dashboard-panel mb-4">
    <div class="dashboard-panel-heading"><div><h2 class="h5">Material engagement</h2></div></div>
    <?php if ($materials === []): ?><p class="text-muted mb-0">No accessible material activity.</p>
    <?php else: ?><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Material</th><th>Students accessed</th><th>Total active reading</th></tr></thead><tbody>
    <?php foreach ($materials as $material): ?><tr><td><a href="<?php echo e(route_url('/admin/study-material-analytics?material_id=' . (int) $material['id'])); ?>"><?php echo e($material['title']); ?></a></td><td><?php echo e((string) $material['accessed_students']); ?></td><td><?php echo e(number_format((int) $material['active_seconds'] / 60, 1)); ?> min</td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</section>
<?php if ($materialId !== null): ?><section class="dashboard-panel">
    <div class="dashboard-panel-heading"><div><h2 class="h5">Student reading activity</h2></div></div>
    <?php if ($studentActivity === []): ?><p class="text-muted mb-0">No reading sessions recorded.</p>
    <?php else: ?><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Student</th><th>Sessions</th><th>Active reading</th><th>Last accessed</th><th>Max page</th></tr></thead><tbody>
    <?php foreach ($studentActivity as $row): ?><tr><td><strong><?php echo e($row['full_name']); ?></strong><br><small><?php echo e($row['student_code']); ?></small></td><td><?php echo e((string) $row['session_count']); ?></td><td><?php echo e(number_format((int) $row['active_seconds'] / 60, 1)); ?> min</td><td><?php echo e($row['last_accessed'] ?: '—'); ?></td><td><?php echo e($row['max_page'] ?: '—'); ?><?php if ($row['page_count']): ?>/<?php echo e((string) $row['page_count']); ?><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</section><?php endif; ?>
<?php render_app_page_end('admin'); ?>
