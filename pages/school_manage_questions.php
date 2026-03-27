<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_connect.php';

require_role(['school_admin']);
pm_ensure_bilingual_question_columns();

$school_id = current_school_id();
if ($school_id === null) {
    http_response_code(400);
    echo 'This account is not linked to a school.';
    exit;
}

// Check if school has 'own' question bank access
$school = db()->prepare("SELECT question_bank_access FROM schools WHERE id = ? LIMIT 1");
$school->execute([$school_id]);
$school_data = $school->fetch();
if (!$school_data || (string)$school_data['question_bank_access'] !== 'own') {
    http_response_code(403);
    echo 'This school uses global question bank. Use the global question management instead.';
    exit;
}

$flash = '';
$error = '';

// Question types (loaded from DB, fallback to defaults)
$question_types = [];
try {
    $rows = db()->query("SELECT label FROM question_types WHERE is_active = 1 ORDER BY sort_order, id")->fetchAll();
    foreach ($rows as $r) {
        $label = trim((string)$r['label']);
        if ($label !== '') {
            $question_types[] = $label;
        }
    }
} catch (Throwable $e) {
    // Table might not exist yet – ignore
}
if (empty($question_types)) {
    $question_types = [
        'MCQS', 'Blanks', 'True False', 'Short', 'Writing Skill', 'Story',
        'Words Meaning', 'Describe Given Picture', 'Reading Comprehensions Paragraph',
        'Essay', 'Singular Plural', 'Paragraph', 'Grammar'
    ];
}

// Get school's classes and subjects (only assigned ones)
$school_classes = [];
$school_subjects = [];
$selected_class_id = 0;
$selected_subject_id = 0;

// Get selected class/subject from GET, REQUEST, or session
if (isset($_GET['class_id']) && (int)$_GET['class_id'] > 0) {
    $selected_class_id = (int)$_GET['class_id'];
    $_SESSION['pm_school_questions_class_id'] = $selected_class_id;
} elseif (isset($_REQUEST['class_id']) && (int)$_REQUEST['class_id'] > 0) {
    $selected_class_id = (int)$_REQUEST['class_id'];
    $_SESSION['pm_school_questions_class_id'] = $selected_class_id;
} elseif (isset($_SESSION['pm_school_questions_class_id'])) {
    $selected_class_id = (int)$_SESSION['pm_school_questions_class_id'];
}

if (isset($_GET['subject_id']) && (int)$_GET['subject_id'] > 0) {
    $selected_subject_id = (int)$_GET['subject_id'];
    $_SESSION['pm_school_questions_subject_id'] = $selected_subject_id;
} elseif (isset($_REQUEST['subject_id']) && (int)$_REQUEST['subject_id'] > 0) {
    $selected_subject_id = (int)$_REQUEST['subject_id'];
    $_SESSION['pm_school_questions_subject_id'] = $selected_subject_id;
} elseif (isset($_SESSION['pm_school_questions_subject_id'])) {
    $selected_subject_id = (int)$_SESSION['pm_school_questions_subject_id'];
}

