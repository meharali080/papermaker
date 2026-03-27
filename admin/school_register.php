<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_role(['super_admin']);

$page_title = 'Schools Register - PaperMaker';
$meta_description = 'Super Admin school registration, status control, and module permissions.';

// When called via AJAX from the app shell, mark this as partial so we only render inner markup.
if (!defined('PM_PARTIAL') && isset($_SERVER['HTTP_X_PM_PARTIAL']) && $_SERVER['HTTP_X_PM_PARTIAL'] === '1') {
    define('PM_PARTIAL', true);
}

// Helpers
function pm_random_password(int $bytes = 9): string
{
    // ~12 chars URL-safe
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

function pm_save_upload(array $file, string $targetDir, array $allowedExts): ?string
{
    if (empty($file) || !isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return null;
    }

    $original = (string)($file['name'] ?? '');
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if ($ext === '' || !in_array($ext, $allowedExts, true)) {
        return null;
    }

    $safeName = bin2hex(random_bytes(8)) . '.' . $ext;
    $targetDir = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR;

    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0775, true);
    }

    $targetPath = $targetDir . $safeName;
    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        return null;
    }

    // Return web-relative path (relative, cPanel-friendly)
    $webPath = str_replace('\\', '/', $targetPath);
    $webPath = preg_replace('#^.*?/papermaker/#', '', $webPath) ?? $webPath;
    // In case the regex fails, fallback to relative from project root:
    if (strpos($webPath, 'uploads/') === false) {
        // Try to just return uploads/... path
        $pos = strpos(str_replace('\\', '/', $targetPath), '/uploads/');
        if ($pos !== false) {
            $webPath = ltrim(substr(str_replace('\\', '/', $targetPath), $pos + 1), '/');
        }
    }
    return $webPath;
}

function pm_seed_school_permissions(int $school_id): void
{
    // School-side sidebar permissions (Super Admin controls what schools see in LEFT sidebar)
    // Top-level: classes_subjects, question_bank, org_profile, my_question_bank
    // Papers Generator (submenu): paper_manual, paper_automatic, paper_history, paper_pattern, paper_format
    $defaultModules = [
        'classes_subjects',
        'question_bank',
        'org_profile',
        'my_question_bank',
        'paper_manual',
        'paper_automatic',
        'paper_history',
        'paper_pattern',
        'paper_format',
    ];

    $ins = db()->prepare("INSERT IGNORE INTO permissions (school_id, module_key, allowed) VALUES (?,?,1)");
    foreach ($defaultModules as $m) {
        $ins->execute([$school_id, $m]);
    }
}

function pm_ensure_global_question_bank(int $created_by_user_id): int
{
    $stmt = db()->prepare("SELECT id FROM question_banks WHERE scope='global' ORDER BY id ASC LIMIT 1");
    $stmt->execute();
    $row = $stmt->fetch();
    if ($row) {
        return (int)$row['id'];
    }
    db()->prepare("INSERT INTO question_banks (name, scope, owner_school_id, created_by_user_id) VALUES (?,?,NULL,?)")
        ->execute(['Global Question Bank', 'global', $created_by_user_id]);
    return (int)db()->lastInsertId();
}

function pm_link_school_to_bank(int $school_id, int $bank_id): void
{
    db()->prepare("INSERT IGNORE INTO school_question_banks (school_id, question_bank_id) VALUES (?,?)")
        ->execute([$school_id, $bank_id]);
}

$flash = '';
$error = '';
$generated_admin_password = '';

$action = (string)($_POST['action'] ?? '');

