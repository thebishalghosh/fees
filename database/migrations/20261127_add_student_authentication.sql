-- Adds student accounts to the shared institution-user authentication model.
-- MySQL commits DDL independently; every schema and seed operation is guarded so
-- this file can be rerun after an interrupted or partially applied execution.
-- Run only after reviewing and executing the separate read-only preflight.

DROP TRIGGER IF EXISTS trg_roles_tenant_bi;
DROP TRIGGER IF EXISTS trg_roles_tenant_bu;
DELIMITER //
CREATE TRIGGER trg_roles_tenant_bi
BEFORE INSERT ON roles
FOR EACH ROW
BEGIN
    IF NEW.is_system NOT IN (0, 1)
       OR (NEW.is_system = 1 AND (
            NEW.institution_id IS NOT NULL
            OR BINARY NEW.name NOT IN ('super_admin', 'admin', 'staff', 'parent', 'student')
       ))
       OR (NEW.is_system = 0 AND NEW.institution_id IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The role has an invalid system or institution association.';
    END IF;
END//

CREATE TRIGGER trg_roles_tenant_bu
BEFORE UPDATE ON roles
FOR EACH ROW
BEGIN
    IF NEW.is_system NOT IN (0, 1)
       OR (NEW.is_system = 1 AND (
            NEW.institution_id IS NOT NULL
            OR BINARY NEW.name NOT IN ('super_admin', 'admin', 'staff', 'parent', 'student')
       ))
       OR (NEW.is_system = 0 AND NEW.institution_id IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The role has an invalid system or institution association.';
    END IF;

    IF EXISTS (
        SELECT 1
          FROM users u
         WHERE u.role_id = OLD.id
           AND (
                (NEW.is_system = 1 AND (
                    NEW.institution_id IS NOT NULL
                    OR BINARY u.user_type <> BINARY NEW.name
                ))
                OR
                (NEW.is_system = 0 AND (
                    NEW.institution_id IS NULL
                    OR u.institution_id <> NEW.institution_id
                    OR u.user_type <> 'staff'
                ))
           )
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The role change would invalidate an assigned user.';
    END IF;
END//
DELIMITER ;

DROP PROCEDURE IF EXISTS fees_add_student_authentication;
DELIMITER //
CREATE PROCEDURE fees_add_student_authentication()
BEGIN
    DECLARE v_count INT DEFAULT 0;
    DECLARE v_parts INT DEFAULT 0;
    DECLARE v_column_type VARCHAR(512) DEFAULT NULL;

    IF DATABASE() IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Select the application database before running this migration.';
    END IF;

    IF (
        SELECT COUNT(*)
          FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ('users', 'students', 'roles', 'permissions', 'role_permissions')
           AND table_type = 'BASE TABLE'
    ) <> 5 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Required users, students, roles, permissions, and role_permissions tables must exist.';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND column_name = 'institution_id' AND column_type = 'bigint unsigned'
           AND is_nullable = 'NO'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND column_name = 'institution_id' AND column_type = 'bigint unsigned'
           AND is_nullable = 'NO'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND column_name = 'id' AND column_type = 'bigint unsigned'
           AND is_nullable = 'NO'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND column_name = 'student_code' AND data_type = 'varchar'
           AND character_maximum_length = 50 AND is_nullable = 'NO'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND column_name = 'gender'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND column_name = 'username' AND data_type = 'varchar'
           AND character_maximum_length = 100
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND column_name IN ('password_hash', 'user_type', 'status')
         GROUP BY table_schema, table_name
        HAVING COUNT(*) = 3
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The core users/students columns do not match the expected authentication schema.';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'roles'
           AND column_name IN ('name', 'description', 'is_system', 'institution_id', 'is_active')
         GROUP BY table_schema, table_name
        HAVING COUNT(*) = 5
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'permissions'
           AND column_name IN ('permission_key', 'description')
         GROUP BY table_schema, table_name
        HAVING COUNT(*) = 2
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'role_permissions'
           AND column_name IN ('role_id', 'permission_id')
         GROUP BY table_schema, table_name
        HAVING COUNT(*) = 2
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The existing RBAC tables do not match the expected schema.';
    END IF;

    IF EXISTS (
        SELECT 1
          FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND column_name = 'mobile'
           AND (data_type <> 'varchar' OR character_maximum_length <> 20 OR is_nullable <> 'YES')
    ) OR EXISTS (
        SELECT 1
          FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND column_name = 'email'
           AND (data_type <> 'varchar' OR character_maximum_length <> 255 OR is_nullable <> 'YES')
    ) OR EXISTS (
        SELECT 1
          FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND column_name = 'student_id'
           AND (column_type <> 'bigint unsigned' OR is_nullable <> 'YES')
    ) OR EXISTS (
        SELECT 1
          FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND column_name = 'must_change_password'
           AND (column_type <> 'tinyint(1)' OR is_nullable <> 'NO' OR column_default <> '0')
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A student-authentication column exists with an incompatible definition; review it before continuing.';
    END IF;

    SELECT column_type INTO v_column_type
      FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'users'
       AND column_name = 'user_type';
    IF v_column_type NOT IN (
        'enum(''super_admin'',''admin'',''staff'',''parent'')',
        'enum(''super_admin'',''admin'',''staff'',''parent'',''student'')'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The users.user_type enum has an unexpected definition.';
    END IF;

    SELECT column_type INTO v_column_type
      FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'users'
       AND column_name = 'status';
    IF v_column_type NOT IN (
        'enum(''pending'',''active'',''inactive'',''suspended'',''blocked'')',
        'enum(''pending'',''active'',''inactive'',''suspended'',''blocked'',''disabled'')'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The users.status enum has an unexpected definition.';
    END IF;

    IF EXISTS (
        SELECT 1 FROM roles
         WHERE LOWER(name) = 'student'
           AND (
                BINARY name <> BINARY 'student'
                OR is_system <> 1
                OR institution_id IS NOT NULL
                OR is_active <> 1
           )
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An incompatible student role already exists; preserve it and resolve the role conflict manually.';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND column_name = 'mobile'
    ) THEN
        ALTER TABLE students ADD COLUMN mobile VARCHAR(20) NULL AFTER gender;
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND column_name = 'email'
    ) THEN
        ALTER TABLE students ADD COLUMN email VARCHAR(255) NULL AFTER mobile;
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND column_name = 'student_id'
    ) THEN
        ALTER TABLE users ADD COLUMN student_id BIGINT UNSIGNED NULL AFTER username;
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND column_name = 'must_change_password'
    ) THEN
        ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0
            AFTER password_hash;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND column_name = 'mobile' AND data_type = 'varchar'
           AND character_maximum_length = 20 AND is_nullable = 'YES'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND column_name = 'email' AND data_type = 'varchar'
           AND character_maximum_length = 255 AND is_nullable = 'YES'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND column_name = 'student_id' AND column_type = 'bigint unsigned'
           AND is_nullable = 'YES'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND column_name = 'must_change_password' AND column_type = 'tinyint(1)'
           AND is_nullable = 'NO' AND column_default = '0'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Student-authentication columns failed definition validation.';
    END IF;

    IF v_column_type = 'enum(''pending'',''active'',''inactive'',''suspended'',''blocked'')' THEN
        ALTER TABLE users
            MODIFY COLUMN status ENUM('pending','active','inactive','suspended','blocked','disabled')
                NOT NULL DEFAULT 'pending';
    END IF;

    SELECT column_type INTO v_column_type
      FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'users'
       AND column_name = 'user_type';
    IF v_column_type = 'enum(''super_admin'',''admin'',''staff'',''parent'')' THEN
        ALTER TABLE users
            MODIFY COLUMN user_type ENUM('super_admin','admin','staff','parent','student')
                NOT NULL DEFAULT 'parent';
    END IF;

    IF EXISTS (
        SELECT 1 FROM users
         WHERE user_type = 'student' AND student_id IS NULL
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A student user has no linked student record; resolve the row before adding the CHECK constraint.';
    END IF;
    IF EXISTS (
        SELECT 1
          FROM users u
          LEFT JOIN students s
            ON s.institution_id = u.institution_id
           AND s.id = u.student_id
         WHERE u.student_id IS NOT NULL
           AND s.id IS NULL
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A user has a missing or cross-institution student link; resolve it before adding the foreign key.';
    END IF;
    IF EXISTS (
        SELECT 1
          FROM users
         WHERE student_id IS NOT NULL
         GROUP BY institution_id, student_id
        HAVING COUNT(*) > 1
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Duplicate institution/student user links exist; resolve them before adding the unique index.';
    END IF;
    IF EXISTS (
        SELECT 1
          FROM students
         GROUP BY institution_id, student_code
        HAVING COUNT(*) > 1
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Duplicate institution/student IDs exist; resolve them before continuing.';
    END IF;
    IF EXISTS (
        SELECT 1
          FROM users
         WHERE username IS NOT NULL
         GROUP BY institution_id, username
        HAVING COUNT(*) > 1
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Duplicate institution/usernames exist; resolve them before continuing.';
    END IF;

    SELECT COUNT(*) INTO v_parts
      FROM information_schema.statistics
     WHERE table_schema = DATABASE() AND table_name = 'students'
       AND index_name = 'uq_students_institution_code';
    IF v_parts > 0 AND NOT EXISTS (
        SELECT 1
          FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND index_name = 'uq_students_institution_code'
         GROUP BY index_name
        HAVING COUNT(*) = 2
           AND MIN(non_unique) = 0 AND MAX(non_unique) = 0
           AND SUM(seq_in_index = 1 AND column_name = 'institution_id' AND sub_part IS NULL) = 1
           AND SUM(seq_in_index = 2 AND column_name = 'student_code' AND sub_part IS NULL) = 1
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Index uq_students_institution_code exists with an incompatible definition.';
    END IF;
    SELECT COUNT(*) INTO v_count
      FROM (
            SELECT index_name
              FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'students'
             GROUP BY index_name
            HAVING COUNT(*) = 2
               AND MIN(non_unique) = 0 AND MAX(non_unique) = 0
               AND SUM(seq_in_index = 1 AND column_name = 'institution_id' AND sub_part IS NULL) = 1
               AND SUM(seq_in_index = 2 AND column_name = 'student_code' AND sub_part IS NULL) = 1
      ) AS matching_student_code_indexes;
    IF v_count = 0 THEN
        ALTER TABLE students
            ADD UNIQUE KEY uq_students_institution_code (institution_id, student_code);
    END IF;

    SELECT COUNT(*) INTO v_parts
      FROM information_schema.statistics
     WHERE table_schema = DATABASE() AND table_name = 'users'
       AND index_name = 'uq_users_username_institution';
    IF v_parts > 0 AND NOT EXISTS (
        SELECT 1
          FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND index_name = 'uq_users_username_institution'
         GROUP BY index_name
        HAVING COUNT(*) = 2
           AND MIN(non_unique) = 0 AND MAX(non_unique) = 0
           AND SUM(seq_in_index = 1 AND column_name = 'institution_id' AND sub_part IS NULL) = 1
           AND SUM(seq_in_index = 2 AND column_name = 'username' AND sub_part IS NULL) = 1
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Index uq_users_username_institution exists with an incompatible definition.';
    END IF;
    SELECT COUNT(*) INTO v_count
      FROM (
            SELECT index_name
              FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'users'
             GROUP BY index_name
            HAVING COUNT(*) = 2
               AND MIN(non_unique) = 0 AND MAX(non_unique) = 0
               AND SUM(seq_in_index = 1 AND column_name = 'institution_id' AND sub_part IS NULL) = 1
               AND SUM(seq_in_index = 2 AND column_name = 'username' AND sub_part IS NULL) = 1
      ) AS matching_username_indexes;
    IF v_count = 0 THEN
        ALTER TABLE users
            ADD UNIQUE KEY uq_users_username_institution (institution_id, username);
    END IF;

    SELECT COUNT(*) INTO v_parts
      FROM information_schema.statistics
     WHERE table_schema = DATABASE() AND table_name = 'students'
       AND index_name = 'uq_students_institution_id';
    IF v_parts > 0 AND NOT EXISTS (
        SELECT 1
          FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = 'students'
           AND index_name = 'uq_students_institution_id'
         GROUP BY index_name
        HAVING COUNT(*) = 2
           AND MIN(non_unique) = 0 AND MAX(non_unique) = 0
           AND SUM(seq_in_index = 1 AND column_name = 'institution_id' AND sub_part IS NULL) = 1
           AND SUM(seq_in_index = 2 AND column_name = 'id' AND sub_part IS NULL) = 1
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Index uq_students_institution_id exists with an incompatible definition.';
    END IF;
    SELECT COUNT(*) INTO v_count
      FROM (
            SELECT index_name
              FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'students'
             GROUP BY index_name
            HAVING COUNT(*) = 2
               AND MIN(non_unique) = 0 AND MAX(non_unique) = 0
               AND SUM(seq_in_index = 1 AND column_name = 'institution_id' AND sub_part IS NULL) = 1
               AND SUM(seq_in_index = 2 AND column_name = 'id' AND sub_part IS NULL) = 1
      ) AS matching_student_indexes;
    IF v_count = 0 THEN
        ALTER TABLE students
            ADD UNIQUE KEY uq_students_institution_id (institution_id, id);
    END IF;

    SELECT COUNT(*) INTO v_parts
      FROM information_schema.statistics
     WHERE table_schema = DATABASE() AND table_name = 'users'
       AND index_name = 'uq_users_institution_student_id';
    IF v_parts > 0 AND NOT EXISTS (
        SELECT 1
          FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND index_name = 'uq_users_institution_student_id'
         GROUP BY index_name
        HAVING COUNT(*) = 2
           AND MIN(non_unique) = 0 AND MAX(non_unique) = 0
           AND SUM(seq_in_index = 1 AND column_name = 'institution_id' AND sub_part IS NULL) = 1
           AND SUM(seq_in_index = 2 AND column_name = 'student_id' AND sub_part IS NULL) = 1
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Index uq_users_institution_student_id exists with an incompatible definition.';
    END IF;
    SELECT COUNT(*) INTO v_count
      FROM (
            SELECT index_name
              FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'users'
             GROUP BY index_name
            HAVING COUNT(*) = 2
               AND MIN(non_unique) = 0 AND MAX(non_unique) = 0
               AND SUM(seq_in_index = 1 AND column_name = 'institution_id' AND sub_part IS NULL) = 1
               AND SUM(seq_in_index = 2 AND column_name = 'student_id' AND sub_part IS NULL) = 1
      ) AS matching_user_indexes;
    IF v_count = 0 THEN
        ALTER TABLE users
            ADD UNIQUE KEY uq_users_institution_student_id (institution_id, student_id);
    END IF;

    SELECT COUNT(*) INTO v_count
      FROM information_schema.table_constraints
     WHERE constraint_schema = DATABASE() AND table_name = 'users'
       AND constraint_name = 'chk_student_user_link';
    IF v_count > 0 AND NOT EXISTS (
        SELECT 1
          FROM information_schema.check_constraints cc
          JOIN information_schema.table_constraints tc
            ON tc.constraint_schema = cc.constraint_schema
           AND tc.constraint_name = cc.constraint_name
         WHERE tc.constraint_schema = DATABASE()
           AND tc.table_name = 'users'
           AND tc.constraint_name = 'chk_student_user_link'
           AND tc.constraint_type = 'CHECK'
           AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(LOWER(cc.check_clause), '`', ''), ' ', ''), CHAR(10), ''), '_utf8mb4', ''), CHAR(92), '')
               = '((user_type<>''student'')or(student_idisnotnull))'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Constraint chk_student_user_link exists with an incompatible definition.';
    END IF;
    SELECT COUNT(*) INTO v_count
      FROM information_schema.check_constraints cc
      JOIN information_schema.table_constraints tc
        ON tc.constraint_schema = cc.constraint_schema
       AND tc.constraint_name = cc.constraint_name
     WHERE tc.constraint_schema = DATABASE()
       AND tc.table_name = 'users'
       AND tc.constraint_type = 'CHECK'
       AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(LOWER(cc.check_clause), '`', ''), ' ', ''), CHAR(10), ''), '_utf8mb4', ''), CHAR(92), '')
           = '((user_type<>''student'')or(student_idisnotnull))';
    IF v_count = 0 THEN
        ALTER TABLE users
            ADD CONSTRAINT chk_student_user_link
                CHECK (user_type <> 'student' OR student_id IS NOT NULL);
    END IF;

    SELECT COUNT(*) INTO v_count
      FROM information_schema.table_constraints
     WHERE constraint_schema = DATABASE() AND table_name = 'users'
       AND constraint_name = 'fk_users_student_institution';
    IF v_count > 0 AND NOT EXISTS (
        SELECT 1
          FROM information_schema.key_column_usage k
          JOIN information_schema.referential_constraints r
            ON r.constraint_schema = k.constraint_schema
           AND r.table_name = k.table_name
           AND r.constraint_name = k.constraint_name
         WHERE k.constraint_schema = DATABASE()
           AND k.table_name = 'users'
           AND k.constraint_name = 'fk_users_student_institution'
         GROUP BY k.constraint_name, r.delete_rule, r.update_rule
        HAVING COUNT(*) = 2
           AND SUM(k.ordinal_position = 1 AND k.column_name = 'institution_id'
                   AND k.referenced_table_name = 'students'
                   AND k.referenced_column_name = 'institution_id') = 1
           AND SUM(k.ordinal_position = 2 AND k.column_name = 'student_id'
                   AND k.referenced_table_name = 'students'
                   AND k.referenced_column_name = 'id') = 1
           AND r.delete_rule = 'RESTRICT'
           AND r.update_rule IN ('RESTRICT', 'NO ACTION')
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Constraint fk_users_student_institution exists with an incompatible definition or referential action.';
    END IF;

    SELECT COUNT(DISTINCT constraint_name) INTO v_count
      FROM information_schema.key_column_usage
     WHERE constraint_schema = DATABASE()
       AND table_name = 'users'
       AND column_name = 'student_id'
       AND referenced_table_name IS NOT NULL;
    IF v_count > 0 AND NOT EXISTS (
        SELECT 1
          FROM information_schema.key_column_usage k
          JOIN information_schema.referential_constraints r
            ON r.constraint_schema = k.constraint_schema
           AND r.table_name = k.table_name
           AND r.constraint_name = k.constraint_name
         WHERE k.constraint_schema = DATABASE()
           AND k.table_name = 'users'
           AND k.constraint_name = 'fk_users_student_institution'
         GROUP BY k.constraint_name, r.delete_rule, r.update_rule
        HAVING COUNT(*) = 2
           AND SUM(k.ordinal_position = 1 AND k.column_name = 'institution_id'
                   AND k.referenced_table_name = 'students'
                   AND k.referenced_column_name = 'institution_id') = 1
           AND SUM(k.ordinal_position = 2 AND k.column_name = 'student_id'
                   AND k.referenced_table_name = 'students'
                   AND k.referenced_column_name = 'id') = 1
           AND r.delete_rule = 'RESTRICT'
           AND r.update_rule IN ('RESTRICT', 'NO ACTION')
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An unexpected foreign key already uses users.student_id; inspect it before continuing.';
    END IF;

    SELECT COUNT(*) INTO v_count
      FROM (
            SELECT k.constraint_name
              FROM information_schema.key_column_usage k
              JOIN information_schema.referential_constraints r
                ON r.constraint_schema = k.constraint_schema
               AND r.table_name = k.table_name
               AND r.constraint_name = k.constraint_name
             WHERE k.constraint_schema = DATABASE()
               AND k.table_name = 'users'
               AND k.constraint_name = 'fk_users_student_institution'
               AND r.delete_rule = 'RESTRICT'
               AND r.update_rule IN ('RESTRICT', 'NO ACTION')
             GROUP BY k.constraint_name
            HAVING COUNT(*) = 2
               AND SUM(k.ordinal_position = 1 AND k.column_name = 'institution_id'
                       AND k.referenced_table_name = 'students'
                       AND k.referenced_column_name = 'institution_id') = 1
               AND SUM(k.ordinal_position = 2 AND k.column_name = 'student_id'
                       AND k.referenced_table_name = 'students'
                       AND k.referenced_column_name = 'id') = 1
      ) AS matching_student_foreign_keys;
    IF v_count = 0 THEN
        ALTER TABLE users
            ADD CONSTRAINT fk_users_student_institution
                FOREIGN KEY (institution_id, student_id)
                REFERENCES students(institution_id, id)
                ON DELETE RESTRICT ON UPDATE RESTRICT;
    END IF;

    INSERT INTO permissions (permission_key, description)
    SELECT required.permission_key, required.description
      FROM (
            SELECT 'student.dashboard.view' AS permission_key, 'View the student portal dashboard' AS description
            UNION ALL
            SELECT 'student.profile.view', 'View the signed-in student profile'
            UNION ALL
            SELECT 'student.password.change', 'Change the signed-in student password'
      ) AS required
     WHERE NOT EXISTS (
        SELECT 1 FROM permissions p
         WHERE p.permission_key = required.permission_key
     );

    INSERT INTO roles (name, description, is_system, institution_id)
    SELECT 'student', 'Student portal account', 1, NULL
      FROM DUAL
     WHERE NOT EXISTS (
        SELECT 1 FROM roles r
         WHERE r.is_system = 1 AND r.institution_id IS NULL
           AND BINARY r.name = BINARY 'student'
     );

    INSERT INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id
      FROM roles r
      JOIN permissions p
        ON p.permission_key IN (
            'student.dashboard.view',
            'student.profile.view',
            'student.password.change'
        )
     WHERE r.is_system = 1
       AND r.institution_id IS NULL
       AND BINARY r.name = BINARY 'student'
       AND NOT EXISTS (
            SELECT 1 FROM role_permissions rp
             WHERE rp.role_id = r.id AND rp.permission_id = p.id
       );

    IF NOT EXISTS (
        SELECT 1 FROM roles
         WHERE is_system = 1 AND institution_id IS NULL
           AND BINARY name = BINARY 'student' AND is_active = 1
    ) OR (
        SELECT COUNT(*)
          FROM permissions p
          JOIN role_permissions rp ON rp.permission_id = p.id
          JOIN roles r ON r.id = rp.role_id
         WHERE r.is_system = 1 AND r.institution_id IS NULL
           AND BINARY r.name = BINARY 'student'
           AND p.permission_key IN (
                'student.dashboard.view',
                'student.profile.view',
                'student.password.change'
           )
    ) <> 3 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Student role or required permission grants failed postcondition validation.';
    END IF;
END//
DELIMITER ;

CALL fees_add_student_authentication();
DROP PROCEDURE fees_add_student_authentication;
