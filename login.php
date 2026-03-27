<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (is_logged_in()) {
    $role = current_role() ?? '';
    if ($role === 'super_admin') redirect(base_url('admin/dashboard'));
    if ($role === 'teacher') redirect(base_url('teacher'));
    redirect(base_url('school'));
}

$page_title = 'Login - PaperMaker';
$meta_description = 'Login to PaperMaker School Management & Paper Generator';

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $token = (string)($_POST['csrf_token'] ?? '');

    if (!csrf_verify($token)) {
        $error = 'Invalid session token. Please refresh and try again.';
    } elseif ($username === '' || $password === '') {
        $error = 'Please enter username and password.';
    } else {
        $stmt = db()->prepare("
            SELECT
              u.id, u.name, u.username, u.password, u.role, u.school_id,
              s.status AS school_status
            FROM users u
            LEFT JOIN schools s ON s.id = u.school_id
            WHERE u.username = ?
            LIMIT 1
        ");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, (string)$user['password'])) {
            $error = 'Invalid username or password.';
        } else {
            // Status control: inactive schools cannot login (except super_admin).
            $role = (string)$user['role'];
            $schoolStatus = (string)($user['school_status'] ?? '');
            if ($role !== 'super_admin' && $user['school_id'] !== null && $schoolStatus === 'inactive') {
                $error = 'This school is inactive. Please contact the super admin.';
            } else {
            // Store minimal user info in session
            $_SESSION['user'] = [
                'id' => (int)$user['id'],
                'name' => (string)$user['name'],
                'username' => (string)$user['username'],
                'role' => (string)$user['role'],
                'school_id' => $user['school_id'] === null ? null : (int)$user['school_id'],
            ];

            redirect('dashboard.php');
            }
        }
    }
}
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
  <style>
    * {
      box-sizing: border-box;
    }
    
    html, body {
      overflow-x: hidden;
      max-width: 100%;
      width: 100%;
      margin: 0;
      padding: 0;
    }
    
    body {
      position: relative;
    }
    
    /* Modern Landing Header */
    .pm-landing-header {
      background: rgba(255, 255, 255, 0.95);
      backdrop-filter: blur(10px);
      box-shadow: 0 2px 20px rgba(0, 0, 0, 0.08);
      position: sticky;
      top: 0;
      z-index: 1000;
      border-bottom: 1px solid rgba(0, 0, 0, 0.05);
      transition: all 0.3s ease;
    }

    .pm-landing-header .navbar {
      padding: 1rem 0;
    }

    .pm-landing-brand {
      display: flex;
      align-items: center;
      gap: 1rem;
      text-decoration: none;
      color: inherit;
      transition: transform 0.2s ease;
    }

    .pm-landing-brand:hover {
      transform: translateY(-2px);
    }

    .pm-brand-icon {
      width: 48px;
      height: 48px;
      background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
      border-radius: 12px;
      display: flex;
      align-items: center;
      justify-content: center;
      color: white;
      font-size: 1.5rem;
      box-shadow: 0 4px 12px rgba(102, 126, 234, 0.3);
    }

    .pm-brand-text {
      display: flex;
      flex-direction: column;
    }

    .pm-brand-name {
      font-size: 1.5rem;
      font-weight: 900;
      color: #111827;
      line-height: 1.2;
      letter-spacing: -0.02em;
    }

    .pm-brand-tagline {
      font-size: 0.75rem;
      color: #6b7280;
      font-weight: 500;
      text-transform: uppercase;
      letter-spacing: 0.05em;
    }

    .pm-landing-header .navbar-nav .nav-link {
      color: #4b5563;
      font-weight: 500;
      padding: 0.5rem 1rem;
      margin: 0 0.25rem;
      border-radius: 8px;
      transition: all 0.2s ease;
      position: relative;
    }

    .pm-landing-header .navbar-nav .nav-link:hover,
    .pm-landing-header .navbar-nav .nav-link.active {
      color: #2563eb;
      background: rgba(37, 99, 235, 0.1);
    }

    .pm-nav-btn {
      border-radius: 10px;
      padding: 0.5rem 1.25rem;
      font-weight: 600;
      transition: all 0.2s ease;
    }

    .pm-nav-btn:hover {
      transform: translateY(-2px);
      box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
    }

    .pm-landing-header .navbar-toggler {
      border: none;
      padding: 0.5rem;
    }

    .pm-landing-header .navbar-toggler:focus {
      box-shadow: none;
    }

    .pm-landing-header .navbar-toggler-icon {
      background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 30 30'%3e%3cpath stroke='rgba%2833, 37, 41, 0.75%29' stroke-linecap='round' stroke-miterlimit='10' stroke-width='2' d='M4 7h22M4 15h22M4 23h22'/%3e%3c/svg%3e");
    }

    @media (max-width: 768px) {
      .pm-landing-header .navbar-nav {
        margin-top: 1rem;
      }
      
      .pm-landing-header .navbar-nav .nav-item {
        margin-bottom: 0.5rem;
      }
    }
  </style>