// Form defaults
$form = [
    'school_name' => '',
    'description' => '',
    'phone' => '',
    'city' => '',
    'address' => '',
    'country' => '',
    'principal_name' => '',
    'principal_email' => '',
    'status' => 'active',
    'admin_username' => '',
    'admin_password' => '',
    // Only used on update to change existing admin password
    'admin_password_edit' => '',
];

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!csrf_verify($token)) {
        $error = 'Invalid session token. Please refresh and try again.';
    } elseif ($action === 'create' || $action === 'update') {
        foreach ($form as $k => $v) {
            $form[$k] = trim((string)($_POST[$k] ?? ''));
        }

        // Banks selected to share (create only)
        $shared_bank_ids = [];
        if (!empty($_POST['shared_bank_ids']) && is_array($_POST['shared_bank_ids'])) {
            $shared_bank_ids = array_values(array_filter(array_map('intval', $_POST['shared_bank_ids']), fn($v) => $v > 0));
        }

        $new_admin_password = trim((string)($_POST['admin_password_edit'] ?? ''));

        if ($form['school_name'] === '') {
            $error = 'School name is required.';
        } elseif ($form['phone'] === '') {
            $error = 'Phone is required.';
        } elseif ($form['city'] === '') {
            $error = 'City is required.';
        } elseif ($form['address'] === '') {
            $error = 'Address is required.';
        } elseif ($form['country'] === '') {
            $error = 'Country is required.';
        } elseif ($form['principal_name'] === '') {
            $error = 'Principal name is required.';
        } elseif ($form['principal_email'] === '' || !filter_var($form['principal_email'], FILTER_VALIDATE_EMAIL)) {
            $error = 'Principal email is required and must be valid.';
        } elseif ($action === 'create' && $form['admin_username'] === '') {
            $error = 'Admin username is required.';
        } elseif ($action === 'create' && $form['admin_password'] === '') {
            $error = 'Admin password is required.';
        } elseif ($action === 'create' && strlen($form['admin_password']) < 6) {
            $error = 'Admin password must be at least 6 characters.';
        } elseif ($action === 'update' && $new_admin_password !== '' && strlen($new_admin_password) < 6) {
            $error = 'New admin password must be at least 6 characters.';
        } elseif (!in_array($form['status'], ['active','inactive'], true)) {
            $error = 'Invalid status.';
        } else {
            // Uploads (optional)
            $logoPath = pm_save_upload($_FILES['school_logo'] ?? [], __DIR__ . '/../uploads/schools', ['png','jpg','jpeg','webp','svg']);
            $sigPath  = pm_save_upload($_FILES['principal_signature'] ?? [], __DIR__ . '/../uploads/signatures', ['png','jpg','jpeg','webp']);

            if ($action === 'create') {
                // Ensure admin username is not already used
                $chk = db()->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
                $chk->execute([$form['admin_username']]);
                if ($chk->fetch()) {
                    $error = 'Admin username is already used. Choose a different username.';
                } else {
                    $current_user_id = (int)($_SESSION['user']['id'] ?? 0);
                    $school_id = 0;

                    try {
                        $ins = db()->prepare("
                            INSERT INTO schools
                            (school_name, description, phone, city, address, country, school_logo, principal_name, principal_email, principal_signature_path, status)
                            VALUES (?,?,?,?,?,?,?,?,?,?,?)
                        ");
                        $ins->execute([
                            $form['school_name'],
                            $form['description'] !== '' ? $form['description'] : null,
                            $form['phone'],
                            $form['city'],
                            $form['address'],
                            $form['country'],
                            $logoPath,
                            $form['principal_name'],
                            $form['principal_email'],
                            $sigPath,
                            $form['status'],
                        ]);

                        $school_id = (int)db()->lastInsertId();
                    } catch (PDOException $e) {
                        // Handle unique constraint on principal_email (and similar)
                        $sqlState = (string)$e->getCode();
                        $driverCode = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
                        $msg = (string)$e->getMessage();

                        if ($sqlState === '23000' && $driverCode === 1062 && stripos($msg, 'uniq_principal_email') !== false) {
                            $error = 'A school with this principal email already exists.';
                        } else {
                            $error = 'Failed to create school. Please check the details and try again.';
                        }
                    }

                    if ($error === '' && $school_id > 0) {
                        pm_seed_school_permissions($school_id);

                        // Create school admin user using provided username/password
                        $hash = password_hash($form['admin_password'], PASSWORD_BCRYPT);
                        $adminName = $form['principal_name'] !== '' ? $form['principal_name'] : ($form['school_name'] . ' Admin');

                        $u = db()->prepare("INSERT INTO users (name, username, password, role, school_id) VALUES (?,?,?,?,?)");
                        $u->execute([$adminName, $form['admin_username'], $hash, 'school_admin', $school_id]);

                        // Create the school's own question bank and link it
                        db()->prepare("INSERT INTO question_banks (name, scope, owner_school_id, created_by_user_id) VALUES (?,?,?,?)")
                            ->execute([$form['school_name'] . ' Question Bank', 'school', $school_id, $current_user_id]);
                        $school_bank_id = (int)db()->lastInsertId();
                        pm_link_school_to_bank($school_id, $school_bank_id);

                        // Always link ALL existing global banks to every school
                        // This ensures new schools get access to all subject-specific global banks
                        $global_banks = db()->query("SELECT id FROM question_banks WHERE scope='global'")->fetchAll();
                        foreach ($global_banks as $gb) {
                            pm_link_school_to_bank($school_id, (int)$gb['id']);
                        }
                        
                        // Also ensure the main global bank exists (for backward compatibility)
                        $main_global_bank_id = pm_ensure_global_question_bank($current_user_id);
                        pm_link_school_to_bank($school_id, $main_global_bank_id);

                        // Link selected shared banks (enables sharing across schools)
                        foreach ($shared_bank_ids as $bid) {
                            pm_link_school_to_bank($school_id, (int)$bid);
                        }

                        $flash = 'School created successfully. School Admin account was created.';
                    }
                }
            } else {
                $id = (int)($_POST['id'] ?? 0);
                if ($id <= 0) {
                    $error = 'Invalid school id.';
                } else {
                    // If requested, change the existing school admin password (username stays the same)
                    if ($new_admin_password !== '') {
                        $hash = password_hash($new_admin_password, PASSWORD_BCRYPT);
                        $upUser = db()->prepare("UPDATE users SET password = ? WHERE role = 'school_admin' AND school_id = ? LIMIT 1");
                        $upUser->execute([$hash, $id]);
                    }

                    $sql = "
                        UPDATE schools SET
                          school_name = ?,
                          description = ?,
                          phone = ?,
                          city = ?,
                          address = ?,
                          country = ?,
                          principal_name = ?,
                          principal_email = ?,
                          status = ?
                    ";
                    $params = [
                        $form['school_name'],
                        $form['description'] !== '' ? $form['description'] : null,
                        $form['phone'] !== '' ? $form['phone'] : null,
                        $form['city'] !== '' ? $form['city'] : null,
                        $form['address'] !== '' ? $form['address'] : null,
                        $form['country'] !== '' ? $form['country'] : null,
                        $form['principal_name'] !== '' ? $form['principal_name'] : null,
                        $form['principal_email'],
                        $form['status'],
                    ];

                    if ($logoPath !== null) {
                        $sql .= ", school_logo = ?";
                        $params[] = $logoPath;
                    }
                    if ($sigPath !== null) {
                        $sql .= ", principal_signature_path = ?";
                        $params[] = $sigPath;
                    }

                    $sql .= " WHERE id = ?";
                    $params[] = $id;

                    db()->prepare($sql)->execute($params);
                    pm_seed_school_permissions($id);
                    $flash = 'School updated.';
                }
            }
        }
    } elseif ($action === 'toggle_status') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            db()->prepare("UPDATE schools SET status = IF(status='active','inactive','active') WHERE id = ?")->execute([$id]);
            $flash = 'School status updated.';
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            db()->prepare("DELETE FROM schools WHERE id = ?")->execute([$id]);
            $flash = 'School deleted.';
        }
    } elseif ($action === 'save_permissions') {
        $id = (int)($_POST['school_id'] ?? 0);
        if ($id > 0) {
            $modules = (array)($_POST['modules'] ?? []);
            $allowed = [];
            foreach ($modules as $m) {
                $m = trim((string)$m);
                if ($m !== '') {
                    $allowed[$m] = true;
                }
            }

            // Only school-side sidebar items + Paper Generator submenus
            $all = [
                'classes_subjects',
                'question_bank',
                'org_profile',
                'my_question_bank',
                'paper_manual',
                'paper_automatic',
                'paper_history',
                'paper_pattern',
                'paper_format',
            ];
            $up = db()->prepare("INSERT INTO permissions (school_id, module_key, allowed) VALUES (?,?,?) ON DUPLICATE KEY UPDATE allowed=VALUES(allowed)");
            foreach ($all as $m) {
                $up->execute([$id, $m, isset($allowed[$m]) ? 1 : 0]);
            }
            $flash = 'Permissions updated.';
        }
    }
}

