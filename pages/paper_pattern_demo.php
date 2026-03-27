<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_role(['teacher','school_admin']);
?>

<section>
  <h1 class="h3 fw-bold mb-2">Paper Pattern</h1>
  <div class="text-muted mb-4">Placeholder: define section-wise pattern (MCQ/Short/Long), marks distribution, and difficulty mix.</div>

  <div class="card pm-card">
    <div class="card-body">
      <div class="alert alert-info mb-0">
        Coming next: pattern templates + per-school presets.
      </div>
    </div>
  </div>
</section>




