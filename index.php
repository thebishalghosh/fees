<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/layouts/head.php';
require_once __DIR__ . '/includes/layouts/header.php';
require_once __DIR__ . '/includes/layouts/footer.php';

require_http_methods(['GET', 'HEAD']);
if (($_GET['verify'] ?? null) === '1'
    && (!is_array($_SESSION['pending_auth'] ?? null)
        || ($_SESSION['pending_auth']['challenge_ready'] ?? false) !== true)) {
    set_flash('warning', 'Start sign-in again to request a new code.');
    safe_redirect('/login');
}

$capabilityGroups = [
    [
        'icon' => 'bi-person-vcard',
        'title' => 'Student lifecycle',
        'description' => 'Keep admissions and student records connected to the right institution.',
        'items' => [
            'Admission enquiries, applications and review',
            'Document verification and admission conversion',
            'Student profiles, guardian links and account status',
            'Student photos and digital identity cards',
        ],
    ],
    [
        'icon' => 'bi-journal-bookmark',
        'title' => 'Academic management',
        'description' => 'Organise the academic structure and the schedules built around it.',
        'items' => [
            'Courses, programmes, classes, batches and subjects',
            'Academic years and student enrolments',
            'Timetable setup and teacher/instructor allocation',
            'Examination scheduling, marks and published results',
        ],
    ],
    [
        'icon' => 'bi-calendar2-check',
        'title' => 'Attendance',
        'description' => 'Record attendance and follow participation across the academic year.',
        'items' => [
            'Daily and session-based attendance',
            'Student attendance history and monthly summaries',
            'Shortage monitoring and report exports',
            'Holiday-aware attendance calculations',
        ],
    ],
    [
        'icon' => 'bi-calendar-event',
        'title' => 'Institutional calendar',
        'description' => 'Bring holidays, institutional events and academic dates into view.',
        'items' => [
            'Single-day and multi-day holidays',
            'Institutional events with visibility controls',
            'Academic calendar views for permitted users',
            'Examinations shown alongside calendar entries',
        ],
    ],
    [
        'icon' => 'bi-cash-coin',
        'title' => 'Fees and finance',
        'description' => 'Manage fee plans and keep payment records traceable.',
        'items' => [
            'Fee structures, student assignments and instalments',
            'Discounts, adjustments and outstanding balances',
            'Payment records, reconciliation and refunds',
            'Receipts and financial reports',
            'Parent checkout using configured Razorpay credentials',
        ],
    ],
    [
        'icon' => 'bi-megaphone',
        'title' => 'Communication',
        'description' => 'Share institution updates with the relevant people.',
        'items' => [
            'Announcements for permitted audiences',
            'Portal notifications and read status',
            'Institutional event information',
        ],
    ],
];

$roles = [
    [
        'icon' => 'bi-globe2',
        'name' => 'Platform administrator',
        'description' => 'Oversee institution workspaces through the central platform administration area.',
        'tag' => 'Platform level',
    ],
    [
        'icon' => 'bi-building-gear',
        'name' => 'Institution administrator',
        'description' => 'Manage the institution’s students, staff, academics, fees and operational settings.',
        'tag' => 'Institution level',
    ],
    [
        'icon' => 'bi-person-workspace',
        'name' => 'Staff and finance teams',
        'description' => 'Use the tools granted to each staff account through its assigned role and permissions.',
        'tag' => 'Permission controlled',
    ],
    [
        'icon' => 'bi-easel2',
        'name' => 'Teachers',
        'description' => 'Teacher accounts are institution staff profiles; timetable and other access depends on assigned permissions.',
        'tag' => 'Assigned access',
    ],
    [
        'icon' => 'bi-mortarboard',
        'name' => 'Students',
        'description' => 'View permitted profile, timetable, attendance, calendar, examination, fee and notification information.',
        'tag' => 'Student portal',
    ],
    [
        'icon' => 'bi-people',
        'name' => 'Parents and guardians',
        'description' => 'See linked students’ permitted academic and attendance information, fees, payments and receipts.',
        'tag' => 'Parent portal',
    ],
];