// List schools
$schools = db()->query("SELECT * FROM schools ORDER BY created_at DESC")->fetchAll();

// List available question banks for sharing (global + other schools)
$banks = db()->query("SELECT id, name, scope FROM question_banks ORDER BY scope DESC, name ASC")->fetchAll();

// Load permissions for a selected school (for matrix)
$perm_school_id = isset($_GET['perm_school_id']) ? (int)$_GET['perm_school_id'] : 0;
$perm_map = [];
if ($perm_school_id > 0) {
    $stmt = db()->prepare("SELECT module_key, allowed FROM permissions WHERE school_id = ?");
    $stmt->execute([$perm_school_id]);
    foreach ($stmt->fetchAll() as $row) {
        $perm_map[(string)$row['module_key']] = (int)$row['allowed'] === 1;
    }
}

// If rendered inside the SPA shell, skip full page chrome.
if (!defined('PM_PARTIAL')) {
    require_once __DIR__ . '/../includes/header.php';
}
?>

<style>
  /* Ensure the school modal content is scrollable on smaller viewports */
  #pmSchoolModal .modal-dialog {
    max-height: 100vh;
    margin-top: 1.5rem;
    margin-bottom: 1.5rem;
  }

  #pmSchoolModal .modal-content {
    max-height: 100%;
    display: flex;
    flex-direction: column;
  }

  #pmSchoolModal .modal-body {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
  }
