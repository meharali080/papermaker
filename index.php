<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (is_logged_in()) {
    $role = current_role() ?? '';
    if ($role === 'super_admin') {
        redirect(base_url('admin/dashboard'));
    } elseif ($role === 'teacher') {
        redirect(base_url('teacher'));
    } else {
        redirect(base_url('school'));
    }
}

// Public SEO homepage for logged-out visitors
$page_title = 'PaperMaker - Simple Exam Paper Maker for Schools';
$meta_description = 'PaperMaker helps schools and teachers create exam papers easily. Add questions, build your paper, and print. Simple and straightforward.';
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
    
    html {
      overflow-x: hidden;
      margin: 0;
      padding: 0;
      width: 100%;
      min-height: 100%;
      height: 100%;
    }
    body {
      margin: 0;
      padding: 0;
      width: 100%;
      min-width: 100%;
      min-height: 100vh;
      position: relative;
      overflow-x: hidden;
      display: flex;
      flex-direction: column;
    }
    body > main {
      flex: 1 0 auto;
    }
    body > footer.pm-landing-footer {
      flex-shrink: 0;
      margin-top: auto;
    }
    
    main.pm-landing-main, main.pm-landing-main .container, main.pm-landing-main .container-fluid {
      max-width: 100%;
      width: 100%;
      padding-left: 1rem;
      padding-right: 1rem;
      margin-left: auto;
      margin-right: auto;
    }
    
    @media (min-width: 576px) {
      main.pm-landing-main, main.pm-landing-main .container {
        padding-left: 1.5rem;
        padding-right: 1.5rem;
      }
    }
    
    @media (min-width: 768px) {
      main.pm-landing-main, main.pm-landing-main .container {
        padding-left: 2rem;
        padding-right: 2rem;
      }
    }
    
    @media (min-width: 992px) {
      main.pm-landing-main, main.pm-landing-main .container {
        max-width: 960px;
      }
    }
    
    @media (min-width: 1200px) {
      main.pm-landing-main, main.pm-landing-main .container {
        max-width: 1140px;
      }
    }
    
    @media (min-width: 1400px) {
      main.pm-landing-main, main.pm-landing-main .container {
        max-width: 1320px;
      }
    }
    
    /* Prevent any element from causing horizontal overflow */
    .row {
      margin-left: 0;
      margin-right: 0;
    }
    
    .row > * {
      padding-left: 0.75rem;
      padding-right: 0.75rem;
    }
    
    img, video, iframe {
      max-width: 100%;
      height: auto;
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

<main class="container py-4 pm-landing-main" style="width: 100%; max-width: 100%; overflow-x: hidden;">

<style>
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

/* Modern Footer – full-bleed to viewport edges, no white space */
.pm-landing-footer {
  background: linear-gradient(180deg, #0f172a 0%, #1e293b 50%, #0f172a 100%);
  color: #e5e7eb;
  padding: 4rem 0 0;
  margin: 4rem 0 0;
  position: relative;
  overflow: hidden;
  box-sizing: border-box;
  padding-bottom: 0;
  margin-bottom: 0;
  /* Full-bleed: span entire viewport width regardless of parent */
  width: 100vw;
  margin-left: calc(-50vw + 50%);
  left: 0;
  right: 0;
}

.pm-landing-footer::before {
  content: '';
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  height: 1px;
  background: linear-gradient(90deg, transparent, rgba(102, 126, 234, 0.5), transparent);
}

.pm-landing-footer .pm-footer-inner {
  width: 100%;
  max-width: 100%;
  padding-left: 1.5rem;
  padding-right: 1.5rem;
  box-sizing: border-box;
}

@media (min-width: 768px) {
  .pm-landing-footer .pm-footer-inner {
    padding-left: 2rem;
    padding-right: 2rem;
  }
}

.pm-footer-content {
  display: grid;
  grid-template-columns: 2.5fr 1.2fr 1.2fr 1.8fr;
  gap: 3rem;
  margin-bottom: 2.5rem;
  position: relative;
  z-index: 1;
}

.pm-footer-section h4 {
  color: white;
  font-size: 1.1rem;
  font-weight: 700;
  margin-bottom: 1.25rem;
  letter-spacing: -0.01em;
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.pm-footer-section h4 i {
  color: #667eea;
  font-size: 1rem;
}

.pm-footer-section p {
  color: #94a3b8;
  line-height: 1.7;
  margin-bottom: 1.25rem;
  font-size: 0.9rem;
}

.pm-footer-links {
  list-style: none;
  padding: 0;
  margin: 0;
}

.pm-footer-links li {
  margin-bottom: 0.75rem;
}

.pm-footer-links a {
  color: #cbd5e1;
  text-decoration: none;
  transition: all 0.2s ease;
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.9rem;
}

.pm-footer-links a:hover {
  color: #667eea;
  transform: translateX(4px);
}

.pm-footer-links a i {
  font-size: 0.75rem;
  opacity: 0.7;
}

.pm-footer-social {
  display: flex;
  gap: 0.75rem;
  margin-top: 1.25rem;
  flex-wrap: wrap;
}

.pm-footer-social a {
  width: 40px;
  height: 40px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.1);
  display: flex;
  align-items: center;
  justify-content: center;
  color: #cbd5e1;
  text-decoration: none;
  transition: all 0.3s ease;
  font-size: 0.9rem;
}

.pm-footer-social a:hover {
  background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
  border-color: transparent;
  color: white;
  transform: translateY(-3px);
  box-shadow: 0 8px 16px rgba(102, 126, 234, 0.3);
}

.pm-footer-contact-item {
  display: flex;
  align-items: flex-start;
  gap: 0.75rem;
  margin-bottom: 0.875rem;
  color: #cbd5e1;
  font-size: 0.9rem;
  line-height: 1.5;
}

.pm-footer-contact-item i {
  color: #667eea;
  margin-top: 0.2rem;
  font-size: 0.95rem;
  flex-shrink: 0;
}

.pm-footer-contact-item a {
  color: #cbd5e1;
  text-decoration: none;
  transition: color 0.2s ease;
  word-break: break-word;
}

.pm-footer-contact-item a:hover {
  color: #667eea;
}

.pm-footer-contact-item span {
  word-break: break-word;
}

.pm-footer-bottom {
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  padding: 1.25rem 1.5rem;
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 1rem;
  position: relative;
  z-index: 1;
}

@media (min-width: 768px) {
  .pm-footer-bottom {
    padding-left: 2rem;
    padding-right: 2rem;
  }
}

.pm-footer-bottom p {
  color: #94a3b8;
  margin: 0;
  font-size: 0.85rem;
}

.pm-footer-bottom-links {
  display: flex;
  gap: 1.5rem;
  flex-wrap: wrap;
}

.pm-footer-bottom-links a {
  color: #94a3b8;
  text-decoration: none;
  font-size: 0.85rem;
  transition: all 0.2s ease;
  position: relative;
}

.pm-footer-bottom-links a::after {
  content: '';
  position: absolute;
  bottom: -2px;
  left: 0;
  width: 0;
  height: 1px;
  background: #667eea;
  transition: width 0.2s ease;
}

.pm-footer-bottom-links a:hover {
  color: #667eea;
}

.pm-footer-bottom-links a:hover::after {
  width: 100%;
}

@media (max-width: 1200px) {
  .pm-footer-content {
    grid-template-columns: 2fr 1fr 1fr;
    gap: 2.5rem;
  }
  
  .pm-footer-section:last-child {
    grid-column: 1 / -1;
  }
}

@media (max-width: 992px) {
  .pm-footer-content {
    grid-template-columns: repeat(2, 1fr);
    gap: 2rem;
  }
  
  .pm-footer-section:last-child {
    grid-column: 1 / -1;
  }
}

@media (max-width: 768px) {
  .pm-landing-footer {
    padding: 3rem 0 0;
    margin-top: 3rem;
  }
  
  .pm-footer-content {
    grid-template-columns: 1fr;
    gap: 2rem;
    padding: 0 0.5rem;
  }
  
  .pm-footer-section:last-child {
    grid-column: 1;
  }
  
  .pm-footer-bottom {
    flex-direction: column;
    text-align: center;
    padding-left: 0.5rem;
    padding-right: 0.5rem;
  }
  
  .pm-footer-bottom-links {
    justify-content: center;
    gap: 1rem;
  }
  
  .pm-footer-social {
    justify-content: center;
  }
  
  .pm-footer-section h4 {
    font-size: 1rem;
  }
  
  .pm-footer-section p,
  .pm-footer-links a,
  .pm-footer-contact-item {
    font-size: 0.875rem;
  }
}

@media (max-width: 768px) {
  .pm-landing-header .navbar-nav {
    margin-top: 1rem;
  }
  
  .pm-landing-header .navbar-nav .nav-item {
    margin-bottom: 0.5rem;
  }
  
  .pm-footer-content {
    grid-template-columns: 1fr;
    gap: 2rem;
  }
  
  .pm-footer-bottom {
    flex-direction: column;
    text-align: center;
  }
  
  .pm-footer-bottom-links {
    justify-content: center;
  }
}

.pm-landing-hero {
  background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
  border-radius: 24px;
  padding: 3rem 2rem;
  color: white;
  margin-bottom: 3rem;
  box-shadow: 0 20px 60px rgba(102, 126, 234, 0.3);
  position: relative;
  overflow: hidden;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

.pm-landing-hero::before {
  content: '';
  position: absolute;
  top: -50%;
  right: -10%;
  width: 400px;
  height: 400px;
  background: rgba(255, 255, 255, 0.1);
  border-radius: 50%;
  filter: blur(80px);
}

.pm-landing-hero h1 {
  font-size: clamp(2rem, 5vw, 3rem);
  font-weight: 900;
  margin-bottom: 1rem;
  letter-spacing: -0.03em;
  line-height: 1.2;
  position: relative;
  z-index: 1;
}

.pm-landing-hero .lead {
  font-size: clamp(1rem, 2vw, 1.125rem);
  opacity: 0.95;
  margin-bottom: 1.5rem;
  line-height: 1.6;
  position: relative;
  z-index: 1;
}

.pm-feature-card-landing {
  background: white;
  border-radius: 20px;
  padding: 2.5rem;
  border: 1px solid #e5e7eb;
  transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
  position: relative;
  overflow: hidden;
  box-shadow: 0 2px 8px rgba(0,0,0,0.08);
  height: 100%;
}

.pm-feature-card-landing::before {
  content: '';
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  height: 4px;
  background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
  transform: scaleX(0);
  transition: transform 0.3s ease;
}

.pm-feature-card-landing:hover {
  transform: translateY(-8px);
  box-shadow: 0 16px 40px rgba(0,0,0,0.15);
  border-color: #2563eb;
}

.pm-feature-card-landing:hover::before {
  transform: scaleX(1);
}

.pm-feature-icon-landing {
  width: 80px;
  height: 80px;
  border-radius: 20px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 2.5rem;
  margin-bottom: 1.5rem;
  position: relative;
  transition: all 0.3s ease;
}

.pm-feature-card-landing:hover .pm-feature-icon-landing {
  transform: scale(1.1) rotate(5deg);
}

.pm-feature-card-landing h3 {
  font-size: 1.5rem;
  font-weight: 800;
  color: #111827;
  margin-bottom: 1rem;
  letter-spacing: -0.01em;
}

.pm-feature-card-landing p {
  color: #6b7280;
  line-height: 1.7;
  font-size: 1rem;
}

.pm-feature-grid-landing {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
  gap: 2rem;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

.pm-cta-section {
  background: linear-gradient(135deg, #f9fafb 0%, #ffffff 100%);
  border-radius: 24px;
  padding: 4rem 2rem;
  text-align: center;
  margin: 4rem 0;
  border: 1px solid #e5e7eb;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

.pm-section-title-landing {
  font-size: 2.5rem;
  font-weight: 900;
  color: #111827;
  margin-bottom: 1rem;
  letter-spacing: -0.02em;
}

.pm-section-subtitle {
  font-size: 1.25rem;
  color: #6b7280;
  margin-bottom: 3rem;
}

.pm-benefit-item {
  display: flex;
  align-items: flex-start;
  gap: 1rem;
  padding: 1.5rem;
  border-radius: 12px;
  background: white;
  border: 1px solid #e5e7eb;
  margin-bottom: 1rem;
  transition: all 0.2s ease;
}

.pm-benefit-item:hover {
  border-color: #2563eb;
  background: #f9fafb;
}

.pm-benefit-icon {
  width: 48px;
  height: 48px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1.5rem;
  flex-shrink: 0;
}

@media (max-width: 768px) {
  .pm-landing-hero {
    padding: 2rem 1.5rem;
    margin-bottom: 2rem;
  }
  .pm-landing-hero h1 {
    font-size: 2rem;
    margin-bottom: 0.75rem;
  }
  .pm-landing-hero .lead {
    font-size: 1rem;
    margin-bottom: 1rem;
  }
  .pm-landing-hero .btn-lg {
    font-size: 0.875rem !important;
    padding: 0.5rem 1rem !important;
  }
  .pm-feature-grid-landing {
    grid-template-columns: 1fr;
  }
  .pm-section-title-landing {
    font-size: 2rem;
  }
}

@media (max-width: 576px) {
  .pm-landing-hero {
    padding: 1.5rem 1rem;
  }
  .pm-landing-hero h1 {
    font-size: 1.75rem;
  }
  .pm-landing-hero .lead {
    font-size: 0.95rem;
  }
}
</style>

<!-- Hero Section -->
<header class="py-4">
  <div class="pm-landing-hero">
    <div class="row align-items-center g-4">
      <div class="col-lg-7">
        <h1>Create Exam Papers the Easy Way</h1>
        <p class="lead">
          PaperMaker helps schools and teachers build exam papers quickly. Add your questions, choose what you need, and get print-ready papers—no hassle.
        </p>
        <div class="d-flex flex-wrap gap-2 mb-3">
          <a class="btn btn-light btn-lg px-4 py-2 fw-semibold" href="<?php echo e(base_url('login')); ?>" style="border-radius: 12px; font-size: 0.95rem;">
            <i class="fa-solid fa-right-to-bracket me-2"></i>Get Started
          </a>
          <a class="btn btn-outline-light btn-lg px-4 py-2 fw-semibold" href="<?php echo e(base_url('about')); ?>" style="border-radius: 12px; font-size: 0.95rem;">Learn More</a>
        </div>
      </div>
      <div class="col-lg-5 mt-3 mt-lg-0">
        <div class="card pm-card" style="border-radius: 20px; border: none; box-shadow: 0 10px 40px rgba(0,0,0,0.15);">
          <div class="card-body p-3">
            <div class="d-flex align-items-center gap-3 mb-3">
              <div class="rounded-3 bg-primary-subtle text-primary p-2" style="flex-shrink: 0;">
                <i class="fa-solid fa-file-lines fa-lg"></i>
              </div>
              <div>
                <div class="h6 fw-bold mb-1">Print-Ready Papers</div>
                <div class="text-muted small">Papers are formatted for A4 with clear layout and marks—ready to print.</div>
              </div>
            </div>
            <div class="d-flex align-items-center gap-3 mb-3">
              <div class="rounded-3 bg-success-subtle text-success p-2" style="flex-shrink: 0;">
                <i class="fa-solid fa-building-columns fa-lg"></i>
              </div>
              <div>
                <div class="h6 fw-bold mb-1">For Schools</div>
                <div class="text-muted small">Each school has its own question bank and papers. Simple and organized.</div>
              </div>
            </div>
            <div class="d-flex align-items-center gap-3">
              <div class="rounded-3 bg-info-subtle text-info p-2" style="flex-shrink: 0;">
                <i class="fa-solid fa-shield-halved fa-lg"></i>
              </div>
              <div>
                <div class="h6 fw-bold mb-1">Safe & Private</div>
                <div class="text-muted small">Your data is protected. Only the right people can access it.</div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</header>

<main>
  <!-- Features Section -->
  <section class="py-5">
    <div class="text-center mb-5">
      <h2 class="pm-section-title-landing">
        Powerful Features for Modern Education
      </h2>
      <p class="pm-section-subtitle">
        Everything you need to streamline your paper generation workflow
      </p>
    </div>
    
    <div class="pm-feature-grid-landing">
      <!-- Feature 1 -->
      <div class="pm-feature-card-landing">
        <div class="pm-feature-icon-landing bg-primary-subtle text-primary">
          <i class="fa-solid fa-pen-to-square"></i>
        </div>
        <h3>Manual Paper Generation</h3>
        <p>Create custom exam papers by manually selecting questions, units, and configuring marks. Full control over every aspect of your paper with intuitive interface.</p>
      </div>

      <!-- Feature 2 -->
      <div class="pm-feature-card-landing">
        <div class="pm-feature-icon-landing bg-success-subtle text-success">
          <i class="fa-solid fa-wand-magic-sparkles"></i>
        </div>
        <h3>Automatic Paper Generation</h3>
        <p>Let AI automatically select questions based on your criteria. Save time with intelligent question distribution and mark allocation algorithms.</p>
      </div>

      <!-- Feature 3 -->
      <div class="pm-feature-card-landing">
        <div class="pm-feature-icon-landing bg-info-subtle text-info">
          <i class="fa-solid fa-database"></i>
        </div>
        <h3>Question Bank Management</h3>
        <p>Organize and manage thousands of questions by class, subject, and unit. Easy search, filter, and categorization tools included for efficient management.</p>
      </div>

      <!-- Feature 4 -->
      <div class="pm-feature-card-landing">
        <div class="pm-feature-icon-landing bg-warning-subtle text-warning">
          <i class="fa-solid fa-floppy-disk"></i>
        </div>
        <h3>Saved Papers Library</h3>
        <p>Save generated papers for future use. Access your paper history anytime, reprint, or delete as needed. Never lose your work with cloud storage.</p>
      </div>

      <!-- Feature 5 -->
      <div class="pm-feature-card-landing">
        <div class="pm-feature-icon-landing bg-danger-subtle text-danger">
          <i class="fa-solid fa-shield-halved"></i>
        </div>
        <h3>Safe & Secure</h3>
        <p>Your data is protected. Only the right people can access it—teachers, school admins, and staff each see what they need.</p>
      </div>

      <!-- Feature 7 -->
      <div class="pm-feature-card-landing">
        <div class="pm-feature-icon-landing" style="background: linear-gradient(135deg, #14b8a615 0%, #0d948815 100%); color: #0d9488;">
          <i class="fa-solid fa-school"></i>
        </div>
        <h3>Works for Many Schools</h3>
        <p>Each school has its own question bank and papers. Admins can manage multiple schools from one place.</p>
      </div>

      <!-- Feature 8 -->
      <div class="pm-feature-card-landing">
        <div class="pm-feature-icon-landing bg-primary-subtle text-primary">
          <i class="fa-solid fa-mobile-screen-button"></i>
        </div>
        <h3>Mobile Friendly</h3>
        <p>Fully responsive design that works seamlessly on desktop, tablet, and mobile devices. Create papers on the go with our mobile-optimized interface.</p>
      </div>

      <!-- Feature 10 -->
      <div class="pm-feature-card-landing">
        <div class="pm-feature-icon-landing bg-info-subtle text-info">
          <i class="fa-solid fa-palette"></i>
        </div>
        <h3>Custom Branding</h3>
        <p>Add your school logo, name, and signature to generated papers. Maintain your institution's professional identity on every paper you create.</p>
      </div>

      <!-- Feature 11 -->
      <div class="pm-feature-card-landing">
        <div class="pm-feature-icon-landing bg-warning-subtle text-warning">
          <i class="fa-solid fa-print"></i>
        </div>
        <h3>Print Ready Format</h3>
        <p>Papers are formatted perfectly for printing. Clean layouts, proper spacing, and print-optimized CSS ensure professional output every time.</p>
      </div>

      <!-- Feature 12 -->
      <div class="pm-feature-card-landing">
        <div class="pm-feature-icon-landing" style="background: linear-gradient(135deg, #a855f715 0%, #9333ea15 100%); color: #9333ea;">
          <i class="fa-solid fa-user-shield"></i>
        </div>
        <h3>Simple Permissions</h3>
        <p>Teachers create papers, school admins manage the question bank, and admins oversee everything. Everyone sees only what they need.</p>
      </div>
    </div>
  </section>

  <!-- Benefits Section -->
  <section class="py-5">
    <div class="row">
      <div class="col-lg-6">
        <h2 class="pm-section-title-landing mb-4">Why Choose PaperMaker?</h2>
        <div class="pm-benefit-item">
          <div class="pm-benefit-icon bg-primary-subtle text-primary">
            <i class="fa-solid fa-clock"></i>
          </div>
          <div>
            <h4 class="h6 fw-bold mb-1">Save Time</h4>
            <p class="text-muted mb-0">Generate papers in minutes instead of hours. Automated question selection and formatting saves valuable time.</p>
          </div>
        </div>
        <div class="pm-benefit-item">
          <div class="pm-benefit-icon bg-success-subtle text-success">
            <i class="fa-solid fa-dollar-sign"></i>
          </div>
          <div>
            <h4 class="h6 fw-bold mb-1">Cost Effective</h4>
            <p class="text-muted mb-0">Reduce paper generation costs and eliminate the need for manual paper creation processes.</p>
          </div>
        </div>
        <div class="pm-benefit-item">
          <div class="pm-benefit-icon bg-info-subtle text-info">
            <i class="fa-solid fa-chart-line"></i>
          </div>
          <div>
            <h4 class="h6 fw-bold mb-1">Improved Quality</h4>
            <p class="text-muted mb-0">Consistent formatting and professional layouts ensure high-quality papers every time.</p>
          </div>
        </div>
        <div class="pm-benefit-item">
          <div class="pm-benefit-icon bg-warning-subtle text-warning">
            <i class="fa-solid fa-users"></i>
          </div>
          <div>
            <h4 class="h6 fw-bold mb-1">Collaborative</h4>
            <p class="text-muted mb-0">Multiple users can work together, share question banks, and manage papers collaboratively.</p>
          </div>
        </div>
      </div>
      <div class="col-lg-6">
        <h2 class="pm-section-title-landing mb-4">How It Works</h2>
        <div class="d-flex align-items-start gap-3 mb-4">
          <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; font-weight: 800; font-size: 1.25rem; flex-shrink: 0;">1</div>
          <div>
            <h4 class="h6 fw-bold mb-1">Register Your School</h4>
            <p class="text-muted mb-0">Sign up and create your school account. Set up your profile with logo and basic information.</p>
          </div>
        </div>
        <div class="d-flex align-items-start gap-3 mb-4">
          <div class="rounded-circle bg-success text-white d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; font-weight: 800; font-size: 1.25rem; flex-shrink: 0;">2</div>
          <div>
            <h4 class="h6 fw-bold mb-1">Organize Your Content</h4>
            <p class="text-muted mb-0">Set up classes, subjects, chapters, and build your question bank with organized questions.</p>
          </div>
        </div>
        <div class="d-flex align-items-start gap-3 mb-4">
          <div class="rounded-circle bg-info text-white d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; font-weight: 800; font-size: 1.25rem; flex-shrink: 0;">3</div>
          <div>
            <h4 class="h6 fw-bold mb-1">Generate Papers</h4>
            <p class="text-muted mb-0">Choose manual or automatic generation, configure your settings, and generate professional papers instantly.</p>
          </div>
        </div>
        <div class="d-flex align-items-start gap-3">
          <div class="rounded-circle bg-warning text-white d-flex align-items-center justify-content-center" style="width: 48px; height: 48px; font-weight: 800; font-size: 1.25rem; flex-shrink: 0;">4</div>
          <div>
            <h4 class="h6 fw-bold mb-1">Print & Save</h4>
            <p class="text-muted mb-0">Print your papers or save them for later use. Access your saved papers anytime from your library.</p>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- CTA Section -->
  <section class="pm-cta-section">
    <h2 class="pm-section-title-landing mb-3">Ready to Transform Your Paper Generation?</h2>
    <p class="pm-section-subtitle mb-4">Join thousands of schools already using PaperMaker to streamline their exam paper creation process.</p>
    <div class="d-flex flex-wrap gap-3 justify-content-center">
      <a class="btn btn-primary btn-lg px-5 py-3 fw-semibold" href="<?php echo e(base_url('login')); ?>" style="border-radius: 12px;">
        <i class="fa-solid fa-right-to-bracket me-2"></i>Get Started Now
      </a>
      <a class="btn btn-outline-primary btn-lg px-5 py-3 fw-semibold" href="<?php echo e(base_url('contact')); ?>" style="border-radius: 12px;">
        <i class="fa-solid fa-envelope me-2"></i>Contact Us
      </a>
    </div>
  </section>
</main>

<!-- Structured Data for SEO -->
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "SoftwareApplication",
  "name": "PaperMaker",
  "description": "Simple exam paper maker for schools. Create question banks, build papers, and print. Easy to use.",
  "url": "<?php echo e(base_url('')); ?>",
  "applicationCategory": "EducationalApplication",
  "operatingSystem": "Web",
  "offers": {
    "@type": "Offer",
    "price": "0",
    "priceCurrency": "USD"
  },
  "aggregateRating": {
    "@type": "AggregateRating",
    "ratingValue": "4.8",
    "ratingCount": "150"
  },
  "featureList": [
    "Manual Paper Generation",
    "Automatic Paper Generation",
    "Question Bank Management",
    "Saved Papers Library",
    "Works for many schools",
    "Simple permissions",
    "Print Ready Format",
    "Custom Branding",
    "Mobile Friendly Interface"
  ]
}
</script>

<!-- Modern Footer -->
<footer class="pm-landing-footer">
  <div class="pm-footer-inner">
    <div class="pm-footer-content">
      <!-- About Section -->
      <div class="pm-footer-section">
        <h4><i class="fa-solid fa-file-circle-check"></i>PaperMaker</h4>
        <p>
          Create exam papers the easy way. Built for schools and teachers.
        </p>
        <div class="pm-footer-social">
          <a href="#" aria-label="Facebook" title="Facebook"><i class="fa-brands fa-facebook-f"></i></a>
          <a href="#" aria-label="Twitter" title="Twitter"><i class="fa-brands fa-twitter"></i></a>
          <a href="#" aria-label="LinkedIn" title="LinkedIn"><i class="fa-brands fa-linkedin-in"></i></a>
          <a href="#" aria-label="GitHub" title="GitHub"><i class="fa-brands fa-github"></i></a>
        </div>
      </div>

      <!-- Quick Links -->
      <div class="pm-footer-section">
        <h4><i class="fa-solid fa-link"></i>Quick Links</h4>
        <ul class="pm-footer-links">
          <li><a href="<?php echo e(base_url('')); ?>"><i class="fa-solid fa-chevron-right"></i>Home</a></li>
          <li><a href="<?php echo e(base_url('about')); ?>"><i class="fa-solid fa-chevron-right"></i>About Us</a></li>
          <li><a href="<?php echo e(base_url('contact')); ?>"><i class="fa-solid fa-chevron-right"></i>Contact</a></li>
          <li><a href="<?php echo e(base_url('login')); ?>"><i class="fa-solid fa-chevron-right"></i>Login</a></li>
        </ul>
      </div>

      <!-- Features -->
      <div class="pm-footer-section">
        <h4><i class="fa-solid fa-star"></i>Features</h4>
        <ul class="pm-footer-links">
          <li><a href="#"><i class="fa-solid fa-chevron-right"></i>Paper Generation</a></li>
          <li><a href="#"><i class="fa-solid fa-chevron-right"></i>Question Bank</a></li>
          <li><a href="#"><i class="fa-solid fa-chevron-right"></i>Multi-School Support</a></li>
          <li><a href="#"><i class="fa-solid fa-chevron-right"></i>Cloud Storage</a></li>
        </ul>
      </div>

      <!-- Contact Info -->
      <div class="pm-footer-section">
        <h4><i class="fa-solid fa-envelope"></i>Get in Touch</h4>
        <div class="pm-footer-contact-item">
          <i class="fa-solid fa-envelope"></i>
          <div>
            <a href="mailto:support@papermaker.com">support@papermaker.com</a>
          </div>
        </div>
        <div class="pm-footer-contact-item">
          <i class="fa-solid fa-phone"></i>
          <div>
            <a href="tel:000">000</a>
          </div>
        </div>
        <div class="pm-footer-contact-item">
          <i class="fa-solid fa-location-dot"></i>
          <div>
            <span>000</span>
          </div>
        </div>
      </div>
    </div>

    <div class="pm-footer-bottom">
      <p>&copy; <?php echo date('Y'); ?> PaperMaker. All rights reserved.</p>
      <div class="pm-footer-bottom-links">
        <a href="#">Privacy Policy</a>
        <a href="#">Terms of Service</a>
        <a href="#">Cookie Policy</a>
      </div>
    </div>
  </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>


