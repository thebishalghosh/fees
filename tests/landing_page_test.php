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

$index = file_get_contents(__DIR__ . '/../index.php');
$header = file_get_contents(__DIR__ . '/../includes/layouts/header.php');
$head = file_get_contents(__DIR__ . '/../includes/layouts/head.php');
$footer = file_get_contents(__DIR__ . '/../includes/layouts/footer.php');
$styles = file_get_contents(__DIR__ . '/../public/assets/css/pages/landing.css');
$readable = is_string($index)
    && is_string($header)
    && is_string($head)
    && is_string($footer)
    && is_string($styles);
$check($readable, 'Read the public landing page and its layout assets');

if ($readable) {
    $check(
        str_contains($index, 'Everything your institution needs.')
            && str_contains($index, 'id="product"')
            && str_contains($index, 'id="features"')
            && str_contains($index, 'id="solutions"')
            && str_contains($index, 'id="institutions"')
            && str_contains($index, 'id="about"')
            && str_contains($index, 'id="security"')
            && str_contains($index, 'id="contact"'),
        'Render the institution-management positioning and requested landing sections'
    );
    $check(
        str_contains($header, "['Product', '#product']")
            && str_contains($header, "['Solutions', '#solutions']")
            && str_contains($header, "['Features', '#features']")
            && str_contains($header, "['For institutions', '#institutions']")
            && str_contains($header, "['About', '#about']")
            && str_contains($header, "['Contact', '#contact']")
            && str_contains($header, "route_url('/login/student')")
            && str_contains($header, "route_url('/login')"),
        'Keep public section navigation and existing login entry points'
    );
    $check(
        str_contains($index, 'Admission enquiries, applications and review')
            && str_contains($index, 'Daily and session-based attendance')
            && str_contains($index, 'Examination scheduling, marks and published results')
            && str_contains($index, 'Parent checkout using configured Razorpay credentials')
            && str_contains($index, 'Homework submission and study-material distribution are not presented as available features'),
        'Advertise implemented capabilities while clearly excluding unfinished workflows'
    );
    $check(
        str_contains($head, 'property="og:title"')
            && str_contains($head, 'property="og:description"')
            && str_contains($index, "'landing.css'"),
        'Include landing-page SEO metadata and its dedicated stylesheet'
    );
    $check(
        str_contains($index, 'Demo enquiries are not connected to a submission workflow')
            && str_contains($index, 'No contact details are collected or sent from this page')
            && !str_contains($index, '<form'),
        'Keep the demo CTA transparent without implying a non-existent enquiry form'
    );
    $check(
        str_contains($index, 'landing-skip-link')
            && str_contains($styles, '@media (max-width: 991.98px)')
            && str_contains($styles, '@media (max-width: 575.98px)')
            && str_contains($styles, '@media (prefers-reduced-motion: reduce)'),
        'Provide keyboard access, responsive layouts, and reduced-motion support'
    );
    $check(
        str_contains($footer, 'Powered by Blue Eyes Infosoft')
            && str_contains($footer, 'landing-footer-links')
            && !str_contains($footer, 'Privacy Policy')
            && !str_contains($footer, 'Terms and Conditions'),
        'Use verified footer branding and omit unavailable legal pages'
    );
}

if ($failures !== []) {
    fwrite(STDERR, 'FAIL: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'PASS: ' . $checks . ' landing page static checks.' . PHP_EOL);
