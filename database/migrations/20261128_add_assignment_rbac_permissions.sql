-- Idempotent manual SQL patch for installations where the assignment
-- workflow migration has been reviewed but its RBAC insert was not applied.

INSERT IGNORE INTO permissions (permission_key, description) VALUES
    ('assignments.view', 'View assignments'),
    ('assignments.create', 'Create assignments'),
    ('assignments.edit', 'Edit assignments'),
    ('assignments.manage', 'Manage assignments and evaluations'),
    ('assignments.evaluate', 'Evaluate assignment submissions');

-- Grant assignment permissions to the existing system administrator roles.
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p
  ON p.permission_key IN (
      'assignments.view',
      'assignments.create',
      'assignments.edit',
      'assignments.manage',
      'assignments.evaluate'
  )
WHERE r.is_system = 1
  AND r.name IN ('super_admin', 'admin');
