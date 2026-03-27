<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_connect.php';

require_role(['school_admin']);

$school_id = current_school_id();
if ($school_id === null) {
    echo '<div class="alert alert-danger mb-0">School not linked.</div>';
    return;
}

$flash = '';
$error = '';

// Simple upload helper for this page only
function pm_org_profile_upload(?array $file, string $subdir): ?string
{
    if (!$file || !isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name']) || (int)($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
        return null;
    }

    $allowed = ['png','jpg','jpeg','webp','svg'];
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) {
        return null;
    }

    $baseDir = __DIR__ . '/../uploads/';
    $targetDir = $baseDir . trim($subdir, '/\\') . '/';
    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0775, true);
    }

    $safeName = bin2hex(random_bytes(8)) . '.' . $ext;
    $targetPath = $targetDir . $safeName;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        return null;
    }

    $webPath = str_replace('\\', '/', $targetPath);
    $webPath = preg_replace('#^.*?/papermaker/#', '', $webPath) ?? $webPath;
    if (strpos($webPath, 'uploads/') === false) {
        $pos = strpos(str_replace('\\', '/', $targetPath), '/uploads/');
        if ($pos !== false) {
            $webPath = ltrim(substr(str_replace('\\', '/', $targetPath), $pos + 1), '/');
        }
    }
    return $webPath;
}

// Load current school profile
$school = null;
try {
    $stmt = db()->prepare("SELECT * FROM schools WHERE id = ? LIMIT 1");
    $stmt->execute([$school_id]);
    $school = $stmt->fetch();
} catch (Throwable $e) {
    $error = 'Failed to load organization profile.';
}