</head>
<body>

<!-- Modern Header (same structure as about/contact for consistent logo position) -->
<header class="pm-landing-header">
  <nav class="navbar navbar-expand-lg">
    <div class="container">
      <a class="navbar-brand pm-landing-brand" href="<?php echo e(base_url('')); ?>">
        <div class="pm-brand-icon">
          <i class="fa-solid fa-file-circle-check"></i>
        </div>
        <div class="pm-brand-text">
          <span class="pm-brand-name">PaperMaker</span>
          <span class="pm-brand-tagline">Smart Paper Generation</span>
        </div>
      </a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarMain" aria-controls="navbarMain" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="navbarMain">
        <ul class="navbar-nav ms-auto align-items-lg-center">
          <li class="nav-item">
            <a class="nav-link" href="<?php echo e(base_url('')); ?>">Home</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="<?php echo e(base_url('about')); ?>">About</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="<?php echo e(base_url('contact')); ?>">Contact</a>
          </li>
          <?php if (!empty($_SESSION['user'])): ?>
            <?php 
              $r = (string)($_SESSION['user']['role'] ?? '');
              $user_name = (string)($_SESSION['user']['name'] ?? 'User');
              $dash = $r === 'super_admin' ? base_url('admin/dashboard') : ($r === 'teacher' ? base_url('teacher') : base_url('school'));
            ?>
            <li class="nav-item">
              <a class="nav-link" href="<?php echo e($dash); ?>">
                <i class="fa-solid fa-gauge-high me-1"></i>Dashboard
              </a>
            </li>
            <li class="nav-item">
              <a class="btn btn-primary pm-nav-btn" href="<?php echo e(base_url('logout')); ?>">
                <i class="fa-solid fa-user me-2"></i><?php echo e($user_name); ?>
              </a>
            </li>
          <?php else: ?>
            <li class="nav-item">
              <a class="btn btn-primary pm-nav-btn" href="<?php echo e(base_url('login')); ?>">
                <i class="fa-solid fa-right-to-bracket me-2"></i>Login
              </a>
            </li>
            <li class="nav-item ms-2">
              <a class="btn btn-outline-primary pm-nav-btn" href="<?php echo e(base_url('login')); ?>">
                Get Started
              </a>
            </li>
          <?php endif; ?>
        </ul>
      </div>
    </div>
  </nav>
</header>

<main class="container py-4" style="width: 100%; max-width: 100%; overflow-x: hidden;">
<div class="row justify-content-center">
  <div class="col-md-6 col-lg-5">
    <section class="card pm-card">
      <div class="card-body p-4">
        <h1 class="h4 fw-bold mb-2">Sign in</h1>
        <p class="pm-muted mb-4">Use your account to access dashboards and paper generator.</p>

        <?php if ($error !== ''): ?>
          <div class="alert alert-danger"><?php echo e($error); ?></div>
        <?php endif; ?>

        <form method="post" action="<?php echo e(base_url('login')); ?>" autocomplete="off">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

          <div class="mb-3">
            <label class="form-label">Username</label>
            <input class="form-control" name="username" value="<?php echo e($username); ?>" required>
          </div>
          <div class="mb-3">
            <label class="form-label">Password</label>
            <input class="form-control" type="password" name="password" required>
          </div>
          <button class="btn btn-primary w-100">
            <i class="fa-solid fa-right-to-bracket me-2"></i>Login
          </button>
        </form>

        <hr class="my-4">
      
      </div>
    </section>
  </div>
</div>
</main>

<!-- Modern Footer -->
<footer class="pm-landing-footer" style="background: linear-gradient(180deg, #0f172a 0%, #1e293b 50%, #0f172a 100%); color: #e5e7eb; padding: 3rem 0 1.5rem; margin-top: 3rem; width: 100%;">
  <div class="container-fluid px-4 px-lg-5">
    <div style="text-align: center; padding-top: 1.5rem; border-top: 1px solid rgba(255, 255, 255, 0.08);">
      <p style="color: #94a3b8; margin: 0; font-size: 0.85rem;">&copy; <?php echo date('Y'); ?> PaperMaker. All rights reserved.</p>
    </div>
  </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>


