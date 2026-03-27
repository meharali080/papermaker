<?php
declare(strict_types=1);

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';

if (!is_logged_in()) {
    return;
}

$role = current_role() ?? '';
$school_id = current_school_id();

// Module definitions (used for school-admin/teacher sidebar driven by permissions)
// App shell routes (SPA-style). Fallback links are kept for older pages.
$isAppShell = defined('PM_APP_SHELL') && PM_APP_SHELL === true;
$currentPage = defined('PM_CURRENT_PAGE') ? (string)PM_CURRENT_PAGE : '';
$appLink = function(string $page): string {
    return base_url('app.php?page=' . urlencode($page));
};

$prettyLink = function(string $page) use ($role): string {
    // Pretty URLs (served by .htaccess). Fallback is app.php?page=...
    if ($page === 'home') {
        if ($role === 'super_admin') return base_url('admin/dashboard');
        if ($role === 'teacher') return base_url('teacher');
        return base_url('school');
    }
    if ($page === 'schools_register') return base_url('admin/schoolRegister');
    if ($page === 'contact_queries_demo') return base_url('admin/contact-queries');
    if ($page === 'global_question_bank_demo') return base_url('admin/global-question-bank');
    if ($page === 'news_alerts_demo') return base_url('admin/news-alerts');
    if ($page === 'stats_demo') return base_url('admin/revenue-stats');
    if ($page === 'manage_units_questions') return base_url('admin/manage-units-questions');
    if ($page === 'classes_subjects_demo') {
        return $role === 'super_admin'
            ? base_url('admin/classes-and-subjects')
            : base_url('school/classes-and-subjects');
    }
    if ($page === 'paper_generator_demo') return base_url('teacher/paper-generator');
    if ($page === 'my_question_bank_demo') return base_url('teacher/my-question-bank');
    if ($page === 'question_bank_demo') return base_url('school/question-bank');
    if ($page === 'manual_paper') return $role === 'teacher' ? base_url('teacher/manual-paper') : base_url('school/manual-paper');
    if ($page === 'automatic_paper') return $role === 'teacher' ? base_url('teacher/automatic-paper') : base_url('school/automatic-paper');
    if ($page === 'paper_history') return $role === 'teacher' ? base_url('teacher/papers/history') : base_url('school/papers/history');
    if ($page === 'saved_papers') {
        if ($role === 'super_admin') return base_url('admin/papers/saved');
        return $role === 'teacher'
            ? base_url('teacher/papers/saved')
            : base_url('school/papers/saved');
    }
    if ($page === 'paper_pattern') return $role === 'teacher' ? base_url('teacher/papers/pattern') : base_url('school/papers/pattern');
    if ($page === 'paper_format') return $role === 'teacher' ? base_url('teacher/papers/format') : base_url('school/papers/format');
    if ($page === 'admin_manual_paper') return base_url('admin/papers/manual');
    if ($page === 'admin_automatic_paper') return base_url('admin/papers/automatic');
    if ($page === 'admin_generate_paper') return base_url('admin/papers/generate');
    if ($page === 'admin_paper_history') return base_url('admin/papers/history');
    if ($page === 'org_profile_demo') return base_url('app.php?page=org_profile_demo');
    if ($page === 'support_contact') {
        return $role === 'teacher'
            ? base_url('teacher/contact-support')
            : base_url('school/contact-support');
    }
    // Fallback: use explicit query param for home
    return base_url('app.php?page=home');
};

$moduleRoutes = [
    'question_bank' => [
        'label' => 'Question Bank',
        'icon' => 'fa-solid fa-database',
        'href'  => $isAppShell ? $prettyLink('question_bank_demo') : base_url('school/question_bank.php'),
    ],
    'my_question_bank' => [
        'label' => 'My Question Bank',
        'icon' => 'fa-solid fa-folder-open',
        'href'  => $isAppShell ? $prettyLink('my_question_bank_demo') : base_url('teacher/my_questions.php'),
    ],
    'saved_papers' => [
        'label' => 'Saved Papers',
        'icon' => 'fa-solid fa-file-circle-check',
        'href'  => $isAppShell ? $prettyLink('saved_papers') : base_url('school/papers/saved.php'),
    ],
    'classes_subjects' => [
        'label' => 'Classes & Subjects',
        'icon' => 'fa-solid fa-diagram-project',
        'href'  => $isAppShell ? $prettyLink('classes_subjects_demo') : base_url('school/classes_subjects.php'),
    ],
    'org_profile' => [
        'label' => 'Organization Profile',
        'icon' => 'fa-solid fa-id-card',
        'href'  => $isAppShell ? $prettyLink('org_profile_demo') : base_url('school/profile.php'),
    ],
];

