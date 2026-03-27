<?php
declare(strict_types=1);

// Same flow as Manual: select school first, then open generator. Redirect to the shared school-select page.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_role(['super_admin']);

$target = base_url('admin/papers/manual');
if (defined('PM_PARTIAL') && PM_PARTIAL) {
    // If loaded as partial (SPA), show the same content as admin_manual_paper_demo
    require __DIR__ . '/admin_manual_paper_demo.php';
    return;
}
header('Location: ' . $target);
exit;
