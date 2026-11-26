-- Add category support to existing holidays and create institution-scoped events.
-- Existing holiday rows are retained and receive the institutional category.

ALTER TABLE holidays
    ADD COLUMN category ENUM('public','institutional','academic_break')
        NOT NULL DEFAULT 'institutional' AFTER description,
    ADD KEY idx_holidays_calendar_scope (institution_id, status, category, start_date);

CREATE TABLE institutional_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    institution_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NULL,
    start_at DATETIME NOT NULL,
    end_at DATETIME NOT NULL,
    venue VARCHAR(255) NULL,
    category ENUM('academic','cultural','sports','meeting','other') NOT NULL DEFAULT 'other',
    status ENUM('draft','published','cancelled') NOT NULL DEFAULT 'draft',
    visibility ENUM('institution','staff','parents') NOT NULL DEFAULT 'institution',
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_institutional_events_scope_id (institution_id, id),
    KEY idx_institutional_events_calendar (institution_id, start_at, end_at, status),
    KEY idx_institutional_events_venue (institution_id, venue, start_at, end_at),
    CONSTRAINT chk_institutional_events_time CHECK (end_at > start_at),
    CONSTRAINT fk_institutional_events_institution
        FOREIGN KEY (institution_id) REFERENCES institutions(id) ON DELETE CASCADE,
    CONSTRAINT fk_institutional_events_creator
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
