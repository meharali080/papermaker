<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_connect.php';

// Teachers, school admins and super admins can view this page.
require_role(['teacher','school_admin','super_admin']);

$role = current_role() ?? '';
$school_id = current_school_id();

// Non-super-admin views are always scoped to a single school.
if ($role !== 'super_admin') {
    if ($school_id === null) {
        echo '<div class="alert alert-danger mb-0">School not linked.</div>';
        return;
    }
}

$rows = [];

// Handle delete action for saved papers
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_saved']) && !empty($_POST['ids']) && is_array($_POST['ids'])) {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!csrf_verify($token)) {
        $error = 'Invalid session token. Please try again.';
    } else {
        $ids = array_values(array_filter(array_map('intval', $_POST['ids']), fn($v) => $v > 0));
        if ($ids) {
            try {
                if ($role === 'super_admin') {
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    $stmt = db()->prepare("DELETE FROM saved_papers WHERE id IN ($in)");
                    $stmt->execute($ids);
                } else {
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    $params = $ids;
                    $params[] = $school_id;
                    $stmt = db()->prepare("DELETE FROM saved_papers WHERE id IN ($in) AND school_id = ?");
                    $stmt->execute($params);
                }
            } catch (Throwable $e) {
                // ignore delete errors
            }
        }
    }
}

