<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/app_router.php';
require_once __DIR__ . '/includes/db_connect.php';

require_login();

define('PM_APP_SHELL', true);

$page = trim((string)($_GET['page'] ?? 'home'));
$page = $page === '' ? 'home' : $page;
define('PM_CURRENT_PAGE', $page);
$routes = pm_app_routes();
if (!isset($routes[$page])) {
    $page = 'home';
}
$route = $routes[$page];

$role = current_role() ?? '';
$school_id = current_school_id();

// Handle "Mark read" for contact queries before any output (avoids "headers already sent")
if ($page === 'contact_queries_demo' && $role === 'super_admin' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['id']) && $_POST['action'] === 'mark_read') {
    $id = (int)$_POST['id'];
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if ($csrf === '' || !csrf_verify($csrf)) {
        header('Location: ' . base_url('admin/contact-queries'));
        exit;
    }
    if ($id > 0) {
        try {
            $stmt = db()->prepare("UPDATE contact_queries SET read_at = NOW() WHERE id = ?");
            $stmt->execute([$id]);
        } catch (Throwable $e) {}
    }
    header('Location: ' . base_url('admin/contact-queries'));
    exit;
}

if (!pm_app_can_access($route, $role, $school_id)) {
    $page = 'home';
    $route = $routes[$page];
}

$page_title = (string)$route['title'];
$meta_description = isset($route['meta_description']) ? (string)$route['meta_description'] : 'PaperMaker SaaS dashboard';

require_once __DIR__ . '/includes/header.php';
?>

<div class="pm-app" id="pmAppShell">
  <div class="pm-overlay" id="pmOverlay" aria-hidden="true"></div>
  <div class="pm-sidebar">
    <?php require __DIR__ . '/includes/sidebar.php'; ?>
  </div>
  <div class="pm-main">
    <div id="pmContent" data-current-page="<?php echo e($page); ?>">
      <?php
        // So generate_paper can detect "came from another route" and reset wizard when needed.
        $_SESSION['pm_prev_page_for_generate'] = $_SESSION['pm_last_visited_page'] ?? '';
        define('PM_PARTIAL', true);
        require $route['file'];
        $_SESSION['pm_last_visited_page'] = $page;
      ?>
    </div>
  </div>
</div>

<script>
  // Provide current page for JS routing
  window.PM_APP = {
    page: <?php echo json_encode($page, JSON_UNESCAPED_SLASHES); ?>,
    base: <?php echo json_encode(base_url(''), JSON_UNESCAPED_SLASHES); ?>,
    role: <?php echo json_encode((string)($_SESSION['user']['role'] ?? ''), JSON_UNESCAPED_SLASHES); ?>
  };
</script>

<script src="<?php echo e(base_url('assets/js/app.js')); ?>"></script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>