// Super Admin fixed sidebar
// Unread contact queries count for super_admin (sidebar badge)
$contact_queries_unread = 0;
if ($role === 'super_admin') {
    try {
        $r = db()->query("SELECT COUNT(*) AS c FROM contact_queries WHERE read_at IS NULL")->fetch();
        $contact_queries_unread = (int)($r['c'] ?? 0);
    } catch (Throwable $e) {}
}

$superAdminItems = [
    ['page' => 'schools_register', 'label' => 'Schools Register', 'icon' => 'fa-solid fa-school', 'href' => $isAppShell ? $prettyLink('schools_register') : base_url('admin/school_register.php')],
    ['page' => 'contact_queries_demo', 'label' => 'Contact Queries', 'icon' => 'fa-solid fa-envelope-open-text', 'href' => $isAppShell ? $prettyLink('contact_queries_demo') : base_url('admin/contact_queries.php'), 'badge' => $contact_queries_unread],
    ['page' => 'classes_subjects_demo', 'label' => 'Classes & Subjects', 'icon' => 'fa-solid fa-diagram-project', 'href' => $isAppShell ? $prettyLink('classes_subjects_demo') : base_url('admin/classes_subjects.php')],
    ['page' => 'manage_units_questions', 'label' => 'Manage Units & Questions', 'icon' => 'fa-solid fa-list-check', 'href' => $isAppShell ? $prettyLink('manage_units_questions') : base_url('admin/manage_units_questions.php')],
    ['page' => 'global_question_bank_demo', 'label' => 'Global Question Bank', 'icon' => 'fa-solid fa-globe', 'href' => $isAppShell ? $prettyLink('global_question_bank_demo') : base_url('admin/global_question_bank.php')],
    ['page' => 'news_alerts_demo', 'label' => 'News Alerts', 'icon' => 'fa-solid fa-bullhorn', 'href' => $isAppShell ? $prettyLink('news_alerts_demo') : base_url('admin/news_alerts.php')],
    ['page' => 'stats_demo', 'label' => 'Revenue / Stats', 'icon' => 'fa-solid fa-chart-line', 'href' => $isAppShell ? $prettyLink('stats_demo') : base_url('admin/stats.php')],
    ['page' => 'saved_papers', 'label' => 'Saved Papers', 'icon' => 'fa-solid fa-file-circle-check', 'href' => $isAppShell ? $prettyLink('saved_papers') : base_url('admin/papers/saved.php')],
];

$items = [];

if ($role === 'super_admin') {
    $items = $superAdminItems;
} else {
    // School-scoped items: filter by permissions table AND role.
    // Permission behavior:
    // - If a permission key exists with allowed=0 => hide it
    // - If a permission key is missing => allow by default (important for older schools when new keys are added)
    $allowed = [];
    if ($school_id !== null) {
        $stmt = db()->prepare("SELECT module_key, allowed FROM permissions WHERE school_id = ?");
        $stmt->execute([$school_id]);
        foreach ($stmt->fetchAll() as $row) {
            $allowed[(string)$row['module_key']] = ((int)$row['allowed'] === 1);
        }
    }

    // Role filters:
    // - school_admin: sees school management tabs (controlled by permissions)
    // - teacher: sees papers generator + my question bank (controlled by permissions)
    if ($role === 'teacher') {
        $wanted = ['my_question_bank', 'saved_papers']; // papers generator is a separate group
    } else { // school_admin
        $wanted = ['classes_subjects', 'org_profile', 'question_bank', 'saved_papers'];
    }

    foreach ($wanted as $key) {
        if (!empty($allowed) && array_key_exists($key, $allowed) && $allowed[$key] === false) {
            continue;
        }
        if (isset($moduleRoutes[$key])) {
            $items[] = $moduleRoutes[$key];
        }
    }
}

?>

