<?php
declare(strict_types=1);

$checks = 0;
$failures = [];
$check = static function (bool $condition, string $label) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) {
        $failures[] = $label;
    }
};

$serviceContents = file_get_contents(__DIR__ . '/../services/student-portal-service.php');
$service = is_string($serviceContents) ? str_replace("\r\n", "\n", $serviceContents) : false;
$calendarService = file_get_contents(__DIR__ . '/../services/holiday-calendar-service.php');
$auth = file_get_contents(__DIR__ . '/../includes/auth.php');
$sidebar = file_get_contents(__DIR__ . '/../includes/layouts/sidebar.php');
$dashboard = file_get_contents(__DIR__ . '/../student/dashboard.php');
$timetable = file_get_contents(__DIR__ . '/../student/timetable.php');
$attendance = file_get_contents(__DIR__ . '/../student/attendance.php');
$calendar = file_get_contents(__DIR__ . '/../student/calendar.php');
$examinations = file_get_contents(__DIR__ . '/../student/examinations.php');
$fees = file_get_contents(__DIR__ . '/../student/fees.php');
$notifications = file_get_contents(__DIR__ . '/../student/notifications.php');
$receiptDownload = file_get_contents(__DIR__ . '/../student/receipts/download.php');
$idCard = file_get_contents(__DIR__ . '/../student/id-card.php');
$studentPortalCss = file_get_contents(__DIR__ . '/../public/assets/css/pages/student-portal.css');