</style>

<section class="mb-3">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div>
      <h1 class="h4 fw-bold mb-1"><i class="fa-solid fa-school me-2 text-primary"></i>Schools Register</h1>
      <div class="text-muted">Manage tenants, status, and permissions.</div>
    </div>
    <div class="d-flex gap-2">
      <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#pmSchoolModal" id="pmCreateSchoolBtn">
        <i class="fa-solid fa-plus me-2"></i>Register New School
      </button>
    </div>
  </div>
</section>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger"><?php echo e($error); ?></div>
<?php endif; ?>
<?php if ($flash !== ''): ?>
  <div class="alert alert-success"><?php echo e($flash); ?></div>
<?php endif; ?>
<?php if ($generated_admin_password !== ''): ?>
  <div class="alert alert-warning">
    <div class="fw-bold mb-1">School Admin Credentials (copy now)</div>
    <div><strong>Username:</strong> <?php echo e($form['principal_email']); ?></div>
    <div><strong>Password:</strong> <?php echo e($generated_admin_password); ?></div>
  </div>
<?php endif; ?>

<section class="card pm-card mb-4">
  <div class="card-body">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h2 class="h5 fw-bold mb-0"><i class="fa-solid fa-list me-2 text-primary"></i>Schools List</h2>
      <div class="text-muted small"><?php echo count($schools); ?> schools</div>
    </div>
    <div class="table-responsive">
      <table class="table table-hover align-middle">
        <thead>
          <tr class="text-muted">
            <th style="width:40%">School</th>
            <th>Principal Email</th>
            <th>Status</th>
            <th class="text-end">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$schools): ?>
            <tr><td colspan="4" class="text-muted">No schools yet.</td></tr>
          <?php endif; ?>
          <?php foreach ($schools as $s): ?>
            <?php
              $sid = (int)$s['id'];
              $payload = [
                'id' => $sid,
                'school_name' => (string)($s['school_name'] ?? ''),
                'description' => (string)($s['description'] ?? ''),
                'phone' => (string)($s['phone'] ?? ''),
                'city' => (string)($s['city'] ?? ''),
                'address' => (string)($s['address'] ?? ''),
                'country' => (string)($s['country'] ?? ''),
                'principal_name' => (string)($s['principal_name'] ?? ''),
                'principal_email' => (string)($s['principal_email'] ?? ''),
                'school_logo' => (string)($s['school_logo'] ?? ''),
                'principal_signature_path' => (string)($s['principal_signature_path'] ?? ''),
                'status' => (string)($s['status'] ?? 'active'),
              ];
            ?>
            <tr>
              <td>
                <div class="fw-semibold"><?php echo e((string)$s['school_name']); ?></div>
                <div class="text-muted small"><?php echo e((string)($s['city'] ?? '')); ?> <?php echo e((string)($s['country'] ?? '')); ?></div>
              </td>
              <td><?php echo e((string)($s['principal_email'] ?? '')); ?></td>
              <td>
                <?php if ((string)$s['status'] === 'active'): ?>
                  <span class="badge bg-success">active</span>
                <?php else: ?>
                  <span class="badge bg-secondary">inactive</span>
                <?php endif; ?>
              </td>
              <td class="text-end">
                <button class="btn btn-sm btn-outline-primary pm-edit-school"
                        type="button"
                        data-bs-toggle="modal"
                        data-bs-target="#pmSchoolModal"
                        data-school="<?php echo e((string)json_encode($payload, JSON_UNESCAPED_SLASHES)); ?>"
                        data-school-id="<?php echo $sid; ?>"
                        data-school-name="<?php echo e((string)($s['school_name'] ?? '')); ?>"
                        data-school-description="<?php echo e((string)($s['description'] ?? '')); ?>"
                        data-school-phone="<?php echo e((string)($s['phone'] ?? '')); ?>"
                        data-school-city="<?php echo e((string)($s['city'] ?? '')); ?>"
                        data-school-address="<?php echo e((string)($s['address'] ?? '')); ?>"
                        data-school-country="<?php echo e((string)($s['country'] ?? '')); ?>"
                        data-principal-name="<?php echo e((string)($s['principal_name'] ?? '')); ?>"
                        data-principal-email="<?php echo e((string)($s['principal_email'] ?? '')); ?>"
                        data-school-status="<?php echo e((string)($s['status'] ?? 'active')); ?>"
                        data-school-logo="<?php echo e((string)($s['school_logo'] ?? '')); ?>"
                        data-principal-signature-path="<?php echo e((string)($s['principal_signature_path'] ?? '')); ?>">
                  <i class="fa-solid fa-pen"></i>
                </button>
                <a class="btn btn-sm btn-outline-dark pm-nav"
                   href="<?php echo e(base_url('admin/schoolRegister?perm_school_id=' . $sid)); ?>"
                   data-page="schools_register"
                   data-query="<?php echo e('perm_school_id=' . $sid); ?>">
                  <i class="fa-solid fa-key"></i>
                </a>
                <form method="post" class="d-inline pm-school-post" action="<?php echo e(base_url('admin/schoolRegister')); ?>">
                  <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                  <input type="hidden" name="action" value="toggle_status">
                  <input type="hidden" name="id" value="<?php echo $sid; ?>">
                  <button class="btn btn-sm btn-outline-warning" type="submit" title="Toggle active/inactive">
                    <i class="fa-solid fa-power-off"></i>
                  </button>
                </form>
                <form method="post" class="d-inline pm-school-post" action="<?php echo e(base_url('admin/schoolRegister')); ?>" data-confirm="Delete this school? This will delete all its data.">
                  <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?php echo $sid; ?>">
                  <button class="btn btn-sm btn-outline-danger" type="submit" title="Delete school">
                    <i class="fa-solid fa-trash"></i>
                  </button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>

