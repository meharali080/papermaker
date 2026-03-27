<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_role(['teacher','school_admin']);
$role = current_role() ?? '';
?>

<section>
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h1 class="h3 fw-bold mb-1">Automatic Paper Generator</h1>
      <div class="text-muted">Choose counts per question type (MCQ / Short / Long). Next step: connect to real DB generation + print template.</div>
    </div>
    <div class="no-print">
      <?php
        // Use app-shell route so the header/sidebar stays consistent.
        $manualHref = $role === 'teacher'
          ? base_url('teacher/manual-paper')
          : base_url('school/manual-paper');
      ?>
      <a class="btn btn-outline-secondary" href="<?php echo e($manualHref); ?>">Open current manual generator</a>
    </div>
  </div>

  <div class="card pm-card">
    <div class="card-body">
      <div class="row g-3">
        <div class="col-md-4">
          <label class="form-label">Class</label>
          <select class="form-select">
            <option>Class 10</option>
            <option>Class 9</option>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label">Subject</label>
          <select class="form-select">
            <option>Mathematics</option>
            <option>English</option>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label">Chapters</label>
          <select class="form-select" multiple>
            <option>Algebra</option>
            <option>Geometry</option>
          </select>
        </div>

        <div class="col-md-3">
          <label class="form-label">MCQs</label>
          <input class="form-control" type="number" value="5" min="0">
        </div>
        <div class="col-md-3">
          <label class="form-label">Short</label>
          <input class="form-control" type="number" value="3" min="0">
        </div>
        <div class="col-md-3">
          <label class="form-label">Long</label>
          <input class="form-control" type="number" value="2" min="0">
        </div>
        <div class="col-md-3">
          <label class="form-label">Total Marks</label>
          <input class="form-control" type="number" value="50" min="1">
        </div>

        <div class="col-12">
          <button class="btn btn-primary" type="button" disabled>
            <i class="fa-solid fa-wand-magic-sparkles me-2"></i>Generate Automatically (coming soon)
          </button>
        </div>
      </div>
    </div>
  </div>
</section>




