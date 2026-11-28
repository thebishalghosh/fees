-- Assignment and homework workflow.
-- Apply manually after the academic management and study-material migrations.

CREATE TABLE assignment_work (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(220) NOT NULL,
    instructions TEXT NULL,
    assignment_type ENUM('homework','classwork','project','practical','quiz','other') NOT NULL DEFAULT 'homework',
    assigned_at DATETIME NOT NULL,
    starts_at DATETIME NOT NULL,
    deadline_at DATETIME NOT NULL,
    max_marks DECIMAL(8,2) NOT NULL,
    submission_mode ENUM('online','offline','both') NOT NULL DEFAULT 'online',
    resubmission_policy ENUM('disabled','before_deadline','anytime') NOT NULL DEFAULT 'before_deadline',
    status ENUM('draft','published','closed','archived') NOT NULL DEFAULT 'draft',
    published_at DATETIME NULL,
    closed_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    creator_instructor_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assignment_work_institution_id (institution_id, id),
    KEY idx_assignment_work_list (institution_id, status, academic_year_id, deadline_at),
    KEY idx_assignment_work_subject (institution_id, subject_id, status),
    CONSTRAINT fk_assignment_work_institution FOREIGN KEY (institution_id)
        REFERENCES institutions(id) ON DELETE CASCADE,
    CONSTRAINT fk_assignment_work_year
        FOREIGN KEY (institution_id, academic_year_id)
        REFERENCES academic_years(institution_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_assignment_work_subject
        FOREIGN KEY (institution_id, subject_id)
        REFERENCES subjects(institution_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_assignment_work_creator
        FOREIGN KEY (institution_id, created_by)
        REFERENCES users(institution_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_assignment_work_instructor
        FOREIGN KEY (institution_id, creator_instructor_id)
        REFERENCES instructors(institution_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_assignment_work_marks CHECK (max_marks > 0),
    CONSTRAINT chk_assignment_work_dates CHECK (deadline_at >= starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE assignment_targets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    assignment_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    academic_group_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assignment_targets_scope
        (institution_id, assignment_id, academic_group_id),
    UNIQUE KEY uq_assignment_targets_id (institution_id, id),
    KEY idx_assignment_targets_lookup
        (institution_id, academic_year_id, academic_group_id),
    CONSTRAINT fk_assignment_targets_assignment
        FOREIGN KEY (institution_id, assignment_id)
        REFERENCES assignment_work(institution_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_assignment_targets_group
        FOREIGN KEY (institution_id, academic_year_id, academic_group_id)
        REFERENCES academic_groups(institution_id, academic_year_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE assignment_attachments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    assignment_id BIGINT UNSIGNED NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    storage_path VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_extension VARCHAR(10) NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    uploaded_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assignment_attachment_id (institution_id, id),
    UNIQUE KEY uq_assignment_attachment_path (institution_id, storage_path),
    KEY idx_assignment_attachment_assignment (institution_id, assignment_id),
    CONSTRAINT fk_assignment_attachment_assignment
        FOREIGN KEY (institution_id, assignment_id)
        REFERENCES assignment_work(institution_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_assignment_attachment_uploader
        FOREIGN KEY (institution_id, uploaded_by)
        REFERENCES users(institution_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE assignment_submissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    assignment_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    attempt_number INT UNSIGNED NOT NULL DEFAULT 1,
    comments TEXT NULL,
    submission_status ENUM('submitted','evaluated','returned') NOT NULL DEFAULT 'submitted',
    submitted_at DATETIME(6) NOT NULL,
    is_late TINYINT(1) NOT NULL DEFAULT 0,
    obtained_marks DECIMAL(8,2) NULL,
    feedback TEXT NULL,
    evaluated_by BIGINT UNSIGNED NULL,
    evaluated_at DATETIME NULL,
    returned_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assignment_submission_attempt
        (institution_id, assignment_id, student_id, attempt_number),
    UNIQUE KEY uq_assignment_submission_id (institution_id, id),
    KEY idx_assignment_submission_assignment
        (institution_id, assignment_id, submission_status, submitted_at),
    KEY idx_assignment_submission_student
        (institution_id, student_id, submitted_at),
    CONSTRAINT fk_assignment_submission_assignment
        FOREIGN KEY (institution_id, assignment_id)
        REFERENCES assignment_work(institution_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_assignment_submission_student
        FOREIGN KEY (institution_id, student_id)
        REFERENCES students(institution_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_assignment_submission_evaluator
        FOREIGN KEY (institution_id, evaluated_by)
        REFERENCES users(institution_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_assignment_submission_marks CHECK
        (obtained_marks IS NULL OR obtained_marks >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE assignment_submission_files (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    submission_id BIGINT UNSIGNED NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    storage_path VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_extension VARCHAR(10) NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assignment_submission_file_id (institution_id, id),
    UNIQUE KEY uq_assignment_submission_file_path (institution_id, storage_path),
    KEY idx_assignment_submission_files (institution_id, submission_id),
    CONSTRAINT fk_assignment_submission_file_submission
        FOREIGN KEY (institution_id, submission_id)
        REFERENCES assignment_submissions(institution_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE assignment_evaluation_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    submission_id BIGINT UNSIGNED NOT NULL,
    action ENUM('evaluated','returned') NOT NULL,
    obtained_marks DECIMAL(8,2) NULL,
    feedback TEXT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assignment_evaluation_history_id (institution_id, id),
    KEY idx_assignment_evaluation_history_submission
        (institution_id, submission_id, created_at),
    CONSTRAINT fk_assignment_evaluation_history_submission
        FOREIGN KEY (institution_id, submission_id)
        REFERENCES assignment_submissions(institution_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_assignment_evaluation_history_actor
        FOREIGN KEY (institution_id, actor_user_id)
        REFERENCES users(institution_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permissions (permission_key, description) VALUES
    ('assignments.view', 'View assignments'),
    ('assignments.create', 'Create assignments'),
    ('assignments.edit', 'Edit assignments'),
    ('assignments.manage', 'Manage assignments and evaluations'),
    ('assignments.evaluate', 'Evaluate assignment submissions');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.permission_key IN (
    'assignments.view', 'assignments.create', 'assignments.edit',
    'assignments.manage', 'assignments.evaluate'
)
WHERE r.is_system = 1 AND r.name IN ('super_admin', 'admin');