if (!$school) {
    echo '<div class="alert alert-danger mb-0">Organization not found.</div>';
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!csrf_verify($token)) {
        $error = 'Invalid session token. Please refresh and try again.';
    } else {
        $name        = trim((string)($_POST['school_name'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $phone       = trim((string)($_POST['phone'] ?? ''));
        $city        = trim((string)($_POST['city'] ?? ''));
        $address     = trim((string)($_POST['address'] ?? ''));
        $country     = trim((string)($_POST['country'] ?? ''));
        $pname       = trim((string)($_POST['principal_name'] ?? ''));
        $pemail      = trim((string)($_POST['principal_email'] ?? ''));

        if ($name === '') {
            $error = 'School name is required.';
        } elseif ($phone === '') {
            $error = 'Phone is required.';
        } elseif ($city === '') {
            $error = 'City is required.';
        } elseif ($address === '') {
            $error = 'Address is required.';
        } elseif ($country === '') {
            $error = 'Country is required.';
        } elseif ($pname === '') {
            $error = 'Principal name is required.';
        } elseif ($pemail === '') {
            $error = 'Principal email is required.';
        } else {
            try {
                $logoPath = pm_org_profile_upload($_FILES['school_logo'] ?? null, 'schools');
                $sigPath  = pm_org_profile_upload($_FILES['principal_signature'] ?? null, 'signatures');

                $sql = "UPDATE schools
                        SET school_name = ?, description = ?, phone = ?, city = ?, address = ?, country = ?,
                            principal_name = ?, principal_email = ?";
                $params = [$name, $description, $phone, $city, $address, $country, $pname, $pemail, $school_id];

                if ($logoPath !== null) {
                    $sql .= ", school_logo = ?";
                    array_splice($params, -1, 0, [$logoPath]);
                }
                if ($sigPath !== null) {
                    $sql .= ", principal_signature_path = ?";
                    array_splice($params, -1, 0, [$sigPath]);
                }

                $sql .= " WHERE id = ?";

                $stmt = db()->prepare($sql);
                $stmt->execute($params);

                $flash = 'Organization profile updated.';

                // Reload fresh data
                $stmt = db()->prepare("SELECT * FROM schools WHERE id = ? LIMIT 1");
                $stmt->execute([$school_id]);
                $school = $stmt->fetch();
            } catch (Throwable $e) {
                $error = 'Failed to update profile.';
            }
        }
    }
}

?>

<section>
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h1 class="h3 fw-bold mb-1">Organization Profile</h1>
      <div class="text-muted">View and update your school information.</div>
    </div>
  </div>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?php echo e($error); ?></div>
  <?php endif; ?>
  <?php if ($flash !== ''): ?>
    <div class="alert alert-success"><?php echo e($flash); ?></div>
  <?php endif; ?>

  <div class="row g-3">
    <div class="col-lg-4">
      <div class="card pm-card h-100">
        <div class="card-body text-center">
          <div class="mb-3">
            <?php
              $logo = (string)($school['school_logo'] ?? $school['logo'] ?? '');
              $logoSrc = $logo !== '' ? base_url($logo) : base_url('assets/images/logo-placeholder.svg');
            ?>
            <img src="<?php echo e($logoSrc); ?>" alt="School Logo" class="rounded border" style="max-width: 160px; max-height: 160px; object-fit: contain;">
          </div>
          <h2 class="h5 fw-bold mb-1"><?php echo e((string)$school['school_name']); ?></h2>
          <?php if (!empty($school['description'])): ?>
            <p class="text-muted mb-2"><?php echo e((string)$school['description']); ?></p>
          <?php endif; ?>
          <div class="text-muted small">
            <div><strong>City:</strong> <?php echo e((string)($school['city'] ?? '-')); ?></div>
            <div><strong>Country:</strong> <?php echo e((string)($school['country'] ?? '-')); ?></div>
          </div>
          <?php if (!empty($school['principal_signature_path'])): ?>
            <hr>
            <div class="text-center">
              <div class="text-muted small mb-1">Principal Signature</div>
              <img src="<?php echo e(base_url((string)$school['principal_signature_path'])); ?>" alt="Principal Signature" style="max-width: 180px; max-height: 80px; object-fit: contain;">
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="col-lg-8">
      <div class="card pm-card">
        <div class="card-body">
          <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

            <div class="row g-3">
              <div class="col-md-12">
                <label class="form-label">School Name <span class="text-danger">*</span></label>
                <input class="form-control" name="school_name" value="<?php echo e((string)$school['school_name']); ?>" required>
              </div>
              <div class="col-md-12">
                <label class="form-label">Description</label>
                <textarea class="form-control" name="description" rows="2" placeholder="Short description"><?php echo e((string)($school['description'] ?? '')); ?></textarea>
              </div>

              <div class="col-md-6">
                <label class="form-label">Phone <span class="text-danger">*</span></label>
                <input class="form-control" name="phone" value="<?php echo e((string)($school['phone'] ?? '')); ?>" required>
              </div>
              <div class="col-md-6">
                <label class="form-label">City <span class="text-danger">*</span></label>
                <input class="form-control" name="city" value="<?php echo e((string)($school['city'] ?? '')); ?>" required>
              </div>

              <div class="col-md-8">
                <label class="form-label">Address <span class="text-danger">*</span></label>
                <input class="form-control" name="address" value="<?php echo e((string)($school['address'] ?? '')); ?>" required>
              </div>
              <div class="col-md-4">
                <label class="form-label">Country <span class="text-danger">*</span></label>
                <input class="form-control" name="country" value="<?php echo e((string)($school['country'] ?? '')); ?>" required>
              </div>

              <div class="col-md-6">
                <label class="form-label">Principal Name <span class="text-danger">*</span></label>
                <input class="form-control" name="principal_name" value="<?php echo e((string)($school['principal_name'] ?? '')); ?>" required>
              </div>
              <div class="col-md-6">
                <label class="form-label">Principal Email <span class="text-danger">*</span></label>
                <input class="form-control" type="email" name="principal_email" value="<?php echo e((string)($school['principal_email'] ?? '')); ?>" required>
              </div>

              <div class="col-md-6">
                <label class="form-label">School Logo</label>
                <input class="form-control" type="file" name="school_logo" accept=".png,.jpg,.jpeg,.webp,.svg">
                <div class="form-text">PNG/JPG/WEBP/SVG - leave blank to keep current logo.</div>
              </div>
              <div class="col-md-6">
                <label class="form-label">Principal Signature</label>
                <input class="form-control" type="file" name="principal_signature" accept=".png,.jpg,.jpeg,.webp">
                <div class="form-text">PNG/JPG/WEBP - leave blank to keep current signature.</div>
              </div>
            </div>

            <div class="mt-3">
              <button class="btn btn-primary">
                <i class="fa-solid fa-floppy-disk me-2"></i>Save Changes
              </button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>
</section>

