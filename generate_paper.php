<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['teacher', 'school_admin', 'super_admin']);
pm_ensure_bilingual_question_columns();
$pm_has_urdu_question_text = pm_questions_has_column('question_text_urdu', false);

function pm_to_roman(int $num): string
{
    if ($num <= 0) return (string)$num;
    $map = [
        'M'  => 1000,
        'CM' => 900,
        'D'  => 500,
        'CD' => 400,
        'C'  => 100,
        'XC' => 90,
        'L'  => 50,
        'XL' => 40,
        'X'  => 10,
        'IX' => 9,
        'V'  => 5,
        'IV' => 4,
        'I'  => 1,
    ];
    $out = '';
    foreach ($map as $roman => $value) {
        while ($num >= $value) {
            $out .= $roman;
            $num -= $value;
        }
    }
    return $out;
}

$page_title = 'Generate Paper - PaperMaker';
$meta_description = 'Generate and print question papers with automated random selection.';

$role = current_role() ?? '';
$school_id = current_school_id();

// Super Admin: school is chosen via GET or session (from "Generate Papers" school selector)
if ($role === 'super_admin') {
    $admin_school_id = null;
    if (isset($_GET['school_id']) && (int)$_GET['school_id'] > 0) {
        $admin_school_id = (int)$_GET['school_id'];
        $_SESSION['pm_admin_school_id'] = $admin_school_id;
    } elseif (isset($_SESSION['pm_admin_school_id']) && (int)$_SESSION['pm_admin_school_id'] > 0) {
        $admin_school_id = (int)$_SESSION['pm_admin_school_id'];
    }
    if ($admin_school_id !== null) {
        $school_id = $admin_school_id;
    }
}

if ($school_id === null) {
    if ($role === 'super_admin') {
        http_response_code(400);
        echo 'Please select a school from <a href="' . e(base_url('admin/papers/manual')) . '">Generate Papers</a> first.';
        exit;
    }
    http_response_code(400);
    echo 'This account is not linked to a school.';
    exit;
}

function pm_accessible_bank_ids(int $school_id): array
{
    // Banks linked to this school via school_question_banks, PLUS all global banks (so questions from Manage Units are included).
    $ids = [];
    try {
        $stmt = db()->prepare("SELECT question_bank_id FROM school_question_banks WHERE school_id = ?");
        $stmt->execute([$school_id]);
        foreach ($stmt->fetchAll() as $r) {
            $ids[] = (int)$r['question_bank_id'];
        }
        // Include all global question banks so questions added in Manage Units & Questions are available to every school
        try {
            $stmt = db()->query("SELECT id FROM question_banks WHERE (owner_school_id IS NULL OR scope = 'global') AND id > 0");
            if ($stmt) {
                foreach ($stmt->fetchAll() as $r) {
                    $ids[] = (int)$r['id'];
                }
            }
        } catch (Throwable $e) {
            try {
                $stmt = db()->query("SELECT id FROM question_banks WHERE owner_school_id IS NULL AND id > 0");
                if ($stmt) {
                    foreach ($stmt->fetchAll() as $r) {
                        $ids[] = (int)$r['id'];
                    }
                }
            } catch (Throwable $e2) {}
        }
        return array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));
    } catch (Throwable $e) {
        return [];
    }
}

// Handle reset request FIRST (before reading session variables)
$is_reset = isset($_POST['reset_paper']) || isset($_GET['reset_paper']);

// Reset when coming from another route or when school changed (so wizard always starts from Step 1).
// Do NOT reset on same-page reload (then pm_last_visited_page is already manual_paper/admin_generate_paper).
$pm_prev_page = (string)($_SESSION['pm_prev_page_for_generate'] ?? '');
$pm_prev_school = isset($_SESSION['pm_paper_school_id']) ? (int)$_SESSION['pm_paper_school_id'] : null;
$generate_paper_pages = ['manual_paper', 'admin_generate_paper'];
$came_from_other_route = ($pm_prev_page === '' || !in_array($pm_prev_page, $generate_paper_pages, true));
$school_changed = ($pm_prev_school !== null && $pm_prev_school !== (int)$school_id);
if ($came_from_other_route || $school_changed) {
    $is_reset = true;
}
$_SESSION['pm_paper_school_id'] = $school_id;
unset($_SESSION['pm_prev_page_for_generate']);

if ($is_reset) {
    // Clear all paper generation session variables
    unset($_SESSION['pm_paper_pattern_id']);
    unset($_SESSION['pm_paper_class_id']);
    unset($_SESSION['pm_paper_subject_id']);
    unset($_SESSION['pm_paper_chapter_ids']);
    unset($_SESSION['pm_paper_total_marks']);
    unset($_SESSION['pm_paper_step']);
    unset($_SESSION['pm_paper_candidates']);
    unset($_SESSION['pm_paper_qconfig']);
    unset($_SESSION['pm_paper_questions']);
    unset($_SESSION['pm_paper_generation_id']);
}

// Handle Save Paper (Step 6) - must run before any output
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_paper'])) {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!csrf_verify($csrf)) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Invalid session. Please refresh and try again.']);
        exit;
    }
    $paper_html = (string)($_POST['paper_html'] ?? '');
    $paper_html = trim($paper_html);
    if ($paper_html === '') {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Paper content is empty.']);
        exit;
    }
    $uid = (int)($_SESSION['user']['id'] ?? 0);
    if ($uid <= 0 || $school_id === null) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Not authorized.']);
        exit;
    }
    $save_class_id = isset($_SESSION['pm_paper_class_id']) ? (int)$_SESSION['pm_paper_class_id'] : null;
    $save_subject_id = isset($_SESSION['pm_paper_subject_id']) ? (int)$_SESSION['pm_paper_subject_id'] : null;
    $save_generation_id = isset($_SESSION['pm_paper_generation_id']) ? (int)$_SESSION['pm_paper_generation_id'] : null;
    if ($save_class_id <= 0) { $save_class_id = null; }
    if ($save_subject_id <= 0) { $save_subject_id = null; }
    if ($save_generation_id <= 0) { $save_generation_id = null; }

    $title = 'Manual Paper';
    if ($save_class_id || $save_subject_id) {
        $parts = [];
        if ($save_class_id) {
            try {
                $r = db()->prepare("SELECT class_name FROM classes WHERE id = ? AND school_id = ? LIMIT 1");
                $r->execute([$save_class_id, $school_id]);
                $row = $r->fetch();
                if ($row) { $parts[] = (string)$row['class_name']; }
            } catch (Throwable $e) {}
        }
        if ($save_subject_id) {
            try {
                $r = db()->prepare("SELECT subject_name FROM subjects WHERE id = ? AND school_id = ? LIMIT 1");
                $r->execute([$save_subject_id, $school_id]);
                $row = $r->fetch();
                if ($row) { $parts[] = (string)$row['subject_name']; }
            } catch (Throwable $e) {}
        }
        if (!empty($parts)) {
            $title .= ' - ' . implode(' - ', $parts);
        }
    }
    $title .= ' - ' . date('d M Y');

    try {
        $stmt = db()->prepare("
            INSERT INTO saved_papers (school_id, user_id, generation_id, class_id, subject_id, title, paper_html)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $school_id,
            $uid,
            $save_generation_id,
            $save_class_id,
            $save_subject_id,
            $title,
            $paper_html,
        ]);
        if (!empty($_SERVER['HTTP_X_PM_PARTIAL'])) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true]);
        } else {
            header('Location: ' . base_url($role === 'super_admin' ? 'admin/papers/saved' : ($role === 'teacher' ? 'teacher/papers/saved' : 'school/papers/saved')));
            exit;
        }
        exit;
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Failed to save paper.']);
        exit;
    }
}

// Inputs - Read from GET, REQUEST, or session (for clean URLs)
// If reset was called, skip reading from session and use defaults
$syllabus_pattern_id = 0;
$class_id = 0;
$subject_id = 0;

// Check GET first (for direct links), then REQUEST, then session (unless reset)
if (!$is_reset) {
    // Syllabus pattern (optional)
    if (isset($_GET['pattern_id']) && (int)$_GET['pattern_id'] > 0) {
        $syllabus_pattern_id = (int)$_GET['pattern_id'];
        $_SESSION['pm_paper_pattern_id'] = $syllabus_pattern_id;
    } elseif (isset($_REQUEST['pattern_id']) && (int)$_REQUEST['pattern_id'] > 0) {
        $syllabus_pattern_id = (int)$_REQUEST['pattern_id'];
        $_SESSION['pm_paper_pattern_id'] = $syllabus_pattern_id;
    } elseif (isset($_SESSION['pm_paper_pattern_id'])) {
        $syllabus_pattern_id = (int)$_SESSION['pm_paper_pattern_id'];
    }

    // Class
    if (isset($_GET['class_id']) && (int)$_GET['class_id'] > 0) {
        $class_id = (int)$_GET['class_id'];
        $_SESSION['pm_paper_class_id'] = $class_id;
    } elseif (isset($_REQUEST['class_id']) && (int)$_REQUEST['class_id'] > 0) {
        $class_id = (int)$_REQUEST['class_id'];
        $_SESSION['pm_paper_class_id'] = $class_id;
    } elseif (isset($_SESSION['pm_paper_class_id'])) {
        $class_id = (int)$_SESSION['pm_paper_class_id'];
    }

    // Subject
    if (isset($_GET['subject_id']) && (int)$_GET['subject_id'] > 0) {
        $subject_id = (int)$_GET['subject_id'];
        $_SESSION['pm_paper_subject_id'] = $subject_id;
    } elseif (isset($_REQUEST['subject_id']) && (int)$_REQUEST['subject_id'] > 0) {
        $subject_id = (int)$_REQUEST['subject_id'];
        $_SESSION['pm_paper_subject_id'] = $subject_id;
    } elseif (isset($_SESSION['pm_paper_subject_id'])) {
        $subject_id = (int)$_SESSION['pm_paper_subject_id'];
    }
}

$selected_chapters = [];
if (!$is_reset) {
    if (!empty($_GET['chapter_ids']) && is_array($_GET['chapter_ids'])) {
        $selected_chapters = array_values(array_filter(array_map('intval', $_GET['chapter_ids']), fn($v) => $v > 0));
    } elseif (!empty($_SESSION['pm_paper_chapter_ids']) && is_array($_SESSION['pm_paper_chapter_ids'])) {
        $selected_chapters = array_values(array_filter(array_map('intval', $_SESSION['pm_paper_chapter_ids']), fn($v) => $v > 0));
    }
}

if ($is_reset) {
    $total_marks = 50;
} else {
    $total_marks = isset($_GET['total_marks']) ? (int)$_GET['total_marks'] : (isset($_SESSION['pm_paper_total_marks']) ? (int)$_SESSION['pm_paper_total_marks'] : 50);
    if ($total_marks > 0) {
        $_SESSION['pm_paper_total_marks'] = $total_marks;
    }

// Exam time (in minutes) - read from GET, REQUEST, or session
$exam_time = 0;
if (isset($_GET['exam_time']) && (int)$_GET['exam_time'] > 0) {
    $exam_time = (int)$_GET['exam_time'];
    $_SESSION['pm_paper_exam_time'] = $exam_time;
} elseif (isset($_REQUEST['exam_time']) && (int)$_REQUEST['exam_time'] > 0) {
    $exam_time = (int)$_REQUEST['exam_time'];
    $_SESSION['pm_paper_exam_time'] = $exam_time;
} elseif (isset($_SESSION['pm_paper_exam_time'])) {
    $exam_time = (int)$_SESSION['pm_paper_exam_time'];
} else {
    // Default: calculate from total marks (1 mark = 1 minute, minimum 30 minutes)
    $exam_time = max(30, (int)($total_marks / 2));
}
}

// Paper layout settings (stored in session, editable on Step 4)
$paper_medium = isset($_SESSION['pm_paper_medium']) ? (string)$_SESSION['pm_paper_medium'] : 'Both';
$paper_size = isset($_SESSION['pm_paper_size']) ? (string)$_SESSION['pm_paper_size'] : 'A4';
$paper_font_size = isset($_SESSION['pm_paper_font_size']) ? (int)$_SESSION['pm_paper_font_size'] : 12;
$paper_term = isset($_SESSION['pm_paper_term']) ? (string)$_SESSION['pm_paper_term'] : '';
$paper_parts = isset($_SESSION['pm_paper_parts']) ? (string)$_SESSION['pm_paper_parts'] : 'both';
if (!in_array($paper_parts, ['objective', 'subjective', 'both'], true)) {
    $paper_parts = 'both';
}
$paper_font_family = isset($_SESSION['pm_paper_font_family']) ? (string)$_SESSION['pm_paper_font_family'] : 'Times New Roman';

// Load syllabus patterns (for optional pattern selection during paper generation)
$syllabus_patterns = [];
try {
    $syllabus_patterns = db()->query("SELECT id, name, status FROM syllabus_patterns WHERE status = 'active' ORDER BY name")->fetchAll();
} catch (Throwable $e) {
    $syllabus_patterns = [];
}

$error = '';
$notice = '';
$paper_questions = [];

// Load school info for header/print
$stmt = db()->prepare("SELECT id, school_name, school_logo, logo, address, principal_signature_path FROM schools WHERE id = ? LIMIT 1");
$stmt->execute([$school_id]);
$school = $stmt->fetch();
if (!$school) {
    http_response_code(400);
    echo 'School not found.';
    exit;
}

// Data for selects
$classes = [];

try {
    // Include global_class_id so we can optionally filter by pattern
    $stmt = db()->prepare("SELECT id, class_name, global_class_id FROM classes WHERE school_id = ? AND status='active' ORDER BY class_name");
    $stmt->execute([$school_id]);
    $classes = $stmt->fetchAll();
} catch (Throwable $e) {
    $stmt = db()->prepare("SELECT id, class_name, global_class_id FROM classes WHERE school_id = ? ORDER BY class_name");
    $stmt->execute([$school_id]);
    $classes = $stmt->fetchAll();
}

