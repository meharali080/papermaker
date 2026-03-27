<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_connect.php';

require_login();
$role = current_role() ?? '';
$school_id = current_school_id();

// Stats
$stats = [
  'total_questions' => 0,
  'generated_papers' => 0,
  'total_schools' => 0,
  'saved_papers' => 0,
  'recent_papers' => [],
];

try {
  if ($role === 'super_admin') {
    $stats['total_schools'] = (int)(db()->query("SELECT COUNT(*) AS c FROM schools")->fetch()['c'] ?? 0);
    $stats['generated_papers'] = (int)(db()->query("SELECT COUNT(*) AS c FROM paper_generations")->fetch()['c'] ?? 0);
    $stats['total_questions'] = (int)(db()->query("SELECT COUNT(*) AS c FROM questions")->fetch()['c'] ?? 0);
    $stats['saved_papers'] = (int)(db()->query("SELECT COUNT(*) AS c FROM saved_papers")->fetch()['c'] ?? 0);
    // Recent Activity should be visible only for super admin
    $stmt = db()->prepare("
      SELECT pg.created_at, c.class_name, sub.subject_name, u.name AS user_name
      FROM paper_generations pg
      LEFT JOIN classes c ON c.id = pg.class_id
      LEFT JOIN subjects sub ON sub.id = pg.subject_id
      JOIN users u ON u.id = pg.user_id
      ORDER BY pg.created_at DESC
      LIMIT 5
    ");
    $stmt->execute();
    $stats['recent_papers'] = $stmt->fetchAll();
  } else {
    if ($school_id !== null) {
      // Count accessible questions via banks
      $bankStmt = db()->prepare("SELECT question_bank_id FROM school_question_banks WHERE school_id = ?");
      $bankStmt->execute([$school_id]);
      $bankIds = array_map(fn($r) => (int)$r['question_bank_id'], $bankStmt->fetchAll());
      $bankIds = array_values(array_unique(array_filter($bankIds, fn($v) => $v > 0)));

      if ($bankIds) {
        $in = implode(',', array_fill(0, count($bankIds), '?'));
        $q = db()->prepare("SELECT COUNT(*) AS c FROM questions WHERE question_bank_id IN ($in)");
        $q->execute($bankIds);
        $stats['total_questions'] = (int)($q->fetch()['c'] ?? 0);
      }

      $p = db()->prepare("SELECT COUNT(*) AS c FROM paper_generations WHERE school_id = ?");
      $p->execute([$school_id]);
      $stats['generated_papers'] = (int)($p->fetch()['c'] ?? 0);
      
      $sp = db()->prepare("SELECT COUNT(*) AS c FROM saved_papers WHERE school_id = ?");
      $sp->execute([$school_id]);
      $stats['saved_papers'] = (int)($sp->fetch()['c'] ?? 0);
    }
  }
} catch (Throwable $e) {
  // ignore stats errors
}

// Unread contact queries (super_admin only: dashboard alert)
$contact_queries_unread = 0;
if ($role === 'super_admin') {
  try {
    $cq = db()->query("SELECT COUNT(*) AS c FROM contact_queries WHERE read_at IS NULL")->fetch();
    $contact_queries_unread = (int)($cq['c'] ?? 0);
  } catch (Throwable $e) {}
}

$school_name = 'PaperMaker';
$user_name = (string)($_SESSION['user']['name'] ?? 'User');
$valid_till = null;
if ($school_id !== null) {
  try {
    $s = db()->prepare("SELECT school_name FROM schools WHERE id = ? LIMIT 1");
    $s->execute([$school_id]);
    $row = $s->fetch();
    if ($row && !empty($row['school_name'])) $school_name = (string)$row['school_name'];
  } catch (Throwable $e) {}
}

// Get current time greeting
$hour = (int)date('H');
$greeting = 'Good Morning';
if ($hour >= 12 && $hour < 17) {
  $greeting = 'Good Afternoon';
} elseif ($hour >= 17) {
  $greeting = 'Good Evening';
}
?>

<style>
.pm-home-hero {
  background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
  border-radius: 12px;
  padding: 1rem 1.25rem;
  color: white;
  margin-bottom: 1.5rem;
  box-shadow: 0 4px 16px rgba(102, 126, 234, 0.25);
}

.pm-home-hero h1 {
  font-size: 1.25rem;
  font-weight: 700;
  margin-bottom: 0.15rem;
  letter-spacing: -0.01em;
}

.pm-home-hero p {
  font-size: 0.85rem;
  opacity: 0.95;
  margin-bottom: 0;
}

.pm-stat-card {
  background: white;
  border-radius: 10px;
  padding: 0.75rem 1rem;
  border: 1px solid #e5e7eb;
  transition: all 0.2s ease;
  height: 100%;
  box-shadow: 0 1px 2px rgba(0,0,0,0.06);
}

.pm-stat-card:hover {
  box-shadow: 0 2px 8px rgba(0,0,0,0.08);
}

.pm-stat-icon {
  width: 36px;
  height: 36px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1rem;
  margin-bottom: 0.5rem;
}

.pm-stat-value {
  font-size: 1.35rem;
  font-weight: 700;
  color: #111827;
  line-height: 1;
  margin-bottom: 0.15rem;
}

.pm-stat-label {
  font-size: 0.7rem;
  color: #6b7280;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.04em;
}

.pm-action-card {
  background: white;
  border-radius: 10px;
  padding: 0.875rem 1rem;
  border: 1px solid #e5e7eb;
  transition: all 0.2s ease;
  display: flex;
  align-items: center;
  gap: 0.75rem;
  text-decoration: none;
  color: inherit;
  box-shadow: 0 1px 2px rgba(0,0,0,0.06);
  height: 100%;
}

.pm-action-card:hover {
  border-color: #2563eb;
  box-shadow: 0 2px 8px rgba(37, 99, 235, 0.12);
  color: inherit;
}

.pm-action-icon {
  width: 40px;
  height: 40px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1.1rem;
  flex-shrink: 0;
}

.pm-action-card .pm-action-title { font-size: 0.9rem; font-weight: 600; margin: 0; flex: 1; }
.pm-action-card .pm-action-arrow { font-size: 0.8rem; color: #9ca3af; }
.pm-action-card:hover .pm-action-arrow { color: #2563eb; }

.pm-section-title {
  font-size: 1.5rem;
  font-weight: 800;
  color: #111827;
  margin-bottom: 1.5rem;
  letter-spacing: -0.01em;
}

.pm-recent-item {
  padding: 1rem;
  border-radius: 12px;
  border: 1px solid #e5e7eb;
  background: white;
  margin-bottom: 0.75rem;
  transition: all 0.2s ease;
}

.pm-recent-item:hover {
  border-color: #2563eb;
  background: #f9fafb;
}

.pm-feature-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
  gap: 1.5rem;
}

.pm-feature-card {
  background: white;
  border-radius: 20px;
  padding: 2rem;
  border: 1px solid #e5e7eb;
  transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
  position: relative;
  overflow: hidden;
  box-shadow: 0 1px 3px rgba(0,0,0,0.1);
}

.pm-feature-card::before {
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

.pm-feature-card:hover {
  transform: translateY(-8px);
  box-shadow: 0 12px 32px rgba(0,0,0,0.15);
  border-color: #2563eb;
}

.pm-feature-card:hover::before {
  transform: scaleX(1);
}

.pm-feature-icon-wrapper {
  width: 72px;
  height: 72px;
  border-radius: 18px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 2rem;
  margin-bottom: 1.5rem;
  position: relative;
  transition: all 0.3s ease;
}

.pm-feature-card:hover .pm-feature-icon-wrapper {
  transform: scale(1.1) rotate(5deg);
}

.pm-feature-icon-wrapper i {
  position: relative;
  z-index: 2;
}

.pm-feature-card h4 {
  font-size: 1.25rem;
  font-weight: 800;
  color: #111827;
  margin-bottom: 0.75rem;
  letter-spacing: -0.01em;
}

.pm-feature-card p {
  color: #6b7280;
  line-height: 1.6;
  margin-bottom: 1rem;
  font-size: 0.95rem;
}

.pm-feature-badge {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.5rem 1rem;
  border-radius: 20px;
  font-size: 0.875rem;
  font-weight: 600;
  margin-top: 0.5rem;
}

.pm-feature-primary { background: linear-gradient(135deg, #667eea15 0%, #764ba215 100%); }
.pm-feature-primary .pm-feature-icon-wrapper { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; }

.pm-feature-success { background: linear-gradient(135deg, #10b98115 0%, #05966915 100%); }
.pm-feature-success .pm-feature-icon-wrapper { background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: white; }

.pm-feature-info { background: linear-gradient(135deg, #3b82f615 0%, #2563eb15 100%); }
.pm-feature-info .pm-feature-icon-wrapper { background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%); color: white; }

.pm-feature-warning { background: linear-gradient(135deg, #f59e0b15 0%, #d9770615 100%); }
.pm-feature-warning .pm-feature-icon-wrapper { background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); color: white; }

.pm-feature-danger { background: linear-gradient(135deg, #ef444415 0%, #dc262615 100%); }
.pm-feature-danger .pm-feature-icon-wrapper { background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); color: white; }

.pm-feature-purple { background: linear-gradient(135deg, #a855f715 0%, #9333ea15 100%); }
.pm-feature-purple .pm-feature-icon-wrapper { background: linear-gradient(135deg, #a855f7 0%, #9333ea 100%); color: white; }

.pm-feature-teal { background: linear-gradient(135deg, #14b8a615 0%, #0d948815 100%); }
.pm-feature-teal .pm-feature-icon-wrapper { background: linear-gradient(135deg, #14b8a6 0%, #0d9488 100%); color: white; }

.bg-purple-subtle { background-color: #f3e8ff !important; }
.text-purple { color: #9333ea !important; }
.bg-teal-subtle { background-color: #ccfbf1 !important; }
.text-teal { color: #0d9488 !important; }

@media (max-width: 768px) {
  .pm-home-hero {
    padding: 0.875rem 1rem;
  }
  .pm-home-hero h1 {
    font-size: 1.1rem;
  }
  .pm-home-hero p {
    font-size: 0.8rem;
  }
  .pm-feature-grid {
    grid-template-columns: 1fr;
  }
}
</style>

<section>
  <!-- Hero Section (short) -->
  <div class="pm-home-hero">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
      <div>
        <h1><?php echo e($greeting); ?>, <?php echo e($user_name); ?></h1>
        <p><?php echo $role === 'super_admin' ? 'Admin' : e($school_name); ?> · <?php echo date('M j, Y'); ?> <?php echo date('g:i A'); ?></p>
      </div>
    </div>
  </div>

  <?php if ($role === 'super_admin' && $contact_queries_unread > 0): ?>
  <div class="alert alert-warning d-flex align-items-center mb-3" role="alert">
    <i class="fa-solid fa-envelope-open-text me-2 fa-lg"></i>
    <div class="flex-grow-1">
      <strong>Contact queries:</strong> You have <?php echo (int)$contact_queries_unread; ?> unread message<?php echo $contact_queries_unread === 1 ? '' : 's'; ?> from the contact page.
    </div>
    <a href="<?php echo e(base_url('admin/contact-queries')); ?>" class="btn btn-sm btn-warning pm-nav" data-page="contact_queries_demo">View</a>
  </div>
  <?php endif; ?>

  <!-- Stats Cards -->
  <div class="row g-2 mb-3">
    <div class="col-md-3 col-sm-6">
      <div class="pm-stat-card">
        <div class="pm-stat-icon bg-primary-subtle text-primary">
          <i class="fa-solid fa-book-open"></i>
        </div>
        <div class="pm-stat-value"><?php echo number_format((int)$stats['total_questions']); ?></div>
        <div class="pm-stat-label">Total Questions</div>
      </div>
    </div>
    <div class="col-md-3 col-sm-6">
      <div class="pm-stat-card">
        <div class="pm-stat-icon bg-success-subtle text-success">
          <i class="fa-solid fa-file-lines"></i>
        </div>
        <div class="pm-stat-value"><?php echo number_format((int)$stats['generated_papers']); ?></div>
        <div class="pm-stat-label">Generated Papers</div>
      </div>
    </div>
    <div class="col-md-3 col-sm-6">
      <div class="pm-stat-card">
        <div class="pm-stat-icon bg-info-subtle text-info">
          <i class="fa-solid fa-floppy-disk"></i>
        </div>
        <div class="pm-stat-value"><?php echo number_format((int)$stats['saved_papers']); ?></div>
        <div class="pm-stat-label">Saved Papers</div>
      </div>
    </div>
    <div class="col-md-3 col-sm-6">
      <div class="pm-stat-card">
        <div class="pm-stat-icon bg-warning-subtle text-warning">
          <?php if ($role === 'super_admin'): ?>
            <i class="fa-solid fa-school"></i>
          <?php else: ?>
            <i class="fa-solid fa-chart-line"></i>
          <?php endif; ?>
        </div>
        <div class="pm-stat-value">
          <?php if ($role === 'super_admin'): ?>
            <?php echo number_format((int)$stats['total_schools']); ?>
          <?php else: ?>
            <?php echo date('F j'); ?>
          <?php endif; ?>
        </div>
        <div class="pm-stat-label">
          <?php echo $role === 'super_admin' ? 'Total Schools' : 'Today'; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Quick Actions -->
  <div class="mb-4">
    <h2 class="pm-section-title" style="font-size: 1.1rem; margin-bottom: 0.75rem;">
      <i class="fa-solid fa-bolt text-primary me-2"></i>Quick Actions
    </h2>
    <div class="row g-2">
      <?php if ($role === 'super_admin'): ?>
        <div class="col-sm-6 col-md-4">
          <a class="pm-action-card pm-nav" href="<?php echo e(base_url('admin/papers/manual')); ?>" data-page="admin_manual_paper">
            <div class="pm-action-icon bg-primary-subtle text-primary">
              <i class="fa-solid fa-pen-to-square"></i>
            </div>
            <span class="pm-action-title">Generate Papers</span>
            <i class="fa-solid fa-chevron-right pm-action-arrow"></i>
          </a>
        </div>
      <?php else: ?>
        <div class="col-sm-6 col-md-4">
          <a class="pm-action-card pm-nav" href="<?php echo e(base_url($role === 'teacher' ? 'teacher/manual-paper' : 'school/manual-paper')); ?>" data-page="manual_paper">
            <div class="pm-action-icon bg-primary-subtle text-primary">
              <i class="fa-solid fa-pen-to-square"></i>
            </div>
            <span class="pm-action-title">Manual Paper</span>
            <i class="fa-solid fa-chevron-right pm-action-arrow"></i>
          </a>
        </div>
        <div class="col-sm-6 col-md-4">
          <a class="pm-action-card pm-nav" href="<?php echo e(base_url($role === 'teacher' ? 'teacher/automatic-paper' : 'school/automatic-paper')); ?>" data-page="automatic_paper">
            <div class="pm-action-icon bg-success-subtle text-success">
              <i class="fa-solid fa-wand-magic-sparkles"></i>
            </div>
            <span class="pm-action-title">Automatic Paper</span>
            <i class="fa-solid fa-chevron-right pm-action-arrow"></i>
          </a>
        </div>
      <?php endif; ?>
      <div class="col-sm-6 col-md-4">
        <a class="pm-action-card pm-nav" href="<?php echo e(base_url('app.php?page=saved_papers')); ?>" data-page="saved_papers">
          <div class="pm-action-icon bg-info-subtle text-info">
            <i class="fa-solid fa-file-circle-check"></i>
          </div>
          <span class="pm-action-title">Saved Papers</span>
          <i class="fa-solid fa-chevron-right pm-action-arrow"></i>
        </a>
      </div>
      <?php if ($role === 'school_admin'): ?>
        <div class="col-sm-6 col-md-4">
          <a class="pm-action-card pm-nav" href="<?php echo e(base_url('app.php?page=question_bank_demo')); ?>" data-page="question_bank_demo">
            <div class="pm-action-icon bg-warning-subtle text-warning">
              <i class="fa-solid fa-database"></i>
            </div>
            <span class="pm-action-title">Question Bank</span>
            <i class="fa-solid fa-chevron-right pm-action-arrow"></i>
          </a>
        </div>
      <?php elseif ($role === 'teacher'): ?>
        <div class="col-sm-6 col-md-4">
          <a class="pm-action-card pm-nav" href="<?php echo e(base_url('app.php?page=my_question_bank_demo')); ?>" data-page="my_question_bank_demo">
            <div class="pm-action-icon bg-warning-subtle text-warning">
              <i class="fa-solid fa-folder-open"></i>
            </div>
            <span class="pm-action-title">My Question Bank</span>
            <i class="fa-solid fa-chevron-right pm-action-arrow"></i>
          </a>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Recent Activity (super admin only) -->
  <?php if ($role === 'super_admin' && !empty($stats['recent_papers'])): ?>
    <div class="mb-4">
      <h2 class="pm-section-title">
        <i class="fa-solid fa-clock-rotate-left text-primary me-2"></i>Recent Activity
      </h2>
      <div class="card pm-card">
        <div class="card-body">
          <?php foreach ($stats['recent_papers'] as $paper): ?>
            <div class="pm-recent-item">
              <div class="d-flex justify-content-between align-items-center">
                <div>
                  <div class="fw-semibold mb-1">
                    <?php echo e((string)($paper['class_name'] ?? 'N/A')); ?>
                    <?php if (!empty($paper['subject_name'])): ?>
                      / <?php echo e((string)$paper['subject_name']); ?>
                    <?php endif; ?>
                  </div>
                  <div class="text-muted small">
                    <i class="fa-solid fa-user me-1"></i><?php echo e((string)($paper['user_name'] ?? 'Unknown')); ?>
                  </div>
                </div>
                <div class="text-end">
                  <div class="text-muted small">
                    <?php
                      $created = (string)$paper['created_at'];
                      if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $created, $m)) {
                        echo date('M j, Y', strtotime($m[1]));
                      } else {
                        echo e($created);
                      }
                    ?>
                  </div>
                  <div class="badge bg-primary-subtle text-primary mt-1">
                    <i class="fa-solid fa-file-lines me-1"></i>Paper Generated
                  </div>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <!-- System Info -->
  <div class="card pm-card">
    <div class="card-body">
      <div class="row align-items-center">
        <div class="col-md-8">
          <h3 class="h5 fw-bold mb-2">
            <i class="fa-solid fa-info-circle text-primary me-2"></i>System Information
          </h3>
          <div class="row g-3">
            <div class="col-sm-6">
              <div class="text-muted small">Account Status</div>
              <div class="fw-semibold">
                <span class="badge bg-success">Active</span>
              </div>
            </div>
            <?php if ($valid_till): ?>
              <div class="col-sm-6">
                <div class="text-muted small">Valid Till</div>
                <div class="fw-semibold"><?php echo e($valid_till); ?></div>
              </div>
            <?php endif; ?>
            <?php if ($role === 'super_admin'): ?>
              <div class="col-sm-6">
                <div class="text-muted small">Total Schools</div>
                <div class="fw-semibold"><?php echo number_format((int)$stats['total_schools']); ?></div>
              </div>
            <?php endif; ?>
            <div class="col-sm-6">
              <div class="text-muted small">Role</div>
              <div class="fw-semibold">
                <span class="badge bg-primary"><?php echo e(ucfirst(str_replace('_', ' ', $role))); ?></span>
              </div>
            </div>
          </div>
        </div>
        <div class="col-md-4 text-center text-md-end mt-3 mt-md-0">
          <div class="text-muted small mb-2">Need Help?</div>
          <a href="<?php echo e(base_url('contact')); ?>" class="btn btn-outline-primary">
            <i class="fa-solid fa-life-ring me-2"></i>Contact Support
          </a>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Structured Data for SEO -->
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "WebApplication",
  "name": "PaperMaker",
  "description": "Automated paper generation system for educational institutions. Generate exam papers, manage question banks, and streamline your educational workflow.",
  "url": "<?php echo e(base_url('')); ?>",
  "applicationCategory": "EducationalApplication",
  "operatingSystem": "Web",
  "offers": {
    "@type": "Offer",
    "price": "0",
    "priceCurrency": "USD"
  },
  "featureList": [
    "Manual Paper Generation",
    "Automatic Paper Generation",
    "Question Bank Management",
    "Saved Papers Library",
    "Multi-School Support",
    "Cloud-Based Storage"
  ]
}
</script>