render_page_head(
    'Institution Management System',
    ['landing.css'],
    null,
    false,
    'FeesPortal by Blue Eyes Infosoft brings admissions, academics, attendance, examinations, fees and institution operations together in one role-based institution management system.'
);
?>
<body class="landing-page">
<a class="landing-skip-link" href="#main-content">Skip to content</a>
<?php render_site_header('public'); ?>

<header class="landing-hero" id="top">
    <div class="landing-hero-glow" aria-hidden="true"></div>
    <div class="container landing-hero-inner">
        <div class="landing-hero-copy">
            <span class="landing-eyebrow"><span></span> Institution management, connected</span>
            <h1>Everything your institution needs.<br><em>One intelligent platform.</em></h1>
            <p class="landing-hero-lead">Bring admissions, academics, attendance, examinations and fee management together in one centralized system, with separate workspaces for each institution and role.</p>
            <div class="landing-hero-actions">
                <a class="landing-button landing-button-primary" href="#features">Explore the platform <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                <a class="landing-button landing-button-quiet" href="#contact">Request a demo <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
            </div>
            <ul class="landing-hero-points" aria-label="Platform highlights">
                <li><i class="bi bi-diagram-3" aria-hidden="true"></i> Institution-specific workspaces</li>
                <li><i class="bi bi-shield-check" aria-hidden="true"></i> Role-controlled access</li>
                <li><i class="bi bi-grid-1x2" aria-hidden="true"></i> Connected operations</li>
            </ul>
        </div>

        <figure class="landing-product-preview">
            <figcaption class="landing-preview-caption">
                <span><i class="bi bi-display" aria-hidden="true"></i> FeesPortal workspace</span>
                <span>Illustrative interface · not live data</span>
            </figcaption>
            <div class="landing-preview-window">
                <aside class="landing-preview-sidebar" aria-label="Illustrative workspace navigation">
                    <div class="landing-preview-brand"><span><i class="bi bi-mortarboard-fill" aria-hidden="true"></i></span><b>FeesPortal</b></div>
                    <span class="landing-preview-nav-label">WORKSPACE</span>
                    <div class="landing-preview-nav-item is-current"><i class="bi bi-grid" aria-hidden="true"></i> Overview</div>
                    <div class="landing-preview-nav-item"><i class="bi bi-person-vcard" aria-hidden="true"></i> Students</div>
                    <div class="landing-preview-nav-item"><i class="bi bi-journal-check" aria-hidden="true"></i> Academics</div>
                    <div class="landing-preview-nav-item"><i class="bi bi-calendar2-check" aria-hidden="true"></i> Attendance</div>
                    <div class="landing-preview-nav-item"><i class="bi bi-cash-stack" aria-hidden="true"></i> Fees</div>
                    <div class="landing-preview-workspace"><i class="bi bi-building" aria-hidden="true"></i><span>Institution workspace<small>Role-specific access</small></span></div>
                </aside>
                <div class="landing-preview-main">
                    <div class="landing-preview-topline">
                        <span>Institution workspace <i class="bi bi-chevron-right" aria-hidden="true"></i> Overview</span>
                        <span class="landing-preview-avatar" aria-hidden="true">A</span>
                    </div>
                    <div class="landing-preview-welcome">
                        <span>ACADEMIC OPERATIONS</span>
                        <h2>One view. Connected workflows.</h2>
                        <p>A product interface preview with illustrative labels only.</p>
                    </div>
                    <div class="landing-preview-modules">
                        <article><span class="preview-module-icon is-blue"><i class="bi bi-people" aria-hidden="true"></i></span><small>STUDENT LIFECYCLE</small><strong>Admissions &amp; records</strong><span>Review and manage</span></article>
                        <article><span class="preview-module-icon is-green"><i class="bi bi-calendar2-check" aria-hidden="true"></i></span><small>ACADEMICS</small><strong>Timetables &amp; attendance</strong><span>Plan and report</span></article>
                        <article><span class="preview-module-icon is-gold"><i class="bi bi-wallet2" aria-hidden="true"></i></span><small>FINANCE</small><strong>Fees &amp; payments</strong><span>Track and reconcile</span></article>
                    </div>
                    <div class="landing-preview-bottom">
                        <div class="landing-preview-calendar">
                            <div><span>ACADEMIC CALENDAR</span><i class="bi bi-three-dots" aria-hidden="true"></i></div>
                            <p><i class="preview-dot is-blue"></i> Examination schedule <small>Academic event</small></p>
                            <p><i class="preview-dot is-gold"></i> Institution event <small>Calendar entry</small></p>
                        </div>
                        <div class="landing-preview-access">
                            <span class="preview-access-icon"><i class="bi bi-shield-lock" aria-hidden="true"></i></span>
                            <div><b>Access is role-based</b><small>Users see the records and tools permitted for their role.</small></div>
                        </div>
                    </div>
                </div>
            </div>
            <p class="landing-preview-note"><i class="bi bi-info-circle" aria-hidden="true"></i> The preview is illustrative and contains no customer or institution statistics.</p>
        </figure>
    </div>
