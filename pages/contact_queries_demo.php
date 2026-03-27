<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_connect.php';

require_role(['super_admin']);

// Mark-as-read is handled in app.php before output to avoid "headers already sent"

// Fetch all contact queries (newest first, unread first)
$queries = [];
try {
    $stmt = db()->query("
        SELECT id, name, email, phone, message, created_at, read_at
        FROM contact_queries
        ORDER BY read_at IS NOT NULL ASC, created_at DESC
    ");
    $queries = $stmt->fetchAll();
} catch (Throwable $e) {
    // table may not exist yet
}

$unread_count = 0;
foreach ($queries as $q) {
    if (empty($q['read_at'])) $unread_count++;
}
?>

<section>
  <h1 class="h4 fw-bold mb-2">
    <i class="fa-solid fa-envelope-open-text text-primary me-2"></i>Contact Queries
  </h1>
  <p class="text-muted small mb-3">Messages sent from the public contact page.</p>

  <?php if (empty($queries)): ?>
    <div class="card pm-card">
      <div class="card-body text-center py-5 text-muted">
        <i class="fa-solid fa-inbox fa-2x mb-2"></i>
        <p class="mb-0">No contact queries yet.</p>
      </div>
    </div>
  <?php else: ?>
    <div class="card pm-card">
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
              <tr>
                <th style="width: 2rem;"></th>
                <th>Name</th>
                <th>Email</th>
                <th>Phone</th>
                <th>Message</th>
                <th>Date</th>
                <th style="width: 7rem;">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($queries as $row): ?>
                <?php $is_unread = empty($row['read_at']); ?>
                <tr class="<?php echo $is_unread ? 'table-warning' : ''; ?>">
                  <td>
                    <?php if ($is_unread): ?>
                      <span class="badge bg-warning" title="Unread">•</span>
                    <?php endif; ?>
                  </td>
                  <td><?php echo e((string)$row['name']); ?></td>
                  <td><a href="mailto:<?php echo e((string)$row['email']); ?>"><?php echo e((string)$row['email']); ?></a></td>
                  <td class="small"><?php echo e((string)($row['phone'] ?? '')); ?></td>
                  <td class="text-muted small" style="max-width: 280px;">
                    <?php echo e(strlen((string)$row['message']) > 120 ? substr((string)$row['message'], 0, 120) . '…' : (string)$row['message']); ?>
                  </td>
                  <td class="small text-muted"><?php echo e(date('M j, Y g:i A', strtotime((string)$row['created_at']))); ?></td>
                  <td>
                    <?php if ($is_unread): ?>
                      <form method="post" class="d-inline">
                        <input type="hidden" name="action" value="mark_read">
                        <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <button type="submit" class="btn btn-sm btn-outline-primary">Mark read</button>
                      </form>
                    <?php else: ?>
                      <span class="text-muted small">Read</span>
                    <?php endif; ?>
                  </td>
                </tr>
                <?php if ($is_unread && strlen((string)$row['message']) > 120): ?>
                  <tr class="table-warning">
                    <td></td>
                    <td colspan="6" class="small text-muted border-0 pt-0">
                      <?php if (!empty($row['phone'])): ?><strong>Phone:</strong> <?php echo e((string)$row['phone']); ?> &nbsp;|&nbsp; <?php endif; ?>
                      <strong>Full message:</strong> <?php echo nl2br(e((string)$row['message'])); ?>
                    </td>
                  </tr>
                <?php endif; ?>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  <?php endif; ?>
</section>
