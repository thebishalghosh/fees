<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/audit-service.php';

const STUDENT_PHOTO_MAX_BYTES = 5242880;
const STUDENT_PHOTO_MAX_STORED_BYTES = 12582912;
const STUDENT_PHOTO_MAX_DIMENSION = 5000;
const STUDENT_PHOTO_MAX_PIXELS = 12000000;

function student_photo_validate_upload(array $upload, bool $requireUploadedFile = true): array
{
    $error = $upload['error'] ?? null;
    if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new InvalidArgumentException('Choose an image no larger than 5 MB.');
    }

    $temporaryPath = $upload['tmp_name'] ?? null;
    if (!is_int($error) || $error !== UPLOAD_ERR_OK
        || !is_string($temporaryPath) || $temporaryPath === ''
        || ($requireUploadedFile && !is_uploaded_file($temporaryPath))
        || (!$requireUploadedFile && !is_file($temporaryPath))) {
        throw new InvalidArgumentException('Choose a JPEG or PNG image to upload.');
    }

    $fileSize = filesize($temporaryPath);
    if (!is_int($fileSize) || $fileSize < 1 || $fileSize > STUDENT_PHOTO_MAX_BYTES) {
        throw new InvalidArgumentException('Choose an image no larger than 5 MB.');
    }

    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
    $imageInfo = @getimagesize($temporaryPath);
    $acceptedTypes = [
        'image/jpeg' => ['extension' => 'jpg', 'image_type' => IMAGETYPE_JPEG],
        'image/png' => ['extension' => 'png', 'image_type' => IMAGETYPE_PNG],
    ];
    if (!is_string($mimeType)
        || !isset($acceptedTypes[$mimeType])
        || !is_array($imageInfo)
        || ($imageInfo['mime'] ?? null) !== $mimeType
        || ($imageInfo[2] ?? null) !== $acceptedTypes[$mimeType]['image_type']) {
        throw new InvalidArgumentException('Upload a valid JPEG or PNG image.');
    }

    $width = filter_var($imageInfo[0] ?? null, FILTER_VALIDATE_INT);
    $height = filter_var($imageInfo[1] ?? null, FILTER_VALIDATE_INT);
    if ($width === false || $height === false
        || $width < 1 || $height < 1
        || $width > STUDENT_PHOTO_MAX_DIMENSION
        || $height > STUDENT_PHOTO_MAX_DIMENSION
        || $width * $height > STUDENT_PHOTO_MAX_PIXELS) {
        throw new InvalidArgumentException('The image dimensions are too large.');
    }

    $contents = file_get_contents($temporaryPath);
    $decodedImage = is_string($contents) ? @imagecreatefromstring($contents) : false;
    if ($decodedImage === false) {
        throw new InvalidArgumentException('Upload a valid JPEG or PNG image.');
    }
    return [
        'temporary_path' => $temporaryPath,
        'mime_type' => $mimeType,
        'extension' => $acceptedTypes[$mimeType]['extension'],
        'size' => $fileSize,
        'width' => $width,
        'height' => $height,
    ];
}

function student_photo_storage_directory(): string
{
    $storageRootPath = APP_ROOT . DIRECTORY_SEPARATOR . 'storage';
    $directory = $storageRootPath . DIRECTORY_SEPARATOR . 'student-photos';
    if (is_link($storageRootPath)
        || is_link($directory)
        || (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory))) {
        throw new RuntimeException('Student photo storage is unavailable.');
    }

    $storageRoot = realpath($storageRootPath);
    $photoDirectory = realpath($directory);
    if ($storageRoot === false
        || $photoDirectory === false
        || strtolower($photoDirectory) !== strtolower($storageRoot . DIRECTORY_SEPARATOR . 'student-photos')) {
        throw new RuntimeException('Student photo storage is unavailable.');
    }

    return $photoDirectory;
}

