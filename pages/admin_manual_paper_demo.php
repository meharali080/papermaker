<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_connect.php';

require_role(['super_admin']);

$schools = [];
try {
    $stmt = db()->query("SELECT id, school_name FROM schools WHERE status = 'active' ORDER BY school_name");
    $schools = $stmt->fetchAll();
} catch (Throwable $e) {}

$generate_url_base = base_url('admin/papers/generate');
$app_page = 'admin_generate_paper';
?>

<section>
  <h1 class="h3 fw-bold mb-2">Generate Papers</h1>
  <p class="text-muted mb-4">
    Select a school first. Then open the Manual or Automatic paper generator for that school. You can generate papers for any school from here.
  </p>

  <div class="card pm-card">
    <div class="card-body">
      <div class="row align-items-end g-3">
        <div class="col-md-5">
          <label class="form-label fw-semibold">Select school</label>
          <select id="pmAdminSchoolSelect" class="form-select">
            <option value="">— Choose a school —</option>
            <?php foreach ($schools as $s): ?>
              <option value="<?php echo (int)$s['id']; ?>"><?php echo e((string)$s['school_name']); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-7 d-flex flex-wrap gap-2">
          <button type="button" class="btn btn-primary" id="pmAdminOpenManual" disabled title="Select a school first">
            <i class="fa-solid fa-pen-to-square me-2"></i>Manual Paper
          </button>
          <button type="button" class="btn btn-outline-primary" id="pmAdminOpenAutomatic" disabled title="Select a school first">
            <i class="fa-solid fa-wand-magic-sparkles me-2"></i>Automatic Paper
          </button>
        </div>
      </div>
      <?php if (empty($schools)): ?>
        <div class="alert alert-info mt-3 mb-0">
          No schools found. <a href="<?php echo e(base_url('admin/schoolRegister')); ?>">Register a school</a> first.
        </div>
      <?php endif; ?>
    </div>
  </div>

  <p class="text-muted small mt-3">
    Manual: choose class, subject, units, question types, and select or auto-pick questions. Automatic: configure counts per type and generate in one step (same generator flow).
  </p>
</section>

<script>
(function() {
  var sel = document.getElementById('pmAdminSchoolSelect');
  var manualBtn = document.getElementById('pmAdminOpenManual');
  var autoBtn = document.getElementById('pmAdminOpenAutomatic');
  var base = <?php echo json_encode($generate_url_base); ?>;

  function updateButtons() {
    var id = sel && sel.value ? sel.value : '';
    var enabled = id.length > 0;
    if (manualBtn) manualBtn.disabled = !enabled;
    if (autoBtn) autoBtn.disabled = !enabled;
    if (manualBtn) manualBtn.removeAttribute('title');
    if (autoBtn) autoBtn.removeAttribute('title');
  }

  function openGenerator() {
    var id = sel && sel.value ? sel.value : '';
    if (!id) return;
    var url = base + (base.indexOf('?') >= 0 ? '&' : '?') + 'school_id=' + encodeURIComponent(id);
    if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
      window.PM_APP_NAV.loadPage('admin_generate_paper', true, 'school_id=' + id);
    } else {
      window.location.href = url;
    }
  }

  if (sel) sel.addEventListener('change', updateButtons);
  updateButtons();  if (manualBtn) manualBtn.addEventListener('click', function() { openGenerator(); });
  if (autoBtn) autoBtn.addEventListener('click', function() { openGenerator(); });
})();
</script>