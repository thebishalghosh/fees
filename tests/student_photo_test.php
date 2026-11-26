<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/student-photo-service.php';

$checks = 0;
$failures = [];
$check = static function (bool $condition, string $label) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) {
        $failures[] = $label;
    }
};
$fixtures = [];
$createImageFixture = static function (string $format) use (&$fixtures): array {
    $path = tempnam(sys_get_temp_dir(), 'student-photo-test-');
    if ($path === false) {
        throw new RuntimeException('Could not create a student-photo fixture.');
    }
    $fixtures[] = $path;
    $image = imagecreatetruecolor(8, 6);
    match ($format) {
        'png' => imagepng($image, $path),
        'gif' => imagegif($image, $path),
        default => imagejpeg($image, $path),
    };
    return [
        'error' => UPLOAD_ERR_OK,
        'tmp_name' => $path,
        'name' => 'untrusted.php',
        'type' => 'application/octet-stream',
        'size' => filesize($path),
    ];
};

$jpegUpload = $createImageFixture('jpeg');
$jpeg = student_photo_validate_upload($jpegUpload, false);
$check(
    $jpeg['mime_type'] === 'image/jpeg'
        && $jpeg['extension'] === 'jpg'
        && $jpeg['width'] === 8
        && $jpeg['height'] === 6,
    'Accept JPEG content based on detected MIME and dimensions'
);
$storageRoot = APP_ROOT . DIRECTORY_SEPARATOR . 'storage';
$photoDirectory = $storageRoot . DIRECTORY_SEPARATOR . 'student-photos';
$storageRootExisted = is_dir($storageRoot);
$photoDirectoryExisted = is_dir($photoDirectory);
$storedPhotoPath = student_photo_store_validated($jpeg);
$storedPhoto = student_photo_resolve_file($storedPhotoPath);
$check(
    preg_match('#^storage/student-photos/[a-f0-9]{32}\.jpg$#D', $storedPhotoPath) === 1
        && is_array($storedPhoto)
        && $storedPhoto['mime_type'] === 'image/jpeg',
    'Re-encode valid photos to randomized files in private storage'
);
$check(student_photo_remove_managed_file($storedPhotoPath), 'Remove a temporary stored photo through its guarded path');
if (!$photoDirectoryExisted && is_dir($photoDirectory) && count(scandir($photoDirectory) ?: []) === 2) {
    if (!rmdir($photoDirectory)) {
        throw new RuntimeException('Could not remove the temporary student-photo directory.');
    }
}
if (!$storageRootExisted && is_dir($storageRoot) && count(scandir($storageRoot) ?: []) === 2) {
    if (!rmdir($storageRoot)) {
        throw new RuntimeException('Could not remove the temporary storage directory.');
    }
}

$pngUpload = $createImageFixture('png');
$png = student_photo_validate_upload($pngUpload, false);
$check($png['mime_type'] === 'image/png' && $png['extension'] === 'png', 'Accept valid PNG content');

$gifUpload = $createImageFixture('gif');
$gifUpload['type'] = 'image/png';
$gifRejected = false;
try {
    student_photo_validate_upload($gifUpload, false);
} catch (InvalidArgumentException) {
    $gifRejected = true;
}
$check($gifRejected, 'Reject unsupported image formats despite client-supplied MIME values');

$dimensionsPath = tempnam(sys_get_temp_dir(), 'student-photo-dimensions-');
if ($dimensionsPath === false) {
    throw new RuntimeException('Could not create an oversized-dimensions fixture.');
}
$fixtures[] = $dimensionsPath;
$dimensionsImage = imagecreatetruecolor(STUDENT_PHOTO_MAX_DIMENSION + 1, 1);
imagepng($dimensionsImage, $dimensionsPath);
unset($dimensionsImage);
$dimensionsRejected = false;
try {
    student_photo_validate_upload([
        'error' => UPLOAD_ERR_OK,
        'tmp_name' => $dimensionsPath,
        'size' => filesize($dimensionsPath),
    ], false);
} catch (InvalidArgumentException) {
    $dimensionsRejected = true;
}
$check($dimensionsRejected, 'Reject images exceeding maximum pixel dimensions');

$malformedPath = tempnam(sys_get_temp_dir(), 'student-photo-malformed-');
if ($malformedPath === false) {
    throw new RuntimeException('Could not create a malformed image fixture.');
}
$fixtures[] = $malformedPath;
file_put_contents($malformedPath, 'not an image');
$malformedRejected = false;
try {
    student_photo_validate_upload([
        'error' => UPLOAD_ERR_OK,
        'tmp_name' => $malformedPath,
        'size' => filesize($malformedPath),
    ], false);
} catch (InvalidArgumentException) {
    $malformedRejected = true;
}
$check($malformedRejected, 'Reject malformed image data');