function student_photo_store_validated(array $validated): string
{
    $contents = file_get_contents((string) $validated['temporary_path']);
    $image = is_string($contents) ? @imagecreatefromstring($contents) : false;
    if ($image === false) {
        throw new InvalidArgumentException('Upload a valid JPEG or PNG image.');
    }

    $directory = student_photo_storage_directory();
    $filename = bin2hex(random_bytes(16)) . '.' . $validated['extension'];
    $destination = $directory . DIRECTORY_SEPARATOR . $filename;
    $stored = $validated['mime_type'] === 'image/jpeg'
        ? imagejpeg($image, $destination, 88)
        : imagepng($image, $destination, 6);
    if (!$stored) {
        if (is_file($destination)) {
            unlink($destination);
        }
        throw new RuntimeException('The student photo could not be stored.');
    }
    $storedSize = filesize($destination);
    if (!is_int($storedSize) || $storedSize < 1 || $storedSize > STUDENT_PHOTO_MAX_STORED_BYTES) {
        unlink($destination);
        throw new InvalidArgumentException('The processed image is too large to store safely.');
    }
    if (!chmod($destination, 0640)) {
        unlink($destination);
        throw new RuntimeException('Student photo permissions could not be secured.');
    }

    return 'storage/student-photos/' . $filename;
}

function student_photo_resolve_file(?string $photoPath): ?array
{
    if (!is_string($photoPath)
        || preg_match('#^storage/student-photos/[a-f0-9]{32}\.(?:jpg|png)$#D', str_replace('\\', '/', $photoPath)) !== 1) {
        return null;
    }

    $storageRootPath = APP_ROOT . DIRECTORY_SEPARATOR . 'storage';
    $directoryPath = $storageRootPath . DIRECTORY_SEPARATOR . 'student-photos';
    if (is_link($storageRootPath) || is_link($directoryPath)) {
        return null;
    }
    $directory = realpath($directoryPath);
    $candidate = APP_ROOT . DIRECTORY_SEPARATOR . str_replace(
        '/',
        DIRECTORY_SEPARATOR,
        str_replace('\\', '/', $photoPath)
    );
    if (is_link($candidate)) {
        return null;
    }
    $file = realpath($candidate);
    if ($directory === false || $file === false
        || !str_starts_with(strtolower($file), strtolower($directory . DIRECTORY_SEPARATOR))
        || !is_file($file)) {
        return null;
    }

    $fileSize = filesize($file);
    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($file);
    $imageInfo = @getimagesize($file);
    if (!is_int($fileSize) || $fileSize < 1 || $fileSize > STUDENT_PHOTO_MAX_STORED_BYTES
        || !is_string($mimeType)
        || !in_array($mimeType, ['image/jpeg', 'image/png'], true)
        || !is_array($imageInfo)
        || ($imageInfo['mime'] ?? null) !== $mimeType
        || !isset($imageInfo[0], $imageInfo[1])
        || $imageInfo[0] > STUDENT_PHOTO_MAX_DIMENSION
        || $imageInfo[1] > STUDENT_PHOTO_MAX_DIMENSION
        || $imageInfo[0] * $imageInfo[1] > STUDENT_PHOTO_MAX_PIXELS) {
        return null;
    }

    return ['path' => $file, 'mime_type' => $mimeType, 'size' => $fileSize];
}

function student_photo_send_image(?string $photoPath, bool $headOnly = false): void
{
    $file = student_photo_resolve_file($photoPath);
    if ($file === null) {
        http_response_code(404);
        exit;
    }
    $contents = file_get_contents($file['path']);
    if (!is_string($contents)) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: ' . $file['mime_type']);
    header('Content-Length: ' . strlen($contents));
    header('Content-Disposition: inline; filename="student-photo.' . ($file['mime_type'] === 'image/jpeg' ? 'jpg' : 'png') . '"');
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    if (!$headOnly) {
        echo $contents;
    }
}