try {
    if ($role === 'super_admin') {
        // Super admin: see saved papers across all schools
        $stmt = db()->prepare("
            SELECT
                sp.id,
                sp.created_at,
                sp.title,
                s.school_name,
                c.class_name,
                sub.subject_name,
                u.name AS user_name,
                pg.total_marks_requested,
                pg.total_marks_generated,
                pg.question_count,
                pg.mode
            FROM saved_papers sp
            JOIN schools s ON s.id = sp.school_id
            LEFT JOIN classes c ON c.id = sp.class_id
            LEFT JOIN subjects sub ON sub.id = sp.subject_id
            JOIN users u ON u.id = sp.user_id
            LEFT JOIN paper_generations pg ON pg.id = sp.generation_id
            ORDER BY sp.created_at DESC
            LIMIT 200
        ");
        $stmt->execute();
    } else {
        // Teacher / school admin: only this school's saved papers
        $stmt = db()->prepare("
            SELECT
                sp.id,
                sp.created_at,
                sp.title,
                c.class_name,
                sub.subject_name,
                u.name AS user_name,
                pg.total_marks_requested,
                pg.total_marks_generated,
                pg.question_count,
                pg.mode
            FROM saved_papers sp
            LEFT JOIN classes c ON c.id = sp.class_id
            LEFT JOIN subjects sub ON sub.id = sp.subject_id
            JOIN users u ON u.id = sp.user_id
            LEFT JOIN paper_generations pg ON pg.id = sp.generation_id
            WHERE sp.school_id = ?
            ORDER BY sp.created_at DESC
            LIMIT 200
        ");
        $stmt->execute([$school_id]);
    }

    $rows = $stmt->fetchAll();
} catch (Throwable $e) {
    $rows = [];
}
?>

<section>
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h1 class="h3 fw-bold mb-1">Saved Papers</h1>
      <?php if ($role === 'super_admin'): ?>
        <div class="text-muted">Saved papers across all schools.</div>
      <?php else: ?>
        <div class="text-muted">Saved papers for your school.</div>
      <?php endif; ?>
    </div>
    <form method="post" id="pmSavedPapersForm" class="d-flex gap-2">
      <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
      <input type="hidden" name="delete_saved" value="1">
      <button type="button" class="btn btn-primary" id="pmSavedPrintBtn" disabled onclick="pmPrintSelectedSavedPaper()">
        <i class="fa-solid fa-print me-1"></i>Print
      </button>
      <button type="submit" class="btn btn-danger" id="pmSavedDeleteBtn" disabled onclick="return confirm('Delete selected saved papers?');">
        <i class="fa-solid fa-trash-can me-1"></i>Delete
      </button>
    </form>
  </div>

  <div class="card pm-card">
    <div class="card-body">
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead>
            <tr class="text-muted">
              <th style="width: 32px;"><input type="checkbox" id="pmSavedSelectAll"></th>
              <?php if ($role === 'super_admin'): ?>
                <th>School</th>
              <?php endif; ?>
              <th>Class Name</th>
              <th>Subject Name</th>
              <th>Paper Type</th>
              <th class="text-end">Marks</th>
              <th class="text-end">Questions</th>
              <th>Created By</th>
              <th>Created Date</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?>
              <tr>
                <td colspan="<?php echo $role === 'super_admin' ? 9 : 8; ?>" class="text-muted">
                  No papers found yet.
                </td>
              </tr>
            <?php else: ?>
              <?php foreach ($rows as $r): ?>
                <?php
                  $createdAt = (string)$r['created_at'];
                  $createdDate = $createdAt;
                  if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $createdAt, $m)) {
                      $createdDate = $m[1] . ' ' . $m[2];
                  }
                ?>
                <tr>
                  <td>
                    <input type="checkbox" class="pmSavedRowCheck" name="ids[]" value="<?php echo (int)$r['id']; ?>">
                  </td>
                  <?php if ($role === 'super_admin'): ?>
                    <td><?php echo e((string)($r['school_name'] ?? '')); ?></td>
                  <?php endif; ?>
                  <td><?php echo e((string)($r['class_name'] ?? '-')); ?></td>
                  <td><?php echo e((string)($r['subject_name'] ?? '-')); ?></td>
                  <td>
                    <?php if (!empty($r['mode'])): ?>
                      <span class="badge bg-primary-subtle text-primary">
                        <?php echo e(ucfirst((string)$r['mode'])); ?>
                      </span>
                    <?php else: ?>
                      <span class="badge bg-secondary-subtle text-secondary">Manual</span>
                    <?php endif; ?>
                  </td>
                  <td class="text-end">
                    <?php if (isset($r['total_marks_generated'], $r['total_marks_requested'])): ?>
                      <?php echo (int)$r['total_marks_generated']; ?> / <?php echo (int)$r['total_marks_requested']; ?>
                    <?php else: ?>
                      -
                    <?php endif; ?>
                  </td>
                  <td class="text-end">
                    <?php echo isset($r['question_count']) ? (int)$r['question_count'] : 0; ?>
                  </td>
                  <td><?php echo e((string)($r['user_name'] ?? '')); ?></td>
                  <td><?php echo e($createdDate); ?></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
      <div class="text-muted small mt-2">
        Select one or more saved papers to print or delete. Saved papers are read-only snapshots.
      </div>
    </div>
  </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function() {
  const selectAll = document.getElementById('pmSavedSelectAll');
  const rowChecks = document.querySelectorAll('.pmSavedRowCheck');
  const printBtn = document.getElementById('pmSavedPrintBtn');
  const deleteBtn = document.getElementById('pmSavedDeleteBtn');

  function updateActions() {
    const checked = document.querySelectorAll('.pmSavedRowCheck:checked');
    const hasAny = checked.length > 0;
    if (printBtn) printBtn.disabled = !hasAny;
    if (deleteBtn) deleteBtn.disabled = !hasAny;
  }

  if (selectAll) {
    selectAll.addEventListener('change', function() {
      rowChecks.forEach(function(cb) {
        cb.checked = selectAll.checked;
      });
      updateActions();
    });
  }

  rowChecks.forEach(function(cb) {
    cb.addEventListener('change', function() {
      if (!this.checked && selectAll) {
        selectAll.checked = false;
      }
      updateActions();
    });
  });
});

function pmPrintSelectedSavedPaper() {
  const checked = document.querySelectorAll('.pmSavedRowCheck:checked');
  if (!checked.length) return;
  const id = checked[0].value;
  window.open('<?php echo e(base_url('saved-paper-view.php?id=')); ?>' + encodeURIComponent(id), '_blank');
}
</script>