$oversizedPath = tempnam(sys_get_temp_dir(), 'student-photo-oversized-');
if ($oversizedPath === false) {
    throw new RuntimeException('Could not create an oversized image fixture.');
}
$fixtures[] = $oversizedPath;
file_put_contents($oversizedPath, str_repeat('x', STUDENT_PHOTO_MAX_BYTES + 1));
$oversizedRejected = false;
try {
    student_photo_validate_upload([
        'error' => UPLOAD_ERR_OK,
        'tmp_name' => $oversizedPath,
        'size' => filesize($oversizedPath),
    ], false);
} catch (InvalidArgumentException) {
    $oversizedRejected = true;
}
$check($oversizedRejected, 'Reject image files larger than the upload limit');
$check(student_photo_resolve_file('storage/student-photos/../../config/app.php') === null, 'Reject paths outside private photo storage');

$service = file_get_contents(__DIR__ . '/../services/student-photo-service.php');
$studentUploadPage = file_get_contents(__DIR__ . '/../student/profile.php');
$studentPhotoRoute = file_get_contents(__DIR__ . '/../student/photo.php');
$parentChildrenPage = file_get_contents(__DIR__ . '/../parent/children.php');
$parentPhotoRoute = file_get_contents(__DIR__ . '/../parent/student-photo.php');
$adminStudentPage = file_get_contents(__DIR__ . '/../admin/students/view.php');
$adminEditPage = file_get_contents(__DIR__ . '/../admin/students/edit.php');
$adminPhotoRoute = file_get_contents(__DIR__ . '/../admin/students/photo.php');
$auth = file_get_contents(__DIR__ . '/../includes/auth.php');
$htaccess = file_get_contents(__DIR__ . '/../.htaccess');
$check(
    is_string($service)
        && str_contains($service, "JOIN users u ON u.institution_id = s.institution_id AND u.student_id = s.id")
        && str_contains($service, 'psr.institution_id = s.institution_id AND psr.student_id = s.id')
        && str_contains($service, 'user_can_access_institution($institutionId)')
        && str_contains($service, 'write_audit_log('),
    'Bind student uploads to the authenticated student, linked parent, or selected institution'
);
$check(
    is_string($studentUploadPage)
        && str_contains($studentUploadPage, 'enctype="multipart/form-data"')
        && str_contains($studentUploadPage, "csrf_field()")
        && str_contains($studentPhotoRoute, 'student_portal_current_context($db)'),
    'Protect student-owned photo uploads and serve only the authenticated student photo'
);
$check(
    is_string($parentChildrenPage)
        && str_contains($parentChildrenPage, 'parent/student-photo')
        && str_contains($parentChildrenPage, 'csrf_field()')
        && str_contains($parentPhotoRoute, 'student_photo_parent_path('),
    'Restrict parent photo access and updates to active linked students'
);
$check(
    is_string($adminStudentPage)
        && str_contains($adminStudentPage, "route_url('/admin/students/photo')")
        && !str_contains($adminStudentPage, 'students-photo-upload')
        && !str_contains($adminStudentPage, 'Upload photo')
        && str_contains($adminPhotoRoute, 'student_photo_admin_path(')
        && str_contains($adminPhotoRoute, 'student_management_institution_id()'),
    'Display admin student photos without a detail-page upload control and preserve institution-scoped serving'
);
$check(
    is_string($adminEditPage)
        && str_contains($adminEditPage, 'students-photo-edit-form')
        && str_contains($adminEditPage, "route_url('/admin/students/photo')")
        && str_contains($adminEditPage, 'csrf_field()')
        && str_contains($adminEditPage, 'photo_path')
        && str_contains($adminPhotoRoute, "route_url('/admin/students/edit')")
        && str_contains($auth, '$studentPhotoEditorRead')
        && str_contains($service, "user_has_compatible_permission('students.edit', 'students.manage')"),
    'Offer a CSRF-protected photo change on the edit page and permit institution-scoped photo preview for editors'
);
$check(
    is_string($auth)
        && str_contains($auth, "'/student/photo.php' => 'student.profile.view'")
        && str_contains($auth, "'/parent/student-photo.php'")
        && is_string($htaccess)
        && str_contains($htaccess, 'storage'),
    'Authorize photo routes and keep photo files outside direct web access'
);

foreach ($fixtures as $fixture) {
    if (is_file($fixture) && !unlink($fixture)) {
        throw new RuntimeException('Could not remove a temporary student-photo fixture.');
    }
}

if ($failures !== []) {
    fwrite(STDERR, 'FAIL: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'PASS: ' . $checks . ' student photo checks.' . PHP_EOL);
