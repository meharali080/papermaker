<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/app_router.php';

require_login();

$page = trim((string)($_GET['page'] ?? 'home'));
$routes = pm_app_routes();

if (!isset($routes[$page])) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<div class="alert alert-danger mb-0">404: Page not found.</div>';
    exit;
}

$route = $routes[$page];
$role = current_role() ?? '';
$school_id = current_school_id();

if (!pm_app_can_access($route, $role, $school_id)) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<div class="alert alert-danger mb-0">403: Access denied.</div>';
    exit;
}

// So generate_paper can detect "came from another route" and reset wizard when needed.
$_SESSION['pm_prev_page_for_generate'] = $_SESSION['pm_last_visited_page'] ?? '';

// Let pages know they are being rendered as partial content.
define('PM_PARTIAL', true);

// For pages that currently render full layout (like admin/school_register.php),
// we allow them to detect PM_PARTIAL to skip header/footer.
ob_start();
require $route['file'];
$html = ob_get_clean();

$_SESSION['pm_last_visited_page'] = $page;

header('Content-Type: text/html; charset=utf-8');
header('X-PM-Title: ' . (string)$route['title']);
echo $html;