</header>

<main id="main-content">
    <section class="landing-intro section-space" id="product">
        <div class="container landing-intro-grid">
            <div>
                <span class="landing-kicker">One platform, many workflows</span>
                <h2>Built for the way modern institutions work.</h2>
            </div>
            <div>
                <p>FeesPortal is an institution management system for schools, colleges, universities, coaching institutes and other education providers. It connects operational and academic workflows while keeping each institution’s records and access within its own workspace.</p>
                <a class="landing-text-link" href="#institutions">See how institution workspaces fit together <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
            </div>
        </div>
        <div class="container">
            <div class="landing-audience-strip" aria-label="Institutions FeesPortal is designed for">
                <span><i class="bi bi-building" aria-hidden="true"></i> Schools</span>
                <span><i class="bi bi-mortarboard" aria-hidden="true"></i> Colleges &amp; universities</span>
                <span><i class="bi bi-easel" aria-hidden="true"></i> Coaching institutes</span>
                <span><i class="bi bi-book" aria-hidden="true"></i> Education providers</span>
            </div>
        </div>
    </section>

    <section class="landing-capabilities section-space" id="features">
        <div class="container">
            <div class="landing-section-heading">
                <div>
                    <span class="landing-kicker">Platform capabilities</span>
                    <h2>Essential operations, working together.</h2>
                </div>
                <p>Explore the workflows currently represented in the FeesPortal application. Access depends on the user’s role and institution permissions.</p>
            </div>
            <div class="landing-capability-grid">
                <?php foreach ($capabilityGroups as $index => $group): ?>
                    <article class="landing-capability-card<?php echo $index === 0 ? ' is-featured' : ''; ?>">
                        <div class="landing-capability-head">
                            <span class="landing-capability-icon"><i class="bi <?php echo e($group['icon']); ?>" aria-hidden="true"></i></span>
                            <span class="landing-capability-index"><?php echo e(str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT)); ?></span>
                        </div>
                        <h3><?php echo e($group['title']); ?></h3>
                        <p><?php echo e($group['description']); ?></p>
                        <ul>
                            <?php foreach ($group['items'] as $item): ?>
                                <li><i class="bi bi-check2" aria-hidden="true"></i><?php echo e($item); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </article>
                <?php endforeach; ?>
            </div>
            <p class="landing-scope-note"><i class="bi bi-info-circle" aria-hidden="true"></i> Homework submission and study-material distribution are not presented as available features.</p>
        </div>
    </section>

    <section class="landing-portals section-space" id="solutions">
        <div class="container">
            <div class="landing-section-heading">
                <div>
                    <span class="landing-kicker">One platform, different roles</span>
                    <h2>Relevant access for every part of your community.</h2>
                </div>
                <p>Each account works within its assigned permissions. Student and parent portal details are limited to the features implemented in the current application.</p>
            </div>
            <div class="landing-role-grid">
                <?php foreach ($roles as $role): ?>
                    <article class="landing-role-card">
                        <span class="landing-role-icon"><i class="bi <?php echo e($role['icon']); ?>" aria-hidden="true"></i></span>
                        <span class="landing-role-tag"><?php echo e($role['tag']); ?></span>
                        <h3><?php echo e($role['name']); ?></h3>
                        <p><?php echo e($role['description']); ?></p>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section class="landing-institutions section-space" id="institutions">
        <div class="container landing-institutions-grid">
            <div class="landing-institutions-copy">
                <span class="landing-kicker">Designed for multiple institutions</span>
                <h2>Multiple institutions. Independent workspaces. One platform.</h2>
                <p>Platform administrators manage institution access centrally. Each institution uses its own operational workspace, with institution-scoped records and role-based permissions.</p>
                <ul class="landing-check-list">
                    <li><i class="bi bi-check-circle" aria-hidden="true"></i> Institution-specific student and academic records</li>
                    <li><i class="bi bi-check-circle" aria-hidden="true"></i> Staff roles and permissions managed per institution</li>
                    <li><i class="bi bi-check-circle" aria-hidden="true"></i> Separate student and parent access to linked records</li>
                </ul>
            </div>
            <div class="landing-tenant-diagram" aria-label="Illustration of the institution workspace structure">
                <div class="tenant-platform"><span><i class="bi bi-globe2" aria-hidden="true"></i></span><div><b>Platform administration</b><small>Central institution management</small></div></div>
                <div class="tenant-connector" aria-hidden="true"><span></span><span></span><span></span></div>
                <div class="tenant-institutions">
                    <article><span class="tenant-icon"><i class="bi bi-building" aria-hidden="true"></i></span><b>Institution A</b><small>Independent workspace</small><span class="tenant-records">Users · students · records</span></article>
                    <article><span class="tenant-icon"><i class="bi bi-building" aria-hidden="true"></i></span><b>Institution B</b><small>Independent workspace</small><span class="tenant-records">Users · students · records</span></article>
                    <article><span class="tenant-icon"><i class="bi bi-building" aria-hidden="true"></i></span><b>Institution C</b><small>Independent workspace</small><span class="tenant-records">Users · students · records</span></article>
                </div>
                <p><i class="bi bi-info-circle" aria-hidden="true"></i> Illustrative structure; institution labels are examples, not customer data.</p>
            </div>
        </div>
    </section>

    <section class="landing-about section-space" id="about">
        <div class="container">
            <div class="landing-about-heading">
                <span class="landing-kicker">Why FeesPortal</span>
                <h2>Less fragmentation. More clarity across the institution.</h2>
                <p>Bring day-to-day administration and academic information into a consistent system—without presenting unimplemented workflows as available.</p>
            </div>
            <div class="landing-benefit-grid">
                <article><span>01</span><i class="bi bi-diagram-3" aria-hidden="true"></i><h3>Centralized operations</h3><p>Connect admissions, student records, academic setup and fees in one application.</p></article>
                <article><span>02</span><i class="bi bi-arrow-left-right" aria-hidden="true"></i><h3>Connected workflows</h3><p>Relate academic years, timetables, attendance, examinations and institutional events.</p></article>
                <article><span>03</span><i class="bi bi-eye" aria-hidden="true"></i><h3>Useful visibility</h3><p>Give staff, students and families relevant information through role-appropriate views.</p></article>
                <article><span>04</span><i class="bi bi-sliders" aria-hidden="true"></i><h3>Institution control</h3><p>Manage institutional operations and access with institution-scoped roles and permissions.</p></article>
            </div>
        </div>
    </section>

    <section class="landing-security section-space" id="security">
        <div class="container landing-security-panel">
            <div class="landing-security-intro">
                <span class="landing-kicker">Access and privacy</span>
                <h2>Controls built into the application workflows.</h2>
                <p>Security relies on server-side authorization and institution-scoped data access—not on the public-facing interface alone.</p>
            </div>
            <div class="landing-security-list">
                <article><i class="bi bi-person-lock" aria-hidden="true"></i><div><b>Role-based authorization</b><span>Access is checked against assigned roles and permissions.</span></div></article>
                <article><i class="bi bi-buildings" aria-hidden="true"></i><div><b>Institution-scoped records</b><span>Operational services query records in the authorized institution context.</span></div></article>
                <article><i class="bi bi-shield-check" aria-hidden="true"></i><div><b>Protected actions</b><span>Administrative changes use permission checks and request protections.</span></div></article>
                <article><i class="bi bi-journal-text" aria-hidden="true"></i><div><b>Auditable operations</b><span>Audit records are used for supported administrative workflows.</span></div></article>
            </div>
            <p class="landing-security-footnote"><i class="bi bi-info-circle" aria-hidden="true"></i> No security certification or absolute security guarantee is claimed.</p>
        </div>
    </section>

    <section class="landing-cta section-space" id="contact">
        <div class="container landing-cta-inner">
            <div>
                <span class="landing-kicker">FeesPortal by Blue Eyes Infosoft</span>
                <h2>Bring your institution’s operations together.</h2>
                <p>Explore how admissions, academics, attendance, examinations and administration can work in one institution management system.</p>
            </div>
            <div class="landing-demo-notice">
                <span class="landing-demo-icon"><i class="bi bi-chat-square-text" aria-hidden="true"></i></span>
                <div>
                    <b>Request a demo</b>
                    <p>Demo enquiries are not connected to a submission workflow on this site yet. No contact details are collected or sent from this page.</p>
                    <span>Integration point: connect an approved demo-request endpoint or verified contact channel here.</span>
                </div>
            </div>
        </div>
    </section>