<section class="card pm-card">
  <div class="card-body">
    <h2 class="h5 fw-bold mb-2"><i class="fa-solid fa-table-cells-large me-2 text-primary"></i>Permission Matrix</h2>
    <div class="text-muted small mb-3">Choose what modules a school can access (sidebar tabs).</div>

    <form method="get" class="row g-2 align-items-end mb-3" onsubmit="return false;">
      <div class="col-md-6">
        <label class="form-label">Select School</label>
        <select class="form-select" name="perm_school_id" id="pmPermSelect">
          <option value="">— Select —</option>
          <?php foreach ($schools as $s): ?>
            <option value="<?php echo (int)$s['id']; ?>" <?php echo $perm_school_id === (int)$s['id'] ? 'selected' : ''; ?>>
              <?php echo e((string)$s['school_name']); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
    </form>

    <?php if ($perm_school_id > 0): ?>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
        <input type="hidden" name="action" value="save_permissions">
        <input type="hidden" name="school_id" value="<?php echo (int)$perm_school_id; ?>">

        <div class="pm-modal-section-title mb-2">Left Sidebar Tabs (School Users)</div>
        <?php
          $tabs = [
            'classes_subjects' => 'Classes & Subjects',
            'question_bank' => 'School Question Bank',
            'org_profile' => 'Organization Profile',
            'my_question_bank' => 'My Question Bank (Teacher)',
          ];
          $paperSubs = [
            'paper_manual' => 'Manual Paper Generate',
            'paper_automatic' => 'Automatic Paper Generate',
            'paper_history' => 'Generated Paper History',
            'paper_pattern' => 'Paper Pattern',
            'paper_format' => 'Paper Format Elements',
          ];
        ?>
        <div class="row g-2 mb-3">
          <?php foreach ($tabs as $key => $label): ?>
            <?php $checked = $perm_map[$key] ?? true; ?>
            <div class="col-md-6">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="modules[]" value="<?php echo e($key); ?>" id="m_<?php echo e($key); ?>" <?php echo $checked ? 'checked' : ''; ?>>
                <label class="form-check-label" for="m_<?php echo e($key); ?>"><?php echo e($label); ?></label>
              </div>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="pm-modal-section-title mb-2">Papers Generator (Sub Menu)</div>
        <div class="row g-2">
          <?php foreach ($paperSubs as $key => $label): ?>
            <?php $checked = $perm_map[$key] ?? true; ?>
            <div class="col-md-6">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="modules[]" value="<?php echo e($key); ?>" id="m_<?php echo e($key); ?>" <?php echo $checked ? 'checked' : ''; ?>>
                <label class="form-check-label" for="m_<?php echo e($key); ?>"><?php echo e($label); ?></label>
              </div>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="mt-3">
          <button class="btn btn-primary">
            <i class="fa-solid fa-floppy-disk me-2"></i>Save Permissions
          </button>
        </div>
      </form>
    <?php else: ?>
      <div class="text-muted">Select a school to edit its permissions.</div>
    <?php endif; ?>
  </div>
