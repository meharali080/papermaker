<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_connect.php';

require_login();
$role = current_role() ?? '';
$school_id = current_school_id();

if ($role === 'super_admin') {
    header('Location: ' . base_url('app.php?page=contact_queries_demo'));
    exit;
}

$success = '';
$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $message = trim((string)($_POST['message'] ?? ''));
    $csrf = (string)($_POST['csrf_token'] ?? '');

    if ($csrf === '' || !function_exists('csrf_verify') || !csrf_verify($csrf)) {
        $error = 'Security check failed. Please reload the page and try again.';
    } elseif ($message === '') {
        $error = 'Please enter your message.';
    } else {
        $user = $_SESSION['user'] ?? [];
        $name = trim((string)($user['name'] ?? ''));
        $email = trim((string)($user['email'] ?? ''));

        // Fallbacks if user record doesn't have email
        if ($email === '' && !empty($user['username'])) {
            $email = (string)$user['username'];
        }

        try {
            $stmt = db()->prepare("INSERT INTO contact_queries (name, email, message, school_id, created_from) VALUES (?,?,?,?,?)");
            $stmt->execute([
                $name !== '' ? $name : 'Logged-in User',
                $email !== '' ? $email : 'no-email@local',
                $message,
                $school_id,
                'app',
            ]);
            $success = 'Your message has been sent to Super Admin.';
        } catch (Throwable $e) {
            try {
                $stmt = db()->prepare("INSERT INTO contact_queries (name, email, message) VALUES (?,?,?)");
                $stmt->execute([
                    $name !== '' ? $name : 'Logged-in User',
                    $email !== '' ? $email : 'no-email@local',
                    $message,
                ]);
                $success = 'Your message has been sent to Super Admin.';
            } catch (Throwable $e2) {
                $error = 'Could not send your message right now. Please try again later.';
            }
        }
    }
}

$is_partial = defined('PM_PARTIAL') && PM_PARTIAL === true;
if (!$is_partial) {
    require_once __DIR__ . '/../includes/header.php';
}
?>

<section>
  <div class="d-flex align-items-center justify-content-between mb-3">
    <div>
      <h1 class="h4 fw-bold mb-1">Contact Support</h1>
      <div class="text-muted">Send a message to Super Admin if you need help.</div>
    </div>
  </div>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
      <?php echo e($error); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif; ?>

  <?php if ($success !== ''): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
      <?php echo e($success); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif; ?>

  <div class="card pm-card">
    <div class="card-body">
      <form method="post" class="pm-ajax-post">
        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
        <div class="mb-3">
          <label class="form-label fw-semibold">Your Message <span class="text-danger">*</span></label>
          <textarea class="form-control" name="message" rows="5" placeholder="Describe your issue or question..." required><?php echo e($message); ?></textarea>
          <div class="form-text">Include as much detail as possible so Super Admin can assist you quickly.</div>
        </div>
   
          <button type="submit" class="btn btn-primary">
            <i class="fa-solid fa-paper-plane me-1"></i>Send Message
          </button>
        </div>
      </form>
    </div>
  </div>
</section>

<?php
if (!$is_partial) {
    require_once __DIR__ . '/../includes/footer.php';
}
