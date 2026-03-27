<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_role(['super_admin']);
?>

<section>
  <h1 class="h3 fw-bold mb-2">Revenue / Stats (Demo)</h1>
  <div class="text-muted mb-4">Placeholder for SaaS metrics: active schools, users, papers generated, subscriptions.</div>
  <div class="row g-3">
    <div class="col-md-4">
      <div class="card pm-card">
        <div class="card-body">
          <div class="text-muted small">Active Schools</div>
          <div class="h3 fw-bold mb-0">—</div>
        </div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="card pm-card">
        <div class="card-body">
          <div class="text-muted small">Papers Generated</div>
          <div class="h3 fw-bold mb-0">—</div>
        </div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="card pm-card">
        <div class="card-body">
          <div class="text-muted small">Revenue</div>
          <div class="h3 fw-bold mb-0">—</div>
        </div>
      </div>
    </div>
  </div>
</section>




