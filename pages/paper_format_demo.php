<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_role(['teacher','school_admin']);
?>

<section>
  <h1 class="h3 fw-bold mb-2">Paper Format Elements</h1>
  <div class="text-muted mb-4">Placeholder: header fields, instructions, footer signature/watermark, margins, and fonts.</div>

  <div class="card pm-card">
    <div class="card-body">
      <div class="alert alert-secondary mb-0">
        Coming next: per-school print template editor and a dedicated <code>print_paper</code> view.
      </div>
    </div>
  </div>
</section>


