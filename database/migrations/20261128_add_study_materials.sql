-- Study Materials publishing and reading analytics.
-- Review and apply only after the 20261120 timetable migration and 20261104
-- academic management migration have been applied.

CREATE TABLE study_materials (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NULL,
    subject_id BIGINT UNSIGNED NULL,
    title VARCHAR(220) NOT NULL,
    description TEXT NULL,
    category VARCHAR(80) NOT NULL DEFAULT 'document',
    original_filename VARCHAR(255) NOT NULL,
    storage_path VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_extension VARCHAR(10) NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    uploaded_by BIGINT UNSIGNED NULL,
    uploader_instructor_id BIGINT UNSIGNED NULL,
    status ENUM('draft','published','unpublished','archived') NOT NULL DEFAULT 'draft',
    published_at DATETIME NULL,
    expires_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_study_materials_institution_id (institution_id, id),
    UNIQUE KEY uq_study_materials_storage (institution_id, storage_path),
    KEY idx_study_materials_list
        (institution_id, status, academic_year_id, published_at),
    KEY idx_study_materials_subject
        (institution_id, subject_id, status),
    CONSTRAINT fk_study_materials_institution FOREIGN KEY (institution_id)
        REFERENCES institutions(id) ON DELETE CASCADE,
    CONSTRAINT fk_study_materials_academic_year
        FOREIGN KEY (institution_id, academic_year_id)
        REFERENCES academic_years(institution_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_study_materials_subject
        FOREIGN KEY (institution_id, subject_id)
        REFERENCES subjects(institution_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_study_materials_uploader
        FOREIGN KEY (institution_id, uploaded_by)
        REFERENCES users(institution_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_study_materials_instructor
        FOREIGN KEY (institution_id, uploader_instructor_id)
        REFERENCES instructors(institution_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE study_material_targets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    material_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    academic_group_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_study_material_targets_scope
        (institution_id, material_id, academic_group_id, subject_id),
    UNIQUE KEY uq_study_material_targets_id (institution_id, id),
    KEY idx_study_material_targets_lookup
        (institution_id, academic_year_id, academic_group_id, subject_id),
    CONSTRAINT fk_study_material_targets_material
        FOREIGN KEY (institution_id, material_id)
        REFERENCES study_materials(institution_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_study_material_targets_group
        FOREIGN KEY (institution_id, academic_year_id, academic_group_id)
        REFERENCES academic_groups(institution_id, academic_year_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_study_material_targets_subject
        FOREIGN KEY (institution_id, subject_id)
        REFERENCES subjects(institution_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE study_material_reading_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    material_id BIGINT UNSIGNED NOT NULL,
    session_token CHAR(64) NOT NULL,
    started_at DATETIME(6) NOT NULL,
    last_heartbeat_at DATETIME(6) NULL,
    ended_at DATETIME(6) NULL,
    active_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    max_page INT UNSIGNED NULL,
    page_count INT UNSIGNED NULL,
    status ENUM('active','closed','expired') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_study_reading_token (institution_id, session_token),
    UNIQUE KEY uq_study_reading_id (institution_id, id),
    KEY idx_study_reading_material (institution_id, material_id, student_id, status),
    KEY idx_study_reading_student (institution_id, student_id, last_heartbeat_at),
    CONSTRAINT fk_study_reading_institution FOREIGN KEY (institution_id)
        REFERENCES institutions(id) ON DELETE CASCADE,
    CONSTRAINT fk_study_reading_student
        FOREIGN KEY (institution_id, student_id)
        REFERENCES students(institution_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_study_reading_material
        FOREIGN KEY (institution_id, material_id)
        REFERENCES study_materials(institution_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE study_material_reading_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    material_id BIGINT UNSIGNED NOT NULL,
    event_type ENUM('session_start','heartbeat','page','download','session_stop') NOT NULL,
    event_key CHAR(64) NOT NULL,
    page_number INT UNSIGNED NULL,
    active_seconds_delta INT UNSIGNED NOT NULL DEFAULT 0,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_study_reading_event (institution_id, event_key),
    KEY idx_study_reading_events_material
        (institution_id, material_id, student_id, occurred_at),
    CONSTRAINT fk_study_reading_event_institution FOREIGN KEY (institution_id)
        REFERENCES institutions(id) ON DELETE CASCADE,
    CONSTRAINT fk_study_reading_event_session
        FOREIGN KEY (institution_id, session_id)
        REFERENCES study_material_reading_sessions(institution_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_study_reading_event_student
        FOREIGN KEY (institution_id, student_id)
        REFERENCES students(institution_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_study_reading_event_material
        FOREIGN KEY (institution_id, material_id)
        REFERENCES study_materials(institution_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