</section>

<!-- Modal: Create/Edit School -->
<div class="modal fade" id="pmSchoolModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="pmSchoolModalTitle">Register New School</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form method="post" action="<?php echo e(base_url('admin/schoolRegister')); ?>" enctype="multipart/form-data" id="pmSchoolForm">
        <div class="modal-body" style="max-height: calc(100vh - 200px); overflow-y: auto;">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
          <input type="hidden" name="action" value="create" id="pmSchoolAction">
          <input type="hidden" name="id" value="" id="pmSchoolId">

          <div class="pm-modal-section-title">School Information</div>
          <div class="mb-3">
            <label class="form-label">School Name <span class="text-danger">*</span></label>
            <input class="form-control" name="school_name" id="pm_school_name" required>
          </div>
          <div class="mb-3">
            <label class="form-label">Description</label>
            <textarea class="form-control" name="description" id="pm_description" rows="2" placeholder="Short description (optional)"></textarea>
          </div>
          <div class="row g-2">
            <div class="col-md-6 mb-3">
              <label class="form-label">Phone <span class="text-danger">*</span></label>
              <input class="form-control" name="phone" id="pm_phone" required>
            </div>
            <div class="col-md-6 mb-3">
              <label class="form-label">City <span class="text-danger">*</span></label>
              <input class="form-control" name="city" id="pm_city" required>
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label">Address <span class="text-danger">*</span></label>
            <input class="form-control" name="address" id="pm_address" required>
          </div>
          <div class="mb-3">
            <label class="form-label">Country <span class="text-danger">*</span></label>
            <input class="form-control" name="country" id="pm_country" required>
          </div>

          <hr class="my-3">

          <div class="pm-modal-section-title">Admin & Principal</div>
          <div class="row g-2">
            <div class="col-md-6 mb-3">
              <label class="form-label">Principal Name <span class="text-danger">*</span></label>
              <input class="form-control" name="principal_name" id="pm_principal_name" required>
            </div>
            <div class="col-md-6 mb-3">
              <label class="form-label">Principal Email <span class="text-danger">*</span></label>
              <input class="form-control" type="email" name="principal_email" id="pm_principal_email" required>
            </div>
          </div>
          <div class="row g-2">
            <div class="col-md-6 mb-3">
              <label class="form-label">Admin Username (for login) <span class="text-danger">*</span></label>
              <input class="form-control" name="admin_username" id="pm_admin_username" required autocomplete="off">
              <div class="form-text">Example: <code>school1_admin</code> or email.</div>
            </div>
            <div class="col-md-6 mb-3">
              <label class="form-label">Admin Password <span class="text-danger">*</span></label>
              <input class="form-control" type="password" name="admin_password" id="pm_admin_password" minlength="6" required autocomplete="new-password">
              <div class="form-text">Minimum 6 characters.</div>
            </div>
          </div>

          <div class="row g-2" id="pm_change_password_row" style="display:none;">
            <div class="col-md-12 mb-3">
              <label class="form-label">Change Admin Password (optional)</label>
              <input class="form-control" type="password" name="admin_password_edit" id="pm_admin_password_edit" minlength="6" autocomplete="new-password">
              <div class="form-text">Leave blank to keep the current admin password. Minimum 6 characters if changed.</div>
            </div>
          </div>

          <hr class="my-3">

          <div class="pm-modal-section-title">Branding (Uploads)</div>
          <div class="row g-2">
            <div class="col-md-6 mb-3">
              <label class="form-label">School Logo</label>
              <div class="d-flex gap-3 align-items-center">
                <img id="pmLogoPreview" class="pm-img-preview" src="<?php echo e(base_url('assets/images/logo-placeholder.svg')); ?>" alt="Logo preview">
                <div class="flex-grow-1">
                  <input class="form-control" type="file" id="pm_school_logo" name="school_logo" accept=".png,.jpg,.jpeg,.webp,.svg">
                  <div class="form-text">PNG/JPG/WEBP/SVG supported.</div>
                </div>
              </div>
            </div>
            <div class="col-md-6 mb-3">
              <label class="form-label">Principal Signature</label>
              <div class="d-flex gap-3 align-items-center">
                <img id="pmSignaturePreview" class="pm-img-preview" src="<?php echo e(base_url('assets/images/logo-placeholder.svg')); ?>" alt="Signature preview">
                <div class="flex-grow-1">
                  <input class="form-control" type="file" id="pm_principal_signature" name="principal_signature" accept=".png,.jpg,.jpeg,.webp">
                  <div class="form-text">PNG/JPG/WEBP supported.</div>
                </div>
              </div>
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label">Status</label>
            <select class="form-select" name="status" id="pm_status" required>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>

          <div class="text-muted small">
            On create: a <strong>School Admin</strong> is created using the username/password above.
          </div>
        </div>
        <div class="modal-footer pm-modal-footer-sticky">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button class="btn btn-primary">
            <i class="fa-solid fa-floppy-disk me-2"></i>Save
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<?php
if (!defined('PM_PARTIAL')) {
    require_once __DIR__ . '/../includes/footer.php';
}
?>

