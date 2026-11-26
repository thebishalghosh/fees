<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/student-portal-service.php';

require_http_methods(['GET', 'HEAD']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
if ($context === null) {
    http_response_code(403);
    exit('Student access is unavailable.');
}
$timetable = $context['academic_available'] && timetable_management_schema_ready($db)
    ? timetable_management_student_timetable($db, (int) $context['institution_id'], (int) $context['student_id'])
    : ['group' => null, 'entries' => []];
$days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
$day = is_string($_GET['day'] ?? null) ? strtolower($_GET['day']) : '';
if ($day !== '' && !in_array($day, $days, true)) {
    $day = '';
}
$subject = is_string($_GET['subject'] ?? null) ? trim($_GET['subject']) : '';
$teacher = is_string($_GET['teacher'] ?? null) ? trim($_GET['teacher']) : '';
$subjects = array_values(array_unique(array_column($timetable['entries'], 'subject_name')));
$teachers = array_values(array_unique(array_column($timetable['entries'], 'teacher_name')));
sort($subjects, SORT_NATURAL | SORT_FLAG_CASE);
sort($teachers, SORT_NATURAL | SORT_FLAG_CASE);
if (!in_array($subject, $subjects, true)) {
    $subject = '';
}
if (!in_array($teacher, $teachers, true)) {
    $teacher = '';
}
$entries = array_values(array_filter(
    $timetable['entries'],
    static fn(array $entry): bool => ($day === '' || $entry['day_of_week'] === $day)
        && ($subject === '' || $entry['subject_name'] === $subject)
        && ($teacher === '' || $entry['teacher_name'] === $teacher)
));

render_app_page_start(
    'My Timetable',
    'Published timetable for your current academic placement.',
    'student',
    ['admin-dashboard.css', 'student-portal.css']
);
?>
<section class="dashboard-panel mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
        <div>
            <h2 class="h5 mb-1"><?php echo e($timetable['group']['class_name'] ?? $timetable['group']['course_name'] ?? 'Current placement'); ?></h2>
            <p class="text-muted mb-0"><?php if ($timetable['group'] !== null): ?><?php echo e($timetable['group']['section_name'] ?? ''); ?><?php echo isset($timetable['group']['academic_year_name']) ? ' · ' . e($timetable['group']['academic_year_name']) : ''; ?><?php else: ?>Your timetable is based on the latest published schedule.<?php endif; ?></p>
        </div>
        <form method="get" action="<?php echo e(route_url('/student/timetable')); ?>" class="d-flex flex-wrap gap-2 align-items-end">
            <div><label class="form-label" for="day">Day</label>
                <select class="form-select" name="day" id="day">
                    <option value="">Full week</option>
                    <?php foreach ($days as $weekday): ?><option value="<?php echo e($weekday); ?>"<?php echo $day === $weekday ? ' selected' : ''; ?>><?php echo e(ucfirst($weekday)); ?></option><?php endforeach; ?>
                </select>
            </div>
            <div><label class="form-label" for="subject">Subject</label>
                <select class="form-select" name="subject" id="subject">
                    <option value="">All subjects</option>
                    <?php foreach ($subjects as $subjectOption): ?><option value="<?php echo e($subjectOption); ?>"<?php echo $subject === $subjectOption ? ' selected' : ''; ?>><?php echo e($subjectOption); ?></option><?php endforeach; ?>
                </select>
            </div>
            <div><label class="form-label" for="teacher">Teacher</label>
                <select class="form-select" name="teacher" id="teacher">
                    <option value="">All teachers</option>
                    <?php foreach ($teachers as $teacherOption): ?><option value="<?php echo e($teacherOption); ?>"<?php echo $teacher === $teacherOption ? ' selected' : ''; ?>><?php echo e($teacherOption); ?></option><?php endforeach; ?>
                </select>
            </div>
            <button class="btn btn-outline-primary" type="submit">Show</button>
        </form>
    </div>
</section>
<section class="dashboard-panel">
    <?php if ($timetable['group'] === null): ?>
        <p class="text-muted mb-0">A published timetable is not available for your current placement.</p>
    <?php elseif ($entries === []): ?>
        <p class="text-muted mb-0">No published timetable periods are available for this view.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Day</th><th>Time</th><th>Subject</th><th>Teacher</th><th>Room</th></tr></thead>
            <tbody><?php foreach ($entries as $entry): ?><tr>
                <td><?php echo e(ucfirst($entry['day_of_week'])); ?></td>
                <td><?php echo e(substr($entry['start_time'], 0, 5) . '–' . substr($entry['end_time'], 0, 5)); ?><br><small class="text-muted"><?php echo e($entry['period_label']); ?></small></td>
                <td><?php echo e($entry['subject_name']); ?></td>
                <td><?php echo e($entry['teacher_name']); ?></td>
                <td><?php echo e(trim((string) $entry['room_code'] . ' ' . (string) $entry['room_name']) ?: '—'); ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
</section>
<?php render_app_page_end('student'); ?>
