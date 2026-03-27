<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_connect.php';

// Optional: load Composer autoloader for PDF parsing if available
$pm_pdf_parser_available = false;
try {
    $vendorAutoload = __DIR__ . '/../vendor/autoload.php';
    if (file_exists($vendorAutoload)) {
        require_once $vendorAutoload;
        if (class_exists(\Smalot\PdfParser\Parser::class)) {
            $pm_pdf_parser_available = true;
        }
    }
} catch (Throwable $e) {
    $pm_pdf_parser_available = false;
}

require_role(['super_admin']);
pm_ensure_bilingual_question_columns();
pm_ensure_question_type_heading_columns();

$flash = '';
$error = '';
$pdf_preview = null;

// Question types (loaded from DB for both config + dropdowns)
$question_type_rows = [];
$question_types = [];
try {
    $hasQTypeHeadings = pm_question_types_has_column('heading_en', false);
    $question_type_rows = $hasQTypeHeadings
        ? db()->query("SELECT id, label, heading_en, heading_ur, instruction_en, instruction_ur, default_marks, is_active, sort_order FROM question_types ORDER BY sort_order, id")->fetchAll()
        : db()->query("SELECT id, label, default_marks, is_active, sort_order FROM question_types ORDER BY sort_order, id")->fetchAll();
    foreach ($question_type_rows as $r) {
        if (!empty($r['is_active'])) {
            $label = trim((string)$r['label']);
            if ($label !== '') {
                $question_types[] = $label;
            }
        }
    }
} catch (Throwable $e) {
    // Table might not exist yet – ignore
    $question_type_rows = [];
}
if (empty($question_types)) {
    $question_types = [
        'MCQS', 'Blanks', 'True False', 'Short', 'Writing Skill', 'Story',
        'Words Meaning', 'Describe Given Picture', 'Reading Comprehensions Paragraph',
        'Essay', 'Singular Plural', 'Paragraph', 'Grammar'
    ];
}

// Syllabus patterns (optional higher-level structure)
$syllabus_patterns = [];
$selected_pattern_id = 0;

// Read pattern selection from GET/REQUEST/SESSION
if (isset($_GET['pattern_id']) && (int)$_GET['pattern_id'] > 0) {
    $selected_pattern_id = (int)$_GET['pattern_id'];
    $_SESSION['pm_units_pattern_id'] = $selected_pattern_id;
} elseif (isset($_REQUEST['pattern_id']) && (int)$_REQUEST['pattern_id'] > 0) {
    $selected_pattern_id = (int)$_REQUEST['pattern_id'];
    $_SESSION['pm_units_pattern_id'] = $selected_pattern_id;
} elseif (isset($_SESSION['pm_units_pattern_id'])) {
    $selected_pattern_id = (int)$_SESSION['pm_units_pattern_id'];
}

try {
    $syllabus_patterns = db()->query("SELECT id, name, board, year, status FROM syllabus_patterns ORDER BY name")->fetchAll();
} catch (Throwable $e) {
    // Table might not exist yet – ignore
    $syllabus_patterns = [];
}

// Get global classes and subjects
$global_classes = [];
$global_subjects = [];
// Read from $_GET, $_REQUEST, or session (for clean URLs)
$selected_class_id = 0;
$selected_subject_id = 0;

// Check GET first (for direct links), then REQUEST, then session
// IMPORTANT: Always prioritize GET/REQUEST over session to ensure we use current dropdown values
if (isset($_GET['class_id']) && (int)$_GET['class_id'] > 0) {
    $selected_class_id = (int)$_GET['class_id'];
    // Store in session for persistence
    $_SESSION['pm_units_class_id'] = $selected_class_id;
} elseif (isset($_REQUEST['class_id']) && (int)$_REQUEST['class_id'] > 0) {
    $selected_class_id = (int)$_REQUEST['class_id'];
    $_SESSION['pm_units_class_id'] = $selected_class_id;
} elseif (isset($_SESSION['pm_units_class_id'])) {
    $selected_class_id = (int)$_SESSION['pm_units_class_id'];
}

if (isset($_GET['subject_id']) && (int)$_GET['subject_id'] > 0) {
    $selected_subject_id = (int)$_GET['subject_id'];
    $_SESSION['pm_units_subject_id'] = $selected_subject_id;
} elseif (isset($_REQUEST['subject_id']) && (int)$_REQUEST['subject_id'] > 0) {
    $selected_subject_id = (int)$_REQUEST['subject_id'];
    $_SESSION['pm_units_subject_id'] = $selected_subject_id;
} elseif (isset($_SESSION['pm_units_subject_id'])) {
    $selected_subject_id = (int)$_SESSION['pm_units_subject_id'];
}

// Debug: Log what values we're using
error_log(
    'Page load - Using pattern_id: ' . $selected_pattern_id .
    ', class_id: ' . $selected_class_id .
    ', subject_id: ' . $selected_subject_id .
    ' (GET: ' . ($_GET['pattern_id'] ?? 'none') . '/' . ($_GET['class_id'] ?? 'none') . '/' . ($_GET['subject_id'] ?? 'none') .
    ', SESSION: ' . ($_SESSION['pm_units_pattern_id'] ?? 'none') . '/' . ($_SESSION['pm_units_class_id'] ?? 'none') . '/' . ($_SESSION['pm_units_subject_id'] ?? 'none') . ')'
);

// Debug: Log if we have class_id but it's 0 (for troubleshooting)
if (isset($_GET['class_id']) && (int)$_GET['class_id'] > 0 && $selected_class_id === 0) {
    error_log('Manage Units: class_id in $_GET but selected_class_id is 0. GET: ' . print_r($_GET, true));
}

