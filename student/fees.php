<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/student-portal-service.php';

require_http_methods(['GET', 'HEAD']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
if ($context === null) {
    http_response_code(403);
    exit('Student access is unavailable.');
}
$assignments = student_portal_get_fee_assignments($db, $context);
$installments = student_portal_get_installments($db, $context);
$requestedPage = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
$requestedPage = $requestedPage === false || $requestedPage === null ? 1 : max(1, $requestedPage);
$payments = student_portal_get_payment_history($db, $context, $requestedPage);

render_app_page_start(
    'Fee Status & Receipts',
    'Read-only fee assignments, installments, payment records and issued receipts.',
    'student',
    ['admin-dashboard.css', 'student-portal.css']
);
?>
<section class="dashboard-panel mb-4">
    <h2 class="h5">Fee assignments</h2>
    <?php if ($assignments === []): ?><p class="text-muted mb-0">No fee assignments are available for your student record.</p>
    <?php else: ?><div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Fee structure</th><th>Academic year</th><th>Status</th><th>Total</th><th>Paid</th><th>Outstanding</th></tr></thead>
        <tbody><?php foreach ($assignments as $assignment): ?><tr>
            <td><?php echo e($assignment['fee_structure_name']); ?></td>
            <td><?php echo e($assignment['academic_year_name']); ?></td>
            <td><?php echo e(ucfirst((string) $assignment['status'])); ?></td>
            <td><?php echo e(number_format((float) $assignment['total_fee'], 2)); ?></td>
            <td><?php echo e(number_format((float) $assignment['total_paid'], 2)); ?></td>
            <td><?php echo e(number_format((float) $assignment['outstanding_amount'], 2)); ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
    <p class="small text-muted mt-3 mb-0">Fee changes and payment actions are managed through your institution or authorized guardian account.</p>
</section>
<section class="dashboard-panel mb-4">
    <h2 class="h5">Installments</h2>
    <?php if ($installments === []): ?><p class="text-muted mb-0">No installments are available.</p>
    <?php else: ?><div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Fee structure</th><th>Installment</th><th>Due date</th><th>Due amount</th><th>Paid</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($installments as $installment): ?><tr>
            <td><?php echo e($installment['fee_structure_name']); ?></td>
            <td><?php echo e((string) $installment['installment_number']); ?></td>
            <td><?php echo e($installment['due_date']); ?></td>
            <td><?php echo e(number_format((float) $installment['due_amount'], 2)); ?></td>
            <td><?php echo e(number_format((float) $installment['amount_paid'], 2)); ?></td>
            <td><?php echo e(ucfirst((string) $installment['status'])); ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
</section>
<section class="dashboard-panel">
    <h2 class="h5">Payment history & receipts</h2>
    <?php if ($payments['items'] === []): ?><p class="text-muted mb-0">No payment records are available.</p>
    <?php else: ?><div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Date</th><th>Reference</th><th>Method</th><th>Amount</th><th>Status</th><th>Receipt</th></tr></thead>
        <tbody><?php foreach ($payments['items'] as $payment): ?><tr>
            <td><?php echo e($payment['verified_at'] ?: ($payment['captured_at'] ?: $payment['created_at'])); ?></td>
            <td><?php echo e($payment['gateway_reference'] ?: $payment['order_number']); ?></td>
            <td><?php echo e(ucfirst((string) $payment['gateway'])); ?></td>
            <td><?php echo e(strtoupper((string) $payment['currency']) . ' ' . number_format((float) $payment['amount'], 2)); ?></td>
            <td><?php echo e(ucwords(str_replace('_', ' ', (string) $payment['status']))); ?></td>
            <td><?php if ($payment['receipt_id'] !== null): ?><a href="<?php echo e(route_url('/student/receipts/download?id=' . (int) $payment['receipt_id'])); ?>">Download PDF</a><?php else: ?>—<?php endif; ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <?php if ($payments['page_count'] > 1): ?><nav class="mt-3" aria-label="Payment history pages"><ul class="pagination pagination-sm mb-0">
        <?php for ($page = 1; $page <= $payments['page_count']; $page++): ?><li class="page-item<?php echo $page === $payments['page'] ? ' active' : ''; ?>"><a class="page-link" href="<?php echo e(route_url('/student/fees?page=' . $page)); ?>"><?php echo $page; ?></a></li><?php endfor; ?>
    </ul></nav><?php endif; ?>
    <?php endif; ?>
</section>
<?php render_app_page_end('student'); ?>
