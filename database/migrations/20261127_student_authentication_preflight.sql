-- READ ONLY. Run against the intended database before the student-authentication
-- migration. These statements inspect metadata and aggregate counts only.

SELECT DATABASE() AS selected_database, VERSION() AS mysql_version;

SHOW CREATE TABLE users;
SHOW CREATE TABLE students;
SHOW CREATE PROCEDURE fees_add_student_authentication;

SELECT table_name, table_type
  FROM information_schema.tables
 WHERE table_schema = DATABASE()
   AND table_name IN ('users', 'students', 'roles', 'permissions', 'role_permissions')
 ORDER BY table_name;

SELECT table_name, column_name, column_type, is_nullable, column_default, extra
  FROM information_schema.columns
 WHERE table_schema = DATABASE()
   AND (
        (table_name = 'users' AND column_name IN (
            'institution_id', 'user_type', 'username', 'student_id',
            'password_hash', 'must_change_password', 'status'
        ))
        OR
        (table_name = 'students' AND column_name IN (
            'id', 'institution_id', 'gender', 'mobile', 'email'
        ))
   )
 ORDER BY table_name, ordinal_position;

SELECT table_name, constraint_name, constraint_type
  FROM information_schema.table_constraints
 WHERE constraint_schema = DATABASE()
   AND table_name IN ('users', 'students')
   AND (
        constraint_name IN (
            'chk_student_user_link',
            'fk_users_student_institution',
            'uq_users_institution_student_id',
            'uq_students_institution_id',
            'uq_users_username_institution',
            'uq_students_institution_code'
        )
        OR constraint_type IN ('CHECK', 'FOREIGN KEY')
   )
 ORDER BY table_name, constraint_type, constraint_name;

SELECT tc.table_name, tc.constraint_name, cc.check_clause
  FROM information_schema.table_constraints tc
  LEFT JOIN information_schema.check_constraints cc
    ON cc.constraint_schema = tc.constraint_schema
   AND cc.constraint_name = tc.constraint_name
 WHERE tc.constraint_schema = DATABASE()
   AND tc.table_name = 'users'
   AND tc.constraint_name = 'chk_student_user_link';

SELECT k.table_name, k.constraint_name, k.column_name, k.ordinal_position,
       k.referenced_table_name, k.referenced_column_name,
       r.delete_rule, r.update_rule
  FROM information_schema.key_column_usage k
  LEFT JOIN information_schema.referential_constraints r
    ON r.constraint_schema = k.constraint_schema
   AND r.table_name = k.table_name
   AND r.constraint_name = k.constraint_name
 WHERE k.constraint_schema = DATABASE()
   AND (
        (k.table_name = 'users' AND
         (k.column_name IN ('institution_id', 'student_id')
          OR k.constraint_name = 'fk_users_student_institution'))
        OR
        (k.table_name = 'students' AND k.constraint_name = 'uq_students_institution_id')
   )
 ORDER BY k.table_name, k.constraint_name, k.ordinal_position;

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

SELECT user_type, status, COUNT(*) AS account_count
  FROM users
 GROUP BY user_type, status
 ORDER BY user_type, status;

SELECT
    (SELECT COUNT(*) FROM users) AS users_total,
    (SELECT COUNT(*) FROM students) AS students_total,
    (SELECT COUNT(*) FROM users WHERE user_type = 'student') AS student_users,
    (SELECT COUNT(*) FROM users WHERE student_id IS NOT NULL) AS linked_users;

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

SELECT institution_id, student_id, COUNT(*) AS linked_user_count
  FROM users
 WHERE student_id IS NOT NULL
 GROUP BY institution_id, student_id
HAVING COUNT(*) > 1;

SELECT id, name, is_system, institution_id, is_active
  FROM roles
 WHERE LOWER(name) = 'student';

SELECT p.permission_key, COUNT(r.id) AS student_role_grant_count
  FROM permissions p
  LEFT JOIN role_permissions rp ON rp.permission_id = p.id
  LEFT JOIN roles r
    ON r.id = rp.role_id
   AND r.is_system = 1
   AND r.institution_id IS NULL
   AND BINARY r.name = BINARY 'student'
 WHERE p.permission_key IN (
        'student.dashboard.view',
        'student.profile.view',
        'student.password.change'
   )
 GROUP BY p.permission_key
 ORDER BY p.permission_key;

SHOW TRIGGERS LIKE 'roles';

SELECT routine_name, routine_type, created, last_altered
  FROM information_schema.routines
 WHERE routine_schema = DATABASE()
   AND routine_name = 'fees_add_student_authentication';

SELECT table_name
  FROM information_schema.tables
 WHERE table_schema = DATABASE()
   AND table_type = 'BASE TABLE'
   AND (
        table_name LIKE '%migration%'
        OR table_name LIKE '%schema%version%'
   )
 ORDER BY table_name;
