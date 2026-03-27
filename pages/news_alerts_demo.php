<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_role(['super_admin']);
?>

<section>
  <h1 class="h3 fw-bold mb-2">News Alerts (Demo)</h1>
  <div class="text-muted mb-4">Placeholder for announcements/broadcast messages to schools.</div>
  <div class="card pm-card">
    <div class="card-body">
      <div class="alert alert-secondary mb-0">
        Next: create alerts, target by school/status, show in school dashboards.
      </div>
    </div>
  </div>
</section>