// If a syllabus pattern is selected, show only classes whose global_class_id belongs to that pattern
if ($syllabus_pattern_id > 0 && !empty($classes)) {
    try {
        $stmt = db()->prepare("
            SELECT DISTINCT global_class_id
            FROM syllabus_pattern_classes
            WHERE pattern_id = ? AND status = 'active'
        ");
        $stmt->execute([$syllabus_pattern_id]);
        $allowed = [];
        foreach ($stmt->fetchAll() as $r) {
            $gcid = (int)($r['global_class_id'] ?? 0);
            if ($gcid > 0) {
                $allowed[$gcid] = true;
            }
        }

        $classes = array_values(array_filter($classes, static function($c) use ($allowed) {
            $gcid = (int)($c['global_class_id'] ?? 0);
            // If there are no allowed entries for this pattern, no classes should appear
            if (empty($allowed)) {
                return false;
            }
            return $gcid > 0 && !empty($allowed[$gcid]);
        }));
    } catch (Throwable $e) {
        // On any failure, fall back to unfiltered classes
    }
}

$subjects = [];
if ($class_id > 0) {
    // Subjects are now attached to a Class and optionally Publisher/Series.
    try {
        // If a pattern is selected, filter subjects using the pattern's global subject list.
        // Many schools may have subjects.global_subject_id missing (NULL), so we also match by subject_name.
        $subjectsFiltered = [];
        if ($syllabus_pattern_id > 0) {
            $stmtGC = db()->prepare("SELECT global_class_id FROM classes WHERE id = ? AND school_id = ? LIMIT 1");
            $stmtGC->execute([$class_id, $school_id]);
            $gcid = $stmtGC->fetch();
            $global_class_id_for_pattern = (int)($gcid['global_class_id'] ?? 0);

            if ($global_class_id_for_pattern > 0) {
                // Get allowed global subjects for this pattern + global_class (ids + names)
                $stmtAllowed = db()->prepare("
                    SELECT DISTINCT sps.global_subject_id, gs.subject_name
                    FROM syllabus_pattern_subjects sps
                    JOIN global_subjects gs ON gs.id = sps.global_subject_id
                    WHERE sps.pattern_id = ?
                      AND sps.global_class_id = ?
                      AND sps.status = 'active'
                      AND gs.status = 'active'
                    ORDER BY gs.subject_name
                ");
                $stmtAllowed->execute([$syllabus_pattern_id, $global_class_id_for_pattern]);
                $allowedGlobalSubjectIds = [];
                $allowedNames = [];
                foreach ($stmtAllowed->fetchAll() as $r) {
                    $gsid = (int)($r['global_subject_id'] ?? 0);
                    $nm = strtolower(trim((string)($r['subject_name'] ?? '')));
                    if ($gsid > 0) $allowedGlobalSubjectIds[] = $gsid;
                    if ($nm !== '') $allowedNames[] = $nm;
                }
                $allowedGlobalSubjectIds = array_values(array_unique($allowedGlobalSubjectIds));
                $allowedNames = array_values(array_unique($allowedNames));

                if (!empty($allowedGlobalSubjectIds) || !empty($allowedNames)) {
                    $whereParts = [];
                    $params = [$school_id, $class_id];

                    if (!empty($allowedGlobalSubjectIds)) {
                        $inIds = build_in_placeholders(count($allowedGlobalSubjectIds));
                        $whereParts[] = "s.global_subject_id IN ($inIds)";
                        $params = array_merge($params, $allowedGlobalSubjectIds);
                    }
                    if (!empty($allowedNames)) {
                        // Name-based fallback for rows without global_subject_id mapping.
                        $inNames = build_in_placeholders(count($allowedNames));
                        $whereParts[] = "(s.global_subject_id IS NULL AND LOWER(s.subject_name) IN ($inNames))";
                        $params = array_merge($params, $allowedNames);
                    }

                    $stmt = db()->prepare("
                        SELECT
                          s.id,
                          s.subject_name,
                          s.global_subject_id,
                          p.name AS publisher_name,
                          se.name AS series_name
                        FROM subjects s
                        LEFT JOIN publishers p ON p.id = s.publisher_id
                        LEFT JOIN series se ON se.id = s.series_id
                        WHERE s.school_id = ?
                          AND s.class_id = ?
                          AND s.status='active'
                          AND (" . implode(' OR ', $whereParts) . ")
                        ORDER BY s.subject_name, publisher_name, series_name
                    ");
                    $stmt->execute($params);
                    $subjectsFiltered = $stmt->fetchAll();
                }
            }
        }

        if (!empty($subjectsFiltered)) {
            $subjects = $subjectsFiltered;
        } else {
            // If pattern is selected but we can't map, fall back to class subjects with a hint.
            if ($syllabus_pattern_id > 0) {
                $notice = 'No subjects matched this syllabus pattern for your school. Showing all class subjects (mapping missing).';
            }
            $stmt = db()->prepare("
                SELECT
                  s.id,
                  s.subject_name,
                  p.name AS publisher_name,
                  se.name AS series_name
                FROM subjects s
                LEFT JOIN publishers p ON p.id = s.publisher_id
                LEFT JOIN series se ON se.id = s.series_id
                WHERE s.school_id = ? AND s.class_id = ? AND s.status='active'
                ORDER BY s.subject_name, publisher_name, series_name
            ");
            $stmt->execute([$school_id, $class_id]);
            $subjects = $stmt->fetchAll();
        }
    } catch (Throwable $e) {
        // Fallback if publishers/series/status columns don't exist yet
        $stmt = db()->prepare("
            SELECT s.id, s.subject_name
            FROM subjects s
            WHERE s.school_id = ? AND s.class_id = ?
            ORDER BY s.subject_name
        ");
        $stmt->execute([$school_id, $class_id]);
        $subjects = $stmt->fetchAll();
    }
}

$chapters = [];
if ($class_id > 0 && $subject_id > 0) {
    // Get global_class_id and global_subject_id from school-level class and subject
    try {
        $stmt = db()->prepare("SELECT global_class_id FROM classes WHERE id = ? AND school_id = ? LIMIT 1");
        $stmt->execute([$class_id, $school_id]);
        $class_row = $stmt->fetch();
        
        $stmt = db()->prepare("SELECT global_subject_id FROM subjects WHERE id = ? AND school_id = ? AND class_id = ? LIMIT 1");
        $stmt->execute([$subject_id, $school_id, $class_id]);
        $subject_row = $stmt->fetch();
        
        if ($class_row && $subject_row) {
            $global_class_id = (int)$class_row['global_class_id'];
            $global_subject_id = (int)$subject_row['global_subject_id'];
            
            // Fetch units from global_units table (optionally pattern-scoped)
            $stmt = db()->prepare("
                SELECT id, unit_title AS chapter_title, unit_no AS chapter_no, status
                FROM global_units
                WHERE global_class_id = ? AND global_subject_id = ? AND status = 'active'
                  AND (
                    (? > 0 AND syllabus_pattern_id = ?)
                    OR (? = 0 AND syllabus_pattern_id IS NULL)
                  )
                ORDER BY (unit_no IS NULL), unit_no, unit_title
            ");
            $stmt->execute([
                $global_class_id,
                $global_subject_id,
                $syllabus_pattern_id,
                $syllabus_pattern_id,
                $syllabus_pattern_id
            ]);
            $chapters = $stmt->fetchAll();
        }
    } catch (Throwable $e) {
        error_log('Error fetching units: ' . $e->getMessage());
        // Fallback to old syllabus table if global_units doesn't exist
        try {
            $stmt = db()->prepare("
                SELECT id, chapter_title, chapter_no
                FROM syllabus
                WHERE school_id = ? AND class_id = ? AND subject_id = ?
                ORDER BY (chapter_no IS NULL), chapter_no, chapter_title
            ");
            $stmt->execute([$school_id, $class_id, $subject_id]);
            $chapters = $stmt->fetchAll();
        } catch (Throwable $e2) {
            // Ignore
        }
    }
}

// Resolve display labels
$class_name = '';
foreach ($classes as $c) {
    if ((int)$c['id'] === $class_id) { $class_name = (string)$c['class_name']; break; }
}
$subject_name = '';
/** Subject title only (no publisher/series) — use in paper header so the row stays compact. */
$subject_name_plain = '';
foreach ($subjects as $s) {
    if ((int)$s['id'] === $subject_id) {
        $subject_name_plain = (string)$s['subject_name'];
        $subject_name = $subject_name_plain;
        $pub = (string)($s['publisher_name'] ?? '');
        $ser = (string)($s['series_name'] ?? '');
        if ($pub !== '' || $ser !== '') {
            $subject_name .= ' (' . $pub . ', ' . $ser . ')';
        }
        break;
    }
}

function build_in_placeholders(int $count): string
{
    return implode(',', array_fill(0, $count, '?'));
}

// Handle question selection from Step 5
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['finalize_questions'])) {
    // Get selected question IDs from Step 5
    $selected_question_ids = [];
    if (!empty($_POST['selected_questions']) && is_array($_POST['selected_questions'])) {
        $selected_question_ids = array_values(array_filter(array_map('intval', $_POST['selected_questions']), fn($v) => $v > 0));
    }
    
    // Get candidates from session
    $candidates_for_selection = $_SESSION['pm_paper_candidates'] ?? [];
    $qconfig = $_SESSION['pm_paper_qconfig'] ?? [];
    
    if (empty($candidates_for_selection)) {
        $error = 'No candidate questions found. Please go back and regenerate.';
    } elseif (empty($selected_question_ids)) {
        $error = 'Please select at least one question.';
    } else {
        // Validate per-type max: no type may have more selected than total_needed
        $over_limit = false;
        $over_limit_type = '';
        foreach ($candidates_for_selection as $type => $type_data) {
            $total_needed = (int)$type_data['total_needed'];
            $count = 0;
            foreach ($type_data['questions'] as $q) {
                if (in_array((int)$q['id'], $selected_question_ids, true)) {
                    $count++;
                }
            }
            if ($count > $total_needed) {
                $over_limit = true;
                $over_limit_type = $type;
                break;
            }
        }
        if ($over_limit) {
            $error = 'Too many questions selected for "' . e($over_limit_type) . '". Please select at most the required number per type.';
        } else {
        // Build paper_questions from selected IDs
        $paper_questions = [];
        foreach ($candidates_for_selection as $type => $type_data) {
            foreach ($type_data['questions'] as $q) {
                if (in_array((int)$q['id'], $selected_question_ids, true)) {
                    $paper_questions[] = $q;
                }
            }
        }
        
        // Shuffle final paper questions
        shuffle($paper_questions);
        
        // Store in session
        $_SESSION['pm_paper_questions'] = $paper_questions;
        
        // Log generation for dashboard stats and store ID for Save Paper
        try {
            $uid = (int)($_SESSION['user']['id'] ?? 0);
            if ($uid > 0) {
                $generatedMarks = 0;
                foreach ($paper_questions as $q) { $generatedMarks += (int)$q['marks']; }
                $stmt = db()->prepare("
                    INSERT INTO paper_generations
                      (school_id, user_id, class_id, subject_id, syllabus_pattern_id, total_marks_requested, total_marks_generated, question_count, mode)
                    VALUES (?,?,?,?,?,?,?,?,?)
                ");
                $stmt->execute([
                    $school_id,
                    $uid,
                    $class_id > 0 ? $class_id : null,
                    $subject_id > 0 ? $subject_id : null,
                    $syllabus_pattern_id > 0 ? $syllabus_pattern_id : null,
                    $total_marks,
                    $generatedMarks,
                    count($paper_questions),
                    'manual'
                ]);
                $gen_id = (int)db()->lastInsertId();
                if ($gen_id > 0) {
                    $_SESSION['pm_paper_generation_id'] = $gen_id;
                }
            }
        } catch (Throwable $e) {
            // Ignore logging errors
        }
        
        $_SESSION['pm_paper_step'] = 6;
        $current_step = 6;
        }
    }
}

// Generate paper on POST when form is submitted from Step 4
// (GET with 'generate' parameter is also supported for backward compatibility)
if (isset($_POST['generate']) || isset($_GET['generate'])) {
    if ($class_id <= 0 || $subject_id <= 0 || $total_marks <= 0) {
        $error = 'Please select class, subject, and total marks.';
    } elseif (count($selected_chapters) === 0) {
        $error = 'Please select at least one unit in Step 3. Units are required to generate the paper.';
    } else {
        // Resolve selected unit names from global_units (matching by global_unit_id)
        $className = $class_name;
        $subjectName = $subject_name;
        $unitNames = [];
        if ($selected_chapters) {
            // Get global_class_id and global_subject_id
            $stmt = db()->prepare("SELECT global_class_id FROM classes WHERE id = ? AND school_id = ? LIMIT 1");
            $stmt->execute([$class_id, $school_id]);
            $class_row = $stmt->fetch();
            
            $stmt = db()->prepare("SELECT global_subject_id FROM subjects WHERE id = ? AND school_id = ? AND class_id = ? LIMIT 1");
            $stmt->execute([$subject_id, $school_id, $class_id]);
            $subject_row = $stmt->fetch();
            
            if ($class_row && $subject_row) {
                $global_class_id = (int)$class_row['global_class_id'];
                $global_subject_id = (int)$subject_row['global_subject_id'];
                
                // Fetch unit names from global_units (selected_chapters contains global_unit IDs)
                $placeholders = build_in_placeholders(count($selected_chapters));
                $stmt = db()->prepare("SELECT id, unit_title FROM global_units WHERE id IN ($placeholders) AND global_class_id = ? AND global_subject_id = ?");
                $stmtParams = array_merge($selected_chapters, [$global_class_id, $global_subject_id]);
                $stmt->execute($stmtParams);
                foreach ($stmt->fetchAll() as $r) {
                    $unitNames[] = (string)$r['unit_title'];
                }
            }
        }

        // Parse question type configuration from POST or GET
        $qconfig = [];
        if (!empty($_POST['qconfig']) && is_array($_POST['qconfig'])) {
            // Parse from POST array (form submission)
            $qconfig = $_POST['qconfig'];
        } elseif (!empty($_GET['qconfig'])) {
            // Fallback to GET (for backward compatibility)
            parse_str($_GET['qconfig'], $qconfig);
        }
        
        $bankIds = pm_accessible_bank_ids($school_id);
        if (!$bankIds) {
            $error = 'No question banks are linked to this school yet.';
        } else {
        // Fetch candidate questions (tenant scoped) grouped by question type
        // IMPORTANT: For global questions, we need to match by global_class_id/global_subject_id
        // Get global_class_id and global_subject_id for the selected class/subject
        $global_class_id = null;
        $global_subject_id = null;
        if ($class_id > 0 && $subject_id > 0) {
            $stmt = db()->prepare("SELECT global_class_id FROM classes WHERE id = ? AND school_id = ? LIMIT 1");
            $stmt->execute([$class_id, $school_id]);
            $class_row = $stmt->fetch();
            
            $stmt = db()->prepare("SELECT global_subject_id FROM subjects WHERE id = ? AND school_id = ? AND class_id = ? LIMIT 1");
            $stmt->execute([$subject_id, $school_id, $class_id]);
            $subject_row = $stmt->fetch();
            
            if ($class_row && $subject_row) {
                $global_class_id = (int)$class_row['global_class_id'];
                $global_subject_id = (int)$subject_row['global_subject_id'];
            }
        }
        
        $params = $bankIds;
        $urduSelect = $pm_has_urdu_question_text ? "q.question_text_urdu," : "NULL AS question_text_urdu,";
        $sql = "SELECT q.id, q.question_text, {$urduSelect} q.marks, q.question_type, q.type, q.difficulty, q.global_unit_id, q.image_path
                FROM questions q
                WHERE q.question_bank_id IN (" . build_in_placeholders(count($bankIds)) . ")";
        
        // Match by school-specific class/subject OR by global class/subject (for global questions)
        $sql .= " AND (";
        $sql .= "  (q.class_id = ? OR (q.class_text IS NOT NULL AND q.class_text = ?))";
        $params[] = $class_id;
        $params[] = $className;
        
        // Match by global_class_id when set (for questions from Manage Units / global banks; q.class_id may be from another school)
        if ($global_class_id > 0) {
            $sql .= " OR EXISTS (
                SELECT 1 FROM classes c 
                WHERE c.id = q.class_id 
                AND c.global_class_id = ?
            )";
            $params[] = $global_class_id;
        }
        $sql .= " )";

        // If a syllabus pattern is selected, prefer questions linked to units under that pattern.
        if ($syllabus_pattern_id > 0) {
            $sql .= " AND (q.global_unit_id IS NULL OR EXISTS (
                SELECT 1 FROM global_units gu
                WHERE gu.id = q.global_unit_id
                  AND gu.syllabus_pattern_id = ?
            ))";
            $params[] = $syllabus_pattern_id;
        }
        
        $sql .= " AND (";
        $sql .= "  (q.subject_id = ? OR (q.subject_text IS NOT NULL AND q.subject_text = ?))";
        $params[] = $subject_id;
        $params[] = $subjectName;
        
        // Match by global_subject_id when set (for questions from Manage Units / global banks)
        if ($global_subject_id > 0) {
            $sql .= " OR EXISTS (
                SELECT 1 FROM subjects s 
                WHERE s.id = q.subject_id 
                AND s.global_subject_id = ?
            )";
            $params[] = $global_subject_id;
        }
        $sql .= " )";

        if (count($selected_chapters) > 0) {
            // Filter by global_unit_id (units are from global_units table)
            // selected_chapters contains global_unit IDs
            $sql .= " AND (global_unit_id IN (" . build_in_placeholders(count($selected_chapters)) . ")";
            $params = array_merge($params, $selected_chapters);
            if ($unitNames) {
                // Also match by unit title if available (for backward compatibility with chapter_text)
                $sql .= " OR (chapter_text IS NOT NULL AND chapter_text IN (" . build_in_placeholders(count($unitNames)) . "))";
                $params = array_merge($params, $unitNames);
            }
            $sql .= ")";
        }

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $all_candidates = $stmt->fetchAll();

        if (empty($all_candidates)) {
            $error = 'No questions found for the selected criteria.';
        } else {
            // Group by question type and filter by configuration
            $candidates_by_type = [];
            $pm_enabled_types = [];
            foreach ($all_candidates as $q) {
                $type = trim((string)($q['question_type'] ?? $q['type'] ?? ''));
                if ($type === '') continue;
                
                // Normalize type name (handle variations)
                $type_normalized = ucfirst(strtolower(str_replace(' ', '', $type)));
                $config_key = strtolower(str_replace(' ', '_', $type));
                
                // Check if this type is enabled
                // IMPORTANT: Unchecked checkboxes don't send values in POST
                // So if the key exists, it means checkbox was checked (value='1')
                // If key doesn't exist BUT qconfig has other keys, it means checkbox was unchecked (exclude it)
                $enabled_key = $config_key . '_enabled';
                $is_enabled = false; // Default to disabled for safety
                
                // If qconfig array is not empty, it means form was submitted
                // Only include types that are explicitly enabled (key exists and value is '1')
                if (!empty($qconfig)) {
                    // Form was submitted - only include if explicitly enabled
                    if (isset($qconfig[$enabled_key])) {
                        $is_enabled = ($qconfig[$enabled_key] === '1' || $qconfig[$enabled_key] === 1 || $qconfig[$enabled_key] === true);
                    }
                    // If key doesn't exist in qconfig, checkbox was unchecked, so is_enabled stays false
                } else {
                    // If qconfig is empty, form might not have been submitted properly
                    // Default to enabled for backward compatibility, but log a warning
                    $is_enabled = true;
                }
                
                if ($is_enabled) {
                    $pm_enabled_types[$type] = true;
                    if (!isset($candidates_by_type[$type])) {
                        $candidates_by_type[$type] = [];
                    }
                    $candidates_by_type[$type][] = $q;
                }
            }

            // If a selected type has an OR group target type, include that target type too (even if unchecked),
            // so Step 5 can show both sides of the OR choice.
            if (!empty($qconfig) && !empty($pm_enabled_types)) {
                foreach (array_keys($pm_enabled_types) as $typeA) {
                    $keyA = strtolower(str_replace(' ', '_', $typeA));
                    $targetLabel = (string)($qconfig[$keyA . '_or_group'] ?? '');
                    $targetLabel = trim($targetLabel);
                    if ($targetLabel === '') continue;
                    // Find actual matching type name from available candidates (case-insensitive)
                    $targetType = '';
                    foreach ($all_candidates as $qq) {
                        $tt = trim((string)($qq['question_type'] ?? $qq['type'] ?? ''));
                        if ($tt !== '' && strcasecmp($tt, $targetLabel) === 0) {
                            $targetType = $tt;
                            break;
                        }
                    }
                    if ($targetType === '') {
                        $targetType = $targetLabel;
                    }
                    if (isset($candidates_by_type[$targetType])) continue;
                    foreach ($all_candidates as $qq) {
                        $tt = trim((string)($qq['question_type'] ?? $qq['type'] ?? ''));
                        if ($tt === '' || strcasecmp($tt, $targetType) !== 0) continue;
                        if (!isset($candidates_by_type[$targetType])) $candidates_by_type[$targetType] = [];
                        $candidates_by_type[$targetType][] = $qq;
                    }
                }
            }
            
            if (empty($candidates_by_type)) {
                // More helpful error - check if we have questions but they're all disabled
                $total_questions_found = count($all_candidates);
                $enabled_types = [];
                foreach ($all_candidates as $q) {
                    $type = trim((string)($q['question_type'] ?? $q['type'] ?? ''));
                    if ($type !== '') {
                        $config_key = strtolower(str_replace(' ', '_', $type));
                        $enabled_key = $config_key . '_enabled';
                        if (!isset($qconfig[$enabled_key]) || $qconfig[$enabled_key] === '1') {
                            $enabled_types[$type] = true;
                        }
                    }
                }
                
                if ($total_questions_found > 0 && !empty($enabled_types)) {
                    $error = 'No question types selected. Please check at least one question type checkbox in Step 4. Found ' . $total_questions_found . ' questions.';
                } elseif ($total_questions_found > 0) {
                    $error = 'All question types are disabled. Please enable at least one question type checkbox in Step 4.';
                } else {
                    $error = 'No questions found for the selected criteria. Please check your class, subject, and units selection.';
                }
            } else {
                // Store candidate questions grouped by type in session for Step 5 selection
                // Also store configuration for each type
                $candidates_for_selection = [];
                foreach ($candidates_by_type as $type => $type_questions) {
                    $config_key = strtolower(str_replace(' ', '_', $type));
                    $marks_per_q = (int)($qconfig[$config_key . '_marks'] ?? 1);
                    $total_needed = (int)($qconfig[$config_key . '_total'] ?? 5);
                    $must_attempt = (int)($qconfig[$config_key . '_must'] ?? $total_needed);

                    $type_lower = strtolower($type);
                    $default_section = (
                        strpos($type_lower, 'mcq') !== false ||
                        strpos($type_lower, 'blank') !== false ||
                        strpos($type_lower, 'true') !== false ||
                        strpos($type_lower, 'false') !== false
                    ) ? 'Objective' : 'Subjective';
                    $section_val = (string)($qconfig[$config_key . '_section'] ?? $default_section);
                    if ($section_val !== 'Objective' && $section_val !== 'Subjective') {
                        $section_val = $default_section;
                    }
                    $or_group_val = (string)($qconfig[$config_key . '_or_group'] ?? '');
                    $or_group_val = trim($or_group_val);

                    // If this type was pulled in only because it's an OR target, inherit config from its partner.
                    if ($or_group_val === '' && !isset($qconfig[$config_key . '_enabled'])) {
                        foreach ($qconfig as $k => $v) {
                            if (!str_ends_with((string)$k, '_or_group')) continue;
                            $maybeKey = substr((string)$k, 0, -strlen('_or_group'));
                            $maybeLabel = trim((string)$v);
                            if ($maybeLabel === '' || strcasecmp($maybeLabel, $type) !== 0) continue;
                            $marks_per_q = (int)($qconfig[$maybeKey . '_marks'] ?? $marks_per_q);
                            $total_needed = (int)($qconfig[$maybeKey . '_total'] ?? $total_needed);
                            $must_attempt = (int)($qconfig[$maybeKey . '_must'] ?? $must_attempt);
                            $section_val = (string)($qconfig[$maybeKey . '_section'] ?? $section_val);
                            $or_group_val = trim((string)($maybeKey !== '' ? str_replace('_', ' ', $maybeLabel) : $maybeLabel));
                            break;
                        }
                    }

                    // Clamp totals so they never exceed available candidates
                    $available_count = count($type_questions);
                    if ($available_count <= 0) {
                        continue;
                    }
                    if ($total_needed > $available_count) {
                        $total_needed = $available_count;
                    } elseif ($total_needed < 0) {
                        $total_needed = 0;
                    }
                    if ($must_attempt > $total_needed) {
                        $must_attempt = $total_needed;
                    } elseif ($must_attempt < 0) {
                        $must_attempt = 0;
                    }
                    
                    // Store all candidates with their marks and section metadata
                    foreach ($type_questions as &$q) {
                        $q['marks'] = $marks_per_q;
                        $q['type'] = $type;
                        $q['section'] = $section_val;
                        $q['or_group'] = $or_group_val;
                    }
                    unset($q);
                    
                    $candidates_for_selection[$type] = [
                        'questions' => $type_questions,
                        'marks_per_q' => $marks_per_q,
                        'total_needed' => $total_needed,
                        'must_attempt' => $must_attempt,
                        'available' => $available_count,
                        'section' => $section_val,
                        'or_group' => $or_group_val,
                    ];
                }
                
                // Store in session for Step 5
                $_SESSION['pm_paper_candidates'] = $candidates_for_selection;
                $_SESSION['pm_paper_qconfig'] = $qconfig;
                
                // Move to Step 5 for question selection
                $_SESSION['pm_paper_step'] = 5;
                $current_step = 5;
            }
        }
        }
    }
}

// Handle selection updates (when dropdown/step changes) - MUST be before actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (!empty($_POST['update_selection']) || !empty($_SERVER['HTTP_X_PM_UPDATE_SELECTION']))) {
    $update_pattern_id = isset($_POST['pattern_id']) ? (int)$_POST['pattern_id'] : 0;
    $pattern_reset = !empty($_POST['pattern_reset']);
    $update_class_id = isset($_POST['class_id']) ? (int)$_POST['class_id'] : 0;
    $update_subject_id = isset($_POST['subject_id']) ? (int)$_POST['subject_id'] : 0;
    $update_step = isset($_POST['step']) ? (int)$_POST['step'] : 0;
    
    // Update exam time if provided
    if (isset($_POST['exam_time']) && (int)$_POST['exam_time'] > 0) {
        $exam_time = (int)$_POST['exam_time'];
        $_SESSION['pm_paper_exam_time'] = $exam_time;
    }

    // Update paper layout settings if provided
    if (isset($_POST['paper_medium'])) {
        $paper_medium = trim((string)$_POST['paper_medium']);
        if ($paper_medium === '') {
            $paper_medium = 'Both';
        }
        $_SESSION['pm_paper_medium'] = $paper_medium;
    }
    if (isset($_POST['paper_size'])) {
        $paper_size = trim((string)$_POST['paper_size']);
        if ($paper_size === '') {
            $paper_size = 'A4';
        }
        $_SESSION['pm_paper_size'] = $paper_size;
    }
    if (isset($_POST['paper_font_size'])) {
        $paper_font_size = (int)$_POST['paper_font_size'];
        if ($paper_font_size <= 0) {
            $paper_font_size = 12;
        }
        $_SESSION['pm_paper_font_size'] = $paper_font_size;
    }
    if (isset($_POST['paper_term'])) {
        $paper_term = trim((string)$_POST['paper_term']);
        $_SESSION['pm_paper_term'] = $paper_term;
    }
    if (isset($_POST['paper_parts'])) {
        $p = trim((string)$_POST['paper_parts']);
        if (in_array($p, ['objective', 'subjective', 'both'], true)) {
            $_SESSION['pm_paper_parts'] = $p;
        }
    }
    if (isset($_POST['paper_font_family'])) {
        $paper_font_family = trim((string)$_POST['paper_font_family']);
        if ($paper_font_family !== '') {
            $_SESSION['pm_paper_font_family'] = $paper_font_family;
        }
    }
    
    // Update syllabus pattern selection
    if ($update_pattern_id > 0) {
        $_SESSION['pm_paper_pattern_id'] = $update_pattern_id;
        $syllabus_pattern_id = $update_pattern_id;
    } elseif ($pattern_reset && isset($_POST['pattern_id'])) {
        // Explicit reset of pattern
        $syllabus_pattern_id = 0;
        unset($_SESSION['pm_paper_pattern_id']);
    }

    // If pattern reset is requested, also clear class/subject/chapters so user starts fresh
    if ($pattern_reset) {
        $update_class_id = 0;
        $update_subject_id = 0;
        unset($_SESSION['pm_paper_class_id'], $_SESSION['pm_paper_subject_id'], $_SESSION['pm_paper_chapter_ids']);
        $class_id = 0;
        $subject_id = 0;
        $selected_chapters = [];
    }

    if ($update_class_id > 0) {
        $_SESSION['pm_paper_class_id'] = $update_class_id;
        $class_id = $update_class_id;
        // When class changes, clear subject + chapters so we don't show mismatched selections.
        unset($_SESSION['pm_paper_subject_id'], $_SESSION['pm_paper_chapter_ids']);
        $subject_id = 0;
        $selected_chapters = [];
    }
    if ($update_subject_id > 0) {
        $_SESSION['pm_paper_subject_id'] = $update_subject_id;
        $subject_id = $update_subject_id;
        // When subject changes, clear selected chapters for the new subject.
        unset($_SESSION['pm_paper_chapter_ids']);
        $selected_chapters = [];
    }
    if ($update_step > 0) {
        // When coming from Step 3 (form submit), require at least one unit before moving to step 4.
        // When going back from Step 5 (AJAX with X-PM-PARTIAL), allow setting step to 4 without chapter_ids.
        if ($update_step === 4 && empty($_SERVER['HTTP_X_PM_PARTIAL'])) {
            $chapters_in_post = !empty($_POST['chapter_ids']) && is_array($_POST['chapter_ids'])
                ? array_values(array_filter(array_map('intval', $_POST['chapter_ids']), fn($v) => $v > 0))
                : [];
            if (count($chapters_in_post) > 0) {
                $_SESSION['pm_paper_step'] = $update_step;
            }
        } else {
            $_SESSION['pm_paper_step'] = $update_step;
        }
    }
    
    // Update selected chapters if provided
    if (!empty($_POST['chapter_ids']) && is_array($_POST['chapter_ids'])) {
        $update_chapters = array_values(array_filter(array_map('intval', $_POST['chapter_ids']), fn($v) => $v > 0));
        $_SESSION['pm_paper_chapter_ids'] = $update_chapters;
        $selected_chapters = $update_chapters;
    }
    
    // Only return JSON when the client explicitly sent X-PM-PARTIAL (AJAX).
    // When the form is submitted normally (e.g. Step 3 "Continue to Options"), no header is sent,
    // so we redirect to the full page URL so the user sees the app with the updated step.
    if (!empty($_SERVER['HTTP_X_PM_PARTIAL'])) {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'pattern_id' => $update_pattern_id,
            'class_id' => $update_class_id,
            'subject_id' => $update_subject_id,
            'step' => $update_step,
            'chapter_ids' => $update_chapters ?? []
        ]);
        exit;
    }
    // Form POST (no X-PM-PARTIAL): redirect so browser loads full page with updated step
    $redirect = ($role === 'super_admin')
        ? base_url('admin/papers/generate')
        : ($role === 'teacher' ? base_url('teacher/manual-paper') : base_url('school/manual-paper'));
    if ($role === 'super_admin' && $school_id) {
        $redirect .= (strpos($redirect, '?') !== false ? '&' : '?') . 'school_id=' . (int)$school_id;
    }
    header('Location: ' . $redirect);
    exit;
}