try {
    // Get only classes assigned to this school
    $school_classes = db()->prepare("
        SELECT id, class_name 
        FROM classes 
        WHERE school_id = ? AND status = 'active' 
        ORDER BY class_name
    ")->execute([$school_id]) ? db()->prepare("
        SELECT id, class_name 
        FROM classes 
        WHERE school_id = ? AND status = 'active' 
        ORDER BY class_name
    ")->fetchAll() : [];
    
    if (!$school_classes) {
        $stmt = db()->prepare("
            SELECT id, class_name 
            FROM classes 
            WHERE school_id = ? AND status = 'active' 
            ORDER BY class_name
        ");
        $stmt->execute([$school_id]);
        $school_classes = $stmt->fetchAll();
    }
    
    if ($selected_class_id > 0) {
        // Get only subjects assigned to this class for this school
        $stmt = db()->prepare("
            SELECT id, subject_name 
            FROM subjects 
            WHERE school_id = ? AND class_id = ? AND status = 'active' 
            ORDER BY subject_name
        ");
        $stmt->execute([$school_id, $selected_class_id]);
        $school_subjects = $stmt->fetchAll();
    }
} catch (Throwable $e) {
    $error = 'Error loading data: ' . $e->getMessage();
    $school_classes = [];
    $school_subjects = [];
}

// Get units for selected class and subject (from syllabus table)
$units = [];
if ($selected_class_id > 0 && $selected_subject_id > 0) {
    try {
        $stmt = db()->prepare("
            SELECT id, chapter_title, chapter_no, status
            FROM syllabus 
            WHERE school_id = ? AND class_id = ? AND subject_id = ? 
            ORDER BY (chapter_no IS NULL), chapter_no, chapter_title
        ");
        $stmt->execute([$school_id, $selected_class_id, $selected_subject_id]);
        $units = $stmt->fetchAll();
    } catch (Throwable $e) {
        // Table might not exist yet
    }
}

// Handle selection updates
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (!empty($_POST['update_selection']) || !empty($_SERVER['HTTP_X_PM_UPDATE_SELECTION']))) {
    $update_class_id = isset($_POST['class_id']) ? (int)$_POST['class_id'] : 0;
    $update_subject_id = isset($_POST['subject_id']) ? (int)$_POST['subject_id'] : 0;
    
    if ($update_class_id > 0) {
        $_SESSION['pm_school_questions_class_id'] = $update_class_id;
        $selected_class_id = $update_class_id;
    }
    if ($update_subject_id > 0) {
        $_SESSION['pm_school_questions_subject_id'] = $update_subject_id;
        $selected_subject_id = $update_subject_id;
    }
    
    if (!empty($_SERVER['HTTP_X_PM_PARTIAL']) || (defined('PM_PARTIAL') && PM_PARTIAL)) {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'class_id' => $update_class_id, 'subject_id' => $update_subject_id]);
        exit;
    }
}

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $token = (string)($_POST['csrf_token'] ?? '');
    
    if (!csrf_verify($token)) {
        $error = 'Invalid session token. Please refresh and try again.';
    } else {
        try {
            if ($action === 'add_question') {
                $chapter_id = !empty($_POST['chapter_id']) ? (int)$_POST['chapter_id'] : null;
                $question_text = trim((string)($_POST['question_text'] ?? ''));
                $question_text_urdu = trim((string)($_POST['question_text_urdu'] ?? ''));
                $question_type = trim((string)($_POST['question_type'] ?? 'Short'));
                $marks = (int)($_POST['marks'] ?? 1);
                
                if ($selected_class_id <= 0) throw new RuntimeException('Select a class.');
                if ($selected_subject_id <= 0) throw new RuntimeException('Select a subject.');
                if ($question_text === '' && $question_text_urdu === '') throw new RuntimeException('Enter English or Urdu question text.');
                
                // Verify class and subject belong to this school
                $stmt = db()->prepare("SELECT id FROM classes WHERE id = ? AND school_id = ? LIMIT 1");
                $stmt->execute([$selected_class_id, $school_id]);
                if (!$stmt->fetch()) {
                    throw new RuntimeException('Invalid class selected.');
                }
                
                $stmt = db()->prepare("SELECT id FROM subjects WHERE id = ? AND school_id = ? AND class_id = ? LIMIT 1");
                $stmt->execute([$selected_subject_id, $school_id, $selected_class_id]);
                if (!$stmt->fetch()) {
                    throw new RuntimeException('Invalid subject selected.');
                }
                
                // Verify chapter belongs to this class/subject if provided
                if ($chapter_id !== null) {
                    $stmt = db()->prepare("SELECT id FROM syllabus WHERE id = ? AND school_id = ? AND class_id = ? AND subject_id = ? LIMIT 1");
                    $stmt->execute([$chapter_id, $school_id, $selected_class_id, $selected_subject_id]);
                    if (!$stmt->fetch()) {
                        throw new RuntimeException('Invalid chapter selected.');
                    }
                }
                
                // Get school's own question bank
                $stmt = db()->prepare("SELECT id FROM question_banks WHERE owner_school_id = ? AND scope = 'school' LIMIT 1");
                $stmt->execute([$school_id]);
                $bank = $stmt->fetch();
                if (!$bank) {
                    throw new RuntimeException('School question bank not found. Please contact administrator.');
                }
                $bank_id = (int)$bank['id'];
                
                // Add question to school's own bank
            if (pm_questions_has_column('question_text_urdu', false)) {
                    $stmt = db()->prepare("
                        INSERT INTO questions (question_bank_id, school_id, class_id, subject_id, chapter_id, question_text, question_text_urdu, question_type, marks, difficulty)
                        VALUES (?,?,?,?,?,?,?,?,?,'medium')
                    ");
                    $stmt->execute([$bank_id, $school_id, $selected_class_id, $selected_subject_id, $chapter_id, $question_text, $question_text_urdu !== '' ? $question_text_urdu : null, $question_type, $marks]);
                } else {
                    $stmt = db()->prepare("
                        INSERT INTO questions (question_bank_id, school_id, class_id, subject_id, chapter_id, question_text, question_type, marks, difficulty)
                        VALUES (?,?,?,?,?,?,?,?,'medium')
                    ");
                    $stmt->execute([$bank_id, $school_id, $selected_class_id, $selected_subject_id, $chapter_id, $question_text, $question_type, $marks]);
                }
                $flash = 'Question added successfully.';
                
            } elseif ($action === 'delete_question') {
                $question_id = (int)($_POST['question_id'] ?? 0);
                
                if ($question_id <= 0) throw new RuntimeException('Invalid question ID.');
                
                // Verify question belongs to this school's bank
                $stmt = db()->prepare("
                    SELECT q.id 
                    FROM questions q
                    INNER JOIN question_banks qb ON qb.id = q.question_bank_id
                    WHERE q.id = ? AND qb.owner_school_id = ? AND qb.scope = 'school'
                    LIMIT 1
                ");
                $stmt->execute([$question_id, $school_id]);
                if (!$stmt->fetch()) {
                    throw new RuntimeException('Question not found or you do not have permission to delete it.');
                }
                
                db()->prepare("DELETE FROM questions WHERE id = ?")->execute([$question_id]);
                $flash = 'Question deleted successfully.';
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

// Get question counts per chapter
$question_counts = [];
if ($selected_class_id > 0 && $selected_subject_id > 0) {
    try {
        // Get school's own bank ID
        $stmt = db()->prepare("SELECT id FROM question_banks WHERE owner_school_id = ? AND scope = 'school' LIMIT 1");
        $stmt->execute([$school_id]);
        $bank = $stmt->fetch();
        $bank_id = $bank ? (int)$bank['id'] : 0;
        
        if ($bank_id > 0) {
            $stmt = db()->prepare("
                SELECT s.id AS chapter_id, q.question_type, COUNT(*) AS count
                FROM syllabus s
                LEFT JOIN questions q ON q.chapter_id = s.id AND q.question_bank_id = ? AND q.class_id = ? AND q.subject_id = ?
                WHERE s.school_id = ? AND s.class_id = ? AND s.subject_id = ?
                GROUP BY s.id, q.question_type
            ");
            $stmt->execute([$bank_id, $selected_class_id, $selected_subject_id, $school_id, $selected_class_id, $selected_subject_id]);
            foreach ($stmt->fetchAll() as $row) {
                $chapter_id = (int)$row['chapter_id'];
                $type = (string)($row['question_type'] ?? '');
                if ($type !== '') {
                    if (!isset($question_counts[$chapter_id])) {
                        $question_counts[$chapter_id] = [];
                    }
                    $question_counts[$chapter_id][$type] = (int)$row['count'];
                }
            }
            
            // Also count questions without chapter
            $stmt = db()->prepare("
                SELECT question_type, COUNT(*) AS count
                FROM questions
                WHERE question_bank_id = ? AND class_id = ? AND subject_id = ? AND chapter_id IS NULL
                GROUP BY question_type
            ");
            $stmt->execute([$bank_id, $selected_class_id, $selected_subject_id]);
            foreach ($stmt->fetchAll() as $row) {
                $type = (string)($row['question_type'] ?? '');
                if ($type !== '') {
                    if (!isset($question_counts[0])) {
                        $question_counts[0] = [];
                    }
                    $question_counts[0][$type] = (int)$row['count'];
                }
            }
        }
    } catch (Throwable $e) {
        // Ignore errors
    }
}
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <div>
    <h1 class="h3 fw-bold mb-1">Manage Questions</h1>
    <div class="text-muted">Create and manage questions for your school's assigned classes and subjects</div>
  </div>
</div>

<?php if ($flash !== ''): ?>
  <div class="alert alert-success alert-dismissible fade show">
    <?php echo e($flash); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
  </div>
<?php endif; ?>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger alert-dismissible fade show">
    <?php echo e($error); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
  </div>
<?php endif; ?>

<div class="row g-4">
  <!-- Selection Panel -->
  <div class="col-lg-4">
    <div class="card pm-card">
      <div class="card-body">
        <h5 class="fw-bold mb-3">Select Class & Subject</h5>
        
        <div class="mb-3">
          <label class="form-label">Class</label>
          <select class="form-select" id="pmSelectClass" onchange="pmLoadSubjects()">
            <option value="">Select Class</option>
            <?php foreach ($school_classes as $c): ?>
              <option value="<?php echo (int)$c['id']; ?>" <?php echo ((int)$c['id'] === $selected_class_id) ? 'selected' : ''; ?>>
                <?php echo e((string)$c['class_name']); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        
        <div class="mb-3">
          <label class="form-label">Subject</label>
          <select class="form-select" id="pmSelectSubject" onchange="pmLoadChapters()" <?php echo ($selected_class_id <= 0) ? 'disabled' : ''; ?>>
            <?php if ($selected_class_id <= 0): ?>
              <option value="">Select a class first</option>
            <?php elseif (empty($school_subjects)): ?>
              <option value="">No subjects assigned</option>
            <?php else: ?>
              <option value="">Select Subject</option>
              <?php foreach ($school_subjects as $s): ?>
                <option value="<?php echo (int)$s['id']; ?>" <?php echo ((int)$s['id'] === $selected_subject_id) ? 'selected' : ''; ?>>
                  <?php echo e((string)$s['subject_name']); ?>
                </option>
              <?php endforeach; ?>
            <?php endif; ?>
          </select>
        </div>
        
        <?php if (empty($school_classes)): ?>
          <div class="alert alert-warning mb-0">
            <i class="fa-solid fa-exclamation-triangle me-2"></i>
            No classes have been assigned to your school yet. Please contact your administrator.
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
  
  <!-- Questions Panel -->
  <div class="col-lg-8">
    <?php if ($selected_class_id > 0 && $selected_subject_id > 0): ?>
      <?php if (empty($units)): ?>
        <div class="card pm-card">
          <div class="card-body">
            <div class="alert alert-info mb-0">
              <i class="fa-solid fa-info-circle me-2"></i>
              No chapters/units have been added for this subject yet. You can still add questions without specifying a chapter.
            </div>
            
            <!-- Add Question Form (without chapter) -->
            <div class="mt-4">
              <h5 class="fw-bold mb-3">Add Question</h5>
              <form method="post" class="pm-ajax-post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="add_question">
                <div class="row g-2">
                  <div class="col-md-3">
                    <select class="form-select" name="question_type" required>
                      <?php foreach ($question_types as $type): ?>
                        <option value="<?php echo e($type); ?>"><?php echo e($type); ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="col-md-2">
                    <input type="number" class="form-control" name="marks" value="1" min="1" required placeholder="Marks">
                  </div>
                  <div class="col-md-4">
                    <textarea class="form-control" name="question_text" rows="2" placeholder="Question text (English)"></textarea>
                  </div>
                  <div class="col-md-3">
                    <textarea class="form-control" name="question_text_urdu" rows="2" placeholder="Question text (Urdu)"></textarea>
                  </div>
                  <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100">Add</button>
                  </div>
                </div>
              </form>
            </div>
          </div>
        </div>
      <?php else: ?>
        <!-- Chapters/Units List -->
        <div class="card pm-card mb-3">
          <div class="card-body">
            <h5 class="fw-bold mb-3">Chapters & Questions</h5>
            
            <?php foreach ($units as $unit): ?>
              <div class="card mb-3">
                <div class="card-body">
                  <div class="d-flex justify-content-between align-items-center mb-3">
                    <div>
                      <h6 class="fw-bold mb-0">
                        <?php if ($unit['chapter_no']): ?>Chapter <?php echo (int)$unit['chapter_no']; ?>: <?php endif; ?>
                        <?php echo e((string)$unit['chapter_title']); ?>
                      </h6>
                      <small class="text-muted">
                        <?php
                          $total = 0;
                          foreach ($question_types as $type) {
                              $count = (int)($question_counts[(int)$unit['id']][$type] ?? 0);
                              $total += $count;
                          }
                          echo $total . ' questions';
                        ?>
                      </small>
                    </div>
                    <button class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#chapter_<?php echo (int)$unit['id']; ?>">
                      <i class="fa-solid fa-chevron-down"></i>
                    </button>
                  </div>
                  
                  <div class="collapse" id="chapter_<?php echo (int)$unit['id']; ?>">
                    <!-- Question Type Summary -->
                    <div class="mb-3">
                      <div class="row g-2">
                        <?php foreach ($question_types as $type): ?>
                          <?php $count = (int)($question_counts[(int)$unit['id']][$type] ?? 0); ?>
                          <div class="col-md-3">
                            <div class="badge bg-<?php echo $count > 0 ? 'success' : 'secondary'; ?>-subtle text-<?php echo $count > 0 ? 'success' : 'secondary'; ?> w-100 p-2">
                              <?php echo e($type); ?>: <?php echo $count; ?>
                            </div>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    </div>
                    
                    <!-- Add Question Form -->
                    <form method="post" class="pm-ajax-post mb-3">
                      <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                      <input type="hidden" name="action" value="add_question">
                      <input type="hidden" name="chapter_id" value="<?php echo (int)$unit['id']; ?>">
                      <div class="row g-2">
                        <div class="col-md-3">
                          <select class="form-select" name="question_type" required>
                            <?php foreach ($question_types as $type): ?>
                              <option value="<?php echo e($type); ?>"><?php echo e($type); ?></option>
                            <?php endforeach; ?>
                          </select>
                        </div>
                        <div class="col-md-2">
                          <input type="number" class="form-control" name="marks" value="1" min="1" required>
                        </div>
                        <div class="col-md-4">
                          <textarea class="form-control" name="question_text" rows="2" placeholder="Question text (English)"></textarea>
                        </div>
                        <div class="col-md-3">
                          <textarea class="form-control" name="question_text_urdu" rows="2" placeholder="Question text (Urdu)"></textarea>
                        </div>
                        <div class="col-md-2">
                          <button type="submit" class="btn btn-primary w-100">Add</button>
                        </div>
                      </div>
                    </form>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
            
            <!-- Add Question Form (without chapter) -->
            <div class="card mt-3">
              <div class="card-body">
                <h6 class="fw-bold mb-3">Add Question (No Chapter)</h6>
                <form method="post" class="pm-ajax-post">
                  <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                  <input type="hidden" name="action" value="add_question">
                  <div class="row g-2">
                    <div class="col-md-3">
                      <select class="form-select" name="question_type" required>
                        <?php foreach ($question_types as $type): ?>
                          <option value="<?php echo e($type); ?>"><?php echo e($type); ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="col-md-2">
                      <input type="number" class="form-control" name="marks" value="1" min="1" required>
                    </div>
                    <div class="col-md-4">
                      <textarea class="form-control" name="question_text" rows="2" placeholder="Question text (English)"></textarea>
                    </div>
                    <div class="col-md-3">
                      <textarea class="form-control" name="question_text_urdu" rows="2" placeholder="Question text (Urdu)"></textarea>
                    </div>
                    <div class="col-md-2">
                      <button type="submit" class="btn btn-primary w-100">Add</button>
                    </div>
                  </div>
                </form>
              </div>
            </div>
          </div>
        </div>
      <?php endif; ?>
    <?php elseif ($selected_class_id > 0 && $selected_subject_id <= 0): ?>
      <div class="card pm-card">
        <div class="card-body text-center text-muted py-5">
          <i class="fa-solid fa-arrow-down fa-2x mb-3"></i>
          <p>Select a subject to manage questions for this class</p>
        </div>
      </div>
    <?php else: ?>
      <div class="card pm-card">
        <div class="card-body text-center text-muted py-5">
          <i class="fa-solid fa-arrow-left fa-2x mb-3"></i>
          <p>Select a class and subject to manage questions</p>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>

<script>
function pmLoadSubjects() {
  const classSelect = document.getElementById('pmSelectClass');
  const subjectSelect = document.getElementById('pmSelectSubject');
  
  if (!classSelect) return;
  
  const classId = classSelect.value;
  if (!classId) {
    if (subjectSelect) {
      subjectSelect.disabled = true;
      subjectSelect.innerHTML = '<option value="">Select a class first</option>';
    }
    return;
  }
  
  if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
    const params = new URLSearchParams();
    params.set('class_id', classId);
    window.PM_APP_NAV.loadPage('school_manage_questions', true, params.toString());
  } else {
    const url = new URL(window.location.href);
    url.searchParams.set('class_id', classId);
    url.searchParams.delete('subject_id');
    window.location.href = url.toString();
  }
}

function pmLoadChapters() {
  const classSelect = document.getElementById('pmSelectClass');
  const subjectSelect = document.getElementById('pmSelectSubject');
  
  if (!classSelect || !subjectSelect) return;
  
  const classId = classSelect.value;
  const subjectId = subjectSelect.value;
  
  if (!classId || !subjectId) return;
  
  if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
    const params = new URLSearchParams();
    params.set('class_id', classId);
    params.set('subject_id', subjectId);
    window.PM_APP_NAV.loadPage('school_manage_questions', true, params.toString());
  } else {
    const url = new URL(window.location.href);
    url.searchParams.set('class_id', classId);
    url.searchParams.set('subject_id', subjectId);
    window.location.href = url.toString();
  }
}

// Handle form submissions
document.addEventListener('DOMContentLoaded', function() {
  document.querySelectorAll('form.pm-ajax-post').forEach(function(form) {
    if (form.dataset.pmBound) return;
    form.dataset.pmBound = '1';
    
    form.addEventListener('submit', async function(e) {
      e.preventDefault();
      const formData = new FormData(this);
      
      try {
        const response = await fetch(window.location.href, {
          method: 'POST',
          body: formData,
          headers: { 'X-PM-PARTIAL': '1' }
        });
        
        if (!response.ok) {
          throw new Error(`HTTP error! status: ${response.status}`);
        }
        
        await response.text();
        
        // Reload page to show updated questions
        const classSelect = document.getElementById('pmSelectClass');
        const subjectSelect = document.getElementById('pmSelectSubject');
        const classId = classSelect ? classSelect.value : '';
        const subjectId = subjectSelect ? subjectSelect.value : '';
        
        if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
          const params = new URLSearchParams();
          if (classId) params.set('class_id', classId);
          if (subjectId) params.set('subject_id', subjectId);
          window.PM_APP_NAV.loadPage('school_manage_questions', true, params.toString());
        } else {
          window.location.reload();
        }
      } catch (err) {
        console.error('Error submitting form:', err);
        alert('Failed to save. Please try again.');
      }
    });
  });
});
</script>