$check(
    is_string($service)
        && str_contains($service, "u.id AS user_id, u.institution_id")
        && str_contains($service, "u.user_type = 'student'")
        && str_contains($service, 's.id = u.student_id')
        && str_contains($service, "i.status = 'active'")
        && str_contains($service, "s.status IN ('admitted','active')"),
    'Resolve student and institution from the active authenticated student account'
);
$check(
    is_string($service)
        && str_contains($service, "academic_configuration_status'] === 'configured'")
        && str_contains($service, "academic_available'] = is_array")
        && is_string($sidebar)
        && str_contains($sidebar, '$unavailableAcademicPaths')
        && str_contains($sidebar, "'/student/attendance'"),
    'Hide academic navigation and data when the institution has not completed academic setup'
);
$check(
    is_string($service)
        && str_contains($service, 'p.effective_at <= CURRENT_TIMESTAMP')
        && str_contains($service, "e.enrolment_status IN ('enrolled','active')")
        && str_contains($service, 'ORDER BY p.effective_at DESC, p.id DESC LIMIT 1'),
    'Use the latest valid academic placement instead of a client-supplied group'
);
$check(
    is_string($attendance)
        && str_contains($attendance, 'attendance_reporting_student_summary(')
        && str_contains($attendance, 'attendance_reporting_student_monthly(')
        && str_contains($attendance, 'attendance_reporting_student_records(')
        && str_contains($attendance, "(int) \$context['student_id']")
        && !str_contains($attendance, "\$_GET['student_id']"),
    'Use the existing holiday-aware attendance reports only for the signed-in student'
);
$check(
    is_string($service)
        && str_contains($service, 'e.results_published_at IS NOT NULL')
        && str_contains($service, 'e.batch_id = s.batch_id')
        && str_contains($service, 'e.academic_year_id = s.academic_year_id')
        && str_contains($service, 'LIMIT ? OFFSET ?')
        && is_string($examinations)
        && str_contains($examinations, 'Unpublished results are not shown'),
    'Limit results to the student cohort and released results with pagination'
);
$check(
    is_string($service)
        && str_contains($service, "'student',\n        false")
        && str_contains($service, 'e.batch_id = ? AND e.academic_year_id = ?')
        && is_string($calendarService)
        && str_contains($calendarService, "visibility = 'institution'")
        && is_string($calendar)
        && str_contains($calendar, 'student_portal_get_calendar_entries'),
    'Show active holidays, institution-visible events, and cohort examinations only'
);
$check(
    is_string($service)
        && str_contains($service, 'sfa.institution_id = ? AND sfa.student_id = ?')
        && str_contains($service, 'pay.institution_id = ? AND pay.student_id = ?')
        && str_contains($service, 'rec.institution_id = ? AND rec.student_id = ? AND rec.id = ?')
        && str_contains($service, 'pay.verified_at IS NOT NULL')
        && is_string($fees)
        && str_contains($fees, 'Download PDF'),
    'Restrict fee, payment, and receipt data to the authenticated student'
);
$check(
    is_string($service)
        && str_contains($service, 'n.recipient_user_id = ?')
        && str_contains($service, 'n.student_id IS NULL OR n.student_id = ?')
        && str_contains($service, 'SET status = \'read\'')
        && str_contains($service, 'n.channel = \'portal\'')
        && is_string($notifications)
        && str_contains($notifications, 'require_valid_csrf_token()'),
    'Scope notifications to the student account and protect read-state updates with CSRF'
);
$check(
    is_string($auth)
        && str_contains($auth, "'/student/profile.php'")
        && str_contains($auth, "'/student/attendance.php'")
        && str_contains($auth, "'/student/receipts/download.php'")
        && str_contains($auth, "if (!str_starts_with(\$scriptPath, '/admin/'))")
        && is_string($sidebar)
        && str_contains($sidebar, "'/student/notifications'")
        && str_contains($sidebar, "'/student/id-card'"),
    'Gate each student route and retain the administrative route boundary'
);
$check(
    is_string($idCard)
        && str_contains($idCard, 'institution_branding_get_for_current_user($db)')
        && str_contains($idCard, "route_url('/student/institution-logo')")
        && str_contains($idCard, "route_url('/student/photo')")
        && str_contains($idCard, "'Academic year'")
        && str_contains($idCard, "'Roll number'")
        && str_contains($idCard, 'Father\'s name')
        && str_contains($idCard, 'Guardian address')
        && str_contains($idCard, 'student-id-card-page')
        && str_contains($service, 'p.address_line1')
        && str_contains($service, 'ORDER BY psr.is_primary DESC, psr.id')
        && str_contains($idCard, "\$context['student_code']")
        && is_string($studentPortalCss)
        && str_contains($studentPortalCss, 'body.student-id-card-page > .site-navbar .navbar-nav')
        && str_contains($studentPortalCss, 'body.student-id-card-page > .site-navbar .site-nav-toggle')
        && str_contains($studentPortalCss, 'body.student-id-card-page > .site-navbar #site-menu')
        && !str_contains($studentPortalCss, 'body.student-id-card-page > .site-navbar {')
        && str_contains($studentPortalCss, 'var(--brand-primary')
        && str_contains($studentPortalCss, 'var(--brand-accent')
        && str_contains($studentPortalCss, 'body.student-id-print .student-id-card'),
    'Render an institution-branded printable ID with the student, primary guardian, address, and academic details'
);
$check(
    is_string($dashboard)
        && str_contains($dashboard, 'student_portal_current_context')
        && str_contains($dashboard, 'attendance_reporting_student_summary')
        && str_contains($dashboard, 'student_portal_get_upcoming_examinations')
        && str_contains($dashboard, 'student_portal_unread_notification_count'),
    'Build the dashboard from current student-specific records'
);
$check(
    is_string($timetable)
        && str_contains($timetable, "name=\"day\"")
        && str_contains($timetable, "name=\"subject\"")
        && str_contains($timetable, "name=\"teacher\"")
        && str_contains($timetable, "in_array(\$subject, \$subjects, true)")
        && str_contains($timetable, "in_array(\$teacher, \$teachers, true)"),
    'Filter the signed-in student timetable by day, subject, and teacher'
);
$check(
    is_string($sidebar)
        && str_contains($sidebar, '/student/assignments')
        && str_contains($sidebar, '/student/study-materials')
        && !str_contains($sidebar, '/student/leave')
        && !str_contains($sidebar, '/student/documents'),
    'Keep leave and document modules hidden while exposing supported assignment and study-material modules'
);
$check(
    is_string($receiptDownload)
        && str_contains($receiptDownload, 'student_portal_get_receipt($db, $context, $receiptId)')
        && str_contains($receiptDownload, 'receipt_service_pdf_send_response')
        && !str_contains($receiptDownload, 'parent_portal_get_receipt'),
    'Use the existing receipt renderer behind a student-owned receipt check'
);

if ($failures !== []) {
    fwrite(STDERR, 'FAIL: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'PASS: ' . $checks . ' student portal static checks.' . PHP_EOL);
