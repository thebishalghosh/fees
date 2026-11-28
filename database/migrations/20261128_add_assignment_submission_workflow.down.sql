-- Rollback for 20261128_add_assignment_submission_workflow.sql

DROP TABLE IF EXISTS assignment_evaluation_history;
DROP TABLE IF EXISTS assignment_submission_files;
DROP TABLE IF EXISTS assignment_submissions;
DROP TABLE IF EXISTS assignment_attachments;
DROP TABLE IF EXISTS assignment_targets;
DROP TABLE IF EXISTS assignment_work;

DELETE FROM permissions
WHERE permission_key IN (
    'assignments.view',
    'assignments.create',
    'assignments.edit',
    'assignments.manage',
    'assignments.evaluate'
);
