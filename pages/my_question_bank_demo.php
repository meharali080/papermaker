<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_role(['teacher']);
?>

<section>
  <h1 class="h3 fw-bold mb-2">My Question Bank (Demo)</h1>
  <div class="text-muted mb-4">Teacher-only placeholder. Next: per-teacher question bank + sharing rules.</div>

  <div class="card pm-card">
    <div class="card-body">
      <div class="alert alert-secondary mb-0">
        This is a demo module for sidebar routing (no DB actions yet).
      </div>
    </div>
  </div>
</section>