// Determine current step
$current_step = 1;
if ($class_id > 0) $current_step = 2;
if ($class_id > 0 && $subject_id > 0) $current_step = 3;
if ($class_id > 0 && $subject_id > 0 && count($selected_chapters) > 0) $current_step = 4;
if (isset($_GET['step'])) {
    $req_step = (int)$_GET['step'];
    if ($req_step >= 1 && $req_step <= 6) {
        $current_step = $req_step;
        $_SESSION['pm_paper_step'] = $current_step;
    }
} elseif (isset($_SESSION['pm_paper_step'])) {
    $req_step = (int)$_SESSION['pm_paper_step'];
    if ($req_step >= 1 && $req_step <= 6) {
        $current_step = $req_step;
    }
}

// Step 6: Header layout selection (stored in session)
if (isset($_GET['header_layout'])) {
    $hl = (int)$_GET['header_layout'];
    if ($hl >= 1 && $hl <= 20) {
        $_SESSION['pm_paper_header_layout'] = $hl;
    }
}
// Step 6: Paper header font size (stored in session)
if (isset($_GET['header_font_size'])) {
    $hfs = (int)$_GET['header_font_size'];
    if ($hfs >= 8 && $hfs <= 24) {
        $_SESSION['pm_paper_header_font_size'] = $hfs;
    }
}
// Load paper questions from session if available
if (!empty($_SESSION['pm_paper_questions']) && is_array($_SESSION['pm_paper_questions'])) {
    $paper_questions = $_SESSION['pm_paper_questions'];
    if ($current_step < 6) {
        $current_step = 6;
    }
}

// Support rendering inside app shell (no nested header/footer)
$is_partial = defined('PM_PARTIAL') && PM_PARTIAL === true;
$pm_is_admin_generate = ($role === 'super_admin');
if (!$is_partial) {
    require_once __DIR__ . '/includes/header.php';
}
?>

<!-- Wizard Header -->
<div class="pm-wizard-header mb-4 no-print">
  <div class="d-flex align-items-center gap-3 mb-3">
    <div class="pm-wizard-icon">
      <i class="fa-regular fa-file-lines"></i>
    </div>
    <div>
      <h1 class="h3 fw-bold mb-1 no-print">Generate Manual Paper</h1>
      <div class="pm-wizard-breadcrumb">
        <?php
          $pattern_name = '';
          if (!empty($syllabus_patterns) && $syllabus_pattern_id > 0) {
              foreach ($syllabus_patterns as $p) {
                  if ((int)$p['id'] === $syllabus_pattern_id) {
                      $pattern_name = (string)$p['name'];
                      break;
                  }
              }
          }
        ?>
        <?php if ($pattern_name): ?>
          <span class="pm-breadcrumb-item"><?php echo e($pattern_name); ?></span>
        <?php endif; ?>
        <?php if ($class_name): ?>
          <?php if ($pattern_name): ?><span class="pm-breadcrumb-sep">/</span><?php endif; ?>
          <span class="pm-breadcrumb-item"><?php echo e($class_name); ?></span>
        <?php endif; ?>
        <?php if ($subject_name): ?>
          <?php if ($class_name || $pattern_name): ?><span class="pm-breadcrumb-sep">/</span><?php endif; ?>
          <span class="pm-breadcrumb-item"><?php echo strtoupper(e($subject_name)); ?></span>
        <?php endif; ?>
        <?php if (!$class_name && !$subject_name): ?>
          <span class="text-muted">
            <?php if (!empty($syllabus_patterns)): ?>
              Start by selecting a syllabus pattern and class
            <?php else: ?>
              Start by selecting a class
            <?php endif; ?>
          </span>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Progress Tracker -->
  <div class="pm-progress-tracker">
    <?php
    $steps = [
      1 => ['label' => 'Select Class', 'icon' => 'fa-check'],
      2 => ['label' => 'Select Subject', 'icon' => 'fa-check'],
      3 => ['label' => 'Select Units', 'icon' => 'fa-3'],
      4 => ['label' => 'Options', 'icon' => 'fa-4'],
      5 => ['label' => 'Select Questions', 'icon' => 'fa-5'],
      6 => ['label' => 'Generated Paper', 'icon' => 'fa-6'],
    ];
    foreach ($steps as $step_num => $step_info):
      $is_completed = $step_num < $current_step;
      $is_active = $step_num === $current_step;
      $is_pending = $step_num > $current_step;
    ?>
      <div class="pm-step <?php echo $is_completed ? 'completed' : ($is_active ? 'active' : 'pending'); ?> pm-step-clickable" 
           data-step="<?php echo $step_num; ?>" 
           onclick="pmGoToStep(<?php echo $step_num; ?>)"
           title="Go to <?php echo e($step_info['label']); ?>">
        <div class="pm-step-circle">
          <?php if ($is_completed): ?>
            <i class="fa-solid fa-check"></i>
          <?php else: ?>
            <span><?php echo $step_num; ?></span>
          <?php endif; ?>
        </div>
        <div class="pm-step-label"><?php echo e($step_info['label']); ?></div>
      </div>
      <?php if ($step_num < 6): ?>
        <div class="pm-step-connector <?php echo $is_completed ? 'completed' : ($is_active ? 'active' : 'pending'); ?>"></div>
      <?php endif; ?>
    <?php endforeach; ?>
  </div>
</div>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger alert-dismissible fade show" role="alert">
    <?php echo e($error); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
  </div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
  <div class="alert alert-warning alert-dismissible fade show" role="alert">
    <?php echo e($notice); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
  </div>
<?php endif; ?>

