<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_connect.php';

require_login();
pm_ensure_bilingual_question_columns();
$role = current_role() ?? '';
$school_id = current_school_id();

// Filter state: pattern / global class / global subject / type
$selected_pattern_id = isset($_GET['pattern_id']) ? (int)$_GET['pattern_id'] : 0;
$selected_class_id   = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;   // global_class_id
$selected_subject_id = isset($_GET['subject_id']) ? (int)$_GET['subject_id'] : 0; // global_subject_id
$question_type_filter = isset($_GET['qtype']) ? trim((string)$_GET['qtype']) : '';

// Load syllabus patterns
$syllabus_patterns = [];
try {
    $syllabus_patterns = db()->query("SELECT id, name, board, year, status FROM syllabus_patterns WHERE status='active' ORDER BY name")->fetchAll();
} catch (Throwable $e) {
    $syllabus_patterns = [];
}

// Load classes for selected pattern
$global_classes = [];
if ($selected_pattern_id > 0) {
    try {
        $stmt = db()->prepare("
            SELECT gc.id, gc.class_name
            FROM syllabus_pattern_classes spc
            JOIN global_classes gc ON gc.id = spc.global_class_id
            WHERE spc.pattern_id = ? AND spc.status='active' AND gc.status='active'
            ORDER BY gc.class_name
        ");
        $stmt->execute([$selected_pattern_id]);
        $global_classes = $stmt->fetchAll();
    } catch (Throwable $e) {
        $global_classes = [];
    }
}

// Load subjects for selected pattern + class
$global_subjects = [];
if ($selected_pattern_id > 0 && $selected_class_id > 0) {
    try {
        $stmt = db()->prepare("
            SELECT sps.global_subject_id AS id,
                   gs.subject_name,
                   p.name AS publisher_name,
                   se.name AS series_name
            FROM syllabus_pattern_subjects sps
            JOIN global_subjects gs ON gs.id = sps.global_subject_id
            LEFT JOIN publishers p ON p.id = gs.publisher_id
            LEFT JOIN series se ON se.id = gs.series_id
            WHERE sps.pattern_id = ? AND sps.global_class_id = ? AND sps.status='active' AND gs.status='active'
            ORDER BY gs.subject_name, publisher_name, series_name
        ");
        $stmt->execute([$selected_pattern_id, $selected_class_id]);
        $global_subjects = $stmt->fetchAll();
    } catch (Throwable $e) {
        $global_subjects = [];
    }
}

// Actions (super admin only)
$flash = '';
$error = '';
$pm_has_urdu = pm_questions_has_column('question_text_urdu', false);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $role === 'super_admin') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if ($csrf === '' || !function_exists('csrf_verify') || !csrf_verify($csrf)) {
        $error = 'Security check failed. Please refresh and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'update_question_type') {
                $qid = (int)($_POST['question_id'] ?? 0);
                $newType = trim((string)($_POST['question_type'] ?? ''));
                if ($qid <= 0 || $newType === '') {
                    throw new RuntimeException('Select a question and type.');
                }
                $stmt = db()->prepare("UPDATE questions SET question_type = ? WHERE id = ?");
                $stmt->execute([$newType, $qid]);
                $flash = 'Question type updated.';
            } elseif ($action === 'update_question_urdu') {
                if (!$pm_has_urdu) {
                    throw new RuntimeException('Urdu column is not available in your database yet.');
                }
                $qid = (int)($_POST['question_id'] ?? 0);
                $urduText = trim((string)($_POST['question_text_urdu'] ?? ''));
                if ($qid <= 0) {
                    throw new RuntimeException('Invalid question id.');
                }
                $stmt = db()->prepare("UPDATE questions SET question_text_urdu = ? WHERE id = ?");
                $stmt->execute([$urduText !== '' ? $urduText : null, $qid]);
                $flash = 'Urdu text updated.';
            } elseif ($action === 'delete_question') {
                $qid = (int)($_POST['question_id'] ?? 0);
                if ($qid <= 0) {
                    throw new RuntimeException('Invalid question id.');
                }
                $stmt = db()->prepare("DELETE FROM questions WHERE id = ?");
                $stmt->execute([$qid]);
                $flash = 'Question deleted.';
            }
        } catch (Throwable $e) {
            $error = $e->getMessage() !== '' ? $e->getMessage() : 'Action failed.';
        }
    }
}