<script>
// Init for School Register modal (works in both SPA and non-SPA)
document.addEventListener('DOMContentLoaded', function () {
  const titleEl = document.getElementById('pmSchoolModalTitle');
  const actionEl = document.getElementById('pmSchoolAction');
  const idEl = document.getElementById('pmSchoolId');

  function setVal(id, val) {
    const el = document.getElementById(id);
    if (el) el.value = val == null ? '' : String(val);
  }

  function setPreviewSrc(imgId, src) {
    const img = document.getElementById(imgId);
    if (!img) return;
    if (!src) {
      img.src = '<?php echo e(base_url('assets/images/logo-placeholder.svg')); ?>';
      return;
    }
    img.src = src;
  }

  function resetToCreate() {
    if (titleEl) titleEl.textContent = 'Register New School';
    if (actionEl) actionEl.value = 'create';
    if (idEl) idEl.value = '';
    setVal('pm_school_name', '');
    setVal('pm_description', '');
    setVal('pm_phone', '');
    setVal('pm_city', '');
    setVal('pm_address', '');
    setVal('pm_country', '');
    setVal('pm_principal_name', '');
    setVal('pm_principal_email', '');
    setVal('pm_admin_username', '');
    setVal('pm_admin_password', '');
    setVal('pm_status', 'active');
    setPreviewSrc('pmLogoPreview', '');
    setPreviewSrc('pmSignaturePreview', '');

    const u = document.getElementById('pm_admin_username');
    const p = document.getElementById('pm_admin_password');
    const changeRow = document.getElementById('pm_change_password_row');
    const pwEdit = document.getElementById('pm_admin_password_edit');
    if (u) { u.disabled = false; u.required = true; }
    if (p) { p.disabled = false; p.required = true; }
    if (pwEdit) { pwEdit.value = ''; }
    if (changeRow) { changeRow.style.display = 'none'; }
  }

  const createBtn = document.getElementById('pmCreateSchoolBtn');
  if (createBtn && !createBtn.dataset.pmBound) {
    createBtn.dataset.pmBound = '1';
    createBtn.addEventListener('click', resetToCreate);
  }

  document.querySelectorAll('.pm-edit-school').forEach(function (btn) {
    if (btn.dataset.pmBound) return;
    btn.dataset.pmBound = '1';
    btn.addEventListener('click', function () {
      let data = {};

      if (btn.dataset.schoolId) {
        data = {
          id: btn.dataset.schoolId || '',
          school_name: btn.dataset.schoolName || '',
          description: btn.dataset.schoolDescription || '',
          phone: btn.dataset.schoolPhone || '',
          city: btn.dataset.schoolCity || '',
          address: btn.dataset.schoolAddress || '',
          country: btn.dataset.schoolCountry || '',
          principal_name: btn.dataset.principalName || '',
          principal_email: btn.dataset.principalEmail || '',
          status: btn.dataset.schoolStatus || 'active',
          school_logo: btn.dataset.schoolLogo || '',
          principal_signature_path: btn.dataset.principalSignaturePath || ''
        };
      } else {
        const raw = btn.getAttribute('data-school') || '{}';
        try { data = JSON.parse(raw); } catch (e) { data = {}; }
      }

      if (titleEl) titleEl.textContent = 'Edit School';
      if (actionEl) actionEl.value = 'update';
      if (idEl) idEl.value = data.id || '';
      setVal('pm_school_name', data.school_name || '');
      setVal('pm_description', data.description || '');
      setVal('pm_phone', data.phone || '');
      setVal('pm_city', data.city || '');
      setVal('pm_address', data.address || '');
      setVal('pm_country', data.country || '');
      setVal('pm_principal_name', data.principal_name || '');
      setVal('pm_principal_email', data.principal_email || '');
      setVal('pm_status', data.status || 'active');
      setPreviewSrc('pmLogoPreview', data.school_logo || '');
      setPreviewSrc('pmSignaturePreview', data.principal_signature_path || '');

      const u = document.getElementById('pm_admin_username');
      const p = document.getElementById('pm_admin_password');
      const changeRow = document.getElementById('pm_change_password_row');
      const pwEdit = document.getElementById('pm_admin_password_edit');
      if (u) { u.disabled = true; u.required = false; }
      if (p) { p.value = ''; p.disabled = true; p.required = false; }
      if (pwEdit) { pwEdit.value = ''; }
      if (changeRow) { changeRow.style.display = ''; }
    });
  });
});
</script>