<!-- Step Content -->
<div class="pm-wizard-content">
  <?php if ($current_step === 1): ?>
    <!-- Step 1: Select Class -->
    <div class="pm-step-content">
      <h2 class="h5 fw-bold mb-4">Select Pattern &amp; Class</h2>
      <?php if (!empty($syllabus_patterns)): ?>
        <div class="mb-4">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <label class="form-label mb-0">Syllabus Pattern <span class="text-danger">*</span></label>
            <?php if ($syllabus_pattern_id > 0): ?>
              <button type="button" class="btn btn-sm btn-outline-secondary" onclick="pmSelectPattern('')">
                <i class="fa-solid fa-arrow-rotate-left me-1"></i>Change Pattern
              </button>
            <?php endif; ?>
          </div>

          <?php if ($syllabus_pattern_id <= 0): ?>
            <div class="row g-3" id="pmPatternCards">
              <?php foreach ($syllabus_patterns as $pat): ?>
                <?php $pid = (int)$pat['id']; ?>
                <div class="col-md-4 col-lg-3">
                  <div class="pm-selection-card"
                       data-pattern-id="<?php echo $pid; ?>"
                       onclick="pmSelectPattern(<?php echo $pid; ?>)">
                    <div class="pm-card-icon">
                      <i class="fa-solid fa-layer-group"></i>
                    </div>
                    <div class="pm-card-title"><?php echo e((string)$pat['name']); ?></div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <?php
              $currentPattern = null;
              foreach ($syllabus_patterns as $pat) {
                if ((int)$pat['id'] === $syllabus_pattern_id) { $currentPattern = $pat; break; }
              }
            ?>
            <?php if ($currentPattern): ?>
              <div class="row g-3" id="pmPatternCards">
                <div class="col-md-4 col-lg-3">
                  <div class="pm-selection-card selected">
                    <div class="pm-card-icon">
                      <i class="fa-solid fa-layer-group"></i>
                    </div>
                    <div class="pm-card-title"><?php echo e((string)$currentPattern['name']); ?></div>
                  </div>
                </div>
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($syllabus_patterns) && $syllabus_pattern_id <= 0): ?>
        <div class="alert alert-info">
          <i class="fa-solid fa-info-circle me-2"></i>
          Please select a syllabus pattern above to see available classes.
        </div>
      <?php else: ?>
        <div class="row g-3" id="pmClassCards">
          <?php if (empty($classes)): ?>
            <div class="col-12">
              <div class="alert alert-info">No classes available. Please contact your administrator.</div>
            </div>
          <?php else: ?>
            <?php foreach ($classes as $c): ?>
              <div class="col-md-4 col-lg-3">
                <div class="pm-selection-card <?php echo ((int)$c['id'] === $class_id) ? 'selected' : ''; ?>" 
                     data-class-id="<?php echo (int)$c['id']; ?>"
                     onclick="pmSelectClass(<?php echo (int)$c['id']; ?>)">
                  <div class="pm-card-icon">
                    <i class="fa-solid fa-graduation-cap"></i>
                  </div>
                  <div class="pm-card-title"><?php echo e((string)$c['class_name']); ?></div>
                  <?php if ((int)$c['id'] === $class_id): ?>
                    <div class="pm-card-check"><i class="fa-solid fa-check-circle"></i></div>
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

  <?php elseif ($current_step === 2): ?>
    <!-- Step 2: Select Subject -->
    <div class="pm-step-content">
      <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="h5 fw-bold mb-0">Select a Subject</h2>
        <button class="btn btn-sm btn-outline-secondary" onclick="pmGoToStep(1)">
          <i class="fa-solid fa-arrow-left me-1"></i>Change Class
        </button>
      </div>
      <div class="row g-3" id="pmSubjectCards">
        <?php if (empty($subjects)): ?>
          <div class="col-12">
            <div class="alert alert-warning">No subjects available for this class. Please select a different class.</div>
          </div>
        <?php else: ?>
          <?php foreach ($subjects as $s): ?>
            <?php
              $label = (string)$s['subject_name'];
              $pub = (string)($s['publisher_name'] ?? '');
              $ser = (string)($s['series_name'] ?? '');
              $subj_id = (int)$s['id'];
            ?>
            <div class="col-md-4 col-lg-3">
              <div class="pm-selection-card <?php echo ($subj_id === $subject_id) ? 'selected' : ''; ?>" 
                   data-subject-id="<?php echo $subj_id; ?>"
                   onclick="pmSelectSubject(<?php echo $subj_id; ?>)">
                <div class="pm-card-icon">
                  <i class="fa-solid fa-book"></i>
                </div>
                <div class="pm-card-title"><?php echo e($label); ?></div>
                <?php if ($pub || $ser): ?>
                  <div class="pm-card-subtitle"><?php echo e($pub . ($ser ? ' • ' . $ser : '')); ?></div>
                <?php endif; ?>
                <?php if ($subj_id === $subject_id): ?>
                  <div class="pm-card-check"><i class="fa-solid fa-check-circle"></i></div>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>

  <?php elseif ($current_step === 3): ?>
    <!-- Step 3: Select Units/Chapters (required) -->
    <div class="pm-step-content">
      <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="h5 fw-bold mb-0">Select Units <span class="text-danger">*</span></h2>
        <button class="btn btn-sm btn-outline-secondary" onclick="pmGoToStep(2)">
          <i class="fa-solid fa-arrow-left me-1"></i>Change Subject
        </button>
      </div>
      <?php if (empty($chapters)): ?>
        <div class="alert alert-warning mb-3">
          <i class="fa-solid fa-exclamation-triangle me-2"></i>
          No units found for this subject. Add units in <strong>Manage Units &amp; Questions</strong> for this class and subject, then try again.
        </div>
        <p class="text-muted small">You cannot proceed until at least one unit exists and is selected.</p>
      <?php else: ?>
        <form method="post" action="" id="pmStep3Form" onsubmit="return typeof pmStep3Validate === 'function' ? pmStep3Validate(event) : true;">
          <input type="hidden" name="update_selection" value="1">
          <input type="hidden" name="step" value="4">
          <input type="hidden" name="class_id" value="<?php echo (int)$class_id; ?>">
          <input type="hidden" name="subject_id" value="<?php echo (int)$subject_id; ?>">
        <div class="alert alert-light border mb-3">
          <i class="fa-solid fa-info-circle me-2 text-primary"></i>
          <strong>Required:</strong> Select at least one unit to continue. Questions will be drawn only from selected units.
        </div>
        <div class="mb-3">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="text-muted small">Select one or more units.</span>
            <button type="button" class="btn btn-sm btn-link p-0" onclick="pmToggleAllChapters()">
              <span id="pmToggleChaptersText">Select All</span>
            </button>
          </div>
        </div>
        <div class="row g-3" id="pmChapterCards">
          <?php foreach ($chapters as $ch): ?>
            <?php
              $cid = (int)$ch['id'];
              $checked = in_array($cid, $selected_chapters, true);
              $label = (string)$ch['chapter_title'];
              $ch_no = !empty($ch['chapter_no']) ? (int)$ch['chapter_no'] : null;
            ?>
            <div class="col-md-4 col-lg-3">
              <div class="pm-selection-card pm-chapter-card <?php echo $checked ? 'selected' : ''; ?>" 
                   data-chapter-id="<?php echo $cid; ?>"
                   onclick="pmToggleChapter(<?php echo $cid; ?>)">
                <div class="pm-card-icon">
                  <i class="fa-solid fa-list"></i>
                </div>
                <div class="pm-card-title">
                  <?php if ($ch_no): ?>Unit <?php echo $ch_no; ?>: <?php endif; ?>
                  <?php echo e($label); ?>
                </div>
                <?php if ($checked): ?>
                  <div class="pm-card-check"><i class="fa-solid fa-check-circle"></i></div>
                <?php endif; ?>
                <input type="checkbox" class="pm-chapter-check d-none" name="chapter_ids[]" value="<?php echo $cid; ?>" <?php echo $checked ? 'checked' : ''; ?>>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="mt-4 d-flex gap-2 align-items-center">
          <button type="submit" class="btn btn-primary" id="pmStep3ContinueBtn">
            Continue to Options <i class="fa-solid fa-arrow-right ms-2"></i>
          </button>
          <span class="text-danger small" id="pmStep3UnitsError" style="display: none;">Select at least one unit.</span>
        </div>
        </form>
      <?php endif; ?>
    </div>

  <?php elseif ($current_step === 4): ?>
    <!-- Step 4: Question Type Configuration -->
    <?php
      // Get available question types and counts for selected units
      $question_type_counts = [];
      // Load question types from DB (fallback to defaults)
      $question_types_list = [];
      try {
        $qtRows = db()->query("SELECT label FROM question_types WHERE is_active = 1 ORDER BY sort_order, id")->fetchAll();
        foreach ($qtRows as $r) {
          $lbl = trim((string)$r['label']);
          if ($lbl !== '') $question_types_list[] = $lbl;
        }
      } catch (Throwable $e) {
        $question_types_list = [];
      }
      if (empty($question_types_list)) {
        $question_types_list = ['MCQS', 'Blanks', 'True False', 'Short', 'Writing Skill', 'Story', 'Words Meaning', 'Describe Given Picture', 'Reading Comprehensions Paragraph', 'Essay', 'Singular Plural', 'Paragraph', 'Grammar'];
      }
      
      if ($class_id > 0 && $subject_id > 0) {
        $bankIds = pm_accessible_bank_ids($school_id);
        if ($bankIds) {
          // Get global_class_id and global_subject_id for matching global questions
          $global_class_id = null;
          $global_subject_id = null;
          $stmt = db()->prepare("SELECT global_class_id FROM classes WHERE id = ? AND school_id = ? LIMIT 1");
          $stmt->execute([$class_id, $school_id]);
          $class_row = $stmt->fetch();
          
          $stmt = db()->prepare("SELECT global_subject_id FROM subjects WHERE id = ? AND school_id = ? AND class_id = ? LIMIT 1");
          $stmt->execute([$subject_id, $school_id, $class_id]);
          $subject_row = $stmt->fetch();
          
          if ($class_row && $subject_row) {
              $global_class_id = (int)$class_row['global_class_id'];
              $global_subject_id = (int)$subject_row['global_subject_id'];
          }
          
          $params = $bankIds;
          $sql = "SELECT q.question_type, COUNT(*) AS count FROM questions q WHERE q.question_bank_id IN (" . build_in_placeholders(count($bankIds)) . ")";
          
          // Filter by class/subject - match by school-specific OR global (for global questions)
          $className = $class_name;
          $subjectName = $subject_name;
          $sql .= " AND (";
          $sql .= "  (q.class_id = ? OR (q.class_text IS NOT NULL AND q.class_text = ?))";
          $params[] = $class_id;
          $params[] = $className;
          
          if ($global_class_id > 0) {
              $sql .= " OR EXISTS (SELECT 1 FROM classes c WHERE c.id = q.class_id AND c.global_class_id = ?)";
              $params[] = $global_class_id;
          }
          $sql .= " )";

          // If a syllabus pattern is selected, prefer questions linked to units under that pattern.
          if ($syllabus_pattern_id > 0) {
              $sql .= " AND (q.global_unit_id IS NULL OR EXISTS (
                  SELECT 1 FROM global_units gu
                  WHERE gu.id = q.global_unit_id
                    AND gu.syllabus_pattern_id = ?
              ))";
              $params[] = $syllabus_pattern_id;
          }
          
          $sql .= " AND (";
          $sql .= "  (q.subject_id = ? OR (q.subject_text IS NOT NULL AND q.subject_text = ?))";
          $params[] = $subject_id;
          $params[] = $subjectName;
          
          if ($global_subject_id > 0) {
              $sql .= " OR EXISTS (SELECT 1 FROM subjects s WHERE s.id = q.subject_id AND s.global_subject_id = ?)";
              $params[] = $global_subject_id;
          }
          $sql .= " )";
          
          // Filter by selected units (global_units) if any
          $unitNames = [];
          if (count($selected_chapters) > 0) {
            // Get global_class_id and global_subject_id
            $stmt = db()->prepare("SELECT global_class_id FROM classes WHERE id = ? AND school_id = ? LIMIT 1");
            $stmt->execute([$class_id, $school_id]);
            $class_row = $stmt->fetch();
            
            $stmt = db()->prepare("SELECT global_subject_id FROM subjects WHERE id = ? AND school_id = ? AND class_id = ? LIMIT 1");
            $stmt->execute([$subject_id, $school_id, $class_id]);
            $subject_row = $stmt->fetch();
            
            if ($class_row && $subject_row) {
              $global_class_id = (int)$class_row['global_class_id'];
              $global_subject_id = (int)$subject_row['global_subject_id'];
              
              // Fetch unit names from global_units (selected_chapters contains global_unit IDs)
              $placeholders = build_in_placeholders(count($selected_chapters));
              $stmt = db()->prepare("SELECT id, unit_title FROM global_units WHERE id IN ($placeholders) AND global_class_id = ? AND global_subject_id = ?");
              $stmtParams = array_merge($selected_chapters, [$global_class_id, $global_subject_id]);
              $stmt->execute($stmtParams);
              foreach ($stmt->fetchAll() as $r) {
                $unitNames[] = (string)$r['unit_title'];
              }
            }
            
            // Filter by global_unit_id (units are from global_units table)
            $sql .= " AND (q.global_unit_id IN (" . build_in_placeholders(count($selected_chapters)) . ")";
            $params = array_merge($params, $selected_chapters);
            if ($unitNames) {
              // Also match by unit title if available (for backward compatibility with chapter_text)
              $sql .= " OR (q.chapter_text IS NOT NULL AND q.chapter_text IN (" . build_in_placeholders(count($unitNames)) . "))";
              $params = array_merge($params, $unitNames);
            }
            $sql .= ")";
          }
          
          $sql .= " GROUP BY question_type";
          
          try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $row) {
              $type = trim((string)$row['question_type']);
              if ($type !== '') {
                $question_type_counts[$type] = (int)$row['count'];
              }
            }
          } catch (Throwable $e) {
            // Error fetching counts
          }
        }
      }
      
      // Get saved configuration from GET params
      $question_config = [];
      if (!empty($_GET['qconfig'])) {
        parse_str($_GET['qconfig'], $question_config);
      }
    ?>
    <div class="pm-step-content">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 fw-bold mb-0">Question Configuration</h2>
        <div class="d-flex gap-2 align-items-center">
          <button class="btn btn-sm btn-outline-secondary" type="button" onclick="pmClearAllTypes()">
            None
          </button>
          <button class="btn btn-sm btn-primary" type="button" id="pmTotalMarksBtn" disabled>
            Total Marks: <span id="pmTotalMarksDisplay">0</span>
          </button>
        </div>
      </div>

      <!-- Paper layout options (Medium, Paper Size, Font Size, Time, Term) -->
      <div class="card mb-3">
        <div class="card-body py-3">
          <div class="row g-3 align-items-end">
            <div class="col-md-2">
              <label class="form-label small fw-semibold mb-1">Medium</label>
              <select class="form-select form-select-sm" id="pmPaperMedium" name="paper_medium" onchange="pmUpdatePaperSettings()">
                <?php
                  $medium_options = ['English', 'Urdu', 'Both'];
                  if (!in_array($paper_medium, $medium_options, true)) {
                      $medium_options[] = $paper_medium;
                  }
                ?>
                <?php foreach ($medium_options as $m): ?>
                  <option value="<?php echo e($m); ?>" <?php echo ($m === $paper_medium) ? 'selected' : ''; ?>>
                    <?php echo e($m); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold mb-1">Paper Size</label>
              <select class="form-select form-select-sm" id="pmPaperSize" name="paper_size" onchange="pmUpdatePaperSettings()">
                <?php
                  $paper_size_options = [
                    'A4' => 'A4 (8.27" x 11.69")',
                    'Letter' => 'Letter (8.5" x 11")',
                    'Legal' => 'Legal (8.5" x 14")'
                  ];
                ?>
                <?php foreach ($paper_size_options as $val => $label): ?>
                  <option value="<?php echo e($val); ?>" <?php echo ($val === $paper_size) ? 'selected' : ''; ?>>
                    <?php echo e($label); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-2">
              <label class="form-label small fw-semibold mb-1">Font Size</label>
              <select class="form-select form-select-sm" id="pmPaperFontSize" name="paper_font_size" onchange="pmUpdatePaperSettings()">
                <?php for ($fs = 10; $fs <= 18; $fs++): ?>
                  <option value="<?php echo $fs; ?>" <?php echo ($fs === (int)$paper_font_size) ? 'selected' : ''; ?>>
                    <?php echo $fs; ?> pt
                  </option>
                <?php endfor; ?>
              </select>
            </div>
            <div class="col-md-2">
              <label for="pmExamTime" class="form-label small fw-semibold mb-1">Time Allowed (Minutes)</label>
              <input type="number" class="form-control form-control-sm" id="pmExamTime" name="exam_time"
                     value="<?php echo (int)$exam_time; ?>" min="1" max="300"
                     onchange="pmUpdateExamTime(); pmUpdatePaperSettings()">
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold mb-1">Term</label>
              <input type="text" class="form-control form-control-sm" id="pmPaperTerm" name="paper_term"
                     value="<?php echo e($paper_term); ?>" placeholder="e.g., Monthly, Mid Term"
                     onchange="pmUpdatePaperSettings()" oninput="pmUpdatePaperSettings()">
            </div>
            <div class="col-12 mt-2"></div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold mb-1">Paper parts</label>
              <select class="form-select form-select-sm" id="pmPaperParts" name="paper_parts" onchange="pmUpdatePaperSettings()">
                <option value="both" <?php echo $paper_parts === 'both' ? 'selected' : ''; ?>>Objective &amp; Subjective (both)</option>
                <option value="objective" <?php echo $paper_parts === 'objective' ? 'selected' : ''; ?>>Objective only</option>
                <option value="subjective" <?php echo $paper_parts === 'subjective' ? 'selected' : ''; ?>>Subjective only</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold mb-1">Font family</label>
              <select class="form-select form-select-sm" id="pmPaperFontFamily" name="paper_font_family" onchange="pmUpdatePaperSettings()">
                <option value="Times New Roman" <?php echo $paper_font_family === 'Times New Roman' ? 'selected' : ''; ?>>Times New Roman</option>
                <option value="Arial" <?php echo $paper_font_family === 'Arial' ? 'selected' : ''; ?>>Arial</option>
                <option value="Georgia" <?php echo $paper_font_family === 'Georgia' ? 'selected' : ''; ?>>Georgia</option>
                <option value="Verdana" <?php echo $paper_font_family === 'Verdana' ? 'selected' : ''; ?>>Verdana</option>
                <option value="sans-serif" <?php echo $paper_font_family === 'sans-serif' ? 'selected' : ''; ?>>Sans-serif (generic)</option>
                <option value="serif" <?php echo $paper_font_family === 'serif' ? 'selected' : ''; ?>>Serif (generic)</option>
              </select>
            </div>
          </div>
        </div>
      </div>

      <!-- Lightweight live preview of header settings -->
      <div class="card mb-3">
        <div class="card-body py-2">
          <div id="pmPaperSettingsPreview" class="small">
            <strong>Preview:</strong>
            <span data-preview-field="medium"><?php echo e($paper_medium); ?></span> medium,
            <span data-preview-field="size"><?php echo e($paper_size); ?></span> size,
            <span data-preview-field="font"><?php echo (int)$paper_font_size; ?> pt</span> questions,
            <span data-preview-field="time"><?php echo (int)$exam_time; ?> min</span>,
            Term: <span data-preview-field="term"><?php echo $paper_term !== '' ? e($paper_term) : '—'; ?></span>
          </div>
        </div>
      </div>
      
      <?php if (empty($question_type_counts)): ?>
        <div class="alert alert-warning">
          <i class="fa-solid fa-exclamation-triangle me-2"></i>
          No questions found for the selected units. Please ensure questions have been added for these units.
        </div>
        <div class="mt-3 d-flex gap-2">
          <button class="btn btn-outline-secondary" type="button" onclick="pmGoToStep(3)">
            <i class="fa-solid fa-arrow-left me-2"></i>Back
          </button>
        </div>
      <?php else: ?>
        <form id="pmQuestionTypeForm">
          <div class="table-responsive">
            <table class="table table-bordered align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th style="width: 50px;" class="text-center">
                    <input type="checkbox" class="form-check-input" id="pmSelectAllTypes" checked onchange="pmToggleAllTypes(this)">
                  </th>
                  <th>QUESTION TYPE</th>
                  <th style="width: 140px;">MARKS/QUESTION</th>
                  <th style="width: 140px;">TOTAL QUESTIONS</th>
                  <th style="width: 140px;">MUST ATTEMPT</th>
                  <th style="width: 140px;">SECTION</th>
                  <th style="width: 140px;">OR GROUP</th>
                  <th style="width: 120px;" class="text-center">AVAILABLE</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($question_types_list as $type): ?>
                  <?php $available = (int)($question_type_counts[$type] ?? 0); ?>
                  <?php if ($available > 0): ?>
                    <?php
                      $config_key = strtolower(str_replace(' ', '_', $type));
                      $enabled = !isset($question_config[$config_key . '_enabled']) || $question_config[$config_key . '_enabled'] === '1';
                      $marks = (int)($question_config[$config_key . '_marks'] ?? 1);
                      $total = (int)($question_config[$config_key . '_total'] ?? min(5, $available));
                      $must = (int)($question_config[$config_key . '_must'] ?? $total);
                      $type_lower = strtolower($type);
                      $default_section = (
                        strpos($type_lower, 'mcq') !== false ||
                        strpos($type_lower, 'blank') !== false ||
                        strpos($type_lower, 'true') !== false ||
                        strpos($type_lower, 'false') !== false
                      ) ? 'Objective' : 'Subjective';
                      $section_val = (string)($question_config[$config_key . '_section'] ?? $default_section);
                      if ($section_val !== 'Objective' && $section_val !== 'Subjective') {
                          $section_val = $default_section;
                      }
                      $or_group_val = (string)($question_config[$config_key . '_or_group'] ?? '');
                    ?>
                    <tr class="pm-qtype-row" data-type="<?php echo e($config_key); ?>">
                      <td class="text-center">
                        <input type="checkbox" class="form-check-input pm-type-check" 
                               name="qconfig[<?php echo e($config_key); ?>_enabled]" 
                               value="1" 
                               <?php echo $enabled ? 'checked' : ''; ?>
                               data-type="<?php echo e($config_key); ?>"
                               onchange="pmUpdateTotalMarks()">
                      </td>
                      <td class="fw-semibold"><?php echo e($type); ?></td>
                      <td>
                        <input type="number" class="form-control form-control-sm pm-type-marks" 
                               name="qconfig[<?php echo e($config_key); ?>_marks]" 
                               value="<?php echo $marks; ?>" 
                               min="1" 
                               step="0.5"
                               data-type="<?php echo e($config_key); ?>"
                               <?php echo !$enabled ? 'disabled' : ''; ?>
                               onchange="pmUpdateTotalMarks()"
                               oninput="pmUpdateTotalMarks()">
                      </td>
                      <td>
                        <input type="number" class="form-control form-control-sm pm-type-total" 
                               name="qconfig[<?php echo e($config_key); ?>_total]" 
                               value="<?php echo $total; ?>" 
                               min="0" 
                               max="<?php echo $available; ?>"
                               data-type="<?php echo e($config_key); ?>"
                               data-available="<?php echo $available; ?>"
                               <?php echo !$enabled ? 'disabled' : ''; ?>
                               onchange="pmUpdateTotalMarks(); pmUpdateMustAttemptMax(this)"
                               oninput="pmUpdateTotalMarks()">
                      </td>
                      <td>
                        <input type="number" class="form-control form-control-sm pm-type-must" 
                               name="qconfig[<?php echo e($config_key); ?>_must]" 
                               value="<?php echo $must; ?>" 
                               min="0" 
                               max="<?php echo $total; ?>"
                               data-type="<?php echo e($config_key); ?>"
                               data-max-total="<?php echo $total; ?>"
                               <?php echo !$enabled ? 'disabled' : ''; ?>
                               onchange="pmUpdateTotalMarks()"
                               oninput="pmUpdateTotalMarks()">
                      </td>
                      <td>
                        <select class="form-select form-select-sm pm-type-section"
                                name="qconfig[<?php echo e($config_key); ?>_section]"
                                data-type="<?php echo e($config_key); ?>">
                          <option value="Objective" <?php echo $section_val === 'Objective' ? 'selected' : ''; ?>>Objective</option>
                          <option value="Subjective" <?php echo $section_val === 'Subjective' ? 'selected' : ''; ?>>Subjective</option>
                        </select>
                      </td>
                      <td>
                        <select class="form-select form-select-sm pm-type-or-group"
                                name="qconfig[<?php echo e($config_key); ?>_or_group]"
                                data-type="<?php echo e($config_key); ?>">
                          <option value="">None</option>
                          <?php foreach ($question_types_list as $otherType): ?>
                            <?php
                              $other_available = (int)($question_type_counts[$otherType] ?? 0);
                              if ($other_available <= 0) continue;
                              $other_key = strtolower(str_replace(' ', '_', $otherType));
                            ?>
                            <option value="<?php echo e($otherType); ?>" <?php echo ($or_group_val === $otherType) ? 'selected' : ''; ?>>
                              <?php echo e($otherType); ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </td>
                      <td class="text-center">
                        <span class="badge bg-secondary-subtle text-secondary rounded-pill px-3 py-1">
                          <?php echo $available; ?>
                        </span>
                      </td>
                    </tr>
                  <?php endif; ?>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          
          <div class="mt-4 d-flex justify-content-between align-items-center">
            <button class="btn btn-outline-secondary" type="button" onclick="pmGoToStep(3)">
              <i class="fa-solid fa-arrow-left me-2"></i>Back
            </button>
            <button class="btn btn-primary btn-lg" type="button" onclick="pmGeneratePaper()">
              <i class="fa-solid fa-arrow-right me-2"></i>Next
            </button>
          </div>
        </form>
      <?php endif; ?>
    </div>

  <?php elseif ($current_step === 5): ?>
    <!-- Step 5: Select Questions -->
    <?php
      $candidates_for_selection = $_SESSION['pm_paper_candidates'] ?? [];
      $qconfig = $_SESSION['pm_paper_qconfig'] ?? [];
    ?>
    <div class="pm-step-content">
      <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="h5 fw-bold mb-0">Select Questions</h2>
        <button class="btn btn-sm btn-outline-secondary" onclick="pmGoToStep(4)">
          <i class="fa-solid fa-arrow-left me-1"></i>Back to Options
        </button>
      </div>
      
      <?php if (empty($candidates_for_selection)): ?>
        <div class="alert alert-warning">
          <i class="fa-solid fa-exclamation-triangle me-2"></i>
          No candidate questions found. Please go back and regenerate.
        </div>
      <?php else: ?>
        <form id="pmQuestionSelectionForm" method="post">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
          <input type="hidden" name="finalize_questions" value="1">
          
          <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
              <button type="button" class="btn btn-sm btn-outline-primary" onclick="pmSelectAllQuestions()">
                <i class="fa-solid fa-check-double me-1"></i>Select All
              </button>
              <button type="button" class="btn btn-sm btn-outline-secondary" onclick="pmDeselectAllQuestions()">
                <i class="fa-solid fa-times me-1"></i>Deselect All
              </button>
            </div>
            <div>
              <button type="button" class="btn btn-sm btn-success" onclick="pmAutoSelectQuestions()">
                <i class="fa-solid fa-wand-magic-sparkles me-1"></i>Auto Select
              </button>
            </div>
          </div>
          
          <div class="mb-3">
            <div class="alert alert-info mb-0">
              <i class="fa-solid fa-info-circle me-2"></i>
              Select questions manually or use "Auto Select" to automatically select based on your configuration.
              <strong>Selected: <span id="pmSelectedCount">0</span> questions</strong>
            </div>
          </div>
          
          <?php foreach ($candidates_for_selection as $type => $type_data): ?>
            <?php
              $total_needed = (int)$type_data['total_needed'];
              $must_attempt = (int)$type_data['must_attempt'];
              $marks_per_q = (int)$type_data['marks_per_q'];
              $questions = $type_data['questions'];
              $section_label = (string)($type_data['section'] ?? '');
              $or_group_label = (string)($type_data['or_group'] ?? '');
            ?>
            <div class="card mb-3 pm-type-card" data-type-key="<?php echo e($type); ?>" data-max="<?php echo $total_needed; ?>">
              <div class="card-header bg-light">
                <div class="d-flex justify-content-between align-items-center">
                  <div>
                    <strong><?php echo e($type); ?></strong>
                    <span class="badge bg-primary ms-2"><?php echo count($questions); ?> available</span>
                    <span class="badge bg-info ms-1"><?php echo $marks_per_q; ?> marks each</span>
                    <span class="text-muted ms-2">(Select up to <?php echo $total_needed; ?>, Must attempt: <?php echo $must_attempt; ?>)</span>
                    <span class="badge bg-success ms-2 pm-type-selected-count" data-type-key="<?php echo e($type); ?>">0 / <?php echo $total_needed; ?> selected</span>
                    <?php if ($section_label !== ''): ?>
                      <span class="badge bg-secondary ms-2"><?php echo e($section_label); ?></span>
                    <?php endif; ?>
                    <?php if ($or_group_label !== ''): ?>
                      <span class="badge bg-warning text-dark ms-1">OR Group: <?php echo e($or_group_label); ?></span>
                    <?php endif; ?>
                  </div>
                  <button type="button" class="btn btn-sm btn-link" onclick="pmToggleTypeQuestions('<?php echo e($type); ?>')">
                    <i class="fa-solid fa-chevron-down"></i>
                  </button>
                </div>
              </div>
              <div class="card-body" id="pmTypeQuestions_<?php echo e(str_replace(' ', '_', $type)); ?>">
                <div class="row g-2">
                  <?php foreach ($questions as $idx => $q): ?>
                    <div class="col-md-6">
                      <div class="card border">
                        <div class="card-body p-2">
                          <div class="form-check">
                            <input class="form-check-input pm-question-check" 
                                   type="checkbox" 
                                   name="selected_questions[]" 
                                   value="<?php echo (int)$q['id']; ?>"
                                   id="q_<?php echo (int)$q['id']; ?>"
                                   data-type="<?php echo e($type); ?>"
                                   data-marks="<?php echo $marks_per_q; ?>"
                                   onchange="pmUpdateSelectedCount()">
                            <label class="form-check-label w-100" for="q_<?php echo (int)$q['id']; ?>">
                              <div class="d-flex justify-content-between align-items-start">
                                <div class="flex-grow-1">
                                  <small class="text-muted">Q<?php echo $idx + 1; ?>:</small>
                                  <?php if (!empty($q['image_path'])): ?>
                                    <div class="mt-1 mb-1">
                                      <img src="<?php echo e(base_url((string)$q['image_path'])); ?>" alt="Question image" style="max-width: 100%; max-height: 120px;">
                                    </div>
                                  <?php endif; ?>
                                  <?php
                                    $q_en = trim((string)($q['question_text'] ?? ''));
                                    $q_ur = trim((string)($q['question_text_urdu'] ?? ''));
                                    $selected_medium = strtolower(trim((string)$paper_medium));
                                    $show_en = ($selected_medium === 'english') ? ($q_en !== '' ? $q_en : $q_ur) : (($selected_medium === 'urdu') ? '' : $q_en);
                                    $show_ur = ($selected_medium === 'urdu') ? ($q_ur !== '' ? $q_ur : $q_en) : (($selected_medium === 'both') ? $q_ur : '');
                                  ?>
                                  <?php if ($show_en !== ''): ?>
                                    <div class="mt-1"><?php echo nl2br(e($show_en)); ?></div>
                                  <?php endif; ?>
                                  <?php if ($show_ur !== ''): ?>
                                    <div class="mt-1" dir="rtl" style="text-align:right;"><?php echo nl2br(e($show_ur)); ?></div>
                                  <?php endif; ?>
                                  <?php if ($show_en === '' && $show_ur === '' && empty($q['image_path'])): ?>
                                    <div class="mt-1 text-muted">No text provided.</div>
                                  <?php endif; ?>
                                </div>
                                <div class="ms-2">
                                  <span class="badge bg-secondary"><?php echo $marks_per_q; ?>m</span>
                                </div>
                              </div>
                            </label>
                          </div>
                        </div>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
          
          <div class="mt-4 d-flex justify-content-between align-items-center">
            <button type="button" class="btn btn-outline-secondary" onclick="pmGoToStep(4)">
              <i class="fa-solid fa-arrow-left me-2"></i>Back
            </button>
            <button type="submit" class="btn btn-primary btn-lg">
              <i class="fa-solid fa-eye me-2"></i>View Paper
            </button>
          </div>
        </form>
      <?php endif; ?>
    </div>

  <?php elseif ($current_step === 6 && !empty($paper_questions)): ?>
    <?php
      $pm_header_layout = (int)($_SESSION['pm_paper_header_layout'] ?? 1);
      if ($pm_header_layout < 1 || $pm_header_layout > 20) {
          $pm_header_layout = 1;
      }
      $pm_header_font_size = (int)($_SESSION['pm_paper_header_font_size'] ?? 12);
      if ($pm_header_font_size < 8 || $pm_header_font_size > 24) {
          $pm_header_font_size = 12;
      }
    ?>
    <!-- Step 6: Generated Paper -->
    <div class="pm-step-content">
      <div class="d-flex justify-content-between align-items-center mb-4 no-print">
        <h2 class="h5 fw-bold mb-0">Generated Paper</h2>
        <div class="d-flex gap-2 flex-wrap">
          <input type="hidden" id="pmSavePaperCsrf" value="<?php echo e(csrf_token()); ?>">
          <button type="button" class="btn btn-primary" id="pmSavePaperBtn" onclick="pmSavePaper()">
            <i class="fa-solid fa-floppy-disk me-2"></i>Save Paper
          </button>
          <button class="btn btn-info" onclick="pmToggleEditor()" id="pmToggleEditorBtn">
            <i class="fa-solid fa-edit me-2"></i>Edit Paper
          </button>
          <button class="btn btn-success" onclick="window.print()">
            <i class="fa-solid fa-print me-2"></i>Print
          </button>
          <button class="btn btn-outline-primary" onclick="pmResetPaperGeneration()">
            <i class="fa-solid fa-plus me-2"></i>Generate Another
          </button>
        </div>
      </div>

      <div class="card mb-3 no-print">
        <div class="card-body py-2">
          <div class="d-flex flex-wrap align-items-center gap-2">
            <div class="small text-muted me-2"><strong>Header Layout</strong></div>
            <select class="form-select form-select-sm" style="width: 220px;" id="pmHeaderLayoutSelect" onchange="pmSetHeaderLayout(this.value)">
              <?php for ($i = 1; $i <= 20; $i++): ?>
                <?php
                  $label = 'Layout ' . $i;
                  if ($i === 1) $label .= ' (Classic)';
                  if ($i === 2) $label .= ' (Exam Grid)';
                  if ($i === 3) $label .= ' (Center Logo)';
                ?>
                <option value="<?php echo $i; ?>" <?php echo $pm_header_layout === $i ? 'selected' : ''; ?>><?php echo e($label); ?></option>
              <?php endfor; ?>
            </select>
            <div class="small text-muted ms-2"><strong>Header font</strong></div>
            <select class="form-select form-select-sm" style="width: 110px;" id="pmHeaderFontSizeSelect" onchange="pmSetHeaderFontSize(this.value)">
              <?php for ($fs = 8; $fs <= 24; $fs++): ?>
                <option value="<?php echo $fs; ?>" <?php echo $pm_header_font_size === $fs ? 'selected' : ''; ?>><?php echo $fs; ?> px</option>
              <?php endfor; ?>
            </select>
            <div class="small text-muted">Only the paper header changes.</div>
          </div>
        </div>
      </div>

      <script>
        function pmSetHeaderLayout(v) {
          try {
            var form = document.getElementById('pmPaperFormHidden');
            if (!form) return;
            var inp = document.getElementById('pmHiddenHeaderLayout');
            if (!inp) return;
            inp.value = String(v || '1');
            var step = document.getElementById('pmHiddenStep');
            if (step) step.value = '6';
            form.submit();
          } catch (e) {}
        }
        function pmSetHeaderFontSize(v) {
          try {
            var form = document.getElementById('pmPaperFormHidden');
            if (!form) return;
            var inp = document.getElementById('pmHiddenHeaderFontSize');
            if (!inp) return;
            inp.value = String(v || '12');
            var step = document.getElementById('pmHiddenStep');
            if (step) step.value = '6';
            form.submit();
          } catch (e) {}
        }
      </script>

      <div class="card mb-3 no-print">
        <div class="card-body py-2">
          <div class="small text-muted mb-2"><strong>Global Design Options</strong></div>
          <div class="row g-2">
            <div class="col-md-2">
              <label class="form-label small mb-1">Heading Size</label>
              <select class="form-select form-select-sm" id="pmHeadingFontSize" onchange="pmApplyGlobalTypography()">
                <?php for ($hs = 12; $hs <= 28; $hs++): ?>
                  <option value="<?php echo $hs; ?>" <?php echo $hs === 15 ? 'selected' : ''; ?>><?php echo $hs; ?> px</option>
                <?php endfor; ?>
              </select>
            </div>
            <div class="col-md-2">
              <label class="form-label small mb-1">Question Size</label>
              <select class="form-select form-select-sm" id="pmQuestionFontSize" onchange="pmApplyGlobalTypography()">
                <?php for ($qs = 10; $qs <= 24; $qs++): ?>
                  <option value="<?php echo $qs; ?>" <?php echo $qs === (int)$paper_font_size ? 'selected' : ''; ?>><?php echo $qs; ?> px</option>
                <?php endfor; ?>
              </select>
            </div>
            <div class="col-md-2">
              <label class="form-label small mb-1">Line Height</label>
              <select class="form-select form-select-sm" id="pmLineHeight" onchange="pmApplyGlobalTypography()">
                <?php for ($lh = 1; $lh <= 10; $lh++): ?>
                  <option value="<?php echo $lh; ?>" <?php echo $lh === 2 ? 'selected' : ''; ?>><?php echo $lh; ?></option>
                <?php endfor; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label small mb-1">English Font</label>
              <select class="form-select form-select-sm" id="pmEnglishFontFamily" onchange="pmApplyGlobalTypography()">
                <?php
                  $enFonts = [
                    'Times New Roman','Arial','Georgia','Verdana','Trebuchet MS','Tahoma','Garamond',
                    'Palatino Linotype','Book Antiqua','Cambria','Calibri','Segoe UI','Courier New',
                    'Lucida Sans Unicode','Century Gothic','Arial Black','Impact','serif','sans-serif','monospace'
                  ];
                  $selectedEn = $paper_font_family !== '' ? $paper_font_family : 'Times New Roman';
                ?>
                <?php foreach ($enFonts as $f): ?>
                  <option value="<?php echo e($f); ?>" <?php echo $selectedEn === $f ? 'selected' : ''; ?>><?php echo e($f); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label small mb-1">Urdu Font</label>
              <select class="form-select form-select-sm" id="pmUrduFontFamily" onchange="pmApplyGlobalTypography()">
                <?php
                  $urFonts = [
                    'Jameel Noori Nastaleeq','Noto Nastaliq Urdu','Noto Naskh Arabic','Urdu Typesetting',
                    'Alvi Nastaleeq','Mehr Nastaliq Web','Pak Nastaleeq','Arial Unicode MS','Tahoma','serif'
                  ];
                ?>
                <?php foreach ($urFonts as $f): ?>
                  <option value="<?php echo e($f); ?>" <?php echo $f === 'Jameel Noori Nastaleeq' ? 'selected' : ''; ?>><?php echo e($f); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
        </div>
      </div>

      <style>
        #pmPaperContent{
          --pm-question-font-size: <?php echo (int)$paper_font_size; ?>px;
          --pm-heading-font-size: 15px;
          --pm-line-height: 2;
          --pm-header-font-size: <?php echo (int)($pm_header_font_size ?? 12); ?>px;
          --pm-font-en: <?php echo json_encode($paper_font_family !== '' ? $paper_font_family : 'Times New Roman'); ?>;
          --pm-font-ur: "Jameel Noori Nastaleeq";
          /* Base font for whole paper (header + questions). Do not use inline font-family on this node — it would block live updates. */
          font-family: var(--pm-font-en), serif;
          min-height: 160px;
        }
        /* Wide header tables scroll instead of clipping the rest of the paper */
        #pmPaperContent .pm-header-wrap{
          overflow-x: auto;
          max-width: 100%;
        }
        /* Paper header: one base size (scales box via em padding + logo); bold outlines. */
        #pmPaperContent .pm-header-wrap .pm-paper-header{
          font-size: var(--pm-header-font-size) !important;
          line-height: 1.25;
          border: 2px solid #000 !important;
          border-collapse: collapse !important;
          table-layout: fixed !important;
          width: 100% !important;
        }
        #pmPaperContent .pm-header-wrap .pm-paper-header td,
        #pmPaperContent .pm-header-wrap .pm-paper-header th{
          font-family: var(--pm-font-en), serif !important;
          font-size: 1em !important;
          line-height: 1.25;
          border: 2px solid #000 !important;
          padding: 0.55em 0.5em !important;
          vertical-align: top !important;
        }
        #pmPaperContent .pm-header-wrap .pm-paper-header td[rowspan],
        #pmPaperContent .pm-header-wrap .pm-paper-header th[rowspan]{
          vertical-align: middle !important;
        }
        #pmPaperContent .pm-header-wrap .pm-paper-header[dir="rtl"] td,
        #pmPaperContent .pm-header-wrap .pm-paper-header[dir="rtl"] th,
        #pmPaperContent .pm-header-wrap .pm-paper-header td[dir="rtl"],
        #pmPaperContent .pm-header-wrap .pm-paper-header th[dir="rtl"]{
          font-family: var(--pm-font-ur), serif !important;
        }
        #pmPaperContent .pm-header-wrap .pm-paper-header td div,
        #pmPaperContent .pm-header-wrap .pm-paper-header td span{
          font-size: inherit !important;
        }
        #pmPaperContent .pm-header-wrap .pm-paper-header img.pm-logo{
          max-width: 5.5em !important;
          max-height: 4.5em !important;
          width: auto !important;
          height: auto !important;
        }
        #pmPaperContent .pm-header-wrap .pm-paper-header table{
          border-collapse: collapse !important;
        }
        #pmPaperContent .pm-header-wrap .pm-paper-header table td,
        #pmPaperContent .pm-header-wrap .pm-paper-header table th{
          border: 2px solid #000 !important;
        }
        #pmPaperContent .pm-instruction-heading{
          font-size: var(--pm-heading-font-size) !important;
          line-height: normal;
        }
        #pmPaperContent .paper-questions{
          display: block;
          clear: both;
        }
        /* Question row: number + text + marks share the first-line baseline (line height only affects wrapped lines inside .q-text). */
        #pmPaperContent .paper-questions .q-row{
          display: flex;
          align-items: baseline;
          flex-wrap: nowrap;
          gap: 6px;
          margin-left: 10px;
        }
        #pmPaperContent .paper-questions .q-num{
          flex: 0 0 auto;
          min-width: 1.75em;
          text-align: right;
          padding-top: 0;
          font-size: var(--pm-question-font-size) !important;
          line-height: var(--pm-line-height) !important;
        }
        #pmPaperContent .paper-questions .q-marks{
          flex: 0 0 auto;
          align-self: baseline;
          font-size: var(--pm-question-font-size) !important;
          line-height: var(--pm-line-height) !important;
        }
        /* Line height (1–10) applies only to question body text, not header or instructions. */
        #pmPaperContent .paper-questions .q-text{
          flex: 1 1 auto;
          min-width: 0;
          font-size: var(--pm-question-font-size) !important;
          line-height: var(--pm-line-height);
        }
        #pmPaperContent .paper-questions .q-text .pm-text-en,
        #pmPaperContent .paper-questions .q-text .pm-text-ur{
          line-height: inherit;
        }
        #pmPaperContent .pm-text-en{
          font-family: var(--pm-font-en);
        }
        #pmPaperContent .pm-text-ur{
          font-family: var(--pm-font-ur);
        }
      </style>

      <script>
        function pmApplyGlobalTypography() {
          var root = document.getElementById('pmPaperContent');
          if (!root) return;
          var headingSize = document.getElementById('pmHeadingFontSize');
          var qSize = document.getElementById('pmQuestionFontSize');
          var lineHeight = document.getElementById('pmLineHeight');
          var enFont = document.getElementById('pmEnglishFontFamily');
          var urFont = document.getElementById('pmUrduFontFamily');
          if (headingSize) root.style.setProperty('--pm-heading-font-size', headingSize.value + 'px');
          if (qSize) root.style.setProperty('--pm-question-font-size', qSize.value + 'px');
          if (lineHeight) root.style.setProperty('--pm-line-height', String(lineHeight.value || '2'));
          if (enFont) {
            root.style.setProperty('--pm-font-en', enFont.value);
            root.style.fontFamily = enFont.value;
          }
          if (urFont) root.style.setProperty('--pm-font-ur', urFont.value);
        }
        window.addEventListener('DOMContentLoaded', function(){ pmApplyGlobalTypography(); });
      </script>

      <!-- Rich Text Editor Toolbar (hidden by default) -->
      <div id="pmEditorToolbar" class="no-print mb-3" style="display: none;">
        <div class="card">
          <div class="card-body p-2">
            <div class="d-flex flex-wrap align-items-center gap-2">
              <select class="form-select form-select-sm" style="width: auto;" id="pmEditorFont">
                <option value="sans-serif">Sans-serif</option>
                <option value="serif">Serif</option>
                <option value="monospace">Monospace</option>
              </select>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('undo')" title="Undo">
                <i class="fa-solid fa-undo"></i>
              </button>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('redo')" title="Redo">
                <i class="fa-solid fa-redo"></i>
              </button>
              <div class="vr"></div>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('bold')" title="Bold">
                <i class="fa-solid fa-bold"></i>
              </button>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('italic')" title="Italic">
                <i class="fa-solid fa-italic"></i>
              </button>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('underline')" title="Underline">
                <i class="fa-solid fa-underline"></i>
              </button>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('strikeThrough')" title="Strikethrough">
                <i class="fa-solid fa-strikethrough"></i>
              </button>
              <div class="vr"></div>
              <select class="form-select form-select-sm" style="width: auto;" id="pmEditorFontSize">
                <option value="1">8px</option>
                <option value="2">10px</option>
                <option value="3">12px</option>
                <option value="4">14px</option>
                <option value="5">18px</option>
                <option value="6">24px</option>
                <option value="7">36px</option>
              </select>
              <input type="color" class="form-control form-control-color form-control-sm" id="pmEditorColor" style="width: 40px; height: 30px;" title="Text Color">
              <div class="vr"></div>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('justifyLeft')" title="Align Left">
                <i class="fa-solid fa-align-left"></i>
              </button>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('justifyCenter')" title="Align Center">
                <i class="fa-solid fa-align-center"></i>
              </button>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('justifyRight')" title="Align Right">
                <i class="fa-solid fa-align-right"></i>
              </button>
              <div class="vr"></div>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('insertUnorderedList')" title="Bullet List">
                <i class="fa-solid fa-list-ul"></i>
              </button>
              <button class="btn btn-sm btn-outline-secondary" onclick="document.execCommand('insertOrderedList')" title="Numbered List">
                <i class="fa-solid fa-list-ol"></i>
              </button>
            </div>
          </div>
        </div>
      </div>

      <?php
        $logo = (string)($school['school_logo'] ?? $school['logo'] ?? '');
        if ($logo !== '' && (stripos($logo, 'http://') === 0 || stripos($logo, 'https://') === 0 || stripos($logo, 'data:') === 0)) {
            $logo_src = $logo;
        } elseif ($logo !== '') {
            $logo_src = base_url(ltrim($logo, '/'));
        } else {
            $logo_src = base_url('assets/images/logo-placeholder.svg');
        }
        $school_name = (string)($school['school_name'] ?? 'School');
        $address = (string)($school['address'] ?? '');
        $signature_path = (string)($school['principal_signature_path'] ?? '');
        $sum_marks = 0;
        foreach ($paper_questions as $q) { $sum_marks += (int)($q['marks'] ?? 0); }

        // Used in Step 6 to show "Attempt any X" and compute total marks.
        $pm_candidates_raw = isset($_SESSION['pm_paper_candidates']) && is_array($_SESSION['pm_paper_candidates'])
            ? $_SESSION['pm_paper_candidates']
            : [];
        // Normalize keys to avoid mismatch due to case/spacing.
        $pm_candidates = [];
        foreach ($pm_candidates_raw as $k => $v) {
            $nk = strtolower(trim((string)$k));
            if ($nk === '') continue;
            $pm_candidates[$nk] = is_array($v) ? $v : [];
        }

        // Group questions by type for instructions
        $questions_by_type = [];
        foreach ($paper_questions as $q) {
            $type = trim((string)($q['question_type'] ?? 'Short'));
            if (!isset($questions_by_type[$type])) {
                $questions_by_type[$type] = [];
            }
            $questions_by_type[$type][] = $q;
        }

        // Group questions by section (Objective / Subjective) for printing
        $questions_by_section = [
            'Objective' => [],
            'Subjective' => [],
        ];
        foreach ($paper_questions as $q) {
            $section = isset($q['section']) ? strtolower((string)$q['section']) : '';
            if ($section === 'objective') {
                $questions_by_section['Objective'][] = $q;
            } elseif ($section === 'subjective') {
                $questions_by_section['Subjective'][] = $q;
            } else {
                $type_lower = strtolower((string)($q['question_type'] ?? ''));
                if (
                    strpos($type_lower, 'mcq') !== false ||
                    strpos($type_lower, 'blank') !== false ||
                    strpos($type_lower, 'true') !== false ||
                    strpos($type_lower, 'false') !== false
                ) {
                    $questions_by_section['Objective'][] = $q;
                } else {
                    $questions_by_section['Subjective'][] = $q;
                }
            }
        }

        // Filter sections by paper_parts (objective / subjective / both)
        if ($paper_parts === 'objective') {
            $questions_by_section['Subjective'] = [];
        } elseif ($paper_parts === 'subjective') {
            $questions_by_section['Objective'] = [];
        }

        // Rebuild instructions by type from the sections we are actually showing
        $questions_by_type = [];
        foreach (array_merge($questions_by_section['Objective'], $questions_by_section['Subjective']) as $q) {
            $type = trim((string)($q['question_type'] ?? 'Short'));
            if (!isset($questions_by_type[$type])) {
                $questions_by_type[$type] = [];
            }
            $questions_by_type[$type][] = $q;
        }

        // Total marks should reflect "Must attempt" (not total shown).
        $paper_total_marks = 0;
        foreach ($questions_by_type as $type => $type_questions) {
            $countShown = count($type_questions);
            $typeKey = strtolower(trim((string)$type));
            $cfg = $typeKey !== '' && isset($pm_candidates[$typeKey]) ? $pm_candidates[$typeKey] : null;
            $must = $cfg ? (int)($cfg['must_attempt'] ?? $countShown) : $countShown;
            $total = $cfg ? (int)($cfg['total_needed'] ?? $countShown) : $countShown;
            $marksPer = $cfg ? (int)($cfg['marks_per_q'] ?? 0) : 0;
            if ($marksPer <= 0) {
                $marksPer = isset($type_questions[0]) ? (int)($type_questions[0]['marks'] ?? 1) : 1;
            }
            if ($marksPer <= 0) $marksPer = 1;
            if ($total <= 0) $total = $countShown;
            $total = min($total, $countShown);
            if ($must <= 0) $must = $total;
            $must = min($must, $total);
            $paper_total_marks += ($must * $marksPer);
        }
        if ($paper_total_marks <= 0) {
            $paper_total_marks = $sum_marks; // fallback
        }

        $has_objective = !empty($questions_by_section['Objective']);
        $has_subjective = !empty($questions_by_section['Subjective']);
        if ($has_objective && !$has_subjective) {
            $paper_type_label = 'Objective';
        } elseif ($has_subjective && !$has_objective) {
            $paper_type_label = 'Subjective';
        } elseif ($has_objective && $has_subjective) {
            $paper_type_label = 'Objective & Subjective';
        } else {
            $paper_type_label = '—';
        }

        $question_font_size = $paper_font_size > 0 ? (int)$paper_font_size : 14;
        $paper_font_family_css = $paper_font_family !== '' ? preg_replace('/[^a-zA-Z0-9\s,\-]/', '', $paper_font_family) : 'Times New Roman';

        // Load headings/instructions from DB (optional)
        $qtype_meta = [];
        try {
            if (function_exists('pm_question_types_has_column') && pm_question_types_has_column('heading_en', false)) {
                $rows = db()->query("SELECT label, heading_en, heading_ur, instruction_en, instruction_ur FROM question_types")->fetchAll();
                foreach ($rows as $r) {
                    $lbl = trim((string)($r['label'] ?? ''));
                    if ($lbl === '') continue;
                    $qtype_meta[$lbl] = [
                        'heading_en' => (string)($r['heading_en'] ?? ''),
                        'heading_ur' => (string)($r['heading_ur'] ?? ''),
                        'instruction_en' => (string)($r['instruction_en'] ?? ''),
                        'instruction_ur' => (string)($r['instruction_ur'] ?? ''),
                    ];
                }
            }
        } catch (Throwable $e) {}
      ?>

      <?php
        // Header renderer with 20 selectable layouts.
        $pmRenderPaperHeader = function(array $ctx) use ($pm_header_layout): void {
            $layout = (int)$pm_header_layout;
            $school_name = (string)($ctx['school_name'] ?? 'School');
            $logo_src = (string)($ctx['logo_src'] ?? '');
            $subject = (string)($ctx['subject'] ?? '—');
            $date = (string)($ctx['date'] ?? '');
            $class = (string)($ctx['class'] ?? '—');
            $medium = (string)($ctx['medium'] ?? '');
            $term = (string)($ctx['term'] ?? '—');
            $paper_type = (string)($ctx['paper_type'] ?? '—');
            $time = (int)($ctx['time'] ?? 0);
            $marks = (int)($ctx['marks'] ?? 0);
            $part_title = (string)($ctx['part_title'] ?? '');

            $b1 = '1px solid #000';
            $b2 = '2px dashed #000';
            $b3 = '2px solid #000';
            $outer = ($layout % 3 === 0) ? $b2 : (($layout % 3 === 1) ? $b1 : $b3);

            // 20 truly distinct header layouts. Keep fields consistent across layouts.
            switch ($layout) {
                case 1:
                    // Classic (current)
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td rowspan="3" style="width:20%; text-align:center; vertical-align:middle; padding:12px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="<?php echo e($school_name); ?> Logo" style="max-width:100px; max-height:80px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                        <td colspan="2" style="text-align:center; font-weight:800; font-size:16px; padding:12px; border: <?php echo e($b1); ?>;">
                          <?php echo e($school_name); ?>
                          <?php if ($part_title !== ''): ?><div style="font-size:13px; font-weight:600; margin-top:2px;"><?php echo e($part_title); ?></div><?php endif; ?>
                        </td>
                        <td style="width:20%; padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:12px;"><strong>Subject:</strong> <?php echo strtoupper(e($subject !== '' ? $subject : '—')); ?></div>
                          <div style="font-size:12px;"><strong>Date:</strong> <?php echo e($date); ?></div>
                        </td>
                      </tr>
                      <tr>
                        <td style="width:20%; padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Student Name:</strong> ___________________</td>
                        <td style="width:20%; padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Roll No:</strong> ___________________</td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <div><strong>Time:</strong> <?php echo (int)$time; ?> Min</div>
                          <div><strong>Marks:</strong> <?php echo (int)$marks; ?></div>
                        </td>
                      </tr>
                      <tr>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Class:</strong> <?php echo e($class !== '' ? $class : '—'); ?></td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Medium:</strong> <?php echo e($medium); ?><br>
                          <strong>Term:</strong> <?php echo e($term); ?><br>
                          <strong>Paper Type:</strong> <?php echo e($paper_type); ?>
                        </td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Marks Obtained:</strong> ___________________</td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 2:
                    // Exam grid (image-like)
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td rowspan="5" style="width:14%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="<?php echo e($school_name); ?> Logo" style="max-width:90px; max-height:80px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                        <td style="width:12%; font-size:12px; font-weight:800;">EXAM</td>
                        <td style="font-size:12px;"><?php echo e($term); ?></td>
                        <td style="width:12%; font-size:12px; font-weight:800;">TYPE</td>
                        <td style="font-size:12px;"><?php echo e($paper_type); ?></td>
                      </tr>
                      <tr>
                        <td style="font-size:12px; font-weight:800;">CLASS</td>
                        <td style="font-size:12px;"><?php echo e($class); ?></td>
                        <td style="font-size:12px; font-weight:800;">DATE</td>
                        <td style="font-size:12px;"><?php echo e($date); ?></td>
                      </tr>
                      <tr>
                        <td style="font-size:12px; font-weight:800;">SUBJECT</td>
                        <td style="font-size:12px;"><?php echo e($subject); ?></td>
                        <td style="font-size:12px; font-weight:800;">DURATION</td>
                        <td style="font-size:12px;"><?php echo (int)$time; ?> Min</td>
                      </tr>
                      <tr>
                        <td style="font-size:12px; font-weight:800;">NAME</td>
                        <td style="font-size:12px;">___________________</td>
                        <td style="font-size:12px; font-weight:800;">MARKS</td>
                        <td style="font-size:12px;"><?php echo (int)$marks; ?></td>
                      </tr>
                      <tr>
                        <td style="font-size:12px; font-weight:800;">ROLL NO</td>
                        <td style="font-size:12px;">___________________</td>
                        <td style="font-size:12px; font-weight:800;">MEDIUM</td>
                        <td style="font-size:12px;"><?php echo e($medium); ?></td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 3:
                    // Center title + left logo + right info
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="width:15%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="<?php echo e($school_name); ?> Logo" style="max-width:80px; max-height:70px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                        <td style="text-align:center; padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:18px; font-style:italic; text-decoration:underline; font-weight:800;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:13px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                        </td>
                        <td style="width:30%; padding:10px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <div><strong>Subject:</strong> <?php echo e($subject); ?></div>
                          <div><strong>Class:</strong> <?php echo e($class); ?></div>
                          <div><strong>Date:</strong> <?php echo e($date); ?></div>
                          <div><strong>Total Marks:</strong> <?php echo (int)$marks; ?></div>
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Student Name:</strong> ___________________ &nbsp; | &nbsp; <strong>Roll No:</strong> ___________________
                        </td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <div><strong>Term:</strong> <?php echo e($term); ?></div>
                          <div><strong>Time:</strong> <?php echo (int)$time; ?> Min</div>
                        </td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 4:
                    // Full-width title bar, details row, logo inline
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td colspan="4" style="padding:10px; border: <?php echo e($b1); ?>; text-align:center;">
                          <div style="display:flex; align-items:center; justify-content:center; gap:10px;">
                            <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:55px; max-height:55px; display:block;" onerror="this.style.display='none'">
                            <div>
                              <div style="font-size:17px; font-weight:900;"><?php echo e($school_name); ?></div>
                              <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:600;"><?php echo e($part_title); ?></div><?php endif; ?>
                            </div>
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td style="padding:8px; font-size:12px; border: <?php echo e($b1); ?>;"><strong>Subject:</strong> <?php echo e($subject); ?></td>
                        <td style="padding:8px; font-size:12px; border: <?php echo e($b1); ?>;"><strong>Class:</strong> <?php echo e($class); ?></td>
                        <td style="padding:8px; font-size:12px; border: <?php echo e($b1); ?>;"><strong>Date:</strong> <?php echo e($date); ?></td>
                        <td style="padding:8px; font-size:12px; border: <?php echo e($b1); ?>;"><strong>Marks:</strong> <?php echo (int)$marks; ?></td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; font-size:12px; border: <?php echo e($b1); ?>;"><strong>Student:</strong> ___________________</td>
                        <td style="padding:8px; font-size:12px; border: <?php echo e($b1); ?>;"><strong>Roll:</strong> ___________________</td>
                        <td style="padding:8px; font-size:12px; border: <?php echo e($b1); ?>;"><strong>Time:</strong> <?php echo (int)$time; ?> Min</td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 5:
                    // Logo right, stacked info left
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:16px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                          <div style="font-size:12px; margin-top:6px;"><strong>Subject:</strong> <?php echo e($subject); ?> &nbsp; | &nbsp; <strong>Class:</strong> <?php echo e($class); ?></div>
                          <div style="font-size:12px;"><strong>Term:</strong> <?php echo e($term); ?> &nbsp; | &nbsp; <strong>Medium:</strong> <?php echo e($medium); ?></div>
                        </td>
                        <td style="width:18%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:85px; max-height:75px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                      </tr>
                      <tr>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Name:</strong> ___________________ &nbsp; | &nbsp; <strong>Roll:</strong> ___________________
                        </td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <div><strong>Date:</strong> <?php echo e($date); ?></div>
                          <div><strong>Time:</strong> <?php echo (int)$time; ?> Min</div>
                          <div><strong>Marks:</strong> <?php echo (int)$marks; ?></div>
                        </td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 6:
                    // Two-tier: details on top, bold school row below
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Date</strong><br><?php echo e($date); ?></td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Time</strong><br><?php echo (int)$time; ?> Min</td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Marks</strong><br><?php echo (int)$marks; ?></td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Medium</strong><br><?php echo e($medium); ?></td>
                      </tr>
                      <tr>
                        <td colspan="3" style="padding:10px; border: <?php echo e($b1); ?>; text-align:center;">
                          <div style="font-size:17px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                          <div style="font-size:12px; font-weight:700;"><?php echo e($subject); ?> &nbsp; | &nbsp; <?php echo e($class); ?></div>
                        </td>
                        <td style="width:18%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:75px; max-height:65px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Student Name:</strong> ___________________</td>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Roll No:</strong> ___________________</td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 7:
                    // Left vertical logo strip + right content blocks
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td rowspan="4" style="width:12%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:70px; max-height:70px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                        <td colspan="3" style="padding:10px; border: <?php echo e($b1); ?>; text-align:left;">
                          <div style="font-size:16px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                        </td>
                      </tr>
                      <tr>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Subject:</strong> <?php echo e($subject); ?></td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Class:</strong> <?php echo e($class); ?></td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Date:</strong> <?php echo e($date); ?></td>
                      </tr>
                      <tr>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Time:</strong> <?php echo (int)$time; ?> Min</td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Marks:</strong> <?php echo (int)$marks; ?></td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Term:</strong> <?php echo e($term); ?></td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Name:</strong> ___________________</td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Roll:</strong> ___________________</td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 8:
                    // Split: left info grid, right big marks box with logo
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:16px; font-weight:900; text-align:center;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700; text-align:center;"><?php echo e($part_title); ?></div><?php endif; ?>
                          <table style="width:100%; border-collapse:collapse; margin-top:8px;">
                            <tr>
                              <td style="border: <?php echo e($b1); ?>; padding:6px; font-size:12px;"><strong>Subject</strong><br><?php echo e($subject); ?></td>
                              <td style="border: <?php echo e($b1); ?>; padding:6px; font-size:12px;"><strong>Class</strong><br><?php echo e($class); ?></td>
                              <td style="border: <?php echo e($b1); ?>; padding:6px; font-size:12px;"><strong>Medium</strong><br><?php echo e($medium); ?></td>
                            </tr>
                            <tr>
                              <td style="border: <?php echo e($b1); ?>; padding:6px; font-size:12px;"><strong>Date</strong><br><?php echo e($date); ?></td>
                              <td style="border: <?php echo e($b1); ?>; padding:6px; font-size:12px;"><strong>Time</strong><br><?php echo (int)$time; ?> Min</td>
                              <td style="border: <?php echo e($b1); ?>; padding:6px; font-size:12px;"><strong>Term</strong><br><?php echo e($term); ?></td>
                            </tr>
                          </table>
                        </td>
                        <td style="width:25%; border: <?php echo e($b1); ?>; padding:10px; text-align:center; vertical-align:middle;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:75px; max-height:70px; display:block; margin:0 auto 6px;" onerror="this.style.display='none'">
                          <div style="border: <?php echo e($b3); ?>; padding:8px; font-size:12px;">
                            <div style="font-weight:900; font-size:13px;">TOTAL MARKS</div>
                            <div style="font-weight:900; font-size:18px;"><?php echo (int)$marks; ?></div>
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Name:</strong> ___________________ &nbsp; | &nbsp; <strong>Roll:</strong> ___________________
                        </td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 9:
                    // Three columns: logo, center title + name fields, right quick facts
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="width:14%; text-align:center; vertical-align:middle; padding:8px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:70px; max-height:70px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                        <td style="padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:16px; font-weight:900; text-align:center;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700; text-align:center;"><?php echo e($part_title); ?></div><?php endif; ?>
                          <div style="margin-top:8px; font-size:12px;"><strong>Student:</strong> ___________________</div>
                          <div style="margin-top:6px; font-size:12px;"><strong>Father Name:</strong> ___________________</div>
                        </td>
                        <td style="width:26%; padding:10px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <div><strong>Class:</strong> <?php echo e($class); ?></div>
                          <div><strong>Subject:</strong> <?php echo e($subject); ?></div>
                          <div><strong>Date:</strong> <?php echo e($date); ?></div>
                          <div><strong>Time:</strong> <?php echo (int)$time; ?> Min</div>
                          <div><strong>Marks:</strong> <?php echo (int)$marks; ?></div>
                        </td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 10:
                    // Address-focused: name row + address line + info row + logo
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:17px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($address !== ''): ?><div style="font-size:11px; margin-top:2px;"><?php echo e($address); ?></div><?php endif; ?>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700; margin-top:4px;"><?php echo e($part_title); ?></div><?php endif; ?>
                        </td>
                        <td style="width:18%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:85px; max-height:70px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Subject:</strong> <?php echo e($subject); ?> &nbsp; | &nbsp; <strong>Class:</strong> <?php echo e($class); ?> &nbsp; | &nbsp; <strong>Date:</strong> <?php echo e($date); ?> &nbsp; | &nbsp; <strong>Marks:</strong> <?php echo (int)$marks; ?>
                        </td>
                      </tr>
                      <tr>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Name:</strong> ___________________</td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Roll:</strong> ___________________ &nbsp; | &nbsp; <strong>Time:</strong> <?php echo (int)$time; ?> Min</td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 11:
                    // Badge marks block top-right
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="width:18%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:80px; max-height:70px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                        <td style="padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:17px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                          <div style="font-size:12px; margin-top:6px;"><strong><?php echo e($subject); ?></strong> — <?php echo e($class); ?></div>
                        </td>
                        <td style="width:22%; padding:10px; border: <?php echo e($b1); ?>; text-align:center;">
                          <div style="border: <?php echo e($b3); ?>; padding:8px;">
                            <div style="font-size:12px; font-weight:900;">TOTAL</div>
                            <div style="font-size:22px; font-weight:900;"><?php echo (int)$marks; ?></div>
                          </div>
                          <div style="font-size:12px; margin-top:6px;"><strong>Time:</strong> <?php echo (int)$time; ?> Min</div>
                        </td>
                      </tr>
                      <tr>
                        <td colspan="3" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Date:</strong> <?php echo e($date); ?> &nbsp; | &nbsp; <strong>Medium:</strong> <?php echo e($medium); ?> &nbsp; | &nbsp; <strong>Term:</strong> <?php echo e($term); ?> &nbsp; | &nbsp; <strong>Paper:</strong> <?php echo e($paper_type); ?>
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Name:</strong> ___________________</td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Roll:</strong> ___________________</td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 12:
                    // Two-row: top info, bottom name/roll, with centered logo
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="width:28%; padding:10px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <div><strong>Class:</strong> <?php echo e($class); ?></div>
                          <div><strong>Subject:</strong> <?php echo e($subject); ?></div>
                          <div><strong>Medium:</strong> <?php echo e($medium); ?></div>
                        </td>
                        <td style="text-align:center; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:70px; max-height:70px; display:block; margin:0 auto 6px;" onerror="this.style.display='none'">
                          <div style="font-size:16px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                        </td>
                        <td style="width:28%; padding:10px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <div><strong>Date:</strong> <?php echo e($date); ?></div>
                          <div><strong>Time:</strong> <?php echo (int)$time; ?> Min</div>
                          <div><strong>Marks:</strong> <?php echo (int)$marks; ?></div>
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Name:</strong> ___________________</td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Roll:</strong> ___________________</td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 13:
                    // Four blocks with thick separators
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="width:16%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b3); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:75px; max-height:70px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                        <td style="padding:10px; border: <?php echo e($b3); ?>;">
                          <div style="font-size:16px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                          <div style="font-size:12px; margin-top:6px;"><strong>Paper:</strong> <?php echo e($paper_type); ?></div>
                        </td>
                        <td style="width:34%; padding:0; border: <?php echo e($b3); ?>;">
                          <table style="width:100%; border-collapse:collapse;">
                            <tr>
                              <td style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Subject</strong><br><?php echo e($subject); ?></td>
                              <td style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Class</strong><br><?php echo e($class); ?></td>
                            </tr>
                            <tr>
                              <td style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Date</strong><br><?php echo e($date); ?></td>
                              <td style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Marks</strong><br><?php echo (int)$marks; ?></td>
                            </tr>
                          </table>
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b3); ?>; font-size:12px;"><strong>Name:</strong> ___________________</td>
                        <td style="padding:8px; border: <?php echo e($b3); ?>; font-size:12px;"><strong>Roll:</strong> ___________________ &nbsp; | &nbsp; <strong>Time:</strong> <?php echo (int)$time; ?> Min</td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 14:
                    // Wide subject strip + compact right logo
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td colspan="3" style="padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:16px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                        </td>
                        <td rowspan="2" style="width:16%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:75px; max-height:70px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                      </tr>
                      <tr>
                        <td colspan="3" style="padding:10px; border: <?php echo e($b1); ?>; font-size:13px; font-weight:900; text-align:center;">
                          <?php echo e($subject); ?> — <?php echo e($class); ?>
                        </td>
                      </tr>
                      <tr>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Date:</strong> <?php echo e($date); ?></td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Time:</strong> <?php echo (int)$time; ?> Min</td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Marks:</strong> <?php echo (int)$marks; ?></td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Term:</strong> <?php echo e($term); ?></td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Name:</strong> ___________________</td>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Roll:</strong> ___________________ &nbsp; | &nbsp; <strong>Medium:</strong> <?php echo e($medium); ?></td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 15:
                    // Minimalistic: one row info chips + name row, logo centered small
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="width:12%; text-align:center; vertical-align:middle; padding:8px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:60px; max-height:60px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:15px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                          <div style="margin-top:6px; display:flex; flex-wrap:wrap; gap:8px; font-size:12px;">
                            <span><strong>Sub:</strong> <?php echo e($subject); ?></span>
                            <span><strong>Cls:</strong> <?php echo e($class); ?></span>
                            <span><strong>Date:</strong> <?php echo e($date); ?></span>
                            <span><strong>Marks:</strong> <?php echo (int)$marks; ?></span>
                            <span><strong>Time:</strong> <?php echo (int)$time; ?>m</span>
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Name:</strong> ___________________ &nbsp; | &nbsp; <strong>Roll:</strong> ___________________ &nbsp; | &nbsp; <strong>Medium:</strong> <?php echo e($medium); ?>
                        </td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 16:
                    // Ticket style: three stacked bars
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="padding:10px; border: <?php echo e($b1); ?>; text-align:center;">
                          <div style="font-size:18px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                        </td>
                      </tr>
                      <tr>
                        <td style="padding:0; border: <?php echo e($b1); ?>;">
                          <div style="display:flex; gap:0; width:100%;">
                            <div style="width:14%; border-right: <?php echo e($b1); ?>; padding:10px; text-align:center;">
                              <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:65px; max-height:60px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                            </div>
                            <div style="flex:1; padding:10px; font-size:12px;">
                              <div><strong>Subject:</strong> <?php echo e($subject); ?></div>
                              <div><strong>Class:</strong> <?php echo e($class); ?></div>
                              <div><strong>Term:</strong> <?php echo e($term); ?> &nbsp; | &nbsp; <strong>Paper:</strong> <?php echo e($paper_type); ?></div>
                            </div>
                            <div style="width:26%; border-left: <?php echo e($b1); ?>; padding:10px; font-size:12px;">
                              <div><strong>Date:</strong> <?php echo e($date); ?></div>
                              <div><strong>Time:</strong> <?php echo (int)$time; ?> Min</div>
                              <div><strong>Marks:</strong> <?php echo (int)$marks; ?></div>
                            </div>
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Name:</strong> ___________________ &nbsp; | &nbsp; <strong>Roll:</strong> ___________________ &nbsp; | &nbsp; <strong>Medium:</strong> <?php echo e($medium); ?>
                        </td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 17:
                    // Boxed right: obtained marks / total marks
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="display:flex; align-items:center; gap:10px;">
                            <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:60px; max-height:60px; display:block;" onerror="this.style.display='none'">
                            <div>
                              <div style="font-size:16px; font-weight:900;"><?php echo e($school_name); ?></div>
                              <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                            </div>
                          </div>
                        </td>
                        <td style="width:28%; padding:10px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <div style="border: <?php echo e($b3); ?>; padding:8px;">
                            <div><strong>Total:</strong> <?php echo (int)$marks; ?></div>
                            <div><strong>Obtained:</strong> __________</div>
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Subject:</strong> <?php echo e($subject); ?> &nbsp; | &nbsp; <strong>Class:</strong> <?php echo e($class); ?> &nbsp; | &nbsp; <strong>Date:</strong> <?php echo e($date); ?>
                        </td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Time:</strong> <?php echo (int)$time; ?> Min &nbsp; | &nbsp; <strong>Medium:</strong> <?php echo e($medium); ?>
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Name:</strong> ___________________ &nbsp; | &nbsp; <strong>Roll:</strong> ___________________ &nbsp; | &nbsp; <strong>Term:</strong> <?php echo e($term); ?>
                        </td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 18:
                    // Three-row grid with centered school title, logo as watermark position
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td colspan="4" style="padding:10px; border: <?php echo e($b1); ?>; text-align:center;">
                          <div style="font-size:17px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                        </td>
                      </tr>
                      <tr>
                        <td style="width:20%; padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Subject</strong><br><?php echo e($subject); ?></td>
                        <td style="width:20%; padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Class</strong><br><?php echo e($class); ?></td>
                        <td style="width:20%; padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Date</strong><br><?php echo e($date); ?></td>
                        <td rowspan="2" style="width:18%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:70px; max-height:70px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                      </tr>
                      <tr>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Time</strong><br><?php echo (int)$time; ?> Min</td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Marks</strong><br><?php echo (int)$marks; ?></td>
                        <td style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Medium</strong><br><?php echo e($medium); ?></td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Name:</strong> ___________________</td>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;"><strong>Roll:</strong> ___________________ &nbsp; | &nbsp; <strong>Term:</strong> <?php echo e($term); ?></td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 19:
                    // Two-column: left school + logo, right big subject + marks
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="display:flex; align-items:center; gap:12px;">
                            <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:70px; max-height:70px; display:block;" onerror="this.style.display='none'">
                            <div>
                              <div style="font-size:16px; font-weight:900;"><?php echo e($school_name); ?></div>
                              <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                              <div style="font-size:12px; margin-top:4px;"><strong>Date:</strong> <?php echo e($date); ?></div>
                            </div>
                          </div>
                        </td>
                        <td style="width:36%; padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:13px; font-weight:900; text-align:center;"><?php echo e($subject); ?></div>
                          <div style="font-size:12px; text-align:center; margin-top:4px;"><strong>Class:</strong> <?php echo e($class); ?> &nbsp; | &nbsp; <strong>Term:</strong> <?php echo e($term); ?></div>
                          <div style="display:flex; gap:8px; margin-top:8px;">
                            <div style="flex:1; border: <?php echo e($b3); ?>; padding:6px; text-align:center; font-size:12px;">
                              <div style="font-weight:900;">MARKS</div>
                              <div style="font-weight:900; font-size:18px;"><?php echo (int)$marks; ?></div>
                            </div>
                            <div style="flex:1; border: <?php echo e($b3); ?>; padding:6px; text-align:center; font-size:12px;">
                              <div style="font-weight:900;">TIME</div>
                              <div style="font-weight:900; font-size:18px;"><?php echo (int)$time; ?></div>
                            </div>
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:8px; border: <?php echo e($b1); ?>; font-size:12px;">
                          <strong>Name:</strong> ___________________ &nbsp; | &nbsp; <strong>Roll:</strong> ___________________ &nbsp; | &nbsp; <strong>Medium:</strong> <?php echo e($medium); ?> &nbsp; | &nbsp; <strong>Paper:</strong> <?php echo e($paper_type); ?>
                        </td>
                      </tr>
                    </table>
                    <?php
                    return;

                case 20:
                default:
                    // Footer-style: logo + title row, then 2-row compact grid (unique)
                    ?>
                    <table class="table table-bordered mb-3 pm-paper-header" style="width:100%; border-collapse:collapse; border: <?php echo e($outer); ?>;">
                      <tr>
                        <td style="width:12%; text-align:center; vertical-align:middle; padding:10px; border: <?php echo e($b1); ?>;">
                          <img class="pm-logo" src="<?php echo e($logo_src); ?>" alt="" style="max-width:65px; max-height:65px; display:block; margin:0 auto;" onerror="this.style.display='none'">
                        </td>
                        <td style="padding:10px; border: <?php echo e($b1); ?>;">
                          <div style="font-size:16px; font-weight:900;"><?php echo e($school_name); ?></div>
                          <?php if ($part_title !== ''): ?><div style="font-size:12px; font-weight:700;"><?php echo e($part_title); ?></div><?php endif; ?>
                          <div style="font-size:12px; margin-top:6px;"><strong>Paper:</strong> <?php echo e($paper_type); ?> &nbsp; | &nbsp; <strong>Term:</strong> <?php echo e($term); ?> &nbsp; | &nbsp; <strong>Medium:</strong> <?php echo e($medium); ?></div>
                        </td>
                      </tr>
                      <tr>
                        <td colspan="2" style="padding:0; border: <?php echo e($b1); ?>;">
                          <table style="width:100%; border-collapse:collapse;">
                            <tr>
                              <td style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Subject:</strong> <?php echo e($subject); ?></td>
                              <td style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Class:</strong> <?php echo e($class); ?></td>
                              <td style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Date:</strong> <?php echo e($date); ?></td>
                              <td style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Time:</strong> <?php echo (int)$time; ?> Min</td>
                              <td style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Marks:</strong> <?php echo (int)$marks; ?></td>
                            </tr>
                            <tr>
                              <td colspan="3" style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Name:</strong> ___________________</td>
                              <td colspan="2" style="border: <?php echo e($b1); ?>; padding:8px; font-size:12px;"><strong>Roll:</strong> ___________________ &nbsp; | &nbsp; <strong>Obtained:</strong> __________</td>
                            </tr>
                          </table>
                        </td>
                      </tr>
                    </table>
                    <?php
                    return;
            }
        };
      ?>

      <section class="card pm-card print-paper">
        <div class="card-body" id="pmPaperContent" contenteditable="false">
          <!-- Paper Header (layout selectable on Step 6) -->
          <div class="pm-header-wrap">
          <?php
            $pmRenderPaperHeader([
              'school_name' => $school_name,
              'logo_src' => $logo_src,
              'subject' => ($subject_name_plain !== '' ? $subject_name_plain : '—'),
              'date' => date('F j, Y'),
              'class' => ($class_name !== '' ? $class_name : '—'),
              'medium' => (string)$paper_medium,
              'term' => ($paper_term !== '' ? (string)$paper_term : '—'),
              'paper_type' => (string)$paper_type_label,
              'time' => (int)$exam_time,
              'marks' => (int)$paper_total_marks,
              'part_title' => '',
            ]);
          ?>
          </div>

          <!-- Questions grouped into Objective and Subjective sections -->
          <div class="paper-questions">
            <?php
              $section_index = 0;
              $heading_no = 1; // Q. No. 1, 2, 3 ... across whole paper

              $renderTypeHeading = function(string $type, array $type_questions) use (&$heading_no, $qtype_meta, $paper_medium, $pm_candidates): void {
                $meta = $qtype_meta[$type] ?? null;
                $h_en = $meta ? trim((string)$meta['heading_en']) : '';
                $h_ur = $meta ? trim((string)$meta['heading_ur']) : '';
                $i_en = $meta ? trim((string)$meta['instruction_en']) : '';
                $i_ur = $meta ? trim((string)$meta['instruction_ur']) : '';

                $countShown = count($type_questions);
                $typeKey = strtolower(trim((string)$type));
                $cfg = $typeKey !== '' && isset($pm_candidates[$typeKey]) ? $pm_candidates[$typeKey] : null;
                $must = $cfg ? (int)($cfg['must_attempt'] ?? $countShown) : $countShown;
                $total = $cfg ? (int)($cfg['total_needed'] ?? $countShown) : $countShown;
                if ($total <= 0) $total = $countShown;
                $total = min($total, $countShown);
                if ($must <= 0) $must = $total;
                $must = min($must, $total);

                // Fallback if not configured
                if ($h_en === '' && $h_ur === '') {
                    $total_type_marks = 0;
                    foreach ($type_questions as $tq) { $total_type_marks += (int)($tq['marks'] ?? 0); }
                    $h_en = $type . ' (' . $total_type_marks . ')';
                }

                $m = strtolower(trim((string)$paper_medium));
                $prefix = 'Q. No. ' . $heading_no . '. ';
                $heading_no++;

                $anyEn = ($must < $total) ? (' (Attempt any ' . $must . ')') : '';
                $anyUr = ($must < $total) ? (' (کوئی بھی ' . $must . ' حل کریں)') : '';

                $h_en_full = $prefix . $h_en . $anyEn;
                $h_ur_full = $h_ur !== '' ? ($h_ur . $anyUr) : '';
                $h_ur_full_for_urdu_only = $prefix . (($h_ur !== '' ? $h_ur : $h_en) . $anyUr);

                // If headings are too long, stack them (EN then UR)
                $len_en = mb_strlen($h_en_full);
                $len_ur = mb_strlen($h_ur_full);
                $stack = ($len_en > 70) || ($len_ur > 70) || (($len_en + $len_ur) > 110);
                ?>
                <div class="pm-instruction-heading pm-text-en" style="font-weight: 800; margin: 14px 0 10px;">
                  <?php if ($m === 'urdu'): ?>
                    <div class="pm-text-ur" dir="rtl" style="text-align:right;"><?php echo e($h_ur_full_for_urdu_only); ?></div>
                    <?php if ($i_ur !== ''): ?><div class="pm-text-ur" dir="rtl" style="text-align:right;font-weight:normal;"><?php echo nl2br(e($i_ur)); ?></div><?php endif; ?>
                  <?php elseif ($m === 'both'): ?>
                    <?php if (!$stack): ?>
                      <div style="display:flex; gap:12px; align-items:baseline; justify-content:space-between;">
                        <div class="pm-text-en" style="flex: 1 1 50%;"><?php echo e($h_en_full); ?></div>
                        <div class="pm-text-ur" style="flex: 1 1 50%; text-align:right;" dir="rtl"><?php echo e($h_ur_full); ?></div>
                      </div>
                    <?php else: ?>
                      <div class="pm-text-en"><?php echo e($h_en_full); ?></div>
                      <?php if ($h_ur_full !== ''): ?><div class="pm-text-ur" dir="rtl" style="text-align:right;"><?php echo e($h_ur_full); ?></div><?php endif; ?>
                    <?php endif; ?>
                    <?php if ($i_en !== ''): ?><div class="pm-text-en" style="font-weight:normal;"><?php echo nl2br(e($i_en)); ?></div><?php endif; ?>
                    <?php if ($i_ur !== ''): ?><div class="pm-text-ur" dir="rtl" style="text-align:right;font-weight:normal;"><?php echo nl2br(e($i_ur)); ?></div><?php endif; ?>
                  <?php else: ?>
                    <div class="pm-text-en"><?php echo e($h_en_full); ?></div>
                    <?php if ($i_en !== ''): ?><div class="pm-text-en" style="font-weight:normal;"><?php echo nl2br(e($i_en)); ?></div><?php endif; ?>
                  <?php endif; ?>
                </div>
                <?php
              };
            ?>
            <?php foreach (['Objective', 'Subjective'] as $section_label): ?>
              <?php if (empty($questions_by_section[$section_label])) continue; ?>

              <?php
                // For Subjective part, always start on a new page with full header
                if ($section_index === 1) {
              ?>
                <div style="page-break-before: always;"></div>
                <div class="pm-header-wrap">
                <?php
                  $pmRenderPaperHeader([
                    'school_name' => $school_name,
                    'logo_src' => $logo_src,
                    'subject' => ($subject_name_plain !== '' ? $subject_name_plain : '—'),
                    'date' => date('F j, Y'),
                    'class' => ($class_name !== '' ? $class_name : '—'),
                    'medium' => (string)$paper_medium,
                    'term' => ($paper_term !== '' ? (string)$paper_term : '—'),
                    'paper_type' => (string)$paper_type_label,
                    'time' => (int)$exam_time,
                    'marks' => (int)$paper_total_marks,
                    'part_title' => 'Subjective Part',
                  ]);
                ?>
                </div>
              <?php
                }
              ?>

              <div class="mt-3 mb-2" style="font-weight: 800; text-decoration: underline;">
                <?php echo e($section_label); ?> Part
              </div>

              <?php
                // Keep Objective content at the top by rendering in section order (Objective then Subjective).
                // Within each section, group questions by type in first-seen order.
                $orderedTypes = [];
                $typeBuckets = [];
                foreach ($questions_by_section[$section_label] as $q) {
                    $t = trim((string)($q['question_type'] ?? 'Short'));
                    if ($t === '') $t = 'Short';
                    if (!isset($typeBuckets[$t])) {
                        $typeBuckets[$t] = [];
                        $orderedTypes[] = $t;
                    }
                    $typeBuckets[$t][] = $q;
                }
                // Question numbers should reset per question type (not continuous across types).
              ?>

              <?php
                // Type-level OR: if a type is OR-grouped with another type in the same section,
                // show a single OR divider between the two type blocks.
                $pmRenderedTypes = [];
              ?>
              <?php foreach ($orderedTypes as $t): ?>
                <?php
                  $renderTypeHeading($t, $typeBuckets[$t]);
                  $i = 1; // reset numbering for this question type
                  // OR should only show for true pairs inside this type bucket.
                  $pmOrCounts = [];
                  foreach ($typeBuckets[$t] as $pmOrQ) {
                      $g = trim((string)($pmOrQ['or_group'] ?? ''));
                      if ($g === '') continue;
                      $pmOrCounts[$g] = ($pmOrCounts[$g] ?? 0) + 1;
                  }
                ?>
                <?php foreach ($typeBuckets[$t] as $q_idx => $q): ?>
                <?php
                  $next_q = $typeBuckets[$t][$q_idx + 1] ?? null;
                  $qtype = strtolower(trim((string)($q['question_type'] ?? 'Short')));
                  $qtext_en = trim((string)($q['question_text'] ?? ''));
                  $qtext_ur = trim((string)($q['question_text_urdu'] ?? ''));
                  $medium_choice = strtolower(trim((string)$paper_medium));
                  if ($medium_choice === 'urdu') {
                      $qtext = $qtext_ur !== '' ? $qtext_ur : $qtext_en;
                      $qtext_alt = '';
                  } elseif ($medium_choice === 'both') {
                      $qtext = $qtext_en !== '' ? $qtext_en : $qtext_ur;
                      $qtext_alt = ($qtext === $qtext_en) ? $qtext_ur : $qtext_en;
                  } else {
                      $qtext = $qtext_en !== '' ? $qtext_en : $qtext_ur;
                      $qtext_alt = '';
                  }
                  $primary_is_urdu = ($medium_choice === 'urdu') || ($qtext !== '' && $qtext === $qtext_ur && $qtext_ur !== '' && $medium_choice !== 'english');
                  $q_primary_class = $primary_is_urdu ? 'pm-text-ur' : 'pm-text-en';
                  $q_primary_dir = $primary_is_urdu ? 'rtl' : 'ltr';
                  $q_alt_class = $primary_is_urdu ? 'pm-text-en' : 'pm-text-ur';
                  $q_alt_dir = $primary_is_urdu ? 'ltr' : 'rtl';
                  $qmarks = (int)$q['marks'];
                  $or_group = trim((string)($q['or_group'] ?? ''));
                  $next_or_group = is_array($next_q) ? trim((string)($next_q['or_group'] ?? '')) : '';
                  $pmThisGroupCount = ($or_group !== '' && isset($pmOrCounts[$or_group])) ? (int)$pmOrCounts[$or_group] : 0;
                  $show_or_after = ($pmThisGroupCount === 2 && $or_group !== '' && $next_or_group !== '' && $or_group === $next_or_group);

                  // Parse MCQ options if question text contains them (format: "Question? a) Option1 b) Option2 c) Option3 d) Option4")
                  $is_mcq = (strpos($qtype, 'mcq') !== false || strpos($qtype, 'multiple') !== false);
                  $options = [];
                  if ($is_mcq) {
                      // Try to extract options from question text
                      if (preg_match('/([a-d]\)\s*[^\n]+)/i', $qtext, $matches)) {
                          preg_match_all('/([a-d])\)\s*([^\n]+)/i', $qtext, $opt_matches);
                          if (!empty($opt_matches[1])) {
                              for ($j = 0; $j < count($opt_matches[1]); $j++) {
                                  $options[strtolower($opt_matches[1][$j])] = trim($opt_matches[2][$j]);
                              }
                          }
                      }
                      // If no options found, create default a, b, c, d
                      if (empty($options)) {
                          $options = ['a' => '', 'b' => '', 'c' => '', 'd' => ''];
                      }
                  }
                ?>
                <div class="q-row mb-2">
                  <div class="q-num"><?php echo strtolower(pm_to_roman($i)); ?>.</div>
                  <div class="q-text <?php echo e($q_primary_class); ?>" dir="<?php echo e($q_primary_dir); ?>" style="padding-left: 2px;">
                    <?php if (!empty($q['image_path'])): ?>
                      <div class="mb-2">
                        <img src="<?php echo e(base_url((string)$q['image_path'])); ?>" alt="Question image" style="max-width: 100%; max-height: 160px;">
                      </div>
                    <?php endif; ?>
                    <?php if ($is_mcq && !empty($options)): ?>
                      <?php
                        // Remove options from question text if they're embedded
                        $main_question = preg_replace('/\s*[a-d]\)\s*[^\n]+/i', '', $qtext);
                        $main_question = trim($main_question);
                      ?>
                      <div class="mb-2"><?php echo nl2br(e($main_question)); ?></div>
                      <div class="ms-3 pm-mcq-options">
                        <?php foreach ($options as $opt_letter => $opt_text): ?>
                          <span class="pm-mcq-option">
                            <strong>(<?php echo strtoupper($opt_letter); ?>)</strong> 
                            <?php echo e($opt_text !== '' ? $opt_text : '___________________'); ?>
                          </span>
                        <?php endforeach; ?>
                      </div>
                    <?php elseif (strpos($qtype, 'blank') !== false || strpos($qtype, 'fill') !== false): ?>
                      <?php
                        // Replace underscores or [BLANK] with spaces for fill-in-the-blank
                        $qtext_formatted = preg_replace('/\[BLANK\]|___+/', '___________________', $qtext);
                        echo nl2br(e($qtext_formatted));
                      ?>
                    <?php elseif (strpos($qtype, 'true') !== false || strpos($qtype, 'false') !== false): ?>
                      <?php echo nl2br(e($qtext)); ?>
                      <div class="mt-2">
                        <strong>( )</strong> True &nbsp;&nbsp;&nbsp; <strong>( )</strong> False
                      </div>
                    <?php else: ?>
                      <?php echo nl2br(e($qtext)); ?>
                    <?php endif; ?>
                    <?php if ($qtext_alt !== ''): ?>
                      <div class="mt-2 pt-1 <?php echo e($q_alt_class); ?>" style="border-top: 1px dashed #999;" dir="<?php echo e($q_alt_dir); ?>">
                        <?php echo nl2br(e($qtext_alt)); ?>
                      </div>
                    <?php endif; ?>
                  </div>
                  <div class="q-marks">
                    (<?php echo $qmarks; ?>)
                  </div>
                </div>
                <?php if ($show_or_after): ?>
                  <div class="my-1" style="text-align:center; font-weight: 800; letter-spacing: 1px;">OR</div>
                <?php endif; ?>
                <?php $i++; ?>
                <?php endforeach; ?>

                <?php
                  // After finishing a type block, if Step 4 configured it as OR with another type that we will render,
                  // print OR divider between type blocks (not after each question).
                  $pmRenderedTypes[strtolower(trim((string)$t))] = true;
                  $cfgKey = strtolower(str_replace(' ', '_', (string)$t));
                  $cfgOr = isset($_SESSION['pm_paper_qconfig']) ? (string)(($_SESSION['pm_paper_qconfig'][$cfgKey . '_or_group'] ?? '')) : '';
                  $cfgOr = trim($cfgOr);
                  if ($cfgOr !== '') {
                      // Only show when the target type exists in this section AND hasn't rendered yet.
                      $targetLower = strtolower(trim($cfgOr));
                      $existsInSection = false;
                      foreach ($orderedTypes as $ot) {
                          if (strtolower(trim((string)$ot)) === $targetLower) { $existsInSection = true; break; }
                      }
                      if ($existsInSection && empty($pmRenderedTypes[$targetLower])) {
                          echo '<div class="my-2" style="text-align:center; font-weight:900; letter-spacing:1px;">OR</div>';
                      }
                  }
                ?>
              <?php endforeach; ?>
              <?php $section_index++; ?>
            <?php endforeach; ?>
          </div>
        </div>
      </section>
    </div>
  <?php endif; ?>
