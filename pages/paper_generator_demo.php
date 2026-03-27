<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_role(['teacher','school_admin']);
?>

<section>
  <h1 class="h3 fw-bold mb-2">Paper Generator (Demo)</h1>
  <div class="text-muted mb-4">Demo module for SPA navigation. Next step: connect it to your real generator + `print_paper.php`.</div>

  <div class="card pm-card">
    <div class="card-body">
      <form class="row g-3">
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
            <i class="fa-solid fa-wand-magic-sparkles me-2"></i>Generate (demo)
          </button>
          <a class="btn btn-outline-secondary" href="<?php echo e(base_url('app.php?page=manual_paper')); ?>">
            Open current generator (full page)
          </a>
        </div>
      </form>
    </div>
  </div>
</section>




