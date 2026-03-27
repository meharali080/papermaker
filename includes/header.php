<?php
declare(strict_types=1);
require_once __DIR__ . '/functions.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$page_title = $page_title ?? 'PaperMaker';
$meta_description = $meta_description ?? 'Multi-Tenant School Management & Automated Paper Generator';
$is_app_shell = defined('PM_APP_SHELL') && PM_APP_SHELL === true;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="description" content="<?php echo e($meta_description); ?>">
  <meta name="keywords" content="paper generator, exam papers, question bank, educational software, test papers, automated paper generation">
  <meta name="author" content="PaperMaker">
  <meta name="robots" content="index, follow">
  <meta property="og:title" content="<?php echo e($page_title); ?>">
  <meta property="og:description" content="<?php echo e($meta_description); ?>">
  <meta property="og:type" content="website">
  <meta property="og:url" content="<?php echo e(base_url($_SERVER['REQUEST_URI'] ?? '')); ?>">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="<?php echo e($page_title); ?>">
  <meta name="twitter:description" content="<?php echo e($meta_description); ?>">
  <link rel="canonical" href="<?php echo e(base_url($_SERVER['REQUEST_URI'] ?? '')); ?>">
  <title><?php echo e($page_title); ?></title>

  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
  <link href="<?php echo e(base_url('assets/css/style.css')); ?>" rel="stylesheet">
  <link href="<?php echo e(base_url('assets/css/app.css')); ?>" rel="stylesheet">
  <link href="<?php echo e(base_url('assets/css/print.css')); ?>" rel="stylesheet">
</head>
<body>

<?php if (!$is_app_shell): ?>
  <header class="no-print">
    <nav class="navbar navbar-expand-lg navbar-dark bg-primary">
      <div class="container">
        <a class="navbar-brand fw-bold" href="<?php echo e(base_url('index.php')); ?>">
          <i class="fa-solid fa-file-circle-check me-2"></i>PaperMaker
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarMain" aria-controls="navbarMain" aria-expanded="false" aria-label="Toggle navigation">
          <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarMain">
          <ul class="navbar-nav ms-auto align-items-lg-center">
            <li class="nav-item"><a class="nav-link" href="<?php echo e(base_url('')); ?>">Home</a></li>
            <li class="nav-item"><a class="nav-link" href="<?php echo e(base_url('about')); ?>">About</a></li>
            <li class="nav-item"><a class="nav-link" href="<?php echo e(base_url('contact')); ?>">Contact</a></li>
            <?php if (!empty($_SESSION['user'])): ?>
              <?php $r = (string)($_SESSION['user']['role'] ?? ''); ?>
              <?php
                $dash = $r === 'super_admin' ? base_url('admin/dashboard') : ($r === 'teacher' ? base_url('teacher') : base_url('school'));
              ?>
              <li class="nav-item"><a class="nav-link" href="<?php echo e($dash); ?>"><i class="fa-solid fa-gauge-high me-1"></i>Dashboard</a></li>
              <li class="nav-item"><a class="nav-link" href="<?php echo e(base_url('logout')); ?>"><i class="fa-solid fa-right-from-bracket me-1"></i>Logout</a></li>
            <?php else: ?>
              <li class="nav-item">
                <a class="nav-link" href="<?php echo e(base_url('login')); ?>">
                  <i class="fa-solid fa-right-to-bracket me-1"></i>Login
                </a>
              </li>
            <?php endif; ?>
          </ul>
        </div>
      </div>
    </nav>
  </header>
<?php endif; ?>

<?php if ($is_app_shell): ?>
  <header class="no-print pm-app-header">
    <div class="pm-app-header-inner">
      <div class="pm-app-header-left">
        <button class="btn btn-outline-primary btn-sm" type="button" id="pmSidebarToggle" aria-label="Toggle sidebar">
          <i class="fa-solid fa-bars"></i>
        </button>
        <a class="pm-app-brand" href="<?php echo e(base_url('app.php?page=home')); ?>">
          <span class="pm-app-brand-name">PaperMaker</span>
          <span class="pm-app-brand-sub">Dashboard</span>
        </a>
      </div>
      <div class="pm-app-header-right">
        <?php if (!empty($_SESSION['user'])): ?>
          <span class="pm-app-user text-muted small d-none d-md-inline">
            <strong><?php echo e((string)($_SESSION['user']['name'] ?? '')); ?></strong>
            (<?php echo e((string)($_SESSION['user']['role'] ?? '')); ?>)
          </span>
          <a class="btn btn-outline-secondary btn-sm" href="<?php echo e(base_url('logout')); ?>">
            <i class="fa-solid fa-right-from-bracket me-1"></i>Logout
          </a>
        <?php endif; ?>
      </div>
    </div>
  </header>
  <main class="pm-main-wrap">
<?php else: ?>
  <main class="container py-4">
<?php endif; ?>


