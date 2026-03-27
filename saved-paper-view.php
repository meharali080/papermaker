<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/db_connect.php';

require_login();

$role = current_role() ?? '';
$school_id = current_school_id();

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    echo '<div class="alert alert-danger m-3">Invalid paper ID.</div>';
    exit;
}

try {
    $stmt = db()->prepare("
        SELECT sp.*, s.school_name, c.class_name, sub.subject_name
        FROM saved_papers sp
        JOIN schools s ON s.id = sp.school_id
        LEFT JOIN classes c ON c.id = sp.class_id
        LEFT JOIN subjects sub ON sub.id = sp.subject_id
        WHERE sp.id = ?
        LIMIT 1
    ");
    $stmt->execute([$id]);
    $paper = $stmt->fetch();
} catch (Throwable $e) {
    $paper = null;
}

if (!$paper) {
    echo '<div class="alert alert-danger m-3">Saved paper not found.</div>';
    exit;
}

// Permission: super admin can see all; others only their own school
if ($role !== 'super_admin' && $school_id !== (int)$paper['school_id']) {
    echo '<div class="alert alert-danger m-3">You are not allowed to view this paper.</div>';
    exit;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title><?php echo e((string)($paper['title'] ?? 'Saved Paper')); ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo e(base_url('assets/css/app.css')); ?>">
  <link rel="stylesheet" href="<?php echo e(base_url('assets/css/print.css')); ?>">
</head>
<body>
  <div class="container my-3 no-print">
    <div class="d-flex justify-content-between align-items-center mb-2">
      <div>
        <h1 class="h5 mb-0"><?php echo e((string)($paper['title'] ?? 'Saved Paper')); ?></h1>
        <div class="text-muted small">
          <?php echo e((string)($paper['school_name'] ?? '')); ?>
          <?php if (!empty($paper['class_name']) || !empty($paper['subject_name'])): ?>
            • <?php echo e((string)($paper['class_name'] ?? '')); ?> <?php if (!empty($paper['subject_name'])): ?> / <?php echo e((string)$paper['subject_name']); ?><?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <div class="d-flex gap-2">
        <button class="btn btn-primary" onclick="window.print()">
          <i class="fa-solid fa-print me-1"></i>Print
        </button>
        <button class="btn btn-outline-secondary" onclick="window.close()">
          Close
        </button>
      </div>
    </div>
    <hr>
  </div>

  <div class="container">
    <div id="pmSavedPaperContent">
      <?php echo (string)$paper['paper_html']; ?>
    </div>
  </div>
</body>
</html>

