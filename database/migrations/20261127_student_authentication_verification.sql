-- READ ONLY. Run after the corrected migration has completed successfully.
-- Expected: zero broken student links, zero duplicate links, the three student
-- permissions granted to the active global student role, and RESTRICT actions
-- on fk_users_student_institution.

SELECT DATABASE() AS selected_database, VERSION() AS mysql_version;

SHOW CREATE TABLE users;
SHOW CREATE TABLE students;
SHOW TRIGGERS LIKE 'roles';

SELECT table_name, column_name, column_type, is_nullable, column_default
  FROM information_schema.columns
 WHERE table_schema = DATABASE()
   AND (
        (table_name = 'users' AND column_name IN (
            'institution_id', 'user_type', 'student_id', 'must_change_password', 'status'
        ))
        OR
        (table_name = 'students' AND column_name IN (
            'id', 'institution_id', 'mobile', 'email'
        ))
   )
 ORDER BY table_name, ordinal_position;

SELECT tc.table_name, tc.constraint_name, tc.constraint_type,
       cc.check_clause, r.delete_rule, r.update_rule
  FROM information_schema.table_constraints tc
  LEFT JOIN information_schema.check_constraints cc
    ON cc.constraint_schema = tc.constraint_schema
   AND cc.constraint_name = tc.constraint_name
  LEFT JOIN information_schema.referential_constraints r
    ON r.constraint_schema = tc.constraint_schema
   AND r.table_name = tc.table_name
   AND r.constraint_name = tc.constraint_name
 WHERE tc.constraint_schema = DATABASE()
   AND tc.table_name = 'users'
   AND tc.constraint_name IN ('chk_student_user_link', 'fk_users_student_institution')
 ORDER BY tc.constraint_name;

SELECT
    CASE WHEN EXISTS (
        SELECT 1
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
    ) THEN 'PASS' ELSE 'FAIL' END AS tenant_fk_non_cascading_status;

SELECT table_name, index_name, non_unique, seq_in_index, column_name, sub_part
  FROM information_schema.statistics
 WHERE table_schema = DATABASE()
   AND (
        (table_name = 'users' AND index_name IN (
            'uq_users_institution_student_id',
            'uq_users_username_institution'
        ))
        OR
        (table_name = 'students' AND index_name IN (
            'uq_students_institution_id',
            'uq_students_institution_code'
        ))
   )
 ORDER BY table_name, index_name, seq_in_index;

SELECT
    (SELECT COUNT(*) FROM users) AS users_total,
    (SELECT COUNT(*) FROM students) AS students_total,
    (SELECT COUNT(*) FROM users WHERE user_type = 'student') AS student_users,
    (SELECT COUNT(*) FROM users WHERE user_type = 'admin') AS admin_users,
    (SELECT COUNT(*) FROM users WHERE user_type = 'parent') AS parent_users;

SELECT COUNT(*) AS student_users_without_link
  FROM users
 WHERE user_type = 'student' AND student_id IS NULL;

SELECT COUNT(*) AS missing_or_cross_institution_links
  FROM users u
  LEFT JOIN students s
    ON s.institution_id = u.institution_id
   AND s.id = u.student_id
 WHERE u.student_id IS NOT NULL
   AND s.id IS NULL;

SELECT COUNT(*) AS duplicate_institution_student_links
  FROM (
        SELECT institution_id, student_id
          FROM users
         WHERE student_id IS NOT NULL
         GROUP BY institution_id, student_id
        HAVING COUNT(*) > 1
  ) AS duplicates;

SELECT required.permission_key,
      r.id AS student_role_id, r.is_system, r.institution_id, r.is_active,
       CASE
           WHEN r.id IS NULL THEN 'MISSING_ROLE'
          WHEN p.id IS NULL THEN 'MISSING_PERMISSION'
           WHEN rp.permission_id IS NULL THEN 'MISSING_GRANT'
           ELSE 'granted'
       END AS verification_status
  FROM (
       SELECT 'student.dashboard.view' AS permission_key
       UNION ALL
       SELECT 'student.profile.view'
       UNION ALL
       SELECT 'student.password.change'
  ) AS required
  LEFT JOIN permissions p ON p.permission_key = required.permission_key
  LEFT JOIN roles r
    ON r.is_system = 1
   AND r.institution_id IS NULL
   AND r.is_active = 1
   AND BINARY r.name = BINARY 'student'
  LEFT JOIN role_permissions rp
    ON rp.role_id = r.id
   AND rp.permission_id = p.id
 ORDER BY required.permission_key;

SELECT routine_name, routine_type
  FROM information_schema.routines
 WHERE routine_schema = DATABASE()
   AND routine_name = 'fees_add_student_authentication';

-- Admission-conversion account creation and rollback are integration behaviors,
-- not provable by a read-only schema query. Run
-- tests/admissions/admission_conversion_integration_test.php only against a
-- dedicated disposable database after loading the corrected schema and seed.