<nav class="pm-sb no-print" aria-label="Sidebar">
  <div class="pm-sb-body">
    <?php
      $dashHref = $isAppShell ? $prettyLink('home') : base_url('dashboard.php');
      $dashActive = $currentPage === 'home';
    ?>
    <a class="pm-sb-item pm-nav <?php echo $dashActive ? 'active' : ''; ?>" href="<?php echo e($dashHref); ?>" data-page="home">
      <span class="pm-sb-ico"><i class="fa-solid fa-border-all"></i></span>
      <span class="pm-sb-label">Dashboard</span>
    </a>

    <div class="pm-sb-divider"></div>

    <?php if ($role === 'super_admin'): ?>
      <?php foreach ($superAdminItems as $idx => $it): ?>
        <?php
          $pageKey = (string)($it['page'] ?? '');
          $active = $pageKey !== '' && $currentPage === $pageKey;
        ?>
        <a class="pm-sb-item pm-nav <?php echo $active ? 'active' : ''; ?>" href="<?php echo e((string)$it['href']); ?>" data-page="<?php echo e($pageKey); ?>">
          <span class="pm-sb-ico"><i class="<?php echo e((string)$it['icon']); ?>"></i></span>
          <span class="pm-sb-label"><?php echo e((string)$it['label']); ?></span>
          <?php if (!empty($it['badge']) && (int)$it['badge'] > 0): ?>
            <span class="badge bg-danger rounded-pill ms-auto"><?php echo (int)$it['badge']; ?></span>
          <?php endif; ?>
        </a>
      <?php endforeach; ?>

      <?php
        $adminPapersActive = in_array($currentPage, ['admin_manual_paper','admin_automatic_paper','admin_paper_history','paper_pattern','paper_format'], true);
      ?>
      <div class="pm-sb-divider"></div>
      <div class="pm-sb-group-wrap <?php echo $adminPapersActive ? 'open' : ''; ?>" data-group="admin_papers">
        <button class="pm-sb-item pm-sb-group-toggle" type="button" data-toggle-group="admin_papers" aria-expanded="<?php echo $adminPapersActive ? 'true' : 'false'; ?>">
          <span class="pm-sb-ico"><i class="fa-regular fa-file-lines"></i></span>
          <span class="pm-sb-label">Papers Generator</span>
          <span class="pm-sb-caret"><i class="fa-solid fa-chevron-down"></i></span>
        </button>
        <div class="pm-sb-group" id="pmGroup_admin_papers">
          <a class="pm-nav <?php echo $currentPage==='admin_manual_paper'?'active':''; ?>" href="<?php echo e($prettyLink('admin_manual_paper')); ?>" data-page="admin_manual_paper">
            Manual Paper Generate
          </a>
          <a class="pm-nav <?php echo $currentPage==='admin_automatic_paper'?'active':''; ?>" href="<?php echo e($prettyLink('admin_automatic_paper')); ?>" data-page="admin_automatic_paper">
            Automatic Paper Generate
          </a>
          <a class="pm-nav <?php echo $currentPage==='admin_paper_history'?'active':''; ?>" href="<?php echo e($prettyLink('admin_paper_history')); ?>" data-page="admin_paper_history">
            Generated Paper History
          </a>
          <a class="pm-nav <?php echo $currentPage==='paper_pattern'?'active':''; ?>" href="<?php echo e($prettyLink('paper_pattern')); ?>" data-page="paper_pattern">
            Paper Pattern
          </a>
          <a class="pm-nav <?php echo $currentPage==='paper_format'?'active':''; ?>" href="<?php echo e($prettyLink('paper_format')); ?>" data-page="paper_format">
            Paper Format Elements
          </a>
        </div>
      </div>
    <?php else: ?>
      <?php
        // Render non-group items except paper generator (we'll show it as a dropdown group)
        $plain = [];
        foreach ($items as $it) {
            if (($it['label'] ?? '') === 'Paper Generator') { continue; }
            $plain[] = $it;
        }
      ?>
      <?php foreach ($plain as $it): ?>
        <?php
          $pageKey = '';
          if (($it['label'] ?? '') === 'Classes & Subjects')   $pageKey = 'classes_subjects_demo';
          if (($it['label'] ?? '') === 'Question Bank')        $pageKey = 'question_bank_demo';
          if (($it['label'] ?? '') === 'Organization Profile') $pageKey = 'org_profile_demo';
          if (($it['label'] ?? '') === 'My Question Bank')     $pageKey = 'my_question_bank_demo';
          $active = $pageKey !== '' && $currentPage === $pageKey;
        ?>
        <a class="pm-sb-item pm-nav <?php echo $active ? 'active' : ''; ?>" href="<?php echo e((string)$it['href']); ?>" <?php echo $pageKey !== '' ? 'data-page="'.e($pageKey).'"' : ''; ?>>
          <span class="pm-sb-ico"><i class="<?php echo e((string)$it['icon']); ?>"></i></span>
          <span class="pm-sb-label"><?php echo e((string)$it['label']); ?></span>
        </a>
      <?php endforeach; ?>

      <?php
        // Always show Contact Support for logged-in non-super-admins
        $supportActive = ($currentPage === 'support_contact');
        $supportHref = $isAppShell ? $prettyLink('support_contact') : base_url('app.php?page=support_contact');
      ?>
      <a class="pm-sb-item pm-nav <?php echo $supportActive ? 'active' : ''; ?>" href="<?php echo e($supportHref); ?>" data-page="support_contact">
        <span class="pm-sb-ico"><i class="fa-solid fa-envelope"></i></span>
        <span class="pm-sb-label">Contact Support</span>
      </a>

      <?php
        // Papers Generator submenus are permission controlled:
        // paper_manual, paper_automatic, paper_history, paper_pattern, paper_format
        $paperKeys = ['paper_manual','paper_automatic','paper_history','paper_pattern','paper_format'];
        $canPaper = false;
        foreach ($paperKeys as $k) {
            if (empty($allowed) || !array_key_exists($k, $allowed) || $allowed[$k] === true) { $canPaper = true; break; }
        }
      ?>
      <?php if ($canPaper): ?>
        <?php $paperActive = in_array($currentPage, ['manual_paper','automatic_paper','paper_history','paper_pattern','paper_format'], true); ?>
        <div class="pm-sb-group-wrap <?php echo $paperActive ? 'open' : ''; ?>" data-group="papers">
          <button class="pm-sb-item pm-sb-group-toggle" type="button" data-toggle-group="papers" aria-expanded="<?php echo $paperActive ? 'true' : 'false'; ?>">
            <span class="pm-sb-ico"><i class="fa-regular fa-file-lines"></i></span>
            <span class="pm-sb-label">Papers Generator</span>
            <span class="pm-sb-caret"><i class="fa-solid fa-chevron-down"></i></span>
          </button>
          <div class="pm-sb-group" id="pmGroup_papers">
            <?php if (empty($allowed) || !array_key_exists('paper_manual', $allowed) || $allowed['paper_manual'] === true): ?>
              <a class="pm-nav <?php echo $currentPage==='manual_paper'?'active':''; ?>" href="<?php echo e($prettyLink('manual_paper')); ?>" data-page="manual_paper">
                Manual Paper Generate
              </a>
            <?php endif; ?>
            <?php if (empty($allowed) || !array_key_exists('paper_automatic', $allowed) || $allowed['paper_automatic'] === true): ?>
              <a class="pm-nav <?php echo $currentPage==='automatic_paper'?'active':''; ?>" href="<?php echo e($prettyLink('automatic_paper')); ?>" data-page="automatic_paper">
                Automatic Paper Generate
              </a>
            <?php endif; ?>
            <?php if (empty($allowed) || !array_key_exists('paper_history', $allowed) || $allowed['paper_history'] === true): ?>
              <a class="pm-nav <?php echo $currentPage==='paper_history'?'active':''; ?>" href="<?php echo e($prettyLink('paper_history')); ?>" data-page="paper_history">
                Generated Paper History
              </a>
            <?php endif; ?>
            <?php if (empty($allowed) || !array_key_exists('paper_pattern', $allowed) || $allowed['paper_pattern'] === true): ?>
              <a class="pm-nav <?php echo $currentPage==='paper_pattern'?'active':''; ?>" href="<?php echo e($prettyLink('paper_pattern')); ?>" data-page="paper_pattern">
                Paper Pattern
              </a>
            <?php endif; ?>
            <?php if (empty($allowed) || !array_key_exists('paper_format', $allowed) || $allowed['paper_format'] === true): ?>
              <a class="pm-nav <?php echo $currentPage==='paper_format'?'active':''; ?>" href="<?php echo e($prettyLink('paper_format')); ?>" data-page="paper_format">
                Paper Format Elements
              </a>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</nav>