</main>

<?php
$loginModalState = $_SESSION['login_modal_state'] ?? [];
unset($_SESSION['login_modal_state']);
$studentLoginModalState = is_array($_SESSION['student_login_modal_state'] ?? null)
    ? $_SESSION['student_login_modal_state']
    : [];
unset($_SESSION['student_login_modal_state']);
$studentLoginError = is_string($studentLoginModalState['error'] ?? null)
    ? $studentLoginModalState['error']
    : '';
$studentRecoveryModalState = is_array($_SESSION['student_password_recovery_modal_state'] ?? null)
    ? $_SESSION['student_password_recovery_modal_state']
    : [];
unset($_SESSION['student_password_recovery_modal_state']);
$studentRecoveryMessage = is_string($studentRecoveryModalState['message'] ?? null)
    ? $studentRecoveryModalState['message']
    : '';
$studentRecoveryError = is_string($studentRecoveryModalState['error'] ?? null)
    ? $studentRecoveryModalState['error']
    : '';
$studentRecoveryShowResetForm = ($studentRecoveryModalState['show_reset_form'] ?? false) === true
    || ($_SESSION['student_password_reset_requested'] ?? false) === true;
$studentRecoveryViewActive = ($_GET['student_forgot_password'] ?? null) === '1'
    || ($studentRecoveryModalState['screen'] ?? null) === 'recovery';
$studentRecoveryModalShouldOpen = ($_GET['student_forgot_password'] ?? null) === '1'
    || is_array($_SESSION['student_password_reset'] ?? null)
    || $studentRecoveryModalState !== [];
require __DIR__ . '/includes/components/otp-verification-modal.php';
require __DIR__ . '/includes/components/login-modal.php';
require __DIR__ . '/includes/components/student-login-modal.php';
?>
<?php render_page_footer('public'); ?>