</div>

<!-- Hidden form for SPA navigation -->
<form id="pmPaperFormHidden" method="get" class="d-none">
  <input type="hidden" name="class_id" id="pmHiddenClassId" value="<?php echo $class_id; ?>">
  <input type="hidden" name="subject_id" id="pmHiddenSubjectId" value="<?php echo $subject_id; ?>">
  <input type="hidden" name="total_marks" id="pmHiddenTotalMarks" value="<?php echo $total_marks; ?>">
  <input type="hidden" name="header_layout" id="pmHiddenHeaderLayout" value="<?php echo (int)($_SESSION['pm_paper_header_layout'] ?? 1); ?>">
  <input type="hidden" name="header_font_size" id="pmHiddenHeaderFontSize" value="<?php echo (int)($_SESSION['pm_paper_header_font_size'] ?? 12); ?>">
  <input type="hidden" name="step" id="pmHiddenStep" value="<?php echo $current_step; ?>">
  <?php if ($pm_is_admin_generate): ?>
  <input type="hidden" name="school_id" id="pmHiddenSchoolId" value="<?php echo (int)$school_id; ?>">
  <?php endif; ?>
</form>
<?php if ($pm_is_admin_generate && $is_partial): ?>
<script>
window.PM_PAPER_NAV_PAGE = 'admin_generate_paper';
window.PM_PAPER_NAV_QUERY = 'school_id=<?php echo (int)$school_id; ?>';
</script>
<?php endif; ?>

<?php
if (!$is_partial) {
    require_once __DIR__ . '/includes/footer.php';
}
?>