function student_photo_parent_path(mysqli $db, int $parentUserId, int $institutionId, int $studentId): ?string
{
    $user = current_user();
    if ($user === null || $user['user_type'] !== 'parent'
        || (int) $user['id'] !== $parentUserId
        || !user_can_access_institution($institutionId)
        || (!user_has_permission('students.view') && !user_has_permission('dashboard.view'))) {
        return null;
    }

    $statement = $db->prepare(
        "SELECT s.photo_path
         FROM students s
         JOIN institutions i ON i.id = s.institution_id AND i.status = 'active'
         JOIN parent_student_relationships psr
           ON psr.institution_id = s.institution_id AND psr.student_id = s.id
         JOIN parents p ON p.institution_id = psr.institution_id AND p.id = psr.parent_id
         JOIN users u ON u.institution_id = p.institution_id AND u.id = p.user_id
         WHERE s.institution_id = ? AND s.id = ?
           AND p.user_id = ? AND p.status = 'active'
           AND u.user_type = 'parent' AND u.status = 'active'
           AND u.email_verified_at IS NOT NULL AND psr.status = 'active'
           AND psr.can_view_academics = 1
         LIMIT 1"
    );
    $statement->bind_param('iii', $institutionId, $studentId, $parentUserId);
    $statement->execute();
    $photoPath = $statement->get_result()->fetch_column();
    $statement->close();
    return is_string($photoPath) && $photoPath !== '' ? $photoPath : null;
}

function student_photo_admin_path(mysqli $db, int $institutionId, int $studentId): ?string
{
    if (!user_can_access_institution($institutionId)
        || (!user_has_permission('students.view')
            && !user_has_compatible_permission('students.edit', 'students.manage'))) {
        return null;
    }
    $statement = $db->prepare(
        'SELECT photo_path FROM students WHERE institution_id = ? AND id = ? LIMIT 1'
    );
    $statement->bind_param('ii', $institutionId, $studentId);
    $statement->execute();
    $photoPath = $statement->get_result()->fetch_column();
    $statement->close();
    return is_string($photoPath) && $photoPath !== '' ? $photoPath : null;
}