try {
    // Load active global classes.
    // If a syllabus pattern is selected, only show classes linked to that pattern.
    if ($selected_pattern_id > 0) {
        $stmt = db()->prepare("
            SELECT gc.id, gc.class_name
            FROM syllabus_pattern_classes spc
            JOIN global_classes gc ON gc.id = spc.global_class_id
            WHERE spc.pattern_id = ? AND spc.status = 'active' AND gc.status = 'active'
            ORDER BY gc.class_name
        ");
        $stmt->execute([$selected_pattern_id]);
        $global_classes = $stmt->fetchAll();
    } else {
        $global_classes = db()->query("SELECT id, class_name FROM global_classes WHERE status='active' ORDER BY class_name")->fetchAll();
    }
    if ($selected_class_id > 0) {
        // When a syllabus pattern is selected: show only subjects linked to this pattern+class (from Classes & Subjects "Add Subject").
        // When no pattern is selected: show all subjects for this class (from global_class_subjects), marked by is_linked.
        if ($selected_pattern_id > 0) {
            // Only subjects linked to this pattern and class in syllabus_pattern_subjects (same as Add Subject in Classes & Subjects)
            $stmt = db()->prepare("
                SELECT gs.id, gs.subject_name, p.name AS publisher_name, se.name AS series_name
                FROM syllabus_pattern_subjects sps
                JOIN global_subjects gs ON gs.id = sps.global_subject_id AND gs.status = 'active'
                LEFT JOIN publishers p ON p.id = gs.publisher_id
                LEFT JOIN series se ON se.id = gs.series_id
                WHERE sps.pattern_id = ? AND sps.global_class_id = ? AND sps.status = 'active'
                ORDER BY gs.subject_name, publisher_name, series_name
            ");
            $stmt->execute([$selected_pattern_id, $selected_class_id]);
            $global_subjects = $stmt->fetchAll();
            foreach ($global_subjects as &$subj) {
                $subj['is_linked'] = 1; // all shown are linked to this pattern+class
            }
            unset($subj);
            if (empty($global_subjects)) {
                $error = 'No subjects are linked to this pattern and class yet. Link subjects in "Classes & Subjects" (Add Subject section) for the same pattern and class.';
            }
            // If current subject selection is not in the filtered list, clear it
            if ($selected_subject_id > 0 && !empty($global_subjects)) {
                $valid_ids = array_map(function ($s) { return (int)$s['id']; }, $global_subjects);
                if (!in_array($selected_subject_id, $valid_ids, true)) {
                    $selected_subject_id = 0;
                    unset($_SESSION['pm_units_subject_id']);
                }
            }
        } else {
            // No pattern selected: show all global subjects, mark which are linked to this class (legacy behavior)
            $stmt = db()->prepare("
                SELECT gs.id, gs.subject_name, p.name AS publisher_name, se.name AS series_name
                FROM global_subjects gs
                LEFT JOIN publishers p ON p.id = gs.publisher_id
                LEFT JOIN series se ON se.id = gs.series_id
                WHERE gs.status='active'
                ORDER BY gs.subject_name, publisher_name, series_name
            ");
            $stmt->execute();
            $all_subjects = $stmt->fetchAll();
            $linked_subject_ids = [];
            $stmt2 = db()->prepare("
                SELECT global_subject_id 
                FROM global_class_subjects 
                WHERE global_class_id=? AND status='active'
            ");
            $stmt2->execute([$selected_class_id]);
            foreach ($stmt2->fetchAll() as $r) {
                $linked_subject_ids[(int)$r['global_subject_id']] = true;
            }
            $global_subjects = [];
            foreach ($all_subjects as $subj) {
                $subj['is_linked'] = isset($linked_subject_ids[(int)$subj['id']]) ? 1 : 0;
                $global_subjects[] = $subj;
            }
            usort($global_subjects, function($a, $b) {
                if ((int)$a['is_linked'] === (int)$b['is_linked']) {
                    return strcmp($a['subject_name'], $b['subject_name']);
                }
                return (int)$b['is_linked'] - (int)$a['is_linked'];
            });
            if (empty($global_subjects)) {
                $all_count = db()->query("SELECT COUNT(*) as cnt FROM global_subjects WHERE status='active'")->fetch()['cnt'] ?? 0;
                if ($all_count === 0) {
                    $error = 'No subjects have been created yet. Please create subjects first in "Classes & Subjects" page.';
                } else {
                    $error = 'No active subjects found. Please check subject status.';
                }
            } else {
                $linked_count = 0;
                foreach ($global_subjects as $subj) {
                    if (!empty($subj['is_linked'])) $linked_count++;
                }
                if ($linked_count === 0 && count($global_subjects) > 0) {
                    $error = 'Note: ' . count($global_subjects) . ' subject(s) are shown but not yet linked to this class. They will be automatically linked when you add units.';
                }
            }
        }
    } else {
        $global_subjects = [];
    }
} catch (Throwable $e) {
    $error = 'Error loading data: ' . $e->getMessage();
    $global_subjects = [];
    error_log('Manage Units Error: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
}

// Get units for selected pattern + class + subject (units are class-specific; pattern-scoped when selected)
$units = [];
if ($selected_pattern_id > 0 && $selected_class_id > 0 && $selected_subject_id > 0) {
    try {
        // Debug: Log the values being used for the query
        error_log('Fetching units - pattern_id: ' . $selected_pattern_id . ', class_id: ' . $selected_class_id . ', subject_id: ' . $selected_subject_id);
        
        $sql = "
            SELECT id, unit_title, unit_no, status, global_class_id, global_subject_id, syllabus_pattern_id
            FROM global_units 
            WHERE global_class_id = ? AND global_subject_id = ? AND syllabus_pattern_id = ?
        ";
        $params = [$selected_class_id, $selected_subject_id, $selected_pattern_id];
        $sql .= " ORDER BY (unit_no IS NULL), unit_no, unit_title";
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $units = $stmt->fetchAll();
        
        // Debug: Log what was actually fetched
        error_log('Fetched ' . count($units) . ' units for class_id: ' . $selected_class_id . ', subject_id: ' . $selected_subject_id);
        foreach ($units as $u) {
            error_log('  Unit ID: ' . $u['id'] . ', Title: ' . $u['unit_title'] . ', Class: ' . $u['global_class_id'] . ', Subject: ' . $u['global_subject_id']);
        }
    } catch (Throwable $e) {
        error_log('Error fetching units: ' . $e->getMessage());
        // Table might not exist yet
    }
}

// Load PDF preview from session (if any)
if (!empty($_SESSION['pm_pdf_import_preview']) && is_array($_SESSION['pm_pdf_import_preview'])) {
    $pdf_preview = $_SESSION['pm_pdf_import_preview'];
}

// Handle selection updates (when dropdown changes) - MUST be before actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (!empty($_POST['update_selection']) || !empty($_SERVER['HTTP_X_PM_UPDATE_SELECTION']))) {
    $update_pattern_id = isset($_POST['pattern_id']) ? (int)$_POST['pattern_id'] : 0;
    $update_class_id = isset($_POST['class_id']) ? (int)$_POST['class_id'] : 0;
    $update_subject_id = isset($_POST['subject_id']) ? (int)$_POST['subject_id'] : 0;
    
    if ($update_pattern_id > 0) {
        $_SESSION['pm_units_pattern_id'] = $update_pattern_id;
        $selected_pattern_id = $update_pattern_id;
    } elseif ($update_pattern_id === 0 && isset($_POST['pattern_id'])) {
        // Explicitly clearing pattern selection
        $selected_pattern_id = 0;
        unset($_SESSION['pm_units_pattern_id']);
    }
    if ($update_class_id > 0) {
        $_SESSION['pm_units_class_id'] = $update_class_id;
        $selected_class_id = $update_class_id;
    }
    if ($update_subject_id > 0) {
        $_SESSION['pm_units_subject_id'] = $update_subject_id;
        $selected_subject_id = $update_subject_id;
    }
    
    error_log('Selection updated via AJAX - pattern_id: ' . $update_pattern_id . ', class_id: ' . $update_class_id . ', subject_id: ' . $update_subject_id);
    
    // For AJAX requests, just return success (page will reload)
    if (!empty($_SERVER['HTTP_X_PM_PARTIAL']) || (defined('PM_PARTIAL') && PM_PARTIAL)) {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'pattern_id' => $update_pattern_id,
            'class_id' => $update_class_id,
            'subject_id' => $update_subject_id
        ]);
        exit;
    }
}

// Helper: very simple PDF question parser (text-based PDFs only)
/**
 * @return array<int, array{text:string,type:string,marks:int,options_json:?string,answer_key:?string}>
 */
function pm_parse_pdf_questions(string $rawText): array {
    // Normalize newlines
    $text = preg_replace("/\r\n?/", "\n", $rawText);
    // Collapse multiple blank lines
    $text = preg_replace("/\n{2,}/", "\n\n", $text);

    // Split into potential question blocks by markers like:
    // Q1. / Q. 1 / Q.NO. 1 / 1.
    $pattern = '/(?:^|\n)\s*((?:Q\.?\s*NO\.?\s*\d+|Q\s*NO\.?\s*\d+|Q\s*\d+\.|Q\.\s*\d+|[0-9]{1,3}\.))\s+/i';
    $parts = preg_split($pattern, $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE);

    $blocks = [];
    $currentLabel = null;
    foreach ($parts as $part) {
        if (preg_match('/^(Q\.?\s*NO\.?\s*\d+|Q\s*NO\.?\s*\d+|Q\s*\d+\.|Q\.\s*\d+|[0-9]{1,3}\.)$/i', trim($part))) {
            if ($currentLabel !== null) {
                // Start new block, previous was already added
            }
            $currentLabel = trim($part);
            $blocks[] = ['label' => $currentLabel, 'body' => ''];
        } else {
            if (empty($blocks)) {
                // Text before first question marker, skip
                continue;
            }
            $idx = count($blocks) - 1;
            $blocks[$idx]['body'] .= ($blocks[$idx]['body'] === '' ? '' : "\n") . trim($part);
        }
    }

    // Fallback 1: if no Q/number markers were found, try roman numerals i), ii), etc. as separate questions
    if (empty($blocks)) {
        $pattern2 = '/(?:^|\n)\s*([ivxIVX]{1,5}\))\s+/';
        $parts2   = preg_split($pattern2, $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE);
        $currentLabel = null;
        foreach ($parts2 as $part) {
            if (preg_match('/^[ivxIVX]{1,5}\)$/', trim($part))) {
                $currentLabel = trim($part);
                $blocks[] = ['label' => $currentLabel, 'body' => ''];
            } else {
                if (empty($blocks)) {
                    continue;
                }
                $idx = count($blocks) - 1;
                $blocks[$idx]['body'] .= ($blocks[$idx]['body'] === '' ? '' : "\n") . trim($part);
            }
        }
    }

    // Fallback 2: if still nothing, treat whole text as one long question
    if (empty($blocks) && trim($text) !== '') {
        $blocks[] = ['label' => 'Q1', 'body' => trim($text)];
    }

    $results = [];
    foreach ($blocks as $block) {
        $body = trim((string)$block['body']);
        if ($body === '') continue;

        // Break into clean lines once
        $lines = preg_split("/\n+/", $body);
        $lines = array_values(array_filter(array_map('trim', $lines), static function ($v) {
            return $v !== '';
        }));
        if (empty($lines)) continue;

        // Normalised joined text (used for several heuristics)
        $joined = implode(' ', $lines);
        $hasRoman = (bool)preg_match('/\b[ivxIVX]{1,5}\)/', $joined);
        $hasBlank = (bool)preg_match('/(___+|\[BLANK\])/', $joined);
        $hasQMark = strpos($joined, '?') !== false;
        $hasArabicSubQs = (bool)preg_match('/\b\d{1,2}\)/', $joined);
        // Detect translation/paragraph style headings (used later for sub-questions)
        $isTranslateBlock = (bool)preg_match('/translate\s+into\s+urdu|re-?write\s+into\s+simple\s+english/i', $joined);
        $isParagraphHeading = (bool)preg_match('/following\s+paragraph/i', $joined);
        // Detect True/False instruction blocks like:
        // "Write \"T\" for a true statement and \"F\" for a false statement"
        $isTrueFalseBlock = (bool)preg_match(
            '/write\s*[\'\"]?t[\'\"]?\s*for\s+a\s*true\s*statement\s*and\s*[\'\"]?f[\'\"]?\s*for\s+a\s*false\s*statement/i',
            $joined
        );

        // 1) Try simple, single-question MCQ detection (A., (a), 1.) based on first block
        // Skip this when we clearly have multiple numbered sub-questions (1),2),3)...) –
        // those will be handled by the sub-question splitter below.
        $questionLine = $lines[0];
        if (!$hasArabicSubQs) {
            $optionLines  = [];
            foreach (array_slice($lines, 1) as $line) {
                // Classic per-line option: "A. Text", "(a) Text", "1. Text"
                if (preg_match('/^\s*[\(\[]?([A-Da-d0-9])[\)\].]\s+(.+)$/', $line, $m)) {
                    $optionLines[] = ['key' => strtoupper($m[1]), 'text' => trim($m[2])];
                    continue;
                }
                // Simpler style: "A Text" on its own line
                if (preg_match('/^\s*([A-Da-d])\s+(.+)$/', $line, $m)) {
                    $optionLines[] = ['key' => strtoupper($m[1]), 'text' => trim($m[2])];
                }
            }

            if (!empty($optionLines)) {
                $optsAssoc = [];
                foreach ($optionLines as $opt) {
                    $optsAssoc[$opt['key']] = $opt['text'];
                }
                $options = json_encode($optsAssoc, JSON_UNESCAPED_UNICODE);
                $answer  = null;
                if (preg_match('/Ans\s*[:\-]\s*([A-Da-d0-9])/i', $body, $m)) {
                    $answer = strtoupper($m[1]);
                }

                $results[] = [
                    'text'         => $questionLine,
                    'type'         => 'MCQS',
                    'marks'        => 1,
                    'options_json' => $options,
                    'answer_key'   => $answer,
                ];
                continue;
            }
        }

        // Skip or specially-handle headings / table titles

        // Special-case: "Words Meaning(s)" tables – treat each word as its own question
        if (!$hasRoman && !$hasBlank && !$hasQMark && preg_match('/Words?\s+Meaning[s]?\b/i', $joined)) {
            // Take the text AFTER the last occurrence of "Words Meaning(s)"
            if (preg_match_all('/Words?\s+Meaning[s]?\b/i', $joined, $wmMatches, PREG_OFFSET_CAPTURE)) {
                $lastMatch = end($wmMatches[0]);
                $offset = $lastMatch[1] + strlen($lastMatch[0]);
                $tail = trim(substr($joined, $offset));
                if ($tail !== '') {
                    // Split tail into candidate words (keep simple – split by spaces)
                    $tokens = preg_split('/\s+/', $tail);
                    foreach ($tokens as $tok) {
                        $word = trim($tok);
                        // Ignore very short tokens and duplicates of "Words"/"Meanings"
                        if ($word === '' || mb_strlen($word) < 3) continue;
                        if (preg_match('/^Words?$/i', $word) || preg_match('/^Meaning[s]?$/i', $word)) continue;
                        $results[] = [
                            'text'         => $word,
                            'type'         => 'Words Meaning',
                            'marks'        => 1,
                            'options_json' => null,
                            'answer_key'   => null,
                        ];
                    }
                }
            }
            continue;
        }

        // Plain headings with no questions – skip
        // BUT keep blocks that clearly contain numbered sub-questions or True/False sections.
        if (!$hasRoman && !$hasBlank && !$hasQMark && !$hasArabicSubQs && !$isTrueFalseBlock) {
            continue;
        }

        // 2) Try to split inside the block by sub-question markers:
        //    - roman numerals i), ii), ...
        //    - or arabic numerals 1), 2), ... (used for MCQs and True/False lines)
        $subQuestions = [];
        // Match segments like: i) text here   ii) next text ...
        if (preg_match_all('/\b([ivxIVX]{1,5})\)\s*(.+?)(?=\s+\b[ivxIVX]{1,5}\)\s*|$)/u', $joined, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $sq = trim((string)$m[2]);
                if ($sq !== '') {
                    $subQuestions[] = $sq;
                }
            }
        }
        // If no roman numerals, fall back to numeric 1), 2), ... style (allowing formats like \"1).\")
        if (empty($subQuestions) && preg_match_all('/\b(\d{1,2})\)\s*\.?\s*(.+?)(?=(?:\s+\d{1,2}\)\s*\.?\s+|$))/us', $joined, $matchesNum, PREG_SET_ORDER)) {
            foreach ($matchesNum as $mn) {
                $sq = trim((string)$mn[2]);
                if ($sq !== '') {
                    $subQuestions[] = $sq;
                }
            }
        }

        if (!empty($subQuestions)) {
            foreach ($subQuestions as $sqBody) {
                if ($sqBody === '') continue;

                // First, try to detect MCQs inside this sub-question body.
                $sqLines = preg_split("/\n+/", $sqBody);
                $sqLines = array_values(array_filter(array_map('trim', $sqLines), static function ($v) {
                    return $v !== '';
                }));

                if (!empty($sqLines)) {
                    $sqQuestionLine = $sqLines[0];
                    $sqOptionsAssoc = [];

                    if (count($sqLines) > 1) {
                        $sqRest = implode(' ', array_slice($sqLines, 1));

                        // Multi-option-in-one-line style:
                        // "A Mouse pad B Desk C Mouse D None of these"
                        if (preg_match_all(
                            '/\b([A-Da-d])\b[)\.]?\s+(.+?)(?=\s+[A-Da-d]\b[)\.]?\s+|$)/u',
                            $sqRest,
                            $optMatches,
                            PREG_SET_ORDER
                        )) {
                            foreach ($optMatches as $om) {
                                $key = strtoupper($om[1]);
                                $textOpt = trim($om[2]);
                                if ($textOpt !== '') {
                                    $sqOptionsAssoc[$key] = $textOpt;
                                }
                            }
                        } else {
                            // Line-by-line options as a fallback.
                            foreach (array_slice($sqLines, 1) as $line) {
                                if (preg_match('/^\s*[\(\[]?([A-Da-d0-9])[\)\].]\s+(.+)$/', $line, $m)) {
                                    $sqOptionsAssoc[strtoupper($m[1])] = trim($m[2]);
                                    continue;
                                }
                                if (preg_match('/^\s*([A-Da-d])\s+(.+)$/', $line, $m)) {
                                    $sqOptionsAssoc[strtoupper($m[1])] = trim($m[2]);
                                }
                            }
                        }
                    }

                    if (!empty($sqOptionsAssoc)) {
                        $options = json_encode($sqOptionsAssoc, JSON_UNESCAPED_UNICODE);
                        $answer  = null;
                        if (preg_match('/Ans\s*[:\-]\s*([A-Da-d0-9])/i', $sqBody, $m)) {
                            $answer = strtoupper($m[1]);
                        }

                        $results[] = [
                            'text'         => $sqQuestionLine,
                            'type'         => 'MCQS',
                            'marks'        => 1,
                            'options_json' => $options,
                            'answer_key'   => $answer,
                        ];
                        continue;
                    }
                }

                // Not an MCQ – fall back to type heuristics
                $sqType = 'Short';
                if (preg_match('/(___+|\[BLANK\])/i', $sqBody)) {
                    $sqType = 'Blanks';
                } elseif ($isTrueFalseBlock && !preg_match('/\?/u', $sqBody)) {
                    // Under a True/False instruction block, plain numbered statements
                    // without a question mark are treated as True/False items.
                    $sqType = 'True False';
                } elseif (preg_match('/\b(True\s*\/\s*False|T\/F)\b/i', $sqBody)) {
                    $sqType = 'True False';
                } elseif (preg_match('/word[s]? (and|&) meaning[s]?|write meaning[s]?|give meaning[s]?/i', $sqBody)) {
                    $sqType = 'Words Meaning';
                } elseif (preg_match('/read (the )?(paragraph|passage)/i', $sqBody)) {
                    $sqType = 'Reading Comprehensions Paragraph';
                } elseif (preg_match('/essay|write (a )?short note/i', $sqBody)) {
                    $sqType = 'Essay';
                } elseif ($isTranslateBlock || $isParagraphHeading) {
                    // Under a translate/paragraph heading, treat all sub-questions as Paragraph type
                    $sqType = 'Paragraph';
                } elseif (preg_match('/translate|paragraph/i', $sqBody) && mb_strlen($sqBody) > 200) {
                    $sqType = 'Paragraph';
                } elseif ($sqType === 'Short') {
                    // Heuristic: long text with multiple sentences → treat as Paragraph
                    $periodCount = substr_count($sqBody, '.');
                    if (mb_strlen($sqBody) > 120 || $periodCount >= 2) {
                        $sqType = 'Paragraph';
                    }
                }

                $results[] = [
                    'text'         => $sqBody,
                    'type'         => $sqType,
                    'marks'        => 1,
                    'options_json' => null,
                    'answer_key'   => null,
                ];
            }
            continue;
        }

        // 2b) Special handling: True/False blocks without explicit numbering
        // e.g. "Write \"T\" for a true statement..." followed by plain statements,
        // each on its own line.
        if ($isTrueFalseBlock && count($lines) > 1) {
            foreach (array_slice($lines, 1) as $line) {
                if ($line === '') {
                    continue;
                }
                $results[] = [
                    'text'         => $line,
                    'type'         => 'True False',
                    'marks'        => 1,
                    'options_json' => null,
                    'answer_key'   => null,
                ];
            }
            continue;
        }

        // 3) Fallback - treat whole block as a single question
        $qType = 'Short';
        if ($isTranslateBlock || $isParagraphHeading) {
            $qType = 'Paragraph';
        }
        if (preg_match('/(___+|\[BLANK\])/i', $body)) {
            $qType = 'Blanks';
        } elseif (preg_match('/\b(True\s*\/\s*False|T\/F)\b/i', $body)) {
            $qType = 'True False';
        } elseif (preg_match('/word[s]? (and|&) meaning[s]?|write meaning[s]?|give meaning[s]?/i', $body)) {
            $qType = 'Words Meaning';
        } elseif (preg_match('/read (the )?(paragraph|passage)/i', $body)) {
            $qType = 'Reading Comprehensions Paragraph';
        } elseif (preg_match('/essay|write (a )?short note/i', $body)) {
            $qType = 'Essay';
        } elseif (preg_match('/translate|paragraph/i', $body) && mb_strlen($body) > 200) {
            $qType = 'Paragraph';
        }

        $results[] = [
            'text'         => $body,
            'type'         => $qType,
            'marks'        => 1,
            'options_json' => null,
            'answer_key'   => null,
        ];
    }

    return $results;
}

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    
    try {
        if ($action === 'add_qtype') {
            $csrf = (string)($_POST['csrf_token'] ?? '');
            if ($csrf === '' || !csrf_verify($csrf)) {
                throw new RuntimeException('Security check failed. Please refresh and try again.');
            }
            $label = trim((string)($_POST['label'] ?? ''));
            $heading_en = trim((string)($_POST['heading_en'] ?? ''));
            $heading_ur = trim((string)($_POST['heading_ur'] ?? ''));
            $instruction_en = trim((string)($_POST['instruction_en'] ?? ''));
            $instruction_ur = trim((string)($_POST['instruction_ur'] ?? ''));
            $default_marks = (int)($_POST['default_marks'] ?? 1);
            $sort_order = (int)($_POST['sort_order'] ?? 0);
            if ($label === '') {
                throw new RuntimeException('Question type label is required.');
            }
            $slug = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', $label));
            if ($slug === '') {
                $slug = 'qtype_' . time();
            }
            if (pm_question_types_has_column('heading_en', false)) {
                $stmt = db()->prepare("
                    INSERT INTO question_types (label, slug, heading_en, heading_ur, instruction_en, instruction_ur, default_marks, is_active, sort_order)
                    VALUES (?,?,?,?,?,?,?,?,?)
                ");
                $stmt->execute([
                    $label,
                    $slug,
                    $heading_en !== '' ? $heading_en : null,
                    $heading_ur !== '' ? $heading_ur : null,
                    $instruction_en !== '' ? $instruction_en : null,
                    $instruction_ur !== '' ? $instruction_ur : null,
                    max(1, $default_marks),
                    1,
                    $sort_order
                ]);
            } else {
                $stmt = db()->prepare("INSERT INTO question_types (label, slug, default_marks, is_active, sort_order) VALUES (?,?,?,?,?)");
                $stmt->execute([$label, $slug, max(1, $default_marks), 1, $sort_order]);
            }
            $flash = 'Question type added.';

        } elseif ($action === 'update_qtype') {
            $csrf = (string)($_POST['csrf_token'] ?? '');
            if ($csrf === '' || !csrf_verify($csrf)) {
                throw new RuntimeException('Security check failed. Please refresh and try again.');
            }
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid question type.');
            $label = trim((string)($_POST['label'] ?? ''));
            $default_marks = (int)($_POST['default_marks'] ?? 1);
            $sort_order = (int)($_POST['sort_order'] ?? 0);
            $heading_en = trim((string)($_POST['heading_en'] ?? ''));
            $heading_ur = trim((string)($_POST['heading_ur'] ?? ''));
            $instruction_en = trim((string)($_POST['instruction_en'] ?? ''));
            $instruction_ur = trim((string)($_POST['instruction_ur'] ?? ''));
            if ($label === '') throw new RuntimeException('Label is required.');
            if (pm_question_types_has_column('heading_en', false)) {
                $up = db()->prepare("
                    UPDATE question_types
                    SET label = ?, heading_en = ?, heading_ur = ?, instruction_en = ?, instruction_ur = ?, default_marks = ?, sort_order = ?
                    WHERE id = ?
                ");
                $up->execute([
                    $label,
                    $heading_en !== '' ? $heading_en : null,
                    $heading_ur !== '' ? $heading_ur : null,
                    $instruction_en !== '' ? $instruction_en : null,
                    $instruction_ur !== '' ? $instruction_ur : null,
                    max(1, $default_marks),
                    $sort_order,
                    $id
                ]);
            } else {
                $up = db()->prepare("UPDATE question_types SET label = ?, default_marks = ?, sort_order = ? WHERE id = ?");
                $up->execute([$label, max(1, $default_marks), $sort_order, $id]);
            }
            $flash = 'Question type updated.';

        } elseif ($action === 'toggle_qtype') {
            $csrf = (string)($_POST['csrf_token'] ?? '');
            if ($csrf === '' || !csrf_verify($csrf)) {
                throw new RuntimeException('Security check failed. Please refresh and try again.');
            }
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Invalid question type.');
            $rowStmt = db()->prepare("SELECT is_active FROM question_types WHERE id = ? LIMIT 1");
            $rowStmt->execute([$id]);
            $row = $rowStmt->fetch();
            if (!$row) throw new RuntimeException('Question type not found.');
            $new = !empty($row['is_active']) ? 0 : 1;
            $up = db()->prepare("UPDATE question_types SET is_active = ? WHERE id = ?");
            $up->execute([$new, $id]);
            $flash = $new ? 'Question type activated.' : 'Question type deactivated.';

        } elseif ($action === 'add_unit') {
            $pattern_id = isset($_POST['pattern_id']) ? (int)$_POST['pattern_id'] : 0;
            $class_id = (int)($_POST['class_id'] ?? 0);
            $subject_id = (int)($_POST['subject_id'] ?? 0);
            $unit_title = trim((string)($_POST['unit_title'] ?? ''));
            $unit_no = !empty($_POST['unit_no']) ? (int)$_POST['unit_no'] : null;
            
            if ($pattern_id <= 0) throw new RuntimeException('Select a syllabus pattern first.');
            if ($class_id <= 0) throw new RuntimeException('Select a class.');
            if ($subject_id <= 0) throw new RuntimeException('Select a subject.');
            if ($unit_title === '') throw new RuntimeException('Unit title is required.');
            
            // Ensure global_class_subjects link exists (create if not exists)
            $stmtCheck = db()->prepare("SELECT id FROM global_class_subjects WHERE global_class_id=? AND global_subject_id=? LIMIT 1");
            $stmtCheck->execute([$class_id, $subject_id]);
            if (!$stmtCheck->fetch()) {
                db()->prepare("INSERT IGNORE INTO global_class_subjects (global_class_id, global_subject_id, status) VALUES (?,?, 'active')")
                    ->execute([$class_id, $subject_id]);
            }
            
            // Check if unit already exists for THIS specific pattern+class+subject combination (prevent duplicate)
            $stmtCheck = db()->prepare("
                SELECT id 
                FROM global_units 
                WHERE global_class_id = ? 
                  AND global_subject_id = ? 
                  AND unit_title = ?
                  AND syllabus_pattern_id = ?
                LIMIT 1
            ");
            $stmtCheck->execute([$class_id, $subject_id, $unit_title, $pattern_id]);
            if ($stmtCheck->fetch()) {
                throw new RuntimeException('A unit with this title already exists for this class and subject combination.');
            }
            
            // Debug: Log what we're about to insert
            error_log('About to insert unit - class_id: ' . $class_id . ', subject_id: ' . $subject_id . ', title: ' . $unit_title . ', POST data: ' . json_encode(['class_id' => $_POST['class_id'] ?? 'NOT SET', 'subject_id' => $_POST['subject_id'] ?? 'NOT SET']));
            
            // Add unit (class-specific, optionally pattern-scoped)
            $stmt = db()->prepare("
                INSERT INTO global_units (global_class_id, global_subject_id, syllabus_pattern_id, unit_title, unit_no, status) 
                VALUES (?,?,?,?,?, 'active')
            ");
            $stmt->execute([
                $class_id,
                $subject_id,
                $pattern_id > 0 ? $pattern_id : null,
                $unit_title,
                $unit_no
            ]);
            
            // Verify the insert by querying it back
            $insertedId = db()->lastInsertId();
            $verify = db()->prepare("SELECT id, global_class_id, global_subject_id, syllabus_pattern_id, unit_title FROM global_units WHERE id=?");
            $verify->execute([$insertedId]);
            $verified = $verify->fetch();
            if ($verified) {
                error_log(
                    'Unit inserted and verified - ID: ' . $verified['id'] .
                    ', Pattern: ' . ($verified['syllabus_pattern_id'] ?? 'NULL') .
                    ', Class: ' . $verified['global_class_id'] .
                    ', Subject: ' . $verified['global_subject_id'] .
                    ', Title: ' . $verified['unit_title']
                );
                if ((int)$verified['global_class_id'] !== $class_id || (int)$verified['global_subject_id'] !== $subject_id) {
                    error_log('ERROR: Unit was inserted with wrong class/subject! Expected: class=' . $class_id . ', subject=' . $subject_id . ', Got: class=' . $verified['global_class_id'] . ', subject=' . $verified['global_subject_id']);
                }
            }
            
            $flash = 'Unit added successfully.';
            
            // Store in session for persistence (clean URLs)
            if ($pattern_id > 0) {
                $_SESSION['pm_units_pattern_id'] = $pattern_id;
            }
            $_SESSION['pm_units_class_id'] = $class_id;
            $_SESSION['pm_units_subject_id'] = $subject_id;
            
            // For AJAX requests, update selected IDs and let page render (JavaScript will reload)
            if (!empty($_SERVER['HTTP_X_PM_PARTIAL']) || (defined('PM_PARTIAL') && PM_PARTIAL)) {
                $selected_class_id = $class_id;
                $selected_subject_id = $subject_id;
                // Don't exit - let the page render with updated data, JavaScript will reload
            } else {
                // Full page reload - redirect to clean URL (no params)
                if (!headers_sent()) {
                    header('Location: ' . strtok($_SERVER['PHP_SELF'], '?'));
                    exit;
                }
            }
            
        } elseif ($action === 'add_question') {
            $unit_id = (int)($_POST['unit_id'] ?? 0);
            $question_text = trim((string)($_POST['question_text'] ?? ''));
            $question_text_urdu = trim((string)($_POST['question_text_urdu'] ?? ''));
            $question_type = trim((string)($_POST['question_type'] ?? 'Short'));
            $marks = (int)($_POST['marks'] ?? 1);

            $hasImageUpload = !empty($_FILES['question_image']) && is_uploaded_file($_FILES['question_image']['tmp_name']);
            
            if ($unit_id <= 0) throw new RuntimeException('Select a unit.');
            if ($question_text === '' && $question_text_urdu === '' && !$hasImageUpload) {
                throw new RuntimeException('Please enter English or Urdu question text, or upload an image.');
            }
            
            // Get class and subject info for question bank (units are now class-specific)
            $stmt = db()->prepare("SELECT global_class_id, global_subject_id FROM global_units WHERE id=?");
            $stmt->execute([$unit_id]);
            $unit = $stmt->fetch();
            if (!$unit) throw new RuntimeException('Unit not found.');
            
            // Find or create global question bank for this subject
            $stmt = db()->prepare("SELECT subject_name FROM global_subjects WHERE id=?");
            $stmt->execute([(int)$unit['global_subject_id']]);
            $gsub = $stmt->fetch();
            $subject_name = (string)($gsub['subject_name'] ?? '');
            
            $stmt = db()->prepare("SELECT id FROM question_banks WHERE owner_school_id IS NULL AND scope='global' AND name LIKE ? LIMIT 1");
            $stmt->execute(['%' . $subject_name . '%']);
            $bank = $stmt->fetch();
            
            if (!$bank) {
                // Create a global question bank (note: question_banks table doesn't have status column)
                $stmt = db()->prepare("INSERT INTO question_banks (owner_school_id, scope, name) VALUES (NULL, 'global', ?)");
                $stmt->execute([$subject_name . ' Question Bank']);
                $bank_id = (int)db()->lastInsertId();
                
                // IMPORTANT: Link this global bank to ALL active schools so they can access these questions
                $schools = db()->query("SELECT id FROM schools WHERE status='active'")->fetchAll();
                foreach ($schools as $school) {
                    $schoolId = (int)$school['id'];
                    try {
                        db()->prepare("INSERT IGNORE INTO school_question_banks (school_id, question_bank_id) VALUES (?,?)")
                            ->execute([$schoolId, $bank_id]);
                    } catch (Throwable $e) {
                        // Ignore duplicate key errors
                        error_log('Error linking bank to school: ' . $e->getMessage());
                    }
                }
            } else {
                $bank_id = (int)$bank['id'];
                
                // Ensure this existing global bank is linked to all active schools
                $schools = db()->query("SELECT id FROM schools WHERE status='active'")->fetchAll();
                foreach ($schools as $school) {
                    $schoolId = (int)$school['id'];
                    try {
                        db()->prepare("INSERT IGNORE INTO school_question_banks (school_id, question_bank_id) VALUES (?,?)")
                            ->execute([$schoolId, $bank_id]);
                    } catch (Throwable $e) {
                        // Ignore duplicate key errors
                    }
                }
            }
            
            // For global questions, we need to find or create school-level class and subject entries
            // Since questions require class_id and subject_id (school-specific), we'll use the first school
            // that has this class/subject assigned, or create a system entry
            
            // Get global class and subject IDs
            $global_class_id = (int)$unit['global_class_id'];
            $global_subject_id = (int)$unit['global_subject_id'];
            
            // Find the first school that has this class and subject assigned
            $stmt = db()->prepare("
                SELECT c.id AS class_id, s.id AS subject_id
                FROM classes c
                JOIN subjects s ON s.class_id = c.id
                WHERE c.global_class_id = ? AND s.global_subject_id = ? AND c.status = 'active' AND s.status = 'active'
                LIMIT 1
            ");
            $stmt->execute([$global_class_id, $global_subject_id]);
            $schoolMapping = $stmt->fetch();
            
            if (!$schoolMapping) {
                // If no school has this class/subject yet, we need to create placeholder entries
                // For now, we'll use a workaround: find any school and create the entries if needed
                // Or we could use a system school - for simplicity, let's find the first school
                $firstSchool = db()->query("SELECT id FROM schools WHERE status='active' LIMIT 1")->fetch();
                if (!$firstSchool) {
                    throw new RuntimeException('No active schools found. Please create a school first.');
                }
                $school_id = (int)$firstSchool['id'];
                
                // Ensure class exists for this school
                $stmt = db()->prepare("SELECT id FROM classes WHERE school_id=? AND global_class_id=? LIMIT 1");
                $stmt->execute([$school_id, $global_class_id]);
                $localClass = $stmt->fetch();
                if (!$localClass) {
                    $gclass = db()->prepare("SELECT class_name FROM global_classes WHERE id=?")->execute([$global_class_id]) 
                        ? db()->prepare("SELECT class_name FROM global_classes WHERE id=?")->fetch() 
                        : null;
                    if (!$gclass) {
                        $stmt2 = db()->prepare("SELECT class_name FROM global_classes WHERE id=?");
                        $stmt2->execute([$global_class_id]);
                        $gclass = $stmt2->fetch();
                    }
                    $className = (string)($gclass['class_name'] ?? 'Class');
                    db()->prepare("INSERT INTO classes (school_id, global_class_id, class_name, status) VALUES (?,?,?, 'active')")
                        ->execute([$school_id, $global_class_id, $className]);
                    $local_class_id = (int)db()->lastInsertId();
                } else {
                    $local_class_id = (int)$localClass['id'];
                }
                
                // Ensure subject exists for this class
                $stmt = db()->prepare("SELECT id FROM subjects WHERE school_id=? AND class_id=? AND global_subject_id=? LIMIT 1");
                $stmt->execute([$school_id, $local_class_id, $global_subject_id]);
                $localSubject = $stmt->fetch();
                if (!$localSubject) {
                    $gsub = db()->prepare("SELECT publisher_id, series_id, subject_name FROM global_subjects WHERE id=?");
                    $gsub->execute([$global_subject_id]);
                    $gsubData = $gsub->fetch();
                    if ($gsubData) {
                        db()->prepare("
                            INSERT INTO subjects (school_id, global_subject_id, class_id, publisher_id, series_id, subject_name, status)
                            VALUES (?,?,?,?,?,?, 'active')
                        ")->execute([
                            $school_id,
                            $global_subject_id,
                            $local_class_id,
                            (int)$gsubData['publisher_id'],
                            (int)$gsubData['series_id'],
                            (string)$gsubData['subject_name']
                        ]);
                        $local_subject_id = (int)db()->lastInsertId();
                    } else {
                        throw new RuntimeException('Global subject not found.');
                    }
                } else {
                    $local_subject_id = (int)$localSubject['id'];
                }
                
                // Ensure class_subjects link exists
                db()->prepare("INSERT IGNORE INTO class_subjects (school_id, class_id, subject_id) VALUES (?,?,?)")
                    ->execute([$school_id, $local_class_id, $local_subject_id]);
                
                $class_id = $local_class_id;
                $subject_id = $local_subject_id;
            } else {
                $class_id = (int)$schoolMapping['class_id'];
                $subject_id = (int)$schoolMapping['subject_id'];
            }
            
            // Optional: handle question image upload
            $imagePath = null;
            if (!empty($_FILES['question_image']) && is_uploaded_file($_FILES['question_image']['tmp_name'])) {
                $imgTmp = $_FILES['question_image']['tmp_name'];
                $imgDir = __DIR__ . '/../uploads/questions';
                if (!is_dir($imgDir)) {
                    @mkdir($imgDir, 0775, true);
                }
                $ext = pathinfo((string)($_FILES['question_image']['name'] ?? ''), PATHINFO_EXTENSION);
                $ext = $ext ? ('.' . strtolower((string)$ext)) : '';
                $filename = 'q_' . uniqid('', true) . $ext;
                $dest = $imgDir . '/' . $filename;
                if (@move_uploaded_file($imgTmp, $dest)) {
                    $imagePath = 'uploads/questions/' . $filename;
                }
            }

            // Add question with required class_id and subject_id
            try {
                if (pm_questions_has_column('question_text_urdu', false)) {
                    $stmt = db()->prepare("
                        INSERT INTO questions (question_bank_id, class_id, subject_id, question_text, question_text_urdu, question_type, marks, global_unit_id, difficulty, image_path)
                        VALUES (?,?,?,?,?,?,?,?, 'medium',?)
                    ");
                    $stmt->execute([$bank_id, $class_id, $subject_id, $question_text, $question_text_urdu !== '' ? $question_text_urdu : null, $question_type, $marks, $unit_id, $imagePath]);
                } else {
                    $stmt = db()->prepare("
                        INSERT INTO questions (question_bank_id, class_id, subject_id, question_text, question_type, marks, global_unit_id, difficulty, image_path)
                        VALUES (?,?,?,?,?,?,?,'medium',?)
                    ");
                    $stmt->execute([$bank_id, $class_id, $subject_id, $question_text, $question_type, $marks, $unit_id, $imagePath]);
                }
            } catch (Throwable $e) {
                // Fallback for older schema without image_path
                if (pm_questions_has_column('question_text_urdu', false)) {
                    $stmt = db()->prepare("
                        INSERT INTO questions (question_bank_id, class_id, subject_id, question_text, question_text_urdu, question_type, marks, global_unit_id, difficulty)
                        VALUES (?,?,?,?,?,?,?,?, 'medium')
                    ");
                    $stmt->execute([$bank_id, $class_id, $subject_id, $question_text, $question_text_urdu !== '' ? $question_text_urdu : null, $question_type, $marks, $unit_id]);
                } else {
                    $stmt = db()->prepare("
                        INSERT INTO questions (question_bank_id, class_id, subject_id, question_text, question_type, marks, global_unit_id, difficulty)
                        VALUES (?,?,?,?,?,?,?,'medium')
                    ");
                    $stmt->execute([$bank_id, $class_id, $subject_id, $question_text, $question_type, $marks, $unit_id]);
                }
            }
            $flash = 'Question added successfully.';
            
            // For AJAX requests, preserve current class/subject selection
            if (!empty($_SERVER['HTTP_X_PM_PARTIAL']) || (defined('PM_PARTIAL') && PM_PARTIAL)) {
                // Get class/subject from unit to preserve selection
                $stmt = db()->prepare("SELECT global_class_id, global_subject_id FROM global_units WHERE id=?");
                $stmt->execute([$unit_id]);
                $unit = $stmt->fetch();
                if ($unit) {
                    $_GET['class_id'] = (int)$unit['global_class_id'];
                    $_GET['subject_id'] = (int)$unit['global_subject_id'];
                    $selected_class_id = (int)$unit['global_class_id'];
                    $selected_subject_id = (int)$unit['global_subject_id'];
                }
                // Don't exit - let the page render with updated data, JavaScript will reload
            }
        } elseif ($action === 'upload_pdf_questions') {
            // Upload + parse PDF into preview (per unit)
            if (!$pm_pdf_parser_available) {
                throw new RuntimeException('PDF parser library is not installed on the server. Please run composer require smalot/pdfparser.');
            }

            $unit_id = (int)($_POST['unit_id'] ?? 0);
            $csrf = (string)($_POST['csrf_token'] ?? '');
            if ($csrf === '' || !csrf_verify($csrf)) {
                throw new RuntimeException('Security check failed. Please refresh and try again.');
            }
            if ($unit_id <= 0) {
                throw new RuntimeException('Select a unit before uploading a PDF.');
            }

            if (empty($_FILES['questions_pdf']) || !is_uploaded_file($_FILES['questions_pdf']['tmp_name'])) {
                throw new RuntimeException('Please choose a PDF file to upload.');
            }

            $tmpPath = $_FILES['questions_pdf']['tmp_name'];
            $destDir = __DIR__ . '/../uploads/questions';
            if (!is_dir($destDir)) {
                @mkdir($destDir, 0775, true);
            }
            $destPath = $destDir . '/' . uniqid('questions_', true) . '.pdf';
            if (!move_uploaded_file($tmpPath, $destPath)) {
                throw new RuntimeException('Failed to save uploaded PDF file.');
            }

            // Extract text using Smalot\PdfParser
            $parser = new \Smalot\PdfParser\Parser();
            $pdf    = $parser->parseFile($destPath);
            $text   = (string)$pdf->getText();

            $items = pm_parse_pdf_questions($text);
            if (empty($items)) {
                throw new RuntimeException('No questions could be detected in the uploaded PDF. Please check the formatting.');
            }

            // Determine class/subject from unit
            $stmt = db()->prepare("SELECT global_class_id, global_subject_id FROM global_units WHERE id=?");
            $stmt->execute([$unit_id]);
            $unit = $stmt->fetch();
            if (!$unit) {
                throw new RuntimeException('Unit not found for PDF import.');
            }

            $_SESSION['pm_pdf_import_preview'] = [
                'unit_id'    => $unit_id,
                'class_id'   => (int)$unit['global_class_id'],
                'subject_id' => (int)$unit['global_subject_id'],
                'items'      => $items,
            ];

            $pdf_preview = $_SESSION['pm_pdf_import_preview'];
            $flash = 'PDF parsed. Please review the extracted questions below.';

        } elseif ($action === 'save_parsed_questions') {
            $csrf = (string)($_POST['csrf_token'] ?? '');
            if ($csrf === '' || !csrf_verify($csrf)) {
                throw new RuntimeException('Security check failed. Please refresh and try again.');
            }

            $preview = $_SESSION['pm_pdf_import_preview'] ?? null;
            if (!$preview || empty($preview['unit_id']) || empty($preview['items'])) {
                throw new RuntimeException('No parsed questions to save. Please upload a PDF again.');
            }

            $unit_id           = (int)$preview['unit_id'];
            $global_class_id   = (int)$preview['class_id'];
            $global_subject_id = (int)$preview['subject_id'];

            // Ensure there is a question bank for this global class+subject (reuse existing logic)
            $stmt = db()->prepare("
                SELECT id FROM question_banks
                WHERE scope = 'global' AND owner_school_id IS NULL AND name = CONCAT('Global ', ? , ' - ', ?)
                LIMIT 1
            ");
            // Fallback names
            $className = 'Class';
            $subjectName = 'Subject';
            $stmtName = db()->prepare("SELECT class_name FROM global_classes WHERE id=? LIMIT 1");
            $stmtName->execute([$global_class_id]);
            if ($row = $stmtName->fetch()) $className = (string)$row['class_name'];
            $stmtName = db()->prepare("SELECT subject_name FROM global_subjects WHERE id=? LIMIT 1");
            $stmtName->execute([$global_subject_id]);
            if ($row = $stmtName->fetch()) $subjectName = (string)$row['subject_name'];

            $stmt->execute([$className, $subjectName]);
            $qb = $stmt->fetch();
            if ($qb) {
                $bank_id = (int)$qb['id'];
            } else {
                $ins = db()->prepare("
                    INSERT INTO question_banks (name, scope, owner_school_id, created_by_user_id)
                    VALUES (?,?,NULL,?)
                ");
                $user_id = (int)(current_user()['id'] ?? 0);
                $ins->execute(['Global ' . $className . ' - ' . $subjectName, 'global', $user_id ?: null]);
                $bank_id = (int)db()->lastInsertId();
            }

            if (empty($_POST['questions']) || !is_array($_POST['questions'])) {
                throw new RuntimeException('No questions were submitted from preview.');
            }

            // Resolve / create a concrete school-level class + subject pair once for this global class+subject
            $stmt = db()->prepare("
                SELECT c.id AS class_id, s.id AS subject_id
                FROM classes c
                JOIN subjects s ON s.class_id = c.id
                WHERE c.global_class_id = ? AND s.global_subject_id = ? AND c.status = 'active' AND s.status = 'active'
                LIMIT 1
            ");
            $stmt->execute([$global_class_id, $global_subject_id]);
            $schoolMapping = $stmt->fetch();

            if (!$schoolMapping) {
                // No school has this class/subject yet – create a minimal mapping on the first active school
                $firstSchool = db()->query("SELECT id FROM schools WHERE status='active' LIMIT 1")->fetch();
                if (!$firstSchool) {
                    throw new RuntimeException('No active schools found. Please create a school first.');
                }
                $school_id = (int)$firstSchool['id'];

                // Ensure class exists
                $stmt = db()->prepare("SELECT id FROM classes WHERE school_id=? AND global_class_id=? LIMIT 1");
                $stmt->execute([$school_id, $global_class_id]);
                $localClass = $stmt->fetch();
                if (!$localClass) {
                    $gclassStmt = db()->prepare("SELECT class_name FROM global_classes WHERE id=?");
                    $gclassStmt->execute([$global_class_id]);
                    $gclass = $gclassStmt->fetch();
                    $classNameLocal = (string)($gclass['class_name'] ?? 'Class');
                    db()->prepare("INSERT INTO classes (school_id, global_class_id, class_name, status) VALUES (?,?,?, 'active')")
                        ->execute([$school_id, $global_class_id, $classNameLocal]);
                    $local_class_id = (int)db()->lastInsertId();
                } else {
                    $local_class_id = (int)$localClass['id'];
                }

                // Ensure subject exists
                $stmt = db()->prepare("SELECT id FROM subjects WHERE school_id=? AND class_id=? AND global_subject_id=? LIMIT 1");
                $stmt->execute([$school_id, $local_class_id, $global_subject_id]);
                $localSubject = $stmt->fetch();
                if (!$localSubject) {
                    $gsubStmt = db()->prepare("SELECT publisher_id, series_id, subject_name FROM global_subjects WHERE id=?");
                    $gsubStmt->execute([$global_subject_id]);
                    $gsubData = $gsubStmt->fetch();
                    if ($gsubData) {
                        db()->prepare("
                            INSERT INTO subjects (school_id, global_subject_id, class_id, publisher_id, series_id, subject_name, status)
                            VALUES (?,?,?,?,?,?, 'active')
                        ")->execute([
                            $school_id,
                            $global_subject_id,
                            $local_class_id,
                            (int)$gsubData['publisher_id'],
                            (int)$gsubData['series_id'],
                            (string)$gsubData['subject_name']
                        ]);
                        $local_subject_id = (int)db()->lastInsertId();
                    } else {
                        throw new RuntimeException('Global subject not found.');
                    }
                } else {
                    $local_subject_id = (int)$localSubject['id'];
                }

                // Ensure class_subjects link exists
                db()->prepare("INSERT IGNORE INTO class_subjects (school_id, class_id, subject_id) VALUES (?,?,?)")
                    ->execute([$school_id, $local_class_id, $local_subject_id]);
            } else {
                $local_class_id   = (int)$schoolMapping['class_id'];
                $local_subject_id = (int)$schoolMapping['subject_id'];
            }

            foreach ($_POST['questions'] as $q) {
                $keep   = isset($q['keep']) && (string)$q['keep'] === '1';
                $text   = trim((string)($q['text'] ?? ''));
                $textUrdu = trim((string)($q['text_urdu'] ?? ''));
                $type   = trim((string)($q['type'] ?? 'Short'));
                $marks  = (int)($q['marks'] ?? 1);
                $answer = trim((string)($q['answer_key'] ?? ''));

                // Skip questions the admin chose to exclude OR blank ones
                if (!$keep || ($text === '' && $textUrdu === '')) {
                    continue;
                }

                // Build options_json automatically for MCQs from separate fields
                $optionsJson = null;
                if (strcasecmp($type, 'MCQS') === 0) {
                    $optA = trim((string)($q['option_A'] ?? ''));
                    $optB = trim((string)($q['option_B'] ?? ''));
                    $optC = trim((string)($q['option_C'] ?? ''));
                    $optD = trim((string)($q['option_D'] ?? ''));
                    $optsAssoc = [];
                    if ($optA !== '') $optsAssoc['A'] = $optA;
                    if ($optB !== '') $optsAssoc['B'] = $optB;
                    if ($optC !== '') $optsAssoc['C'] = $optC;
                    if ($optD !== '') $optsAssoc['D'] = $optD;
                    if (!empty($optsAssoc)) {
                        $optionsJson = json_encode($optsAssoc, JSON_UNESCAPED_UNICODE);
                    }
                }

                $answerKey   = $answer !== '' ? $answer : null;

                if (pm_questions_has_column('question_text_urdu')) {
                    $stmtIns = db()->prepare("
                        INSERT INTO questions
                            (question_bank_id, class_id, subject_id, question_text, question_text_urdu, options_json, answer_key, question_type, marks, global_unit_id, difficulty)
                        VALUES (?,?,?,?,?,?,?,?,?,?,'medium')
                    ");
                    $stmtIns->execute([
                        $bank_id,
                        $local_class_id,
                        $local_subject_id,
                        $text,
                        $textUrdu !== '' ? $textUrdu : null,
                        $optionsJson,
                        $answerKey,
                        $type,
                        $marks,
                        $unit_id,
                    ]);
                } else {
                    $stmtIns = db()->prepare("
                        INSERT INTO questions
                            (question_bank_id, class_id, subject_id, question_text, options_json, answer_key, question_type, marks, global_unit_id, difficulty)
                        VALUES (?,?,?,?,?,?,?,?,?,'medium')
                    ");
                    $stmtIns->execute([
                        $bank_id,
                        $local_class_id,
                        $local_subject_id,
                        $text,
                        $optionsJson,
                        $answerKey,
                        $type,
                        $marks,
                        $unit_id,
                    ]);
                }
            }

            unset($_SESSION['pm_pdf_import_preview']);
            $pdf_preview = null;
            $flash = 'Parsed questions saved successfully from PDF.';

        } elseif ($action === 'discard_pdf_preview') {
            $csrf = (string)($_POST['csrf_token'] ?? '');
            if ($csrf === '' || !csrf_verify($csrf)) {
                throw new RuntimeException('Security check failed. Please refresh and try again.');
            }
            unset($_SESSION['pm_pdf_import_preview']);
            $pdf_preview = null;
            $flash = 'PDF import preview discarded.';

        } elseif ($action === 'delete_unit') {
            $unit_id = (int)($_POST['unit_id'] ?? 0);
            
            if ($unit_id <= 0) throw new RuntimeException('Invalid unit ID.');
            
            // Get unit info for redirect
            $stmt = db()->prepare("SELECT global_class_id, global_subject_id FROM global_units WHERE id=?");
            $stmt->execute([$unit_id]);
            $unit = $stmt->fetch();
            if (!$unit) throw new RuntimeException('Unit not found.');
            
            $class_id = (int)$unit['global_class_id'];
            $subject_id = (int)$unit['global_subject_id'];
            
            // Delete all questions associated with this unit first (cascade delete)
            // Note: Database foreign key should handle this, but we'll do it explicitly for safety
            $stmt = db()->prepare("DELETE FROM questions WHERE global_unit_id=?");
            $stmt->execute([$unit_id]);
            
            // Delete the unit
            $stmt = db()->prepare("DELETE FROM global_units WHERE id=?");
            $stmt->execute([$unit_id]);
            
            $flash = 'Unit and all associated questions deleted successfully.';
            
            // Store in session for persistence (clean URLs)
            $_SESSION['pm_units_class_id'] = $class_id;
            $_SESSION['pm_units_subject_id'] = $subject_id;
            
            // For AJAX requests, update selected IDs and let page render (JavaScript will reload)
            if (!empty($_SERVER['HTTP_X_PM_PARTIAL']) || (defined('PM_PARTIAL') && PM_PARTIAL)) {
                $selected_class_id = $class_id;
                $selected_subject_id = $subject_id;
            } else {
                // Full page reload - redirect to clean URL (no params)
                if (!headers_sent()) {
                    header('Location: ' . strtok($_SERVER['PHP_SELF'], '?'));
                    exit;
                }
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// Get question counts per unit and type (units are class-specific and pattern-scoped)
$question_counts = [];
if ($selected_pattern_id > 0 && $selected_class_id > 0 && $selected_subject_id > 0) {
    try {
        $stmt = db()->prepare("
            SELECT gu.id AS unit_id, q.question_type, COUNT(*) AS count
            FROM global_units gu
            LEFT JOIN questions q ON q.global_unit_id = gu.id
            WHERE gu.global_class_id = ? AND gu.global_subject_id = ? AND gu.syllabus_pattern_id = ?
            GROUP BY gu.id, q.question_type
        ");
        $stmt->execute([$selected_class_id, $selected_subject_id, $selected_pattern_id]);
        foreach ($stmt->fetchAll() as $row) {
            $unit_id = (int)$row['unit_id'];
            $type = (string)($row['question_type'] ?? '');
            if ($type !== '') {
                if (!isset($question_counts[$unit_id])) {
                    $question_counts[$unit_id] = [];
                }
                $question_counts[$unit_id][$type] = (int)$row['count'];
            }
        }
    } catch (Throwable $e) {
        // Table might not exist
    }
}

// PM_PARTIAL is already defined by app_content.php, don't redefine it
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <div>
    <h1 class="h3 fw-bold mb-1">Manage Units & Questions</h1>
    <div class="text-muted">Add units/chapters to subjects and manage questions by type</div>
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
  <!-- Selection + Question Types Panel -->
  <div class="col-lg-4">
    <div class="card pm-card mb-3">
      <div class="card-body">
        <h5 class="fw-bold mb-3">Select Subject</h5>

        <?php if (!empty($syllabus_patterns)): ?>
        <div class="mb-3">
          <label class="form-label">Syllabus Pattern <span class="text-danger">*</span></label>
          <select class="form-select" id="pmSelectPattern" onchange="pmChangePatternSelection()">
            <option value="">Select Pattern</option>
            <?php foreach ($syllabus_patterns as $pat): ?>
              <option value="<?php echo (int)$pat['id']; ?>" <?php echo ((int)$pat['id'] === $selected_pattern_id) ? 'selected' : ''; ?>>
                <?php echo e((string)$pat['name']); ?>
              </option>
            <?php endforeach; ?>
          </select>
          <?php if ($selected_pattern_id <= 0): ?>
            <div class="form-text text-danger mt-1">
              Please select a syllabus pattern before choosing class and subject.
            </div>
          <?php else: ?>
            <div class="form-text text-success mt-1">
              <i class="fa-solid fa-check-circle me-1"></i>Pattern selected
            </div>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="mb-3">
          <label class="form-label">Class</label>
          <select class="form-select" id="pmSelectClass" onchange="pmChangeClassSelection()" <?php echo ($selected_pattern_id <= 0) ? 'disabled' : ''; ?>>
            <option value="">Select Class</option>
            <?php foreach ($global_classes as $gc): ?>
              <option value="<?php echo (int)$gc['id']; ?>" <?php echo ((int)$gc['id'] === $selected_class_id) ? 'selected' : ''; ?>>
                <?php echo e((string)$gc['class_name']); ?>
              </option>
            <?php endforeach; ?>
          </select>
          <?php if ($selected_pattern_id > 0 && $selected_class_id > 0): ?>
            <div class="form-text text-success mt-1">
              <i class="fa-solid fa-check-circle me-1"></i>Class selected
            </div>
          <?php endif; ?>
        </div>
        
        <div class="mb-3">
          <label class="form-label">Subject</label>
          <div class="position-relative">
            <select class="form-select" id="pmSelectSubject" onchange="pmChangeSubjectSelection()" <?php echo ($selected_pattern_id <= 0 || $selected_class_id <= 0) ? 'disabled' : ''; ?>>
              <?php if ($selected_pattern_id <= 0): ?>
                <option value="">Select a pattern first</option>
              <?php elseif ($selected_class_id <= 0): ?>
                <option value="">Select a class first</option>
              <?php elseif (empty($global_subjects)): ?>
                <option value="">Loading subjects...</option>
              <?php else: ?>
                <option value="">Select Subject</option>
                <?php foreach ($global_subjects as $gs): ?>
                  <?php
                    $label = (string)$gs['subject_name'];
                    $pub = (string)($gs['publisher_name'] ?? '');
                    $ser = (string)($gs['series_name'] ?? '');
                    if ($pub || $ser) {
                        $label .= ' (' . $pub . ($ser ? ', ' . $ser : '') . ')';
                    }
                    $is_linked = !empty($gs['is_linked']);
                    $label_prefix = $is_linked ? '' : '⚠ ';
                  ?>
                  <option value="<?php echo (int)$gs['id']; ?>" <?php echo ((int)$gs['id'] === $selected_subject_id) ? 'selected' : ''; ?>>
                    <?php echo e($label_prefix . $label); ?>
                  </option>
                <?php endforeach; ?>
              <?php endif; ?>
            </select>
            <div id="pmSubjectLoading" class="position-absolute top-50 end-0 translate-middle-y pe-3" style="display: none; pointer-events: none;">
              <span class="spinner-border spinner-border-sm text-primary" role="status" aria-hidden="true"></span>
            </div>
          </div>
          <div class="d-grid mt-2">
            <button type="button"
                    class="btn btn-primary btn-sm"
                    onclick="pmChangeSubjectSelection()"
                    <?php echo ($selected_pattern_id > 0 && $selected_class_id > 0 && $selected_subject_id > 0) ? '' : 'disabled'; ?>>
              <i class="fa-solid fa-search me-1"></i>Search Units
            </button>
          </div>
          <?php if (!empty($global_subjects) && $selected_class_id > 0): ?>
            <?php
              $linked_count = 0;
              foreach ($global_subjects as $gs) {
                  if (!empty($gs['is_linked'])) $linked_count++;
              }
            ?>
            <?php if ($linked_count < count($global_subjects)): ?>
              <div class="form-text text-info mt-1">
                <i class="fa-solid fa-info-circle me-1"></i>
                Subjects marked with ⚠ are not yet linked to this class. They will be automatically linked when you add units.
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Manage Question Types (Admin) -->
    <div class="card pm-card">
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-start gap-3">
          <div>
            <h5 class="fw-bold mb-1">Question Types</h5>
            <p class="text-muted small mb-0">
              Add or disable question types. These appear everywhere (question forms and generator step 4).
            </p>
          </div>
          <div>
            <button
              type="button"
              class="btn btn-sm btn-outline-primary"
              data-bs-toggle="modal"
              data-bs-target="#pmQuestionTypesModal"
            >
              <i class="fa-solid fa-list me-1"></i>Manage
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
  
  <!-- Units & Questions Panel -->
  <div class="col-lg-8">
    <?php if ($selected_pattern_id <= 0): ?>
      <div class="card pm-card">
        <div class="card-body text-center text-muted py-5">
          <i class="fa-solid fa-layer-group fa-2x mb-3"></i>
          <p class="mb-1 fw-semibold">Select a syllabus pattern</p>
          <p class="small mb-0">Choose a pattern on the left to manage units and questions for its classes and subjects.</p>
        </div>
      </div>
    <?php elseif ($selected_class_id > 0 && $selected_subject_id > 0): ?>
      <!-- Add Unit Form -->
      <div class="card pm-card mb-3">
        <div class="card-body">
          <h5 class="fw-bold mb-3">Add New Unit</h5>
          <div class="alert alert-info mb-3">
            <i class="fa-solid fa-info-circle me-2"></i>
            <?php if ($selected_pattern_id > 0): ?>
              <strong>Pattern:</strong>
              <?php
                $pat = null;
                foreach ($syllabus_patterns as $p) {
                    if ((int)$p['id'] === $selected_pattern_id) { $pat = $p; break; }
                }
                echo e((string)($pat['name'] ?? ''));
              ?>
              <br>
            <?php endif; ?>
            <strong>Class:</strong> <?php echo e((string)($global_classes[array_search($selected_class_id, array_column($global_classes, 'id'))]['class_name'] ?? '')); ?> | 
            <strong>Subject:</strong> <?php 
              $subj = $global_subjects[array_search($selected_subject_id, array_column($global_subjects, 'id'))] ?? null;
              echo e((string)($subj['subject_name'] ?? ''));
            ?>
          </div>
          <form method="post" class="pm-ajax-post">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="add_unit">
            <input type="hidden" name="pattern_id" value="<?php echo (int)$selected_pattern_id; ?>">
            <input type="hidden" name="class_id" value="<?php echo $selected_class_id; ?>">
            <input type="hidden" name="subject_id" value="<?php echo $selected_subject_id; ?>">
            <div class="row g-2">
              <div class="col-md-2">
                <input type="number" class="form-control" name="unit_no" placeholder="Unit #" min="1">
              </div>
              <div class="col-md-8">
                <input type="text" class="form-control" name="unit_title" placeholder="Unit Title" required>
              </div>
              <div class="col-md-2">
                <button type="submit" class="btn btn-primary w-100">Add Unit</button>
              </div>
            </div>
          </form>
        </div>
      </div>
      
      <!-- Units List -->
      <div class="card pm-card">
        <div class="card-body">
          <h5 class="fw-bold mb-3">Units & Questions</h5>
          
          <?php if (empty($units)): ?>
            <div class="alert alert-info">No units added yet. Add a unit above.</div>
          <?php else: ?>
            <?php foreach ($units as $unit): ?>
              <div class="card mb-3">
                <div class="card-body">
                  <div class="d-flex justify-content-between align-items-center mb-3">
                    <div>
                      <h6 class="fw-bold mb-0">
                        <?php if ($unit['unit_no']): ?>Unit <?php echo (int)$unit['unit_no']; ?>: <?php endif; ?>
                        <?php echo e((string)$unit['unit_title']); ?>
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
                    <div class="d-flex gap-2">
                      <button class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#unit_<?php echo (int)$unit['id']; ?>">
                        <i class="fa-solid fa-chevron-down"></i>
                      </button>
                      <form method="post" class="pm-ajax-post d-inline" onsubmit="return confirm('Are you sure you want to delete this unit? All questions in this unit will also be deleted. This action cannot be undone.');">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="action" value="delete_unit">
                        <input type="hidden" name="unit_id" value="<?php echo (int)$unit['id']; ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete Unit">
                          <i class="fa-solid fa-trash"></i>
                        </button>
                      </form>
                    </div>
                  </div>
                  
                  <div class="collapse" id="unit_<?php echo (int)$unit['id']; ?>">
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
                    <form method="post" class="pm-ajax-post mb-3" enctype="multipart/form-data">
                      <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                      <input type="hidden" name="action" value="add_question">
                      <input type="hidden" name="unit_id" value="<?php echo (int)$unit['id']; ?>">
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
                        <div class="col-md-2 d-grid gap-2">
                          <input type="file" name="question_image" class="form-control form-control-sm" accept="image/*">
                          <button type="submit" class="btn btn-primary w-100">Add</button>
                        </div>
                      </div>
                    </form>

                    <!-- Import from PDF -->
                    <form method="post" enctype="multipart/form-data" class="mb-3">
                      <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                      <input type="hidden" name="action" value="upload_pdf_questions">
                      <input type="hidden" name="unit_id" value="<?php echo (int)$unit['id']; ?>">
                      <div class="row g-2 align-items-end">
                        <div class="col-md-6">
                          <label class="form-label small mb-1">Import questions from PDF (text-based only)</label>
                          <input type="file" name="questions_pdf" class="form-control form-control-sm" accept="application/pdf">
                        </div>
                        <div class="col-md-3">
                          <button type="submit" class="btn btn-outline-secondary btn-sm w-100">
                            <i class="fa-solid fa-file-pdf me-1"></i>Upload &amp; Extract
                          </button>
                        </div>
                        <?php if ($pm_pdf_parser_available === false): ?>
                          <div class="col-12 small text-muted mt-1">
                            PDF parsing library is not installed. Ask your developer to run
                            <code>composer require smalot/pdfparser</code> on the server.
                          </div>
                        <?php endif; ?>
                      </div>
                    </form>

                    <!-- per-unit inline PDF preview removed; now handled via global modal -->
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    <?php elseif ($selected_class_id > 0 && $selected_subject_id <= 0): ?>
      <div class="card pm-card">
        <div class="card-body text-center text-muted py-5">
          <i class="fa-solid fa-arrow-down fa-2x mb-3"></i>
          <p>Select a subject to manage units and questions for this class</p>
        </div>
      </div>
    <?php else: ?>
      <div class="card pm-card">
        <div class="card-body text-center text-muted py-5">
          <i class="fa-solid fa-arrow-left fa-2x mb-3"></i>
          <p>Select a class and subject to manage units and questions</p>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <!-- Question Types Modal -->
  <div class="modal fade" id="pmQuestionTypesModal" tabindex="-1" aria-labelledby="pmQuestionTypesLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" style="max-width: 80vw;">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="pmQuestionTypesLabel">
            <i class="fa-solid fa-layer-group me-2 text-primary"></i>Question Types
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <p class="text-muted small mb-3">
            Add or disable question types. These appear everywhere (question forms and generator step 4).
          </p>

          <?php if (!empty($question_type_rows)): ?>
            <div class="mb-3" style="max-height: 50vh; overflow-y: auto;">
              <table class="table table-sm align-middle mb-0">
                <thead>
                  <tr>
                    <th>Label</th>
                    <th>Heading (EN/UR)</th>
                    <th class="text-center" style="width: 80px;">Marks</th>
                    <th class="text-center" style="width: 80px;">Status</th>
                    <th style="width: 90px;">Edit</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($question_type_rows as $row): ?>
                    <tr>
                      <td><?php echo e((string)$row['label']); ?></td>
                      <td class="small">
                        <div><?php echo e((string)($row['heading_en'] ?? '')); ?></div>
                        <div dir="rtl" style="text-align:right;"><?php echo e((string)($row['heading_ur'] ?? '')); ?></div>
                      </td>
                      <td class="text-center"><?php echo (int)$row['default_marks']; ?></td>
                      <td class="text-center">
                        <form method="post" class="d-inline">
                          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                          <input type="hidden" name="action" value="toggle_qtype">
                          <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                          <?php if (!empty($row['is_active'])): ?>
                            <button type="submit" class="btn btn-xs btn-success btn-sm">Active</button>
                          <?php else: ?>
                            <button type="submit" class="btn btn-xs btn-outline-secondary btn-sm">Inactive</button>
                          <?php endif; ?>
                        </form>
                      </td>
                      <td>
                        <button
                          type="button"
                          class="btn btn-sm btn-outline-primary pm-edit-qtype-btn"
                          data-bs-toggle="modal"
                          data-bs-target="#pmEditQTypeModal"
                          data-id="<?php echo (int)$row['id']; ?>"
                          data-label="<?php echo e((string)$row['label']); ?>"
                          data-default-marks="<?php echo (int)($row['default_marks'] ?? 1); ?>"
                          data-sort-order="<?php echo (int)($row['sort_order'] ?? 0); ?>"
                          data-heading-en="<?php echo e((string)($row['heading_en'] ?? '')); ?>"
                          data-heading-ur="<?php echo e((string)($row['heading_ur'] ?? '')); ?>"
                          data-instruction-en="<?php echo e((string)($row['instruction_en'] ?? '')); ?>"
                          data-instruction-ur="<?php echo e((string)($row['instruction_ur'] ?? '')); ?>"
                        >
                          Edit
                        </button>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php else: ?>
            <div class="alert alert-info small py-2">
              No custom question types yet. Add one below.
            </div>
          <?php endif; ?>

          <hr class="my-2">
          <h6 class="fw-bold mb-2">Add New Type</h6>
          <form method="post" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="add_qtype">
            <div class="col-12">
              <input type="text" name="label" class="form-control form-control-sm" placeholder="e.g. Oral Question" required>
            </div>
            <div class="col-12">
              <input type="text" name="heading_en" class="form-control form-control-sm" placeholder="Heading (English) e.g. Choose the correct option">
            </div>
            <div class="col-12">
              <input type="text" name="heading_ur" class="form-control form-control-sm" dir="rtl" placeholder="Heading (Urdu)">
            </div>
            <div class="col-12">
              <textarea name="instruction_en" class="form-control form-control-sm" rows="2" placeholder="Instruction (English)"></textarea>
            </div>
            <div class="col-12">
              <textarea name="instruction_ur" class="form-control form-control-sm" rows="2" dir="rtl" placeholder="Instruction (Urdu)"></textarea>
            </div>
            <div class="col-6">
              <input type="number" name="default_marks" class="form-control form-control-sm" placeholder="Default marks" value="1" min="1">
            </div>
            <div class="col-6">
              <input type="number" name="sort_order" class="form-control form-control-sm" placeholder="Sort order" value="200" min="0">
            </div>
            <div class="col-12 d-grid">
              <button type="submit" class="btn btn-primary btn-sm">
                <i class="fa-solid fa-plus me-1"></i>Add Type
              </button>
            </div>
          </form>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>

  <!-- Edit Question Type Modal (better UI) -->
  <div class="modal fade" id="pmEditQTypeModal" tabindex="-1" aria-labelledby="pmEditQTypeLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="pmEditQTypeLabel">
            <i class="fa-solid fa-pen-to-square me-2 text-primary"></i>Edit Question Type
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <form method="post">
          <div class="modal-body">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="update_qtype">
            <input type="hidden" name="id" id="pmEditQType_id" value="">

            <div class="row g-3">
              <div class="col-md-6">
                <label class="form-label fw-semibold">Label</label>
                <input type="text" class="form-control" name="label" id="pmEditQType_label" required>
              </div>
              <div class="col-md-3">
                <label class="form-label fw-semibold">Default marks</label>
                <input type="number" class="form-control" name="default_marks" id="pmEditQType_default_marks" min="1" value="1">
              </div>
              <div class="col-md-3">
                <label class="form-label fw-semibold">Sort order</label>
                <input type="number" class="form-control" name="sort_order" id="pmEditQType_sort_order" min="0" value="0">
              </div>

              <div class="col-md-6">
                <label class="form-label fw-semibold">Heading (English)</label>
                <input type="text" class="form-control" name="heading_en" id="pmEditQType_heading_en" placeholder="e.g. Choose the correct option/answer">
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold">Heading (Urdu)</label>
                <input type="text" class="form-control" name="heading_ur" id="pmEditQType_heading_ur" dir="rtl" style="text-align:right;" placeholder="اردو ہیڈنگ">
              </div>

              <div class="col-md-6">
                <label class="form-label fw-semibold">Instruction (English)</label>
                <textarea class="form-control" name="instruction_en" id="pmEditQType_instruction_en" rows="4" placeholder="Optional instruction shown in paper"></textarea>
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold">Instruction (Urdu)</label>
                <textarea class="form-control" name="instruction_ur" id="pmEditQType_instruction_ur" rows="4" dir="rtl" style="text-align:right;" placeholder="اختیاری ہدایات"></textarea>
              </div>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary">Save changes</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <script>
    (function () {
      const modal = document.getElementById('pmEditQTypeModal');
      if (!modal) return;
      modal.addEventListener('show.bs.modal', function (ev) {
        const btn = ev.relatedTarget;
        if (!btn) return;
        const get = (k) => btn.getAttribute(k) || '';
        const setVal = (id, val) => {
          const el = document.getElementById(id);
          if (el) el.value = val;
        };
        setVal('pmEditQType_id', get('data-id'));
        setVal('pmEditQType_label', get('data-label'));
        setVal('pmEditQType_default_marks', get('data-default-marks'));
        setVal('pmEditQType_sort_order', get('data-sort-order'));
        setVal('pmEditQType_heading_en', get('data-heading-en'));
        setVal('pmEditQType_heading_ur', get('data-heading-ur'));
        setVal('pmEditQType_instruction_en', get('data-instruction-en'));
        setVal('pmEditQType_instruction_ur', get('data-instruction-ur'));
      });
    })();
  </script>

<?php if ($pdf_preview && !empty($pdf_preview['items'])): ?>
  <!-- Global PDF Import Preview Modal -->
  <div class="modal fade" id="pmPdfPreviewModal" tabindex="-1" aria-labelledby="pmPdfPreviewLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable" style="max-width: 90vw;">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="pmPdfPreviewLabel">
            <i class="fa-solid fa-file-pdf me-2 text-primary"></i>PDF Import Preview
          </h5>
          <div class="d-flex align-items-center gap-2 ms-auto">
            <form method="post" class="d-inline mb-0">
              <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
              <input type="hidden" name="action" value="discard_pdf_preview">
              <button type="submit" class="btn btn-outline-secondary btn-sm">
                <i class="fa-solid fa-xmark me-1"></i>Discard
              </button>
            </form>
            <button type="submit" form="pmPdfSaveAllForm" class="btn btn-success btn-sm">
              <i class="fa-solid fa-save me-1"></i>Save All
            </button>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
        </div>
        <div class="modal-body">
          <p class="text-muted small mb-3">
            Review the extracted questions from your PDF. You can adjust types, marks, question text,
            options JSON (for MCQs / words meanings), and answer keys before saving.
          </p>
          <form method="post" id="pmPdfSaveAllForm">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="save_parsed_questions">

            <?php foreach ($pdf_preview['items'] as $idx => $item): ?>
              <div class="border rounded-3 p-3 mb-3 bg-light pm-pdf-question-card" data-index="<?php echo (int)$idx; ?>">
                <div class="d-flex flex-wrap gap-3 align-items-center mb-2">
                  <div class="fw-bold">#<?php echo (int)($idx + 1); ?></div>
                  <div class="form-check form-check-sm">
                    <input class="form-check-input" type="checkbox" name="questions[<?php echo (int)$idx; ?>][keep]" value="1" id="pmPdfKeep_<?php echo (int)$idx; ?>" checked>
                    <label class="form-check-label small" for="pmPdfKeep_<?php echo (int)$idx; ?>">
                      Include
                    </label>
                  </div>
                  <div style="min-width: 180px;">
                    <label class="form-label form-label-sm mb-1">Type</label>
                    <select name="questions[<?php echo (int)$idx; ?>][type]" class="form-select form-select-sm pm-pdf-type-select" data-index="<?php echo (int)$idx; ?>">
                      <?php foreach ($question_types as $type): ?>
                        <option value="<?php echo e($type); ?>" <?php echo ($item['type'] === $type) ? 'selected' : ''; ?>>
                          <?php echo e($type); ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div style="width: 100px;">
                    <label class="form-label form-label-sm mb-1">Marks</label>
                    <input type="number"
                           name="questions[<?php echo (int)$idx; ?>][marks]"
                           class="form-control form-control-sm"
                           value="<?php echo (int)($item['marks'] ?? 1); ?>"
                           min="1">
                  </div>
                  <div style="min-width: 160px;">
                    <label class="form-label form-label-sm mb-1">Answer key</label>
                    <input type="text"
                           name="questions[<?php echo (int)$idx; ?>][answer_key]"
                           class="form-control form-control-sm"
                           value="<?php echo e((string)($item['answer_key'] ?? '')); ?>">
                  </div>
                  <div class="ms-auto">
                    <button type="button"
                            class="btn btn-outline-danger btn-sm pm-pdf-remove-btn"
                            data-index="<?php echo (int)$idx; ?>"
                            title="Remove this question from import">
                      <i class="fa-solid fa-xmark"></i>
                    </button>
                  </div>
                </div>

                <div class="mb-2">
                  <label class="form-label form-label-sm mb-1">Question text</label>
                  <textarea name="questions[<?php echo (int)$idx; ?>][text]"
                            class="form-control form-control-sm"
                            rows="3"><?php echo e((string)$item['text']); ?></textarea>
                </div>

                <?php
                  $optA = $optB = $optC = $optD = '';
                  if (!empty($item['options_json'])) {
                      $decoded = json_decode((string)$item['options_json'], true);
                      if (is_array($decoded)) {
                          if (isset($decoded['A'])) $optA = (string)$decoded['A'];
                          if (isset($decoded['B'])) $optB = (string)$decoded['B'];
                          if (isset($decoded['C'])) $optC = (string)$decoded['C'];
                          if (isset($decoded['D'])) $optD = (string)$decoded['D'];
                      }
                  }
                  $isMcq = (isset($item['type']) && strcasecmp($item['type'], 'MCQS') === 0);
                ?>
                <div class="pm-mcq-options" data-index="<?php echo (int)$idx; ?>" style="<?php echo $isMcq ? '' : 'display:none;'; ?>">
                  <label class="form-label form-label-sm mb-1">MCQ Options</label>
                  <div class="row g-2">
                    <div class="col-md-3 col-6">
                      <div class="input-group input-group-sm">
                        <span class="input-group-text">A</span>
                        <input type="text" name="questions[<?php echo (int)$idx; ?>][option_A]" class="form-control" value="<?php echo e($optA); ?>">
                      </div>
                    </div>
                    <div class="col-md-3 col-6">
                      <div class="input-group input-group-sm">
                        <span class="input-group-text">B</span>
                        <input type="text" name="questions[<?php echo (int)$idx; ?>][option_B]" class="form-control" value="<?php echo e($optB); ?>">
                      </div>
                    </div>
                    <div class="col-md-3 col-6">
                      <div class="input-group input-group-sm">
                        <span class="input-group-text">C</span>
                        <input type="text" name="questions[<?php echo (int)$idx; ?>][option_C]" class="form-control" value="<?php echo e($optC); ?>">
                      </div>
                    </div>
                    <div class="col-md-3 col-6">
                      <div class="input-group input-group-sm">
                        <span class="input-group-text">D</span>
                        <input type="text" name="questions[<?php echo (int)$idx; ?>][option_D]" class="form-control" value="<?php echo e($optD); ?>">
                      </div>
                    </div>
                  </div>
                  <div class="form-text small mt-1">
                    These options will be saved as JSON automatically for MCQs.
                  </div>
                </div>
              </div>
            <?php endforeach; ?>

            <div class="d-flex justify-content-between align-items-center mt-2">
              <div class="text-muted small">
                Use <strong>Save All</strong> to insert these questions into the selected unit, or discard to cancel this import.
              </div>
              <div class="d-flex gap-2">
                <button type="submit" class="btn btn-success btn-sm">
                  <i class="fa-solid fa-save me-1"></i>Save All Questions
                </button>
              </div>
            </div>
          </form>

          <hr class="my-3">

          <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="discard_pdf_preview">
            <button type="submit" class="btn btn-outline-secondary btn-sm">
              <i class="fa-solid fa-xmark me-1"></i>Discard Preview
            </button>
          </form>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>

<script>
// Initialize on page load and after SPA content loads
(function() {
  function initManageUnits() {
    const patternSelect = document.getElementById('pmSelectPattern');
    const classSelect = document.getElementById('pmSelectClass');
    const subjectSelect = document.getElementById('pmSelectSubject');
    
    if (!classSelect) return;
    
    // Read state from URL (source of truth)
    const urlParams = new URLSearchParams(window.location.search);
    const urlPatternId = urlParams.get('pattern_id') || '';
    const urlClassId = urlParams.get('class_id') || '';
    const urlSubjectId = urlParams.get('subject_id') || '';
    
    // Apply to dropdowns
    if (patternSelect && urlPatternId && patternSelect.value !== urlPatternId) {
      patternSelect.value = urlPatternId;
    }
    if (classSelect && urlClassId && classSelect.value !== urlClassId) {
      classSelect.value = urlClassId;
    }
    if (subjectSelect && urlSubjectId && subjectSelect.value !== urlSubjectId) {
      subjectSelect.value = urlSubjectId;
    }
  }
  
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function() {
      setTimeout(initManageUnits, 50);
    });
  } else {
    setTimeout(initManageUnits, 50);
  }
  
  document.addEventListener('pm:contentLoaded', function() {
    setTimeout(initManageUnits, 100);
  });
})();

<?php if ($pdf_preview && !empty($pdf_preview['items'])): ?>
// Auto-open PDF preview modal after extraction
(function() {
  function openPdfModal() {
    var el = document.getElementById('pmPdfPreviewModal');
    if (!el || typeof bootstrap === 'undefined' || !bootstrap.Modal) return;
    var m = bootstrap.Modal.getOrCreateInstance(el);
    m.show();
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', openPdfModal);
  } else {
    openPdfModal();
  }
  document.addEventListener('pm:contentLoaded', function (e) {
    openPdfModal();
  });
})();

// Toggle MCQ options block based on type select
(function() {
  function updateMcqVisibility() {
    var selects = document.querySelectorAll('.pm-pdf-type-select');
    selects.forEach(function(sel) {
      var idx = sel.getAttribute('data-index');
      if (!idx) return;
      var optBlock = document.querySelector('.pm-mcq-options[data-index="' + idx + '"]');
      if (!optBlock) return;
      if (sel.value === 'MCQS') {
        optBlock.style.display = '';
      } else {
        optBlock.style.display = 'none';
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', updateMcqVisibility);
  } else {
    updateMcqVisibility();
  }

  document.addEventListener('change', function(e) {
    if (e.target && e.target.classList && e.target.classList.contains('pm-pdf-type-select')) {
      updateMcqVisibility();
    }
  });

  // Handle per-question remove (cross button)
  document.addEventListener('click', function(e) {
    if (e.target && e.target.closest && e.target.closest('.pm-pdf-remove-btn')) {
      var btn = e.target.closest('.pm-pdf-remove-btn');
      var idx = btn.getAttribute('data-index');
      if (!idx) return;
      var card = document.querySelector('.pm-pdf-question-card[data-index="' + idx + '"]');
      var keep = document.getElementById('pmPdfKeep_' + idx);
      if (keep) {
        keep.checked = false;
      }
      if (card) {
        card.style.display = 'none';
      }
    }
  });
})();
<?php endif; ?>

function pmChangePatternSelection() {
  const patternSelect = document.getElementById('pmSelectPattern');
  const patternId = patternSelect ? patternSelect.value : '';

  const params = new URLSearchParams();
  if (patternId) params.set('pattern_id', patternId);

  if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
    window.PM_APP_NAV.loadPage('manage_units_questions', true, params.toString());
  } else {
    const url = new URL(window.location.href);
    url.search = params.toString();
    window.location.href = url.toString();
  }
}

function pmChangeClassSelection() {
  const patternSelect = document.getElementById('pmSelectPattern');
  const classSelect = document.getElementById('pmSelectClass');
  const loadingEl = document.getElementById('pmSubjectLoading');
  const subjectSelect = document.getElementById('pmSelectSubject');
  
  if (!classSelect) return;
  
  const patternId = patternSelect ? patternSelect.value : '';
  const classId = classSelect.value;
  if (!classId) {
    // Clear subject selection if no class selected
    if (loadingEl) loadingEl.style.display = 'none';
    if (subjectSelect) {
      subjectSelect.disabled = true;
      subjectSelect.innerHTML = '<option value="">Select a class first</option>';
    }
    const params = new URLSearchParams();
    if (patternId) {
      params.set('pattern_id', patternId);
    }
    // Update localStorage for pattern when clearing class
    try {
      if (patternId) {
        localStorage.setItem('pm_units_pattern_id', patternId);
      } else {
        localStorage.removeItem('pm_units_pattern_id');
      }
      localStorage.removeItem('pm_units_class_id');
      localStorage.removeItem('pm_units_subject_id');
    } catch (e) {}

    if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
      window.PM_APP_NAV.loadPage('manage_units_questions', true, params.toString());
    }
    return;
  }
  
  // Show loading state
  if (loadingEl) loadingEl.style.display = 'block';
  if (subjectSelect) {
    subjectSelect.disabled = true;
    subjectSelect.innerHTML = '<option value="">Loading subjects...</option>';
  }
  
  const params = new URLSearchParams();
  if (patternId) {
    params.set('pattern_id', patternId);
  }
  params.set('class_id', classId);
  
  if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
    window.PM_APP_NAV.loadPage('manage_units_questions', true, params.toString()).then(function() {
      // Loading will be hidden when new content loads
    }).catch(function(err) {
      console.error('Error loading subjects:', err);
      if (loadingEl) loadingEl.style.display = 'none';
      if (subjectSelect) {
        subjectSelect.disabled = false;
        subjectSelect.innerHTML = '<option value="">Error loading subjects. Please try again.</option>';
      }
    });
  } else {
    // Fallback: full page reload
    const url = new URL(window.location.href);
    url.searchParams.set('class_id', classId);
    url.searchParams.delete('subject_id'); // Clear subject when changing class
    window.location.href = url.toString();
  }
}

function pmChangeSubjectSelection() {
  const patternSelect = document.getElementById('pmSelectPattern');
  const classSelect = document.getElementById('pmSelectClass');
  const subjectSelect = document.getElementById('pmSelectSubject');
  
  if (!classSelect || !subjectSelect) return;
  
  const patternId = patternSelect ? patternSelect.value : '';
  const classId = classSelect.value;
  const subjectId = subjectSelect.value;
  
  const params = new URLSearchParams();
  if (patternId) params.set('pattern_id', patternId);
  if (classId) params.set('class_id', classId);
  if (subjectId) params.set('subject_id', subjectId);

  if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
    window.PM_APP_NAV.loadPage('manage_units_questions', true, params.toString());
  } else {
    const url = new URL(window.location.href);
    url.search = params.toString();
    window.location.href = url.toString();
  }
}

// Handle form submissions for real-time updates
document.addEventListener('DOMContentLoaded', function() {
  function reloadPageWithParams(patternId, classId, subjectId) {
    // Store in localStorage for persistence (clean URLs)
    if (patternId) {
      try {
        localStorage.setItem('pm_units_pattern_id', patternId);
      } catch (e) {}
    }
    if (classId) {
      try {
        localStorage.setItem('pm_units_class_id', classId);
      } catch (e) {}
    }
    if (subjectId) {
      try {
        localStorage.setItem('pm_units_subject_id', subjectId);
      } catch (e) {}
    }
    
    // Reload with clean URL (no query params)
    const params = new URLSearchParams();
    if (patternId) params.set('pattern_id', patternId);
    if (classId) params.set('class_id', classId);
    if (subjectId) params.set('subject_id', subjectId);

    if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
      window.PM_APP_NAV.loadPage('manage_units_questions', true, params.toString());
    } else if (window.loadPage) {
      window.loadPage('manage_units_questions' + (params.toString() ? ('?' + params.toString()) : ''));
    } else {
      // Fallback: full page reload with query params
      const url = new URL(window.location.href);
      url.search = params.toString();
      window.location.href = url.toString();
    }
  }
  
  // Handle Add Unit form - bind on every content load
  function bindAddUnitForm() {
    const addUnitForm = document.querySelector('form input[name="action"][value="add_unit"]')?.closest('form');
    if (addUnitForm && addUnitForm.classList.contains('pm-ajax-post') && !addUnitForm.dataset.pmAddUnitBound) {
      addUnitForm.dataset.pmAddUnitBound = '1';
      addUnitForm.addEventListener('submit', async function(e) {
        e.preventDefault();
        e.stopPropagation(); // Prevent other handlers from running
        
        // IMPORTANT: Always use the CURRENT dropdown values, not form hidden inputs (they may be stale)
        const classSelect = document.getElementById('pmSelectClass');
        const subjectSelect = document.getElementById('pmSelectSubject');
        const patternSelect = document.getElementById('pmSelectPattern');
        
        if (!classSelect || !classSelect.value) {
          alert('Please select a class first.');
          return false;
        }
        if (!subjectSelect || !subjectSelect.value) {
          alert('Please select a subject first.');
          return false;
        }
        
        const patternId = patternSelect ? patternSelect.value : '';
        const classId = classSelect.value;
        const subjectId = subjectSelect.value;
        
        // Create form data and ensure class_id and subject_id are set correctly
        const formData = new FormData(this);
        formData.set('pattern_id', patternId || '0');
        formData.set('class_id', classId);
        formData.set('subject_id', subjectId);
        
        // Also update hidden inputs in the form for consistency
        const patternInput = this.querySelector('input[name="pattern_id"]');
        const classInput = this.querySelector('input[name="class_id"]');
        const subjectInput = this.querySelector('input[name="subject_id"]');
        if (patternInput) patternInput.value = patternId || '0';
        if (classInput) classInput.value = classId;
        if (subjectInput) subjectInput.value = subjectId;
        
        console.log('Submitting add unit form - Using CURRENT dropdown values:', {
          class_id: classId,
          subject_id: subjectId,
          unit_title: formData.get('unit_title'),
          unit_no: formData.get('unit_no')
        });
        
        try {
          
          // Use current page URL for the fetch (form doesn't have action attribute)
          const fetchUrl = window.location.href;
          console.log('Fetching to URL:', fetchUrl);
          
          const response = await fetch(fetchUrl, {
            method: 'POST',
            body: formData,
            headers: { 'X-PM-PARTIAL': '1' }
          });
          
          if (!response.ok) {
            throw new Error(`HTTP error! status: ${response.status}`);
          }
          
          const html = await response.text();
          
          // Always reload the page after adding unit
          console.log('Unit added successfully, reloading page...');
          reloadPageWithParams(patternId, classId, subjectId);
        } catch (err) {
          console.error('Error adding unit:', err);
          alert('Failed to add unit. Please try again.');
        }
        
        return false; // Prevent default and stop propagation
      }, true); // Use capture phase to run before other handlers
    }
  }
  
  // Bind on initial load
  bindAddUnitForm();
  
  // Re-bind after SPA content loads
  document.addEventListener('pm:contentLoaded', function() {
    // Reset bound flag
    const addUnitForm = document.querySelector('form input[name="action"][value="add_unit"]')?.closest('form');
    if (addUnitForm && addUnitForm.dataset.pmAddUnitBound) {
      addUnitForm.removeAttribute('data-pm-add-unit-bound');
    }
    setTimeout(bindAddUnitForm, 100);
  });
  
  // Handle Delete Unit form
  function bindDeleteForms() {
    document.querySelectorAll('form input[name="action"][value="delete_unit"]').forEach(function(input) {
      const form = input.closest('form');
      if (form && form.classList.contains('pm-ajax-post') && !form.dataset.pmDeleteBound) {
        form.dataset.pmDeleteBound = '1';
        form.addEventListener('submit', async function(e) {
          e.preventDefault();
          const formData = new FormData(this);
          
          // Get class/subject from localStorage first (clean URLs), then dropdowns
          let classId = '';
          let subjectId = '';
          
          try {
            classId = localStorage.getItem('pm_units_class_id') || '';
            subjectId = localStorage.getItem('pm_units_subject_id') || '';
          } catch (e) {}
          
          // Fallback to dropdowns if localStorage not available
          if (!classId || !subjectId) {
            const classSelect = document.getElementById('pmSelectClass');
            const subjectSelect = document.getElementById('pmSelectSubject');
            if (classSelect) classId = classSelect.value || classId;
            if (subjectSelect) subjectId = subjectSelect.value || subjectId;
          }
          
          try {
            // Use current page URL for the fetch (form has input[name="action"] which conflicts with this.action)
            const fetchUrl = window.location.href;
            const response = await fetch(fetchUrl, {
              method: 'POST',
              body: formData,
              headers: { 'X-PM-PARTIAL': '1' }
            });
            
            if (!response.ok) {
              throw new Error(`HTTP error! status: ${response.status}`);
            }
            
            const html = await response.text();
            
            // Force reload the page after deletion - always reload
            console.log('Unit deleted, reloading page with class_id:', classId, 'subject_id:', subjectId);
            
            if (classId && subjectId) {
              const patternId = (function() {
                try {
                  return localStorage.getItem('pm_units_pattern_id') || '';
                } catch (e) { return ''; }
              })();
              reloadPageWithParams(patternId, classId, subjectId);
            } else {
              // If we don't have IDs, just reload current page
              console.log('No class/subject IDs, doing full reload');
              if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
                window.PM_APP_NAV.loadPage('manage_units_questions', true, '');
              } else if (window.loadPage) {
                window.loadPage('manage_units_questions');
              } else {
                window.location.reload();
              }
            }
          } catch (err) {
            console.error('Error deleting unit:', err);
            alert('Failed to delete unit. Please try again.');
          }
        });
      }
    });
  }
  
  // Bind delete forms on initial load
  bindDeleteForms();
  
  // Re-bind after SPA content loads
  document.addEventListener('pm:contentLoaded', function() {
    // Reset bound flags so forms can be re-bound
    document.querySelectorAll('form[data-pm-delete-bound]').forEach(function(f) {
      f.removeAttribute('data-pm-delete-bound');
    });
    setTimeout(bindDeleteForms, 100);
  });
  
  // Handle Add Question form
  document.querySelectorAll('form.pm-ajax-post').forEach(function(form) {
    if (form.querySelector('input[name="action"][value="add_question"]') && !form.dataset.pmQuestionBound) {
      form.dataset.pmQuestionBound = '1';
      form.addEventListener('submit', async function(e) {
        e.preventDefault();
        const formData = new FormData(this);
        
        const classSelect = document.getElementById('pmSelectClass');
        const subjectSelect = document.getElementById('pmSelectSubject');
        const classId = classSelect ? classSelect.value : '';
        const subjectId = subjectSelect ? subjectSelect.value : '';
        
          try {
            // Use current page URL for the fetch (form has input[name="action"] which conflicts with this.action)
            const fetchUrl = window.location.href;
            const response = await fetch(fetchUrl, {
              method: 'POST',
              body: formData,
              headers: { 'X-PM-PARTIAL': '1' }
            });
            
            if (!response.ok) {
              throw new Error(`HTTP error! status: ${response.status}`);
            }
            
            await response.text();
          reloadPageWithParams(classId, subjectId);
        } catch (err) {
          console.error('Error adding question:', err);
          alert('Failed to add question. Please try again.');
        }
      });
    }
  });
});
</script>