// Determine accessible global bank IDs
$bankIds = [];
try {
    if ($role === 'super_admin') {
        $rows = db()->query("SELECT id FROM question_banks WHERE scope='global'")->fetchAll();
        foreach ($rows as $r) {
            $bankIds[] = (int)$r['id'];
        }
    } elseif ($school_id !== null) {
        $stmt = db()->prepare("
            SELECT qb.id
            FROM question_banks qb
            JOIN school_question_banks sqb ON sqb.question_bank_id = qb.id
            WHERE sqb.school_id = ? AND qb.scope='global'
        ");
        $stmt->execute([$school_id]);
        foreach ($stmt->fetchAll() as $r) {
            $bankIds[] = (int)$r['id'];
        }
    }
} catch (Throwable $e) {
    $bankIds = [];
}

// Load questions for selected pattern + class + subject
$questions = [];
if ($selected_pattern_id > 0 && $selected_class_id > 0 && $selected_subject_id > 0 && !empty($bankIds)) {
    try {
        $params = $bankIds;
        $placeholders = implode(',', array_fill(0, count($bankIds), '?'));
        $urduSelect = pm_questions_has_column('question_text_urdu', false)
            ? "q.question_text_urdu,"
            : "NULL AS question_text_urdu,";
        $sql = "
            SELECT q.id, q.question_text, {$urduSelect} q.question_type, q.marks, q.difficulty,
                   q.options_json, q.image_path,
                   c.class_name, s.subject_name, gu.unit_title
            FROM questions q
            JOIN classes c ON c.id = q.class_id
            JOIN subjects s ON s.id = q.subject_id
            LEFT JOIN global_units gu ON gu.id = q.global_unit_id
            WHERE q.question_bank_id IN ($placeholders)
              AND c.global_class_id = ?
              AND s.global_subject_id = ?
        ";
        $params[] = $selected_class_id;
        $params[] = $selected_subject_id;

        if ($selected_pattern_id > 0) {
            $sql .= " AND (q.global_unit_id IS NULL OR (gu.id = q.global_unit_id AND gu.syllabus_pattern_id = ?))";
            $params[] = $selected_pattern_id;
        }
        if ($question_type_filter !== '') {
            $sql .= " AND q.question_type = ?";
            $params[] = $question_type_filter;
        }
        $sql .= " ORDER BY q.id DESC LIMIT 300";
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $questions = $stmt->fetchAll();
    } catch (Throwable $e) {
        $questions = [];
    }
}

// Load all known question types for filter (seeded + any custom in data)
$question_types = [];
try {
    // Start with seeded/active types from question_types table
    $baseTypes = db()->query("SELECT label FROM question_types WHERE is_active = 1 ORDER BY sort_order, id")->fetchAll();
    foreach ($baseTypes as $row) {
        $lbl = trim((string)$row['label']);
        if ($lbl !== '' && !in_array($lbl, $question_types, true)) {
            $question_types[] = $lbl;
        }
    }

    // Merge in any additional distinct values from questions.question_type
    $qtRows = db()->query("SELECT DISTINCT question_type FROM questions ORDER BY question_type")->fetchAll();
    foreach ($qtRows as $row) {
        $lbl = trim((string)$row['question_type']);
        if ($lbl !== '' && !in_array($lbl, $question_types, true)) {
            $question_types[] = $lbl;
        }
    }
} catch (Throwable $e) {}

$is_partial = defined('PM_PARTIAL') && PM_PARTIAL === true;
if (!$is_partial) {
    require_once __DIR__ . '/../includes/header.php';
}
?>

<section>
  <div class="d-flex align-items-center justify-content-between mb-3">
    <div>
      <h1 class="h3 fw-bold mb-1">Global Question Bank</h1>
      <div class="text-muted">
        Browse shared questions across all schools.<?php if ($role === 'super_admin'): ?> You can edit types or remove questions here.<?php endif; ?>
      </div>
    </div>
  </div>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
      <?php echo e($error); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif; ?>

  <?php if ($flash !== ''): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
      <?php echo e($flash); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif; ?>

  <div class="card pm-card mb-3">
    <div class="card-body">
      <form method="get" class="row g-3 align-items-end">
        <div class="col-md-4">
          <label class="form-label">Syllabus Pattern <span class="text-danger">*</span></label>
          <select class="form-select" name="pattern_id" onchange="this.form.submit()">
            <option value="">Select Pattern</option>
            <?php foreach ($syllabus_patterns as $pat): ?>
              <option value="<?php echo (int)$pat['id']; ?>" <?php echo ((int)$pat['id'] === $selected_pattern_id) ? 'selected' : ''; ?>>
                <?php echo e((string)$pat['name']); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label">Class</label>
          <select class="form-select" name="class_id" onchange="this.form.submit()" <?php echo $selected_pattern_id > 0 ? '' : 'disabled'; ?>>
            <option value="">Select Class</option>
            <?php foreach ($global_classes as $gc): ?>
              <option value="<?php echo (int)$gc['id']; ?>" <?php echo ((int)$gc['id'] === $selected_class_id) ? 'selected' : ''; ?>>
                <?php echo e((string)$gc['class_name']); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label">Subject</label>
          <select class="form-select" name="subject_id" onchange="this.form.submit()" <?php echo ($selected_pattern_id > 0 && $selected_class_id > 0) ? '' : 'disabled'; ?>>
            <option value="">Select Subject</option>
            <?php foreach ($global_subjects as $gs): ?>
              <?php
                $label = (string)$gs['subject_name'];
                $pub = (string)($gs['publisher_name'] ?? '');
                $ser = (string)($gs['series_name'] ?? '');
                if ($pub || $ser) {
                    $label .= ' (' . $pub . ($ser ? ', ' . $ser : '') . ')';
                }
              ?>
              <option value="<?php echo (int)$gs['id']; ?>" <?php echo ((int)$gs['id'] === $selected_subject_id) ? 'selected' : ''; ?>>
                <?php echo e($label); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label">Question Type</label>
          <select class="form-select" name="qtype" onchange="this.form.submit()" <?php echo ($selected_pattern_id > 0 && $selected_class_id > 0 && $selected_subject_id > 0) ? '' : 'disabled'; ?>>
            <option value="">All Types</option>
            <?php foreach ($question_types as $qt): ?>
              <option value="<?php echo e($qt); ?>" <?php echo $qt === $question_type_filter ? 'selected' : ''; ?>>
                <?php echo e($qt); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
      </form>
    </div>
  </div>

  <?php if ($selected_pattern_id <= 0 || $selected_class_id <= 0 || $selected_subject_id <= 0): ?>
    <div class="card pm-card">
      <div class="card-body text-muted">
        Select a syllabus pattern, class, and subject to view questions.
      </div>
    </div>
  <?php elseif (empty($questions)): ?>
    <div class="card pm-card">
      <div class="card-body text-muted">
        No questions found for this bank and filter.
      </div>
    </div>
  <?php else: ?>
    <div class="card pm-card">
      <div class="card-body">
        <div class="table-responsive">
          <table class="table table-sm align-middle">
            <thead>
              <tr>
                <th style="width: 60px;">ID</th>
                <th>Question</th>
                <th style="width: 140px;">Class / Subject</th>
                <th style="width: 120px;">Unit</th>
                <th style="width: 110px;">Type</th>
                <th style="width: 70px;">Marks</th>
                <?php if ($role === 'super_admin'): ?>
                  <th style="width: 150px;">Actions</th>
                <?php endif; ?>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($questions as $q): ?>
                <tr>
                  <td><?php echo (int)$q['id']; ?></td>
                  <td>
                    <?php if (!empty($q['image_path'])): ?>
                      <div class="mb-1">
                        <img src="<?php echo e(base_url((string)$q['image_path'])); ?>" alt="Question image" style="max-width: 160px; max-height: 100px;">
                      </div>
                    <?php endif; ?>
                    <?php if (trim((string)$q['question_text']) !== ''): ?>
                      <div class="small">
                        <?php echo nl2br(e(mb_substr((string)$q['question_text'], 0, 260))); ?>
                        <?php if (mb_strlen((string)$q['question_text']) > 260): ?>…<?php endif; ?>
                      </div>
                    <?php elseif (empty($q['image_path'])): ?>
                      <div class="small text-muted">No text provided.</div>
                    <?php endif; ?>
                    <?php if (trim((string)($q['question_text_urdu'] ?? '')) !== ''): ?>
                      <div class="small mt-1" dir="rtl" style="text-align: right;">
                        <?php echo nl2br(e(mb_substr((string)$q['question_text_urdu'], 0, 260))); ?>
                        <?php if (mb_strlen((string)$q['question_text_urdu']) > 260): ?>…<?php endif; ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td class="small">
                    <?php echo e((string)($q['class_name'] ?? '—')); ?><br>
                    <span class="text-muted"><?php echo e((string)($q['subject_name'] ?? '')); ?></span>
                  </td>
                  <td class="small">
                    <?php echo e((string)($q['unit_title'] ?? '')); ?>
                  </td>
                  <td class="small">
                    <?php echo e((string)$q['question_type']); ?>
                  </td>
                  <td class="small"><?php echo (int)$q['marks']; ?></td>
                  <?php if ($role === 'super_admin'): ?>
                    <td>
                      <form method="post" class="d-flex flex-column gap-1">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="question_id" value="<?php echo (int)$q['id']; ?>">
                        <div class="d-flex gap-1">
                          <select name="question_type" class="form-select form-select-sm">
                            <?php foreach ($question_types as $qt): ?>
                              <option value="<?php echo e($qt); ?>" <?php echo $qt === (string)$q['question_type'] ? 'selected' : ''; ?>>
                                <?php echo e($qt); ?>
                              </option>
                            <?php endforeach; ?>
                          </select>
                          <button type="submit" name="action" value="update_question_type" class="btn btn-sm btn-outline-primary">
                            Save
                          </button>
                        </div>
                        <button type="submit" name="action" value="delete_question" class="btn btn-sm btn-outline-danger"
                                onclick="return confirm('Delete this question?');">
                          Delete
                        </button>
                      </form>

                      <?php if ($pm_has_urdu): ?>
                        <form method="post" class="mt-2 d-flex flex-column gap-1">
                          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                          <input type="hidden" name="question_id" value="<?php echo (int)$q['id']; ?>">
                          <textarea
                            name="question_text_urdu"
                            class="form-control form-control-sm"
                            rows="2"
                            dir="rtl"
                            placeholder="Urdu text"
                          ><?php echo e((string)($q['question_text_urdu'] ?? '')); ?></textarea>
                          <button type="submit" name="action" value="update_question_urdu" class="btn btn-sm btn-outline-success">
                            Save Urdu
                          </button>
                        </form>
                      <?php else: ?>
                        <div class="small text-muted mt-2">
                          Urdu column missing in DB (need <code>questions.question_text_urdu</code>).
                          <div class="mt-1">
                            Run:<br>
                            <code>ALTER TABLE questions ADD COLUMN question_text_urdu TEXT NULL AFTER question_text;</code>
                          </div>
                          <?php $migErr = pm_get_bilingual_question_columns_last_error(); ?>
                          <?php if ($migErr !== ''): ?>
                            <div class="mt-2 small" style="color:#b91c1c;">
                              Migration error:
                              <code><?php echo e($migErr); ?></code>
                            </div>
                          <?php endif; ?>
                        </div>
                      <?php endif; ?>
                    </td>
                  <?php endif; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  <?php endif; ?>
</section>

<?php
if (!$is_partial) {
    require_once __DIR__ . '/../includes/footer.php';
}