function student_photo_update(
    mysqli $db,
    int $institutionId,
    int $studentId,
    int $actorUserId,
    string $actorType,
    array $upload,
    bool $requireUploadedFile = true
): string {
    $user = current_user();
    $hasUploadPermission = match ($actorType) {
        'student' => user_has_permission('student.profile.view'),
        'parent' => user_has_permission('students.view'),
        'admin', 'staff', 'super_admin' => user_has_compatible_permission('students.edit', 'students.manage'),
        default => false,
    };
    if ($institutionId < 1 || $studentId < 1
        || !in_array($actorType, ['student', 'parent', 'admin', 'staff', 'super_admin'], true)
        || $user === null
        || $user['user_type'] !== $actorType
        || (int) $user['id'] !== $actorUserId
        || !user_can_access_institution($institutionId)
        || !$hasUploadPermission) {
        throw new OutOfBoundsException('The student photo could not be updated for this account.');
    }

    $validated = student_photo_validate_upload($upload, $requireUploadedFile);
    $newPhotoPath = null;
    $transactionStarted = false;
    try {
        if (!$db->begin_transaction()) {
            throw new RuntimeException('The student photo update could not be started.');
        }
        $transactionStarted = true;

        if ($actorType === 'student') {
            $statement = $db->prepare(
                "SELECT s.photo_path
                 FROM students s
                 JOIN users u ON u.institution_id = s.institution_id AND u.student_id = s.id
                 JOIN institutions i ON i.id = s.institution_id AND i.status = 'active'
                 WHERE s.institution_id = ? AND s.id = ? AND u.id = ?
                   AND u.user_type = 'student' AND u.status = 'active'
                   AND s.status IN ('admitted', 'active')
                 LIMIT 1 FOR UPDATE"
            );
            $statement->bind_param('iii', $institutionId, $studentId, $actorUserId);
        } elseif ($actorType === 'parent') {
            $statement = $db->prepare(
                "SELECT s.photo_path
                 FROM students s
                 JOIN institutions i ON i.id = s.institution_id AND i.status = 'active'
                 JOIN parent_student_relationships psr
                   ON psr.institution_id = s.institution_id AND psr.student_id = s.id
                 JOIN parents p ON p.institution_id = psr.institution_id AND p.id = psr.parent_id
                 JOIN users u ON u.institution_id = p.institution_id AND u.id = p.user_id
                 WHERE s.institution_id = ? AND s.id = ? AND p.user_id = ?
                   AND p.status = 'active' AND u.user_type = 'parent' AND u.status = 'active'
                   AND u.email_verified_at IS NOT NULL AND psr.status = 'active'
                   AND psr.can_view_academics = 1
                 LIMIT 1 FOR UPDATE"
            );
            $statement->bind_param('iii', $institutionId, $studentId, $actorUserId);
        } else {
            $statement = $db->prepare(
                'SELECT photo_path FROM students WHERE institution_id = ? AND id = ? LIMIT 1 FOR UPDATE'
            );
            $statement->bind_param('ii', $institutionId, $studentId);
        }
        $statement->execute();
        $student = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!is_array($student)) {
            throw new OutOfBoundsException('The student photo could not be updated for this account.');
        }

        $oldPhotoPath = is_string($student['photo_path']) && $student['photo_path'] !== ''
            ? $student['photo_path']
            : null;
        $newPhotoPath = student_photo_store_validated($validated);
        $statement = $db->prepare(
            'UPDATE students SET photo_path = ? WHERE institution_id = ? AND id = ?'
        );
        $statement->bind_param('sii', $newPhotoPath, $institutionId, $studentId);
        $statement->execute();
        if ($statement->affected_rows !== 1) {
            $statement->close();
            throw new RuntimeException('The student photo could not be saved.');
        }
        $statement->close();

        write_audit_log(
            $db,
            $institutionId,
            institution_audit_actor_user_id($actorUserId),
            $actorType,
            'student.photo.update',
            'student',
            (string) $studentId,
            ['photo_present' => $oldPhotoPath !== null],
            ['photo_present' => true]
        );
        if (!$db->commit()) {
            throw new RuntimeException('The student photo update could not be completed.');
        }
        $transactionStarted = false;
    } catch (Throwable $exception) {
        if ($transactionStarted) {
            $db->rollback();
        }
        if (is_string($newPhotoPath) && !student_photo_remove_managed_file($newPhotoPath)) {
            log_error('student_photo_rollback_file_cleanup_failed', [
                'institution_id' => $institutionId,
                'student_id' => $studentId,
            ]);
        }
        throw $exception;
    }

    if (isset($oldPhotoPath) && $oldPhotoPath !== null && $oldPhotoPath !== $newPhotoPath) {
        try {
            student_photo_cleanup_old_file($db, $institutionId, $studentId, $oldPhotoPath);
        } catch (Throwable $exception) {
            log_error('student_photo_old_file_cleanup_failed', [
                'institution_id' => $institutionId,
                'student_id' => $studentId,
                'error_type' => get_class($exception),
            ]);
        }
    }

    return $newPhotoPath;
}

function student_photo_remove_managed_file(string $photoPath): bool
{
    $file = student_photo_resolve_file($photoPath);
    return $file === null || unlink($file['path']);
}

function student_photo_cleanup_old_file(
    mysqli $db,
    int $institutionId,
    int $studentId,
    string $oldPhotoPath
): void {
    $file = student_photo_resolve_file($oldPhotoPath);
    if ($file === null) {
        return;
    }
    $statement = $db->prepare(
        'SELECT COUNT(*) FROM students WHERE photo_path = ? AND NOT (institution_id = ? AND id = ?)'
    );
    $statement->bind_param('sii', $oldPhotoPath, $institutionId, $studentId);
    $statement->execute();
    $referencedElsewhere = (int) $statement->get_result()->fetch_column() > 0;
    $statement->close();
    if (!$referencedElsewhere && !unlink($file['path'])) {
        throw new RuntimeException('The previous student photo could not be removed.');
    }
}
