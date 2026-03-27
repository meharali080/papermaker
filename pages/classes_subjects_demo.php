<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_connect.php';

require_role(['school_admin','super_admin']);
$role = current_role() ?? '';
$school_id = current_school_id();

$flash = '';
$error = '';

// UI state (GET)
$target_school_id = isset($_GET['target_school_id']) ? (int)$_GET['target_school_id'] : 0; // super admin
$gclass_id = isset($_GET['gclass_id']) ? (int)$_GET['gclass_id'] : 0; // super admin
$map_class_id = isset($_GET['map_class_id']) ? (int)$_GET['map_class_id'] : 0; // school admin mapping tab

// --- Actions (POST) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (function_exists('csrf_verify') && !csrf_verify($token)) {
        $error = 'Invalid session token. Please refresh and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        try {
            if ($role === 'super_admin') {
                if ($action === 'add_global_class') {
                    $name = trim((string)($_POST['class_name'] ?? ''));
                    $pattern_id = (int)($_POST['pattern_id'] ?? 0);
                    if ($name === '') throw new RuntimeException('Class name is required.');
                    if ($pattern_id <= 0) throw new RuntimeException('Select a syllabus pattern first.');

                    // Create / ensure global class exists
                    db()->prepare("INSERT IGNORE INTO global_classes (class_name, status) VALUES (?, 'active')")->execute([$name]);

                    // Fetch its ID (works for both new and existing names)
                    $stmt = db()->prepare("SELECT id FROM global_classes WHERE class_name = ? ORDER BY id ASC LIMIT 1");
                    $stmt->execute([$name]);
                    $gcid = (int)($stmt->fetch()['id'] ?? 0);

                    // Link this class to the selected syllabus pattern so it appears in pattern-scoped flows
                    if ($gcid > 0) {
                        db()->prepare("
                            INSERT INTO syllabus_pattern_classes (pattern_id, global_class_id, status)
                            VALUES (?,?, 'active')
                            ON DUPLICATE KEY UPDATE status = 'active'
                        ")->execute([$pattern_id, $gcid]);
                    }

                    $flash = 'Class saved and linked to pattern.';
                } elseif ($action === 'add_global_subject') {
                    $pattern_id = (int)($_POST['pattern_id'] ?? 0);
                    $global_class_id = (int)($_POST['global_class_id'] ?? 0);
                    $publisher_id = (int)($_POST['publisher_id'] ?? 0);
                    $series_id = (int)($_POST['series_id'] ?? 0);
                    $nameInput = trim((string)($_POST['subject_name'] ?? ''));

                    if ($pattern_id <= 0) throw new RuntimeException('Select a syllabus pattern first.');
                    if ($global_class_id <= 0) throw new RuntimeException('Select a class first.');
                    if ($publisher_id <= 0) throw new RuntimeException('Select publisher.');
                    if ($series_id <= 0) throw new RuntimeException('Select series.');
                    if ($nameInput === '') throw new RuntimeException('Subject name is required.');
                    
                    // Support multiple subjects: split by newlines or commas
                    $names = preg_split('/[\n\r,]+/', $nameInput);
                    $names = array_map('trim', $names);
                    $names = array_filter($names, function($n) { return $n !== ''; });
                    
                    if (empty($names)) throw new RuntimeException('Enter at least one subject name.');
                    
                    $added = 0;
                    $stmtInsert = db()->prepare("INSERT IGNORE INTO global_subjects (publisher_id, series_id, subject_name, status) VALUES (?,?,?, 'active')");
                    $stmtFind = db()->prepare("SELECT id FROM global_subjects WHERE publisher_id=? AND series_id=? AND subject_name=? ORDER BY id ASC LIMIT 1");
                    
                    foreach ($names as $name) {
                        try {
                            // Try to insert (or ignore if duplicate)
                            $stmtInsert->execute([$publisher_id, $series_id, $name]);
                            if ($stmtInsert->rowCount() > 0) {
                                $added++;
                            }
                        } catch (Throwable $e) {
                            // Skip insert errors for duplicates
                        }

                        // Get global_subject_id whether newly created or existing
                        $stmtFind->execute([$publisher_id, $series_id, $name]);
                        $gsid = (int)($stmtFind->fetch()['id'] ?? 0);

                        if ($gsid > 0) {
                            // Link subject to this global class
                            db()->prepare("
                                INSERT IGNORE INTO global_class_subjects (global_class_id, global_subject_id, status)
                                VALUES (?,?, 'active')
                            ")->execute([$global_class_id, $gsid]);

                            // Link subject to this pattern + class
                            db()->prepare("
                                INSERT INTO syllabus_pattern_subjects (pattern_id, global_class_id, global_subject_id, status)
                                VALUES (?,?,?, 'active')
                                ON DUPLICATE KEY UPDATE status = 'active'
                            ")->execute([$pattern_id, $global_class_id, $gsid]);

                            // Sync this subject to all schools that use this pattern
                            try {
                                $stmtSchools = db()->prepare("
                                    SELECT school_id 
                                    FROM school_syllabus_patterns 
                                    WHERE pattern_id = ? AND status = 'active'
                                ");
                                $stmtSchools->execute([$pattern_id]);
                                foreach ($stmtSchools->fetchAll() as $sr) {
                                    $sid = (int)$sr['school_id'];
                                    if ($sid <= 0) {
                                        continue;
                                    }

                                    // Ensure local class exists (or re-activate) for this school
                                    $stmtLc = db()->prepare("
                                        SELECT id FROM classes 
                                        WHERE school_id = ? AND global_class_id = ? 
                                        LIMIT 1
                                    ");
                                    $stmtLc->execute([$sid, $global_class_id]);
                                    $lcRow = $stmtLc->fetch();
                                    if (!$lcRow) {
                                        db()->prepare("
                                            INSERT INTO classes (school_id, global_class_id, class_name, status)
                                            VALUES (?,?,?, 'active')
                                        ")->execute([$sid, $global_class_id, $name]);
                                        $localClassId = (int)db()->lastInsertId();
                                    } else {
                                        $localClassId = (int)$lcRow['id'];
                                        db()->prepare("UPDATE classes SET status = 'active' WHERE id = ?")
                                            ->execute([$localClassId]);
                                    }

                                    // Ensure local subject exists (or re-activate) for this school/class
                                    $stmtLs = db()->prepare("
                                        SELECT id FROM subjects 
                                        WHERE school_id = ? AND class_id = ? AND global_subject_id = ? 
                                        LIMIT 1
                                    ");
                                    $stmtLs->execute([$sid, $localClassId, $gsid]);
                                    $lsRow = $stmtLs->fetch();
                                    if (!$lsRow) {
                                        db()->prepare("
                                            INSERT INTO subjects (
                                                school_id, global_subject_id, class_id,
                                                publisher_id, series_id, subject_name, status
                                            ) VALUES (?,?,?,?,?,?, 'active')
                                        ")->execute([
                                            $sid,
                                            $gsid,
                                            $localClassId,
                                            $publisher_id,
                                            $series_id,
                                            $name,
                                        ]);
                                        $localSubjectId = (int)db()->lastInsertId();
                                    } else {
                                        $localSubjectId = (int)$lsRow['id'];
                                        db()->prepare("UPDATE subjects SET status = 'active' WHERE id = ?")
                                            ->execute([$localSubjectId]);
                                    }

                                    // Ensure mapping exists in class_subjects
                                    db()->prepare("
                                        INSERT IGNORE INTO class_subjects (school_id, class_id, subject_id)
                                        VALUES (?,?,?)
                                    ")->execute([$sid, $localClassId, $localSubjectId]);
                                }
                            } catch (Throwable $e) {
                                // If sync fails, we still keep global + pattern links
                            }
                        }
                    }
                    
                    if ($added > 0) {
                        $flash = $added === 1 ? 'Subject saved and linked to pattern/class.' : $added . ' subjects saved and linked.';
                    } else {
                        $flash = 'All subjects already exist; links updated.';
                    }
                } elseif ($action === 'assign_global_subject_to_class') {
                    $gc = (int)($_POST['global_class_id'] ?? 0);
                    $gs = (int)($_POST['global_subject_id'] ?? 0);
                    if ($gc <= 0 || $gs <= 0) throw new RuntimeException('Select class and subject.');
                    db()->prepare("INSERT IGNORE INTO global_class_subjects (global_class_id, global_subject_id, status) VALUES (?,?, 'active')")->execute([$gc, $gs]);
                    $flash = 'Class-subject link saved.';
                } elseif ($action === 'assign_to_school') {
                    $target_school_id = (int)($_POST['target_school_id'] ?? 0);
                    $gc = (int)($_POST['global_class_id'] ?? 0);
                    $gs = (int)($_POST['global_subject_id'] ?? 0);
                    if ($target_school_id <= 0 || $gc <= 0 || $gs <= 0) throw new RuntimeException('Select school, class and subject.');

                    // Ensure local class exists (or re-activate)
                    $stmt = db()->prepare("SELECT id, status FROM classes WHERE school_id=? AND global_class_id=? LIMIT 1");
                    $stmt->execute([$target_school_id, $gc]);
                    $row = $stmt->fetch();
                    if (!$row) {
                        $cname = (string)(db()->prepare("SELECT class_name FROM global_classes WHERE id=?")->execute([$gc]) ?: '');
                        $stmt2 = db()->prepare("SELECT class_name FROM global_classes WHERE id=?");
                        $stmt2->execute([$gc]);
                        $cname = (string)($stmt2->fetch()['class_name'] ?? '');
                        db()->prepare("INSERT INTO classes (school_id, global_class_id, class_name, status) VALUES (?,?,?, 'active')")
                            ->execute([$target_school_id, $gc, $cname]);
                        $local_class_id = (int)db()->lastInsertId();
                    } else {
                        $local_class_id = (int)$row['id'];
                        db()->prepare("UPDATE classes SET status='active' WHERE id=?")->execute([$local_class_id]);
                    }

                    // Ensure local subject exists (or re-activate) for this class
                    $stmt = db()->prepare("SELECT publisher_id, series_id, subject_name FROM global_subjects WHERE id=?");
                    $stmt->execute([$gs]);
                    $gsub = $stmt->fetch();
                    if (!$gsub) throw new RuntimeException('Subject not found.');

                    $stmt = db()->prepare("SELECT id FROM subjects WHERE school_id=? AND class_id=? AND global_subject_id=? LIMIT 1");
                    $stmt->execute([$target_school_id, $local_class_id, $gs]);
                    $row = $stmt->fetch();
                    if (!$row) {
                        db()->prepare("
                            INSERT INTO subjects (school_id, global_subject_id, class_id, publisher_id, series_id, subject_name, status)
                            VALUES (?,?,?,?,?,?, 'active')
                        ")->execute([
                            $target_school_id,
                            $gs,
                            $local_class_id,
                            (int)$gsub['publisher_id'],
                            (int)$gsub['series_id'],
                            (string)$gsub['subject_name'],
                        ]);
                        $local_subject_id = (int)db()->lastInsertId();
                    } else {
                        $local_subject_id = (int)$row['id'];
                        db()->prepare("UPDATE subjects SET status='active' WHERE id=?")->execute([$local_subject_id]);
                    }

                    // Link local mapping
                    db()->prepare("INSERT IGNORE INTO class_subjects (school_id, class_id, subject_id) VALUES (?,?,?)")
                        ->execute([$target_school_id, $local_class_id, $local_subject_id]);

                    $flash = 'Assigned to school.';
                } elseif ($action === 'deactivate_school_class') {
                    $cid = (int)($_POST['class_id'] ?? 0);
                    $sid = (int)($_POST['school_id'] ?? 0);
                    if ($cid <= 0 || $sid <= 0) throw new RuntimeException('Invalid request.');
                    db()->prepare("UPDATE classes SET status='inactive' WHERE id=? AND school_id=?")->execute([$cid, $sid]);
                    $flash = 'Class deactivated for that school.';
                } elseif ($action === 'deactivate_school_subject') {
                    $subid = (int)($_POST['subject_id'] ?? 0);
                    $sid = (int)($_POST['school_id'] ?? 0);
                    if ($subid <= 0 || $sid <= 0) throw new RuntimeException('Invalid request.');
                    db()->prepare("UPDATE subjects SET status='inactive' WHERE id=? AND school_id=?")->execute([$subid, $sid]);
                    $flash = 'Subject deactivated for that school.';
                } elseif ($action === 'save_school_global_assignments') {
                    $target_school_id = (int)($_POST['target_school_id'] ?? 0);
                    $gclass_id = (int)($_POST['global_class_id'] ?? 0);
                    $selected = [];
                    if (!empty($_POST['global_subject_ids']) && is_array($_POST['global_subject_ids'])) {
                        $selected = array_values(array_filter(array_map('intval', $_POST['global_subject_ids']), fn($v) => $v > 0));
                    }
                    if ($target_school_id <= 0 || $gclass_id <= 0) throw new RuntimeException('Select a school and class.');

                    // Ensure local class exists (active)
                    $stmt = db()->prepare("SELECT id FROM classes WHERE school_id=? AND global_class_id=? LIMIT 1");
                    $stmt->execute([$target_school_id, $gclass_id]);
                    $row = $stmt->fetch();
                    if (!$row) {
                        $stmt2 = db()->prepare("SELECT class_name FROM global_classes WHERE id=?");
                        $stmt2->execute([$gclass_id]);
                        $cname = (string)($stmt2->fetch()['class_name'] ?? '');
                        db()->prepare("INSERT INTO classes (school_id, global_class_id, class_name, status) VALUES (?,?,?, 'active')")
                            ->execute([$target_school_id, $gclass_id, $cname]);
                        $local_class_id = (int)db()->lastInsertId();
                    } else {
                        $local_class_id = (int)$row['id'];
                        db()->prepare("UPDATE classes SET status='active' WHERE id=?")->execute([$local_class_id]);
                    }

                    // Build map global_subject_id -> local_subject_id (per class)
                    $subMap = [];
                    $stmt = db()->prepare("SELECT id, global_subject_id FROM subjects WHERE school_id=? AND class_id=? AND global_subject_id IS NOT NULL");
                    $stmt->execute([$target_school_id, $local_class_id]);
                    foreach ($stmt->fetchAll() as $r) {
                        $subMap[(int)$r['global_subject_id']] = (int)$r['id'];
                    }

                    // Ensure selected subjects exist and are active, and mapping exists
                    foreach ($selected as $gsid) {
                        // First, ensure global_class_subjects link exists (new workflow: create link when assigning)
                        $stmtCheck = db()->prepare("SELECT id FROM global_class_subjects WHERE global_class_id=? AND global_subject_id=? LIMIT 1");
                        $stmtCheck->execute([$gclass_id, $gsid]);
                        if (!$stmtCheck->fetch()) {
                            // Create the global link if it doesn't exist
                            db()->prepare("INSERT IGNORE INTO global_class_subjects (global_class_id, global_subject_id, status) VALUES (?,?, 'active')")
                                ->execute([$gclass_id, $gsid]);
                        }
                        
                        if (!isset($subMap[$gsid])) {
                            $stmt2 = db()->prepare("SELECT publisher_id, series_id, subject_name FROM global_subjects WHERE id=?");
                            $stmt2->execute([$gsid]);
                            $gsub = $stmt2->fetch();
                            if (!$gsub) { continue; }
                            db()->prepare("
                                INSERT INTO subjects (school_id, global_subject_id, class_id, publisher_id, series_id, subject_name, status)
                                VALUES (?,?,?,?,?,?, 'active')
                            ")->execute([
                                $target_school_id,
                                (int)$gsid,
                                $local_class_id,
                                (int)$gsub['publisher_id'],
                                (int)$gsub['series_id'],
                                (string)$gsub['subject_name'],
                            ]);
                            $subMap[$gsid] = (int)db()->lastInsertId();
                        } else {
                            db()->prepare("UPDATE subjects SET status='active' WHERE id=?")->execute([$subMap[$gsid]]);
                        }
                        db()->prepare("INSERT IGNORE INTO class_subjects (school_id, class_id, subject_id) VALUES (?,?,?)")
                            ->execute([$target_school_id, $local_class_id, $subMap[$gsid]]);
                    }

                    // Unchecked => remove mapping rows for this class/global_class_id
                    $stmt = db()->prepare("
                        SELECT cs.subject_id, s.global_subject_id
                        FROM class_subjects cs
                        JOIN subjects s ON s.id = cs.subject_id
                        JOIN classes c ON c.id = cs.class_id
                        WHERE cs.school_id=? AND cs.class_id=? AND c.global_class_id=? AND s.global_subject_id IS NOT NULL
                    ");
                    $stmt->execute([$target_school_id, $local_class_id, $gclass_id]);
                    foreach ($stmt->fetchAll() as $r) {
                        $gsid = (int)$r['global_subject_id'];
                        if (!in_array($gsid, $selected, true)) {
                            db()->prepare("DELETE FROM class_subjects WHERE school_id=? AND class_id=? AND subject_id=?")
                                ->execute([$target_school_id, $local_class_id, (int)$r['subject_id']]);
                            // Soft-disable the subject row too
                            db()->prepare("UPDATE subjects SET status='inactive' WHERE id=?")->execute([(int)$r['subject_id']]);
                        }
                    }

                    $flash = 'Assignments saved for the selected school.';
                } elseif ($action === 'save_school_global_classes') {
                    $target_school_id = (int)($_POST['target_school_id'] ?? 0);
                    $selected = [];
                    if (!empty($_POST['global_class_ids']) && is_array($_POST['global_class_ids'])) {
                        $selected = array_values(array_filter(array_map('intval', $_POST['global_class_ids']), fn($v) => $v > 0));
                    }
                    if ($target_school_id <= 0) throw new RuntimeException('Select a school.');

                    // Activate selected global classes (create local rows if needed)
                    foreach ($selected as $gcid) {
                        $stmt = db()->prepare("SELECT id FROM classes WHERE school_id=? AND global_class_id=? LIMIT 1");
                        $stmt->execute([$target_school_id, $gcid]);
                        $row = $stmt->fetch();
                        if (!$row) {
                            $stmt2 = db()->prepare("SELECT class_name FROM global_classes WHERE id=?");
                            $stmt2->execute([$gcid]);
                            $cname = (string)($stmt2->fetch()['class_name'] ?? '');
                            db()->prepare("INSERT INTO classes (school_id, global_class_id, class_name, status) VALUES (?,?,?, 'active')")
                                ->execute([$target_school_id, $gcid, $cname]);
                        } else {
                            db()->prepare("UPDATE classes SET status='active' WHERE id=?")->execute([(int)$row['id']]);
                        }
                    }

                    // Deactivate unselected global classes for this school
                    $stmt = db()->prepare("SELECT id, global_class_id FROM classes WHERE school_id=? AND global_class_id IS NOT NULL");
                    $stmt->execute([$target_school_id]);
                    foreach ($stmt->fetchAll() as $r) {
                        $gcid = (int)$r['global_class_id'];
                        if (!in_array($gcid, $selected, true)) {
                            $cid = (int)$r['id'];
                            db()->prepare("UPDATE classes SET status='inactive' WHERE id=?")->execute([$cid]);
                            // Remove mappings and disable subjects under this class
                            db()->prepare("DELETE FROM class_subjects WHERE school_id=? AND class_id=?")->execute([$target_school_id, $cid]);
                            db()->prepare("UPDATE subjects SET status='inactive' WHERE school_id=? AND class_id=?")->execute([$target_school_id, $cid]);
                        }
                    }

                    $flash = 'School class assignments updated.';
                } elseif ($action === 'add_publisher') {
                    $name = trim((string)($_POST['publisher_name'] ?? ''));
                    if ($name === '') throw new RuntimeException('Publisher name is required.');
                    db()->prepare("INSERT IGNORE INTO publishers (name, status) VALUES (?, 'active')")->execute([$name]);
                    $flash = 'Publisher saved.';
                } elseif ($action === 'add_series') {
                    $publisher_id = (int)($_POST['publisher_id'] ?? 0);
                    $name = trim((string)($_POST['series_name'] ?? ''));
                    if ($publisher_id <= 0) throw new RuntimeException('Select publisher.');
                    if ($name === '') throw new RuntimeException('Series name is required.');
                    db()->prepare("INSERT IGNORE INTO series (publisher_id, name, status) VALUES (?,?, 'active')")->execute([$publisher_id, $name]);
                    $flash = 'Series saved.';
                } elseif ($action === 'add_pattern') {
                    $name = trim((string)($_POST['name'] ?? ''));
                    $board = trim((string)($_POST['board'] ?? ''));
                    $year = trim((string)($_POST['year'] ?? ''));
                    if ($name === '') {
                        throw new RuntimeException('Pattern name is required.');
                    }

                    // Avoid duplicate name error – if pattern already exists, just show a friendly message
                    $check = db()->prepare("SELECT id FROM syllabus_patterns WHERE name = ? LIMIT 1");
                    $check->execute([$name]);
                    $existing = $check->fetch();
                    if ($existing) {
                        $flash = 'Pattern "' . e($name) . '" already exists.';
                    } else {
                        $stmt = db()->prepare("INSERT INTO syllabus_patterns (name, board, year, status) VALUES (?,?,?, 'active')");
                        $stmt->execute([$name, $board !== '' ? $board : null, $year !== '' ? $year : null]);
                        $flash = 'Syllabus pattern added.';
                    }
                } elseif ($action === 'toggle_pattern') {
                    $id = (int)($_POST['id'] ?? 0);
                    if ($id <= 0) {
                        throw new RuntimeException('Invalid pattern.');
                    }
                    $rowStmt = db()->prepare("SELECT status FROM syllabus_patterns WHERE id = ? LIMIT 1");
                    $rowStmt->execute([$id]);
                    $row = $rowStmt->fetch();
                    if (!$row) {
                        throw new RuntimeException('Pattern not found.');
                    }
                    $currentStatus = (string)$row['status'];
                    $newStatus = $currentStatus === 'active' ? 'inactive' : 'active';
                    $up = db()->prepare("UPDATE syllabus_patterns SET status = ? WHERE id = ?");
                    $up->execute([$newStatus, $id]);
                    $flash = $newStatus === 'active' ? 'Pattern activated.' : 'Pattern deactivated.';
                }
            } else {
                // school_admin actions
                if ($school_id === null) throw new RuntimeException('School not linked.');

                if ($action === 'toggle_class') {
                    $cid = (int)($_POST['class_id'] ?? 0);
                    if ($cid <= 0) throw new RuntimeException('Invalid class.');
                    db()->prepare("UPDATE classes SET status = IF(status='active','inactive','active') WHERE id=? AND school_id=?")
                        ->execute([$cid, $school_id]);
                    $flash = 'Class status updated.';
                } elseif ($action === 'toggle_subject') {
                    $subid = (int)($_POST['subject_id'] ?? 0);
                    if ($subid <= 0) throw new RuntimeException('Invalid subject.');
                    db()->prepare("UPDATE subjects SET status = IF(status='active','inactive','active') WHERE id=? AND school_id=?")
                        ->execute([$subid, $school_id]);
                    $flash = 'Subject status updated.';
                }
            }
        } catch (Throwable $e) {
            $error = $e->getMessage() !== '' ? $e->getMessage() : 'Action failed.';
        }
    }
}

// Pattern-level and school-pattern mapping actions (super_admin only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $role === 'super_admin') {
    $action2 = (string)($_POST['action'] ?? '');
    try {
        if ($action2 === 'save_pattern_classes') {
            $csrf = (string)($_POST['csrf_token'] ?? '');
            if ($csrf === '' || !csrf_verify($csrf)) {
                throw new RuntimeException('Security check failed. Please refresh and try again.');
            }
            $pattern_id = (int)($_POST['pattern_id'] ?? 0);
            if ($pattern_id <= 0) {
                throw new RuntimeException('Select a pattern.');
            }
            $selected_classes = [];
            if (!empty($_POST['global_class_ids']) && is_array($_POST['global_class_ids'])) {
                $selected_classes = array_values(array_filter(array_map('intval', $_POST['global_class_ids']), fn($v) => $v > 0));
            }

            // Activate selected classes for this pattern (create rows if needed)
            foreach ($selected_classes as $gcid) {
                db()->prepare("
                    INSERT INTO syllabus_pattern_classes (pattern_id, global_class_id, status)
                    VALUES (?,?, 'active')
                    ON DUPLICATE KEY UPDATE status = 'active'
                ")->execute([$pattern_id, $gcid]);
            }

            // Deactivate unselected classes for this pattern
            $stmt = db()->prepare("SELECT id, global_class_id FROM syllabus_pattern_classes WHERE pattern_id = ?");
            $stmt->execute([$pattern_id]);
            foreach ($stmt->fetchAll() as $row) {
                $gcid = (int)$row['global_class_id'];
                if (!in_array($gcid, $selected_classes, true)) {
                    db()->prepare("UPDATE syllabus_pattern_classes SET status='inactive' WHERE id=?")->execute([(int)$row['id']]);
                }
            }

            $flash = 'Pattern classes updated.';
        } elseif ($action2 === 'save_pattern_subjects') {
            $csrf = (string)($_POST['csrf_token'] ?? '');
            if ($csrf === '' || !csrf_verify($csrf)) {
                throw new RuntimeException('Security check failed. Please refresh and try again.');
            }
            $pattern_id = (int)($_POST['pattern_id'] ?? 0);
            $gclass_id = (int)($_POST['global_class_id'] ?? 0);
            if ($pattern_id <= 0 || $gclass_id <= 0) {
                throw new RuntimeException('Select pattern and class.');
            }
            $selected_subjects = [];
            if (!empty($_POST['global_subject_ids']) && is_array($_POST['global_subject_ids'])) {
                $selected_subjects = array_values(array_filter(array_map('intval', $_POST['global_subject_ids']), fn($v) => $v > 0));
            }

            // Activate selected subjects for this pattern+class (create rows if needed)
            foreach ($selected_subjects as $gsid) {
                db()->prepare("
                    INSERT INTO syllabus_pattern_subjects (pattern_id, global_class_id, global_subject_id, status)
                    VALUES (?,?,?, 'active')
                    ON DUPLICATE KEY UPDATE status = 'active'
                ")->execute([$pattern_id, $gclass_id, $gsid]);
            }

            // Deactivate unselected subjects for this pattern+class
            $stmt = db()->prepare("
                SELECT id, global_subject_id 
                FROM syllabus_pattern_subjects 
                WHERE pattern_id = ? AND global_class_id = ?
            ");
            $stmt->execute([$pattern_id, $gclass_id]);
            foreach ($stmt->fetchAll() as $row) {
                $gsid = (int)$row['global_subject_id'];
                if (!in_array($gsid, $selected_subjects, true)) {
                    db()->prepare("UPDATE syllabus_pattern_subjects SET status='inactive' WHERE id=?")->execute([(int)$row['id']]);
                }
            }

            $flash = 'Pattern subjects updated.';
        } elseif ($action2 === 'save_school_patterns') {
            $csrf = (string)($_POST['csrf_token'] ?? '');
            if ($csrf === '' || !csrf_verify($csrf)) {
                throw new RuntimeException('Security check failed. Please refresh and try again.');
            }
            $target_school_id = (int)($_POST['target_school_id'] ?? 0);
            if ($target_school_id <= 0) {
                throw new RuntimeException('Select a school.');
            }
            $selected_patterns = [];
            if (!empty($_POST['pattern_ids']) && is_array($_POST['pattern_ids'])) {
                $selected_patterns = array_values(array_filter(array_map('intval', $_POST['pattern_ids']), fn($v) => $v > 0));
            }

            // Activate selected patterns for this school
            foreach ($selected_patterns as $pid) {
                db()->prepare("
                    INSERT INTO school_syllabus_patterns (school_id, pattern_id, status)
                    VALUES (?,?, 'active')
                    ON DUPLICATE KEY UPDATE status = 'active'
                ")->execute([$target_school_id, $pid]);
            }

            // Deactivate unselected patterns
            $stmt = db()->prepare("SELECT id, pattern_id FROM school_syllabus_patterns WHERE school_id = ?");
            $stmt->execute([$target_school_id]);
            foreach ($stmt->fetchAll() as $row) {
                $pid = (int)$row['pattern_id'];
                if (!in_array($pid, $selected_patterns, true)) {
                    db()->prepare("UPDATE school_syllabus_patterns SET status='inactive' WHERE id=?")->execute([(int)$row['id']]);
                }
            }

            // Ensure local classes/subjects exist for this school based on its active patterns
            if (!empty($selected_patterns)) {
                // For each active pattern on this school
                $stmt = db()->prepare("
                    SELECT DISTINCT pattern_id 
                    FROM school_syllabus_patterns 
                    WHERE school_id = ? AND status = 'active'
                ");
                $stmt->execute([$target_school_id]);
                $activePatterns = $stmt->fetchAll();

                foreach ($activePatterns as $prow) {
                    $pid = (int)$prow['pattern_id'];
                    if ($pid <= 0) continue;

                    // Get all global classes linked to this pattern
                    $stmtClasses = db()->prepare("
                        SELECT spc.global_class_id, gc.class_name
                        FROM syllabus_pattern_classes spc
                        JOIN global_classes gc ON gc.id = spc.global_class_id
                        WHERE spc.pattern_id = ? AND spc.status = 'active' AND gc.status = 'active'
                    ");
                    $stmtClasses->execute([$pid]);
                    $patternClasses = $stmtClasses->fetchAll();

                    foreach ($patternClasses as $pc) {
                        $gcid = (int)$pc['global_class_id'];
                        if ($gcid <= 0) continue;

                        // Ensure local class exists (or re-activate)
                        $stmtLc = db()->prepare("SELECT id FROM classes WHERE school_id = ? AND global_class_id = ? LIMIT 1");
                        $stmtLc->execute([$target_school_id, $gcid]);
                        $lcRow = $stmtLc->fetch();
                        if (!$lcRow) {
                            db()->prepare("
                                INSERT INTO classes (school_id, global_class_id, class_name, status)
                                VALUES (?,?,?, 'active')
                            ")->execute([$target_school_id, $gcid, (string)$pc['class_name']]);
                            $localClassId = (int)db()->lastInsertId();
                        } else {
                            $localClassId = (int)$lcRow['id'];
                            db()->prepare("UPDATE classes SET status = 'active' WHERE id = ?")->execute([$localClassId]);
                        }

                        // Now ensure subjects for this pattern+class exist for this school
                        $stmtSubs = db()->prepare("
                            SELECT DISTINCT sps.global_subject_id, gs.publisher_id, gs.series_id, gs.subject_name
                            FROM syllabus_pattern_subjects sps
                            JOIN global_subjects gs ON gs.id = sps.global_subject_id
                            WHERE sps.pattern_id = ? AND sps.global_class_id = ? AND sps.status = 'active' AND gs.status = 'active'
                        ");
                        $stmtSubs->execute([$pid, $gcid]);
                        $patternSubs = $stmtSubs->fetchAll();

                        foreach ($patternSubs as $ps) {
                            $gsid = (int)$ps['global_subject_id'];
                            if ($gsid <= 0) continue;

                            // Ensure local subject exists (or re-activate) for this class
                            $stmtLs = db()->prepare("
                                SELECT id FROM subjects 
                                WHERE school_id = ? AND class_id = ? AND global_subject_id = ? LIMIT 1
                            ");
                            $stmtLs->execute([$target_school_id, $localClassId, $gsid]);
                            $lsRow = $stmtLs->fetch();
                            if (!$lsRow) {
                                db()->prepare("
                                    INSERT INTO subjects (
                                        school_id, global_subject_id, class_id, 
                                        publisher_id, series_id, subject_name, status
                                    ) VALUES (?,?,?,?,?,?, 'active')
                                ")->execute([
                                    $target_school_id,
                                    $gsid,
                                    $localClassId,
                                    (int)$ps['publisher_id'],
                                    (int)$ps['series_id'],
                                    (string)$ps['subject_name'],
                                ]);
                                $localSubjectId = (int)db()->lastInsertId();
                            } else {
                                $localSubjectId = (int)$lsRow['id'];
                                db()->prepare("UPDATE subjects SET status = 'active' WHERE id = ?")->execute([$localSubjectId]);
                            }

                            // Ensure mapping exists in class_subjects
                            db()->prepare("
                                INSERT IGNORE INTO class_subjects (school_id, class_id, subject_id)
                                VALUES (?,?,?)
                            ")->execute([$target_school_id, $localClassId, $localSubjectId]);
                        }
                    }
                }
            }

            $flash = 'School patterns updated and synced to classes/subjects.';
        }
    } catch (Throwable $e) {
        if ($error === '') {
            $error = $e->getMessage() !== '' ? $e->getMessage() : 'Action failed.';
        }
    }
}

// --- Data ---
$schools = [];
$global_classes = [];
$global_subjects = [];
$global_links = [];
$syllabus_patterns = [];
$selected_pattern_id = 0;
$pattern_classes_by_pattern = []; // pattern_id => [ ['id'=>global_class_id, 'class_name'=>...], ... ]
$school_assigned_patterns = [];   // for school_admin view: patterns assigned to current school

try {
    $schools = db()->query("SELECT id, school_name FROM schools ORDER BY school_name")->fetchAll();
    $global_classes = db()->query("SELECT id, class_name FROM global_classes WHERE status='active' ORDER BY class_name")->fetchAll();
    
    // Get ALL global subjects (for modal display)
    $global_subjects = db()->query("
        SELECT gs.id, gs.publisher_id, gs.series_id, gs.subject_name,
               p.name AS publisher_name, se.name AS series_name
        FROM global_subjects gs
        LEFT JOIN publishers p ON p.id = gs.publisher_id
        LEFT JOIN series se ON se.id = gs.series_id
        WHERE gs.status='active'
        ORDER BY gs.subject_name, publisher_name, series_name
    ")->fetchAll();
    
    $global_links = db()->query("
        SELECT gcs.global_class_id, gcs.global_subject_id, gc.class_name,
               gs.subject_name, p.name AS publisher_name, se.name AS series_name
        FROM global_class_subjects gcs
        JOIN global_classes gc ON gc.id = gcs.global_class_id
        JOIN global_subjects gs ON gs.id = gcs.global_subject_id
        LEFT JOIN publishers p ON p.id = gs.publisher_id
        LEFT JOIN series se ON se.id = gs.series_id
        WHERE gcs.status='active'
        ORDER BY gc.class_name, gs.subject_name, publisher_name, series_name
    ")->fetchAll();

    // Load syllabus patterns for pattern-based assignment
    $syllabus_patterns = db()->query("SELECT id, name, board, year, status FROM syllabus_patterns ORDER BY name")->fetchAll();

    // For each pattern, collect its active classes for display and filtering
    if (!empty($syllabus_patterns)) {
        $stmt = db()->prepare("
            SELECT spc.pattern_id, spc.global_class_id, gc.class_name
            FROM syllabus_pattern_classes spc
            JOIN global_classes gc ON gc.id = spc.global_class_id
            WHERE spc.status = 'active' AND gc.status = 'active'
        ");
        $stmt->execute();
        foreach ($stmt->fetchAll() as $row) {
            $pid = (int)$row['pattern_id'];
            if (!isset($pattern_classes_by_pattern[$pid])) {
                $pattern_classes_by_pattern[$pid] = [];
            }
            $pattern_classes_by_pattern[$pid][] = [
                'id' => (int)$row['global_class_id'],
                'class_name' => (string)$row['class_name'],
            ];
        }
    }

    // For logged-in school_admin, load patterns assigned to their own school
    if ($role === 'school_admin' && $school_id !== null) {
        $stmt = db()->prepare("
            SELECT sp.id, sp.name, sp.board, sp.year
            FROM syllabus_patterns sp
            JOIN school_syllabus_patterns ssp ON ssp.pattern_id = sp.id
            WHERE ssp.school_id = ? AND ssp.status = 'active' AND sp.status = 'active'
            ORDER BY sp.name
        ");
        $stmt->execute([$school_id]);
        $school_assigned_patterns = $stmt->fetchAll();
    }
} catch (Throwable $e) {
    error_log('Classes Subjects Demo Error: ' . $e->getMessage());
    $global_subjects = [];
    $global_classes = [];
    $global_links = [];
    $syllabus_patterns = [];
}

$school_classes = [];
$school_subjects = [];
$school_classes_with_subjects = [];
if ($school_id !== null) {
    try {
        $stmt = db()->prepare("SELECT id, class_name, status, global_class_id FROM classes WHERE school_id=? ORDER BY class_name");
        $stmt->execute([$school_id]);
        $school_classes = $stmt->fetchAll();
        $stmt = db()->prepare("SELECT id, subject_name, status, global_subject_id, class_id, publisher_id, series_id FROM subjects WHERE school_id=? ORDER BY subject_name");
        $stmt->execute([$school_id]);
        $school_subjects = $stmt->fetchAll();
        
        // Group subjects by class for display
        foreach ($school_classes as &$cls) {
            $cls['subjects'] = [];
            $stmt2 = db()->prepare("
                SELECT s.id, s.subject_name, s.status, s.publisher_id, s.series_id,
                       p.name AS publisher_name, se.name AS series_name
                FROM class_subjects cs
                JOIN subjects s ON s.id = cs.subject_id
                LEFT JOIN publishers p ON p.id = s.publisher_id
                LEFT JOIN series se ON se.id = s.series_id
                WHERE cs.school_id=? AND cs.class_id=?
                ORDER BY s.subject_name, publisher_name, series_name
            ");
            $stmt2->execute([$school_id, (int)$cls['id']]);
            $cls['subjects'] = $stmt2->fetchAll();
        }
        unset($cls);
        $school_classes_with_subjects = $school_classes;
    } catch (Throwable $e) {}
}

// Publishers/Series (global)
$publishers = [];
$series = [];
try {
    $publishers = db()->query("SELECT id, name FROM publishers WHERE status='active' ORDER BY name")->fetchAll();
    $series = db()->query("SELECT id, publisher_id, name FROM series WHERE status='active' ORDER BY name")->fetchAll();
} catch (Throwable $e) {}

// Super admin: choose a school to manage assignments
$selected_school = null;
if ($role === 'super_admin') {
    if ($target_school_id <= 0 && !empty($schools[0]['id'])) {
        $target_school_id = (int)$schools[0]['id'];
    }
    foreach ($schools as $sc) {
        if ((int)$sc['id'] === $target_school_id) { $selected_school = $sc; break; }
    }
    if ($gclass_id <= 0 && !empty($global_classes[0]['id'])) {
        $gclass_id = (int)$global_classes[0]['id'];
    }
    // Default pattern selection (for pattern-based mapping)
    if (!empty($_GET['pattern_id']) && (int)$_GET['pattern_id'] > 0) {
        $selected_pattern_id = (int)$_GET['pattern_id'];
    } elseif (!empty($syllabus_patterns)) {
        $selected_pattern_id = (int)$syllabus_patterns[0]['id'];
    }
}

// Super admin: which global classes are assigned (active) to selected school?
$assigned_global_classes = [];
if ($role === 'super_admin' && $target_school_id > 0) {
    try {
        $stmt = db()->prepare("SELECT global_class_id FROM classes WHERE school_id=? AND global_class_id IS NOT NULL AND status='active'");
        $stmt->execute([$target_school_id]);
        foreach ($stmt->fetchAll() as $r) {
            $assigned_global_classes[(int)$r['global_class_id']] = true;
        }
    } catch (Throwable $e) {}
}

// Super admin: global class -> global subjects list
$gclass_subjects = [];
if ($role === 'super_admin' && $gclass_id > 0) {
    try {
        $stmt = db()->prepare("
            SELECT gs.id, gs.subject_name, p.name AS publisher_name, se.name AS series_name
            FROM global_class_subjects gcs
            JOIN global_subjects gs ON gs.id = gcs.global_subject_id
            LEFT JOIN publishers p ON p.id = gs.publisher_id
            LEFT JOIN series se ON se.id = gs.series_id
            WHERE gcs.global_class_id=? AND gcs.status='active' AND gs.status='active'
            ORDER BY gs.subject_name, publisher_name, series_name
        ");
        $stmt->execute([$gclass_id]);
        $gclass_subjects = $stmt->fetchAll();
    } catch (Throwable $e) {}
}

// School-level: which patterns are assigned to this school
$school_patterns = []; // pattern_id => true
if ($role === 'super_admin' && $target_school_id > 0) {
    try {
        $stmt = db()->prepare("SELECT pattern_id FROM school_syllabus_patterns WHERE school_id = ? AND status = 'active'");
        $stmt->execute([$target_school_id]);
        foreach ($stmt->fetchAll() as $r) {
            $school_patterns[(int)$r['pattern_id']] = true;
        }
    } catch (Throwable $e) {}
}

// Super admin: which global subjects are assigned to selected school for this global class?
$assigned_global_subjects = [];
if ($role === 'super_admin' && $target_school_id > 0 && $gclass_id > 0) {
    try {
        $stmt = db()->prepare("
            SELECT DISTINCT s.global_subject_id
            FROM class_subjects cs
            JOIN classes c ON c.id = cs.class_id
            JOIN subjects s ON s.id = cs.subject_id
            WHERE cs.school_id=? AND c.global_class_id=? AND s.global_subject_id IS NOT NULL
        ");
        $stmt->execute([$target_school_id, $gclass_id]);
        foreach ($stmt->fetchAll() as $r) {
            $assigned_global_subjects[(int)$r['global_subject_id']] = true;
        }
    } catch (Throwable $e) {}
}

// Super admin: Get all global classes (to show in table) and their subjects for selected school
// Note: For non-super-admin roles, $school_classes_with_subjects is already populated above
$class_assigned_subjects_map = []; // global_class_id => [global_subject_id => true]
if ($role === 'super_admin' && $target_school_id > 0) {
    $school_classes_with_subjects = [];
    try {
        // Show all global classes, not just assigned ones
        foreach ($global_classes as $gc) {
            $gcid = (int)$gc['id'];
            
            // Check if this class is assigned to the school
            $stmt = db()->prepare("SELECT id, class_name, status FROM classes WHERE school_id=? AND global_class_id=? LIMIT 1");
            $stmt->execute([$target_school_id, $gcid]);
            $localClass = $stmt->fetch();
            
            $cls = [
                'id' => $localClass ? (int)$localClass['id'] : 0,
                'class_name' => (string)$gc['class_name'],
                'global_class_id' => $gcid,
                'status' => $localClass ? (string)$localClass['status'] : 'inactive',
                'subjects' => []
            ];
            
            // Get subjects if class is assigned
            if ($localClass) {
                $stmt2 = db()->prepare("
                    SELECT s.id, s.subject_name, s.global_subject_id, s.publisher_id, s.series_id,
                           p.name AS publisher_name, se.name AS series_name
                    FROM class_subjects cs
                    JOIN subjects s ON s.id = cs.subject_id
                    LEFT JOIN publishers p ON p.id = s.publisher_id
                    LEFT JOIN series se ON se.id = s.series_id
                    WHERE cs.school_id=? AND cs.class_id=? AND s.status='active'
                    ORDER BY s.subject_name, publisher_name, series_name
                ");
                $stmt2->execute([$target_school_id, (int)$localClass['id']]);
                $cls['subjects'] = $stmt2->fetchAll();
                
                // Build map of assigned global_subject_ids for this global_class
                if (!isset($class_assigned_subjects_map[$gcid])) {
                    $class_assigned_subjects_map[$gcid] = [];
                }
                foreach ($cls['subjects'] as $sub) {
                    if (!empty($sub['global_subject_id'])) {
                        $class_assigned_subjects_map[$gcid][(int)$sub['global_subject_id']] = true;
                    }
                }
            }
            
            $school_classes_with_subjects[] = $cls;
        }
    } catch (Throwable $e) {}
}

// School admin mapping tab
$existing_subject_ids_for_class = [];
if ($role !== 'super_admin' && $school_id !== null) {
    // school can only enable/disable what super admin assigned
}
?>

<section>
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h1 class="h3 fw-bold mb-1">Classes & Subjects</h1>
      <div class="text-muted">Manage templates and assign them to schools.</div>
    </div>
  </div>

  <?php if ($error !== ''): ?><div class="alert alert-danger"><?php echo e($error); ?></div><?php endif; ?>
  <?php if ($flash !== ''): ?><div class="alert alert-success"><?php echo e($flash); ?></div><?php endif; ?>

  <?php if ($role === 'super_admin'): ?>
    <!-- Select school to manage (top) -->
    <div class="card pm-card mb-3">
      <div class="card-body">
        <div class="row g-2 align-items-end">
          <div class="col-md-6">
            <label class="form-label">Select School to Manage</label>
            <select class="form-select" id="pmTargetSchoolSelect">
              <?php foreach ($schools as $sc): ?>
                <option value="<?php echo (int)$sc['id']; ?>" <?php echo ((int)$sc['id'] === $target_school_id) ? 'selected' : ''; ?>>
                  <?php echo e((string)$sc['school_name']); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="text-muted small mt-2">Choose a school, then assign syllabus patterns and manage its classes &amp; subjects.</div>
      </div>
    </div>

    <!-- Manage Syllabus Patterns -->
    <div class="card pm-card mb-3">
      <div class="card-body">
        <h5 class="fw-bold mb-2">Syllabus Patterns</h5>
        <p class="text-muted small mb-3">
          Create and enable patterns (e.g. Sindh Board 2024) to organize units and papers.
        </p>

        <?php if (!empty($syllabus_patterns)): ?>
        <div class="mb-3" style="max-height: 180px; overflow-y: auto;">
          <table class="table table-sm align-middle mb-0">
            <thead>
              <tr>
                <th>Name</th>
                <th>Board</th>
                <th>Year</th>
                <th class="text-center" style="width: 90px;">Status</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($syllabus_patterns as $pat): ?>
                <tr>
                  <td><?php echo e((string)$pat['name']); ?></td>
                  <td><?php echo e((string)($pat['board'] ?? '')); ?></td>
                  <td><?php echo e((string)($pat['year'] ?? '')); ?></td>
                  <td class="text-center">
                    <form method="post" class="d-inline pm-ajax-post">
                      <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                      <input type="hidden" name="action" value="toggle_pattern">
                      <input type="hidden" name="id" value="<?php echo (int)$pat['id']; ?>">
                      <?php if ((string)$pat['status'] === 'active'): ?>
                        <button type="submit" class="btn btn-xs btn-success btn-sm">Active</button>
                      <?php else: ?>
                        <button type="submit" class="btn btn-xs btn-outline-secondary btn-sm">Inactive</button>
                      <?php endif; ?>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <hr class="my-2">
        <?php endif; ?>
        
        <h6 class="fw-bold mb-2">Add New Pattern</h6>
        <form method="post" class="row g-2 pm-ajax-post">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
          <input type="hidden" name="action" value="add_pattern">
          <div class="col-12">
            <input type="text"
                   name="name"
                   class="form-control form-control-sm"
                   placeholder="Pattern name (e.g. Sindh Board 2024)"
                   required>
          </div>
          <div class="col-6">
            <input type="text"
                   name="board"
                   class="form-control form-control-sm"
                   placeholder="Board (optional)">
          </div>
          <div class="col-6">
            <input type="text"
                   name="year"
                   class="form-control form-control-sm"
                   placeholder="Year / Session (optional)">
          </div>
          <div class="col-12 d-grid">
            <button type="submit" class="btn btn-primary btn-sm">
              <i class="fa-solid fa-plus me-1"></i>Add Pattern
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Assign patterns to selected school -->
    <div class="card pm-card mb-3">
      <div class="card-body">
        <div class="fw-bold mb-2">Assign Patterns to School</div>
        <p class="text-muted small mb-3">
          Select which syllabus patterns are available for <strong><?php echo e((string)($selected_school['school_name'] ?? '')); ?></strong>.
          When this school generates papers, its units and questions will be organised by these patterns.
        </p>
        <form method="post" class="pm-ajax-post">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
          <input type="hidden" name="action" value="save_school_patterns">
          <input type="hidden" name="target_school_id" value="<?php echo (int)$target_school_id; ?>">
          <div class="row g-2">
            <?php if (empty($syllabus_patterns)): ?>
              <div class="col-12 text-muted small">No syllabus patterns created yet. Use the Manage Units screen to create patterns.</div>
            <?php else: ?>
              <?php foreach ($syllabus_patterns as $pat): ?>
                <?php
                  $pid = (int)$pat['id'];
                  $checked = !empty($school_patterns[$pid]);
                  $patClasses = $pattern_classes_by_pattern[$pid] ?? [];
                ?>
                <div class="col-md-4">
                  <div class="form-check">
                    <input class="form-check-input" type="checkbox"
                           name="pattern_ids[]"
                           value="<?php echo $pid; ?>"
                           id="pmSchoolPattern_<?php echo $pid; ?>"
                           <?php echo $checked ? 'checked' : ''; ?>>
                    <label class="form-check-label w-100" for="pmSchoolPattern_<?php echo $pid; ?>">
                      <div class="d-flex flex-column">
                        <div>
                          <?php echo e((string)$pat['name']); ?>
                          <?php if (!empty($pat['board']) || !empty($pat['year'])): ?>
                            <span class="text-muted small">
                              (<?php echo e(trim(((string)($pat['board'] ?? '')) . ' ' . ((string)($pat['year'] ?? '')))); ?>)
                            </span>
                          <?php endif; ?>
                        </div>
                        <?php if (!empty($patClasses)): ?>
                          <div class="mt-1 d-flex flex-wrap gap-1">
                            <?php foreach ($patClasses as $cinfo): ?>
                              <?php $cname = (string)($cinfo['class_name'] ?? ''); ?>
                              <span class="badge bg-primary-subtle text-primary border border-primary-subtle small">
                                <?php echo e($cname); ?>
                              </span>
                            <?php endforeach; ?>
                          </div>
                        <?php else: ?>
                          <div class="mt-1 text-muted small">
                            No classes linked to this pattern yet.
                          </div>
                        <?php endif; ?>
                      </div>
                    </label>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
          <?php if (!empty($syllabus_patterns)): ?>
          <div class="mt-3">
            <button type="submit" class="btn btn-sm btn-primary">
              <i class="fa-solid fa-save me-1"></i>Save School Patterns
            </button>
          </div>
          <?php endif; ?>
        </form>
      </div>
    </div>

    <div class="row g-3">
      <div class="col-12">
        <div class="row g-3">
          <!-- Left: Quick Add (Classes & Subjects) -->
          <div class="col-lg-6">
            <div class="card pm-card h-100">
              <div class="card-body">
                <div class="fw-bold mb-3">Quick Add</div>
                <form method="post" class="pm-ajax-post mb-3">
                  <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                  <input type="hidden" name="action" value="add_global_class">
                  <div class="mb-2">
                    <label class="form-label small fw-semibold">Syllabus Pattern <span class="text-danger">*</span></label>
                    <select class="form-select" name="pattern_id" required>
                      <option value="">Select Pattern</option>
                      <?php foreach ($syllabus_patterns as $pat): ?>
                        <option value="<?php echo (int)$pat['id']; ?>" <?php echo ((int)$pat['id'] === $selected_pattern_id) ? 'selected' : ''; ?>>
                          <?php echo e((string)$pat['name']); ?>
                          <?php if (!empty($pat['board']) || !empty($pat['year'])): ?>
                            (<?php echo e(trim(((string)($pat['board'] ?? '')) . ' ' . ((string)($pat['year'] ?? '')))); ?>)
                          <?php endif; ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <label class="form-label">Add Class</label>
                  <div class="d-flex gap-2">
                    <input class="form-control" name="class_name" placeholder="e.g., Class 9" required>
                    <button class="btn btn-outline-primary">Add</button>
                  </div>
                </form>
                <div class="card border-primary-subtle">
                  <div class="card-body">
                    <div class="fw-bold mb-3">
                      <i class="fa-solid fa-plus-circle me-2 text-primary"></i>Add Subject(s)
                    </div>
                    <form method="post" class="pm-ajax-post" id="pmAddSubjectForm">
                      <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                      <input type="hidden" name="action" value="add_global_subject">
                      <div class="mb-2">
                        <label class="form-label small fw-semibold">Syllabus Pattern <span class="text-danger">*</span></label>
                        <select class="form-select" name="pattern_id" required>
                          <option value="">Select Pattern</option>
                          <?php foreach ($syllabus_patterns as $pat): ?>
                            <option value="<?php echo (int)$pat['id']; ?>" <?php echo ((int)$pat['id'] === $selected_pattern_id) ? 'selected' : ''; ?>>
                              <?php echo e((string)$pat['name']); ?>
                              <?php if (!empty($pat['board']) || !empty($pat['year'])): ?>
                                (<?php echo e(trim(((string)($pat['board'] ?? '')) . ' ' . ((string)($pat['year'] ?? '')))); ?>)
                              <?php endif; ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="mb-2">
                        <label class="form-label small fw-semibold">Class <span class="text-danger">*</span></label>
                        <select class="form-select" name="global_class_id" required>
                          <option value="">Select Class</option>
                          <?php foreach ($global_classes as $gc): ?>
                            <option value="<?php echo (int)$gc['id']; ?>"><?php echo e((string)$gc['class_name']); ?></option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="mb-2">
                        <label class="form-label small fw-semibold">Publisher <span class="text-danger">*</span></label>
                        <select class="form-select" name="publisher_id" id="pmPubGlobalSubject" required>
                          <option value="">Select Publisher</option>
                          <?php foreach ($publishers as $p): ?>
                            <option value="<?php echo (int)$p['id']; ?>"><?php echo e((string)$p['name']); ?></option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="mb-2">
                        <label class="form-label small fw-semibold">Series <span class="text-danger">*</span></label>
                        <select class="form-select" name="series_id" id="pmSerGlobalSubject" required disabled>
                          <option value="">Select Series</option>
                          <?php foreach ($series as $se): ?>
                            <option value="<?php echo (int)$se['id']; ?>" data-publisher="<?php echo (int)$se['publisher_id']; ?>">
                              <?php echo e((string)$se['name']); ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-semibold">Subject Name(s) <span class="text-danger">*</span> (One per line or comma-separated)</label>
                        <textarea class="form-control" name="subject_name" id="pmGlobalSubjectName" rows="3" 
                                  placeholder="Enter subject name(s)&#10;Example:&#10;Mathematics&#10;Science&#10;English&#10;&#10;Or: Mathematics, Science, English" 
                                  required disabled></textarea>
                        <div class="form-text">You can add multiple subjects at once. Each line or comma-separated value will create a separate subject.</div>
                      </div>
                      <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary flex-fill"><i class="fa-solid fa-plus me-2"></i>Add Subject(s)</button>
                        <button type="button" class="btn btn-outline-secondary" onclick="pmClearSubjectForm()"><i class="fa-solid fa-eraser me-2"></i>Clear</button>
                      </div>
                    </form>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <!-- Right: Publishers & Series -->
          <div class="col-lg-6">
            <div class="card pm-card h-100">
              <div class="card-body">
                <div class="fw-bold mb-3">Publishers & Series (Super Admin)</div>
                <form method="post" class="pm-ajax-post mb-3">
                  <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                  <input type="hidden" name="action" value="add_publisher">
                  <label class="form-label">Add Publisher</label>
                  <div class="d-flex gap-2">
                    <input class="form-control" name="publisher_name" placeholder="Publisher name" required>
                    <button class="btn btn-outline-primary">Add</button>
                  </div>
                </form>
                <form method="post" class="pm-ajax-post">
                  <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                  <input type="hidden" name="action" value="add_series">
                  <label class="form-label">Add Series</label>
                  <div class="row g-2">
                    <div class="col-12">
                      <select class="form-select" name="publisher_id" required>
                        <option value="">Select Publisher</option>
                        <?php foreach ($publishers as $p): ?>
                          <option value="<?php echo (int)$p['id']; ?>"><?php echo e((string)$p['name']); ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="col-12">
                      <input class="form-control" name="series_name" placeholder="Series name" required>
                    </div>
                    <div class="col-12">
                      <button class="btn btn-outline-primary w-100">Add Series</button>
                    </div>
                  </div>
                </form>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  <?php else: ?>
    <!-- School Admin View -->
    <div class="card pm-card">
      <div class="card-body">
        <h2 class="h5 fw-bold mb-2">Your Assigned Structure</h2>
        <div class="text-muted mb-3">View the classes and their assigned subjects for your school.</div>

        <?php if (!empty($school_assigned_patterns)): ?>
          <div class="mb-3">
            <div class="fw-semibold mb-1">Your Syllabus Patterns</div>
            <div class="d-flex flex-wrap gap-2">
              <?php foreach ($school_assigned_patterns as $pat): ?>
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-3 py-2">
                  <i class="fa-solid fa-layer-group me-1"></i><?php echo e((string)$pat['name']); ?>
                  <?php if (!empty($pat['board']) || !empty($pat['year'])): ?>
                    <span class="text-muted small ms-1">
                      (<?php echo e(trim(((string)($pat['board'] ?? '')) . ' ' . ((string)($pat['year'] ?? '')))); ?>)
                    </span>
                  <?php endif; ?>
                </span>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>

        <?php if (empty($school_classes_with_subjects)): ?>
          <div class="text-center py-5 px-3">
            <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-light text-muted mb-3" style="width: 64px; height: 64px;">
              <i class="fa-solid fa-layer-group fa-lg"></i>
            </div>
            <p class="text-muted mb-1 fw-semibold">No classes assigned yet</p>
            <p class="text-muted small mb-0" style="max-width: 320px; margin-left: auto !important; margin-right: auto !important;">Add classes and assign subjects from the options above to see your structure here.</p>
          </div>
        <?php else: ?>
          <div class="d-flex flex-column gap-3">
            <?php foreach ($school_classes_with_subjects as $cls): ?>
              <div class="border rounded p-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                  <h3 class="h6 fw-bold mb-0"><?php echo e((string)$cls['class_name']); ?></h3>
                  <span class="badge bg-<?php echo ((string)$cls['status'] === 'active') ? 'success' : 'secondary'; ?>-subtle text-<?php echo ((string)$cls['status'] === 'active') ? 'success' : 'secondary'; ?>">
                    <?php echo e((string)$cls['status']); ?>
                  </span>
                </div>
                <?php if (empty($cls['subjects'])): ?>
                  <div class="text-muted small">No subjects assigned to this class yet.</div>
                <?php else: ?>
                  <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($cls['subjects'] as $sub): ?>
                      <?php
                        $pname = (string)($sub['publisher_name'] ?? '');
                        $sname = (string)($sub['series_name'] ?? '');
                        $label = (string)$sub['subject_name'];
                        if ($pname !== '' || $sname !== '') {
                          $label .= ' (' . $pname . ', ' . $sname . ')';
                        }
                        $isActive = isset($sub['status']) ? ((string)$sub['status'] === 'active') : true;
                      ?>
                      <span class="badge px-3 py-2 bg-<?php echo $isActive ? 'success' : 'secondary'; ?> text-white">
                        <i class="fa-solid fa-check me-1"></i><?php echo e($label); ?>
                      </span>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
</section>

<!-- Assign Subjects Modal (Super Admin) -->
<?php if ($role === 'super_admin'): ?>
<div class="modal fade" id="pmAssignSubjectsModal" tabindex="-1" aria-labelledby="pmAssignSubjectsModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="pmAssignSubjectsModalLabel">Assign Subjects</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body" style="max-height: 70vh; overflow-y: auto;">
        <!-- Loading State -->
        <div id="pmModalLoading" class="text-center py-5" style="display: none;">
          <div class="spinner-border text-primary mb-3" role="status">
            <span class="visually-hidden">Loading...</span>
          </div>
          <p class="text-muted">Loading subjects...</p>
        </div>
        
        <!-- Content (hidden while loading) -->
        <div id="pmModalContent">
          <div class="mb-3">
            <label class="form-label fw-semibold mb-2">Filter by Series</label>
            <div class="d-flex flex-wrap gap-2 mb-2" id="pmSeriesFilterButtons">
              <button type="button" class="btn btn-sm btn-primary pm-series-filter" data-series="" onclick="pmFilterBySeries('')">
                <i class="fa-solid fa-list me-1"></i>All Series
              </button>
              <!-- Populated by JavaScript -->
            </div>
            <div class="form-text small">Click a series to filter subjects. Click "All Series" to show all.</div>
          </div>

          <div class="mb-3">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="pmSelectAllSubjects" onchange="pmToggleAllSubjects(this)">
              <label class="form-check-label fw-semibold" for="pmSelectAllSubjects">Select All</label>
            </div>
          </div>

          <form id="pmAssignSubjectsForm" method="post" class="pm-ajax-post">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="action" value="save_school_global_assignments">
            <input type="hidden" name="target_school_id" value="<?php echo (int)$target_school_id; ?>">
            <input type="hidden" name="global_class_id" id="pmModalGlobalClassId" value="">

            <div class="table-responsive">
              <table class="table table-sm align-middle">
                <thead>
                  <tr>
                    <th style="width: 40px;"></th>
                    <th>Subject</th>
                    <th>Publisher</th>
                    <th>Series</th>
                  </tr>
                </thead>
                <tbody id="pmSubjectsTableBody">
                  <!-- Populated by JavaScript -->
                </tbody>
              </table>
            </div>
          </form>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" onclick="pmSaveSubjectAssignments()">
          <i class="fa-solid fa-floppy-disk me-2"></i>Save Assignment
        </button>
      </div>
    </div>
  </div>
</div>

<script>
// Pattern change handler (Super Admin)
<?php if ($role === 'super_admin'): ?>
function pmChangePattern(patternId) {
  const params = new URLSearchParams();
  const schoolSelect = document.getElementById('pmTargetSchoolSelect');
  if (schoolSelect && schoolSelect.value) {
    params.set('target_school_id', schoolSelect.value);
  }
  if (patternId) {
    params.set('pattern_id', patternId);
  }

  if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
    window.PM_APP_NAV.loadPage('classes_subjects_demo', true, params.toString());
  } else if (window.loadPage) {
    window.loadPage('classes_subjects_demo' + (params.toString() ? '?' + params.toString() : ''));
  } else {
    const url = new URL(window.location.href);
    url.search = params.toString();
    window.location.href = url.toString();
  }
}

// Data for modal and Quick Add (Super Admin only)
window.PM_CLASS_SUBJECTS_DATA = {
  globalClasses: <?php echo json_encode($global_classes ?? [], JSON_UNESCAPED_SLASHES); ?>,
  globalSubjects: <?php echo json_encode($global_subjects ?? [], JSON_UNESCAPED_SLASHES); ?>,
  publishers: <?php echo json_encode($publishers ?? [], JSON_UNESCAPED_SLASHES); ?>,
  series: <?php echo json_encode($series ?? [], JSON_UNESCAPED_SLASHES); ?>,
  globalLinks: <?php echo json_encode($global_links ?? [], JSON_UNESCAPED_SLASHES); ?>,
  classAssignedSubjects: <?php echo json_encode($class_assigned_subjects_map ?? [], JSON_UNESCAPED_SLASHES); ?>
};
window.PM_PATTERN_CLASSES = <?php echo json_encode($pattern_classes_by_pattern ?? [], JSON_UNESCAPED_SLASHES); ?>;

// Debug: Log if subjects are loaded
if (window.console && window.console.log) {
  console.log('PM_CLASS_SUBJECTS_DATA loaded:', {
    subjectsCount: window.PM_CLASS_SUBJECTS_DATA.globalSubjects.length,
    classesCount: window.PM_CLASS_SUBJECTS_DATA.globalClasses.length
  });
}

// Handle school selection change (Super Admin) - reload page content
(function() {
  function initSchoolSelect() {
    const schoolSelect = document.getElementById('pmTargetSchoolSelect');
    if (!schoolSelect) return;
    
    // Remove any existing listeners by cloning the element
    const newSelect = schoolSelect.cloneNode(true);
    schoolSelect.parentNode.replaceChild(newSelect, schoolSelect);
    
    newSelect.addEventListener('change', function() {
      const schoolId = this.value;
      if (!schoolId) return;
      
      // Reload page content with new school ID via SPA navigation
      const params = new URLSearchParams();
      params.set('target_school_id', schoolId);
      
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        window.PM_APP_NAV.loadPage('classes_subjects_demo', true, params.toString());
      } else if (window.loadPage) {
        window.loadPage('classes_subjects_demo?' + params.toString());
      } else {
        // Fallback: full page reload
        const url = new URL(window.location.href);
        url.searchParams.set('target_school_id', schoolId);
        window.location.href = url.toString();
      }
    });
  }
  
  // Initialize on DOM ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSchoolSelect);
  } else {
    initSchoolSelect();
  }
  
  // Re-initialize after SPA content loads
  document.addEventListener('pm:contentLoaded', initSchoolSelect);
})();

// Quick Add: filter class list in "Add Subject(s)" by selected pattern
function pmInitQuickAddPatternFilters() {
  const form = document.getElementById('pmAddSubjectForm');
  if (!form || !window.PM_PATTERN_CLASSES || !window.PM_CLASS_SUBJECTS_DATA) return;

  const patternSelect = form.querySelector('select[name="pattern_id"]');
  const classSelect = form.querySelector('select[name="global_class_id"]');
  if (!patternSelect || !classSelect) return;

  const allClasses = window.PM_CLASS_SUBJECTS_DATA.globalClasses || [];

  function rebuildClassOptions() {
    const pid = parseInt(patternSelect.value || '0', 10);
    let classes = [];

    if (pid > 0 && window.PM_PATTERN_CLASSES[pid]) {
      classes = window.PM_PATTERN_CLASSES[pid];
    } else {
      classes = allClasses;
    }

    const current = classSelect.value;
    classSelect.innerHTML = '<option value=\"\">Select Class</option>';
    classes.forEach(function(c) {
      const id = parseInt(c.id || c.global_class_id || 0, 10);
      const name = c.class_name || c.name || '';
      if (!id || !name) return;
      const opt = document.createElement('option');
      opt.value = String(id);
      opt.textContent = name;
      if (String(id) === String(current)) {
        opt.selected = true;
      }
      classSelect.appendChild(opt);
    });
  }

  patternSelect.addEventListener('change', rebuildClassOptions);
  // Initial population
  rebuildClassOptions();
}

document.addEventListener('DOMContentLoaded', pmInitQuickAddPatternFilters);
document.addEventListener('pm:contentLoaded', pmInitQuickAddPatternFilters);

// Function to load subjects for modal (can be called before modal opens)
function pmLoadSubjectsForModal(globalClassId, className) {
  // Show loading state immediately
  const loadingEl = document.getElementById('pmModalLoading');
  const contentEl = document.getElementById('pmModalContent');
  if (loadingEl) loadingEl.style.display = 'block';
  if (contentEl) contentEl.style.display = 'none';
  
  // Set modal title and class ID
  document.getElementById('pmModalGlobalClassId').value = globalClassId;
  document.getElementById('pmAssignSubjectsModalLabel').textContent = 'Assign Subjects - ' + className;
  
  // Load subjects data
  loadSubjectsIntoModal(globalClassId);
}

function loadSubjectsIntoModal(globalClassId) {
  // Check if data is available
  if (!window.PM_CLASS_SUBJECTS_DATA) {
    console.error('PM_CLASS_SUBJECTS_DATA not available. Reloading page...');
    const loadingEl = document.getElementById('pmModalLoading');
    const contentEl = document.getElementById('pmModalContent');
    if (loadingEl) {
      loadingEl.innerHTML = '<div class="alert alert-warning"><i class="fa-solid fa-exclamation-triangle me-2"></i>Data not loaded. Please refresh the page.</div>';
    }
    return;
  }
  
  // Show ALL global subjects (not just linked ones) - new workflow: create subjects first, then assign
  const fullSubjects = [];
  const subjectsData = window.PM_CLASS_SUBJECTS_DATA.globalSubjects || [];
  const publishersData = window.PM_CLASS_SUBJECTS_DATA.publishers || [];
  const seriesData = window.PM_CLASS_SUBJECTS_DATA.series || [];
  
  if (window.console && window.console.log) {
    console.log('Loading subjects for modal:', {
      totalSubjects: subjectsData.length,
      globalClassId: globalClassId,
      hasData: !!window.PM_CLASS_SUBJECTS_DATA
    });
  }
  
  // If no subjects data, show message
  if (subjectsData.length === 0) {
    const loadingEl = document.getElementById('pmModalLoading');
    const contentEl = document.getElementById('pmModalContent');
    if (loadingEl) {
      loadingEl.innerHTML = '<div class="alert alert-info"><i class="fa-solid fa-info-circle me-2"></i>No subjects found. Please create subjects first in "Classes & Subjects" page.</div>';
    }
    if (contentEl) contentEl.style.display = 'none';
    return;
  }
  
  subjectsData.forEach(function(gs) {
    // Use publisher_name and series_name if already in data, otherwise look them up
    let pubName = gs.publisher_name || '';
    let serName = gs.series_name || '';
    
    if (!pubName && gs.publisher_id) {
      const pub = publishersData.find(function(p) {
        return parseInt(p.id) === parseInt(gs.publisher_id);
      });
      pubName = pub ? pub.name : '';
    }
    
    if (!serName && gs.series_id) {
      const ser = seriesData.find(function(s) {
        return parseInt(s.id) === parseInt(gs.series_id);
      });
      serName = ser ? ser.name : '';
    }
    
    fullSubjects.push({
      id: parseInt(gs.id),
      subject_name: gs.subject_name || '',
      publisher_name: pubName,
      series_name: serName,
      publisher_id: parseInt(gs.publisher_id || 0),
      series_id: parseInt(gs.series_id || 0)
    });
  });
  
  if (window.console && window.console.log) {
    console.log('Processed subjects:', fullSubjects.length);
  }
  
  // Store for filtering
  window.PM_CURRENT_SUBJECTS = fullSubjects;
  window.PM_CURRENT_GLOBAL_CLASS_ID = globalClassId;
  window.PM_CURRENT_FILTER_SERIES = ''; // Start with "All Series"
  
  // Get currently assigned subjects for this class
  const assigned = window.PM_CLASS_SUBJECTS_DATA.classAssignedSubjects[globalClassId] || {};
  window.PM_CURRENT_ASSIGNED = assigned;
  
  // Populate UI
  try {
    if (typeof populateSeriesFilterButtons === 'function') {
      populateSeriesFilterButtons();
    } else {
      console.error('populateSeriesFilterButtons is not defined');
    }
    if (typeof pmRenderSubjectsTable === 'function') {
      pmRenderSubjectsTable();
    } else {
      console.error('pmRenderSubjectsTable is not defined');
    }
    
    // Hide loading, show content
    const loadingEl = document.getElementById('pmModalLoading');
    const contentEl = document.getElementById('pmModalContent');
    if (loadingEl) loadingEl.style.display = 'none';
    if (contentEl) contentEl.style.display = 'block';
    
    // Set "All Series" as active initially
    const allBtn = document.querySelector('.pm-series-filter[data-series=""]');
    if (allBtn) {
      allBtn.classList.add('active', 'btn-primary');
      allBtn.classList.remove('btn-outline-primary');
    }
  } catch (err) {
    console.error('Error populating modal:', err);
    const loadingEl = document.getElementById('pmModalLoading');
    const contentEl = document.getElementById('pmModalContent');
    if (loadingEl) {
      loadingEl.innerHTML = '<div class="alert alert-danger"><i class="fa-solid fa-exclamation-circle me-2"></i>Error loading subjects. Please try again.</div>';
    }
    if (contentEl) contentEl.style.display = 'none';
  }
}

// Populate series filter buttons (must be global for loadSubjectsIntoModal)
function populateSeriesFilterButtons() {
  const container = document.getElementById('pmSeriesFilterButtons');
  if (!container) return;
  
  // Get unique series from current subjects
  const uniqueSeries = {};
  if (window.PM_CURRENT_SUBJECTS) {
    window.PM_CURRENT_SUBJECTS.forEach(function(subj) {
      if (subj.series_name && subj.series_name.trim() !== '') {
        uniqueSeries[subj.series_name] = subj.series_name;
      }
    });
  }
  
  const seriesList = Object.keys(uniqueSeries).sort();
  
  // Keep "All Series" button, add series buttons
  const allBtn = container.querySelector('button[data-series=""]');
  container.innerHTML = '';
  if (allBtn) container.appendChild(allBtn);
  
  seriesList.forEach(function(seriesName) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn btn-sm btn-outline-primary pm-series-filter';
    btn.setAttribute('data-series', seriesName);
    btn.textContent = seriesName;
    btn.onclick = function() { pmFilterBySeries(seriesName); };
    container.appendChild(btn);
  });
}

// Populate modal when opened (fallback for direct modal trigger)
document.addEventListener('DOMContentLoaded', function() {
  const modal = document.getElementById('pmAssignSubjectsModal');
  if (!modal) return;
  
  modal.addEventListener('show.bs.modal', function(e) {
    const btn = e.relatedTarget;
    const globalClassId = parseInt(btn.getAttribute('data-global-class-id') || '0');
    const className = btn.getAttribute('data-class-name') || '';
    
    // Always reload subjects when modal opens (ensures fresh data)
    pmLoadSubjectsForModal(globalClassId, className);
  });
  
  // Clear filters on close and reset loading state
  modal.addEventListener('hidden.bs.modal', function() {
    window.PM_CURRENT_FILTER_SERIES = '';
    document.querySelectorAll('.pm-series-filter').forEach(function(btn) {
      btn.classList.remove('active');
      if (btn.getAttribute('data-series') === '') {
        btn.classList.add('btn-primary');
        btn.classList.remove('btn-outline-primary');
      } else {
        btn.classList.add('btn-outline-primary');
        btn.classList.remove('btn-primary');
      }
    });
    document.getElementById('pmSelectAllSubjects').checked = false;
    
    // Reset loading state - restore original loading HTML
    const loadingEl = document.getElementById('pmModalLoading');
    const contentEl = document.getElementById('pmModalContent');
    if (loadingEl) {
      loadingEl.innerHTML = '<div class="spinner-border text-primary mb-3" role="status"><span class="visually-hidden">Loading...</span></div><p class="text-muted">Loading subjects...</p>';
      loadingEl.style.display = 'none';
    }
    if (contentEl) contentEl.style.display = 'block';
  });
});

function pmRenderSubjectsTable() {
  const tbody = document.getElementById('pmSubjectsTableBody');
  if (!tbody || !window.PM_CURRENT_SUBJECTS) return;
  
  tbody.innerHTML = '';
  
  window.PM_CURRENT_SUBJECTS.forEach(function(subj) {
    const isAssigned = window.PM_CURRENT_ASSIGNED[subj.id] || false;
    const row = document.createElement('tr');
    row.className = 'pm-subject-row';
    row.setAttribute('data-series', (subj.series_name || '').toLowerCase());
    row.setAttribute('data-publisher', (subj.publisher_name || '').toLowerCase());
    row.innerHTML = `
      <td>
        <input class="form-check-input pm-subject-check" type="checkbox" 
               name="global_subject_ids[]" value="${subj.id}" 
               id="pm_subj_${subj.id}" ${isAssigned ? 'checked' : ''}>
      </td>
      <td><label class="form-check-label" for="pm_subj_${subj.id}">${escapeHtml(subj.subject_name)}</label></td>
      <td>${escapeHtml(subj.publisher_name || '')}</td>
      <td>${escapeHtml(subj.series_name || '')}</td>
    `;
    tbody.appendChild(row);
  });
  
  pmUpdateSelectAllState();
}

function pmFilterBySeries(seriesName) {
  window.PM_CURRENT_FILTER_SERIES = seriesName || '';
  const filter = (seriesName || '').toLowerCase();
  const rows = document.querySelectorAll('#pmSubjectsTableBody .pm-subject-row');
  
  rows.forEach(function(row) {
    const series = row.getAttribute('data-series') || '';
    const show = !filter || series === filter;
    row.style.display = show ? '' : 'none';
  });
  
  // Update button states
  document.querySelectorAll('.pm-series-filter').forEach(function(btn) {
    const btnSeries = btn.getAttribute('data-series') || '';
    if (btnSeries === seriesName) {
      btn.classList.add('active', 'btn-primary');
      btn.classList.remove('btn-outline-primary');
    } else {
      btn.classList.remove('active', 'btn-primary');
      btn.classList.add('btn-outline-primary');
    }
  });
  
  pmUpdateSelectAllState();
}

function pmFilterSubjects() {
  // Legacy function - redirect to new filter
  pmFilterBySeries(window.PM_CURRENT_FILTER_SERIES || '');
}

function pmToggleAllSubjects(checkbox) {
  const visibleRows = document.querySelectorAll('#pmSubjectsTableBody .pm-subject-row:not([style*="display: none"])');
  visibleRows.forEach(function(row) {
    const cb = row.querySelector('.pm-subject-check');
    if (cb) cb.checked = checkbox.checked;
  });
}

function pmUpdateSelectAllState() {
  const visibleRows = document.querySelectorAll('#pmSubjectsTableBody .pm-subject-row:not([style*="display: none"])');
  const checkedVisible = document.querySelectorAll('#pmSubjectsTableBody .pm-subject-row:not([style*="display: none"]) .pm-subject-check:checked');
  const selectAll = document.getElementById('pmSelectAllSubjects');
  if (selectAll && visibleRows.length > 0) {
    selectAll.checked = checkedVisible.length === visibleRows.length;
  }
}

// Update select all when individual checkboxes change
document.addEventListener('change', function(e) {
  if (e.target.classList.contains('pm-subject-check')) {
    pmUpdateSelectAllState();
  }
});

function pmSaveSubjectAssignments() {
  const form = document.getElementById('pmAssignSubjectsForm');
  const saveBtn = document.querySelector('#pmAssignSubjectsModal .btn-primary[onclick="pmSaveSubjectAssignments()"]');
  if (!form) return;
  
  // Disable button and show loading
  if (saveBtn) {
    saveBtn.disabled = true;
    const originalText = saveBtn.innerHTML;
    saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Saving...';
    
    // Re-enable after 5 seconds as fallback
    setTimeout(function() {
      if (saveBtn.disabled) {
        saveBtn.disabled = false;
        saveBtn.innerHTML = originalText;
      }
    }, 5000);
  }
  
  const formData = new FormData(form);
  const base = (window.PM_APP && window.PM_APP.base) ? String(window.PM_APP.base).replace(/\/$/, '') : '';
  const url = (base ? base + '/' : '') + 'app/content?page=classes_subjects_demo';
  
  fetch(url, {
    method: 'POST',
    body: formData
  })
  .then(res => {
    if (!res.ok) {
      throw new Error('Network response was not ok');
    }
    return res.text();
  })
  .then(html => {
    // Close modal first
    const modalEl = document.getElementById('pmAssignSubjectsModal');
    if (modalEl) {
      const modal = bootstrap.Modal.getInstance(modalEl);
      if (modal) modal.hide();
    }
    
    // Show success message
    const successMsg = document.createElement('div');
    successMsg.className = 'alert alert-success alert-dismissible fade show position-fixed top-0 start-50 translate-middle-x mt-3';
    successMsg.style.zIndex = '9999';
    successMsg.innerHTML = '<i class="fa-solid fa-check-circle me-2"></i>Subjects assigned successfully!<button type="button" class="btn-close" data-bs-dismiss="alert"></button>';
    document.body.appendChild(successMsg);
    
    // Remove message after 3 seconds
    setTimeout(function() {
      successMsg.remove();
    }, 3000);
    
    // Reload the page content with current school ID
    const schoolSelect = document.getElementById('pmTargetSchoolSelect');
    const schoolId = schoolSelect ? schoolSelect.value : '';
    const params = new URLSearchParams();
    if (schoolId) params.set('target_school_id', schoolId);
    
    if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
      window.PM_APP_NAV.loadPage('classes_subjects_demo', true, params.toString());
    } else if (window.loadPage) {
      window.loadPage('classes_subjects_demo' + (params.toString() ? '?' + params.toString() : ''));
    } else {
      location.reload();
    }
  })
  .catch(err => {
    console.error('Error:', err);
    
    // Re-enable button
    if (saveBtn) {
      saveBtn.disabled = false;
      saveBtn.innerHTML = '<i class="fa-solid fa-floppy-disk me-2"></i>Save Assignment';
    }
    
    // Show error message
    const errorMsg = document.createElement('div');
    errorMsg.className = 'alert alert-danger alert-dismissible fade show position-fixed top-0 start-50 translate-middle-x mt-3';
    errorMsg.style.zIndex = '9999';
    errorMsg.innerHTML = '<i class="fa-solid fa-exclamation-circle me-2"></i>Failed to save assignments. Please try again.<button type="button" class="btn-close" data-bs-dismiss="alert"></button>';
    document.body.appendChild(errorMsg);
    
    // Remove message after 5 seconds
    setTimeout(function() {
      errorMsg.remove();
    }, 5000);
  });
}

function escapeHtml(text) {
  const div = document.createElement('div');
  div.textContent = text;
  return div.innerHTML;
}

// Remember last selected Publisher/Series for Add Subject form
// and dynamically filter/enable Series + Subject inputs (Super Admin)
document.addEventListener('DOMContentLoaded', function() {
  const pubSel = document.getElementById('pmPubGlobalSubject');
  const serSel = document.getElementById('pmSerGlobalSubject');
  const subjInput = document.getElementById('pmGlobalSubjectName');
  const addForm = document.getElementById('pmAddSubjectForm');
  
  if (!pubSel || !serSel || !subjInput || !addForm) return;
  
  function filterSeriesByPublisher(publisherId) {
    const options = serSel.querySelectorAll('option[data-publisher]');
    options.forEach(function(opt) {
      const matches = !publisherId || String(opt.getAttribute('data-publisher')) === String(publisherId);
      opt.style.display = matches ? '' : 'none';
    });
  }
  
  function handlePublisherChange() {
    const pubId = pubSel.value;
    
    // Reset series + subjects when publisher changes
    serSel.value = '';
    subjInput.value = '';
    subjInput.disabled = true;
    
    if (!pubId) {
      serSel.disabled = true;
      filterSeriesByPublisher(null);
      return;
    }
    
    // Enable and filter series for this publisher
    serSel.disabled = false;
    filterSeriesByPublisher(pubId);
    
    try {
      localStorage.setItem('pm_last_publisher', pubId);
    } catch (e) {}
  }
  
  function handleSeriesChange() {
    const hasSeries = !!serSel.value;
    subjInput.disabled = !hasSeries;
    
    if (hasSeries) {
      try {
        localStorage.setItem('pm_last_series', serSel.value);
      } catch (e) {}
    }
  }
  
  // Initial state: keep series/subject disabled until a selection is made
  serSel.disabled = !pubSel.value;
  subjInput.disabled = !serSel.value;
  if (pubSel.value) {
    filterSeriesByPublisher(pubSel.value);
  }
  
  pubSel.addEventListener('change', handlePublisherChange);
  serSel.addEventListener('change', handleSeriesChange);
  
  // Restore last selected publisher/series from localStorage (will trigger handlers)
  try {
    const lastPub = localStorage.getItem('pm_last_publisher');
    const lastSer = localStorage.getItem('pm_last_series');
    if (lastPub && pubSel.querySelector('option[value="' + lastPub + '"]')) {
      pubSel.value = lastPub;
      handlePublisherChange();
    }
    if (lastSer && serSel.querySelector('option[value="' + lastSer + '"]')) {
      serSel.value = lastSer;
      handleSeriesChange();
    }
  } catch (e) {}
  
  // After successful form submission, keep publisher/series, only clear subject name
  addForm.addEventListener('submit', function(e) {
    // Form will submit via AJAX, so we'll handle this in the success callback
    const form = this;
    const originalSubmit = form.onsubmit;
    
    // Intercept via pm-ajax-post handler (it's already set up)
    // We'll add a custom handler after page reload
  });
  
  // After AJAX success, restore publisher/series and clear only subject name
  document.addEventListener('pm:contentLoaded', function() {
    const pubSel2 = document.getElementById('pmPubGlobalSubject');
    const serSel2 = document.getElementById('pmSerGlobalSubject');
    const subjInput2 = document.getElementById('pmGlobalSubjectName');
    
    if (pubSel2 && serSel2 && subjInput2) {
      try {
        const lastPub = localStorage.getItem('pm_last_publisher');
        const lastSer = localStorage.getItem('pm_last_series');
        if (lastPub && pubSel2.querySelector('option[value="' + lastPub + '"]')) {
          pubSel2.value = lastPub;
          pubSel2.dispatchEvent(new Event('change'));
        }
        if (lastSer && serSel2.querySelector('option[value="' + lastSer + '"]')) {
          setTimeout(function() {
            serSel2.value = lastSer;
            serSel2.dispatchEvent(new Event('change'));
          }, 100);
        }
        // Clear subject name only
        subjInput2.value = '';
      } catch (e) {}
    }
  });
});

// Clear form function
function pmClearSubjectForm() {
  const pubSel = document.getElementById('pmPubGlobalSubject');
  const serSel = document.getElementById('pmSerGlobalSubject');
  const subjInput = document.getElementById('pmGlobalSubjectName');
  
  if (pubSel) pubSel.value = '';
  if (serSel) {
    serSel.value = '';
    serSel.disabled = true;
  }
  if (subjInput) {
    subjInput.value = '';
    subjInput.disabled = true;
  }
  
  try {
    localStorage.removeItem('pm_last_publisher');
    localStorage.removeItem('pm_last_series');
  } catch (e) {}
}

// Save class assignment when checkbox is toggled
function pmSaveClassAssignment(checkbox, globalClassId) {
  const form = document.getElementById('pmClassForm_' + globalClassId);
  if (!form) return;
  
  // Show loading on checkbox
  checkbox.disabled = true;
  const isChecked = checkbox.checked;
  
  // Update button visibility immediately (optimistic update)
  const row = checkbox.closest('tr');
  if (row) {
    const btnWrapper = row.querySelector('.pm-assign-subjects-btn-wrapper[data-global-class-id="' + globalClassId + '"]');
    const msgWrapper = row.querySelector('.pm-assign-class-first');
    if (btnWrapper) btnWrapper.style.display = isChecked ? 'block' : 'none';
    if (msgWrapper) msgWrapper.style.display = isChecked ? 'none' : 'block';
  }
  
  // Collect all checked class IDs
  const checkedClasses = [];
  document.querySelectorAll('.pm-class-checkbox:checked').forEach(function(cb) {
    checkedClasses.push(cb.value);
  });
  
  // Update form with all checked classes
  const formData = new FormData(form);
  formData.delete('global_class_ids[]');
  checkedClasses.forEach(function(id) {
    formData.append('global_class_ids[]', id);
  });
  
  const base = (window.PM_APP && window.PM_APP.base) ? String(window.PM_APP.base).replace(/\/$/, '') : '';
  const url = (base ? base + '/' : '') + 'app/content?page=classes_subjects_demo';
  const patternSelect = document.getElementById('pmPatternSelect');
  const patternId = patternSelect ? patternSelect.value : '';
  
  fetch(url, {
    method: 'POST',
    body: formData
  })
  .then(res => {
    if (!res.ok) {
      throw new Error('Network response was not ok: ' + res.status);
    }
    return res.text();
  })
  .then(html => {
    // Re-enable checkbox
    checkbox.disabled = false;
    
    // Reload the page content with current school ID and pattern ID
    const schoolSelect = document.getElementById('pmTargetSchoolSelect');
    const schoolId = schoolSelect ? schoolSelect.value : '';
    const params = new URLSearchParams();
    if (schoolId) params.set('target_school_id', schoolId);
    if (patternId) params.set('pattern_id', patternId);
    
    if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
      window.PM_APP_NAV.loadPage('classes_subjects_demo', true, params.toString());
    } else if (window.loadPage) {
      window.loadPage('classes_subjects_demo' + (params.toString() ? '?' + params.toString() : ''));
    } else {
      location.reload();
    }
  })
  .catch(err => {
    console.error('Error saving class assignment:', err);
    checkbox.checked = !checkbox.checked; // Revert on error
    checkbox.disabled = false;
    
    // Revert button visibility
    const row = checkbox.closest('tr');
    if (row) {
      const btnWrapper = row.querySelector('.pm-assign-subjects-btn-wrapper[data-global-class-id="' + globalClassId + '"]');
      const msgWrapper = row.querySelector('.pm-assign-class-first');
      if (btnWrapper) btnWrapper.style.display = checkbox.checked ? 'block' : 'none';
      if (msgWrapper) msgWrapper.style.display = checkbox.checked ? 'none' : 'block';
    }
    
    // Show error message
    const errorMsg = document.createElement('div');
    errorMsg.className = 'alert alert-danger alert-dismissible fade show position-fixed top-0 start-50 translate-middle-x mt-3';
    errorMsg.style.zIndex = '9999';
    errorMsg.innerHTML = '<i class="fa-solid fa-exclamation-circle me-2"></i>Failed to save class assignment. Please try again.<button type="button" class="btn-close" data-bs-dismiss="alert"></button>';
    document.body.appendChild(errorMsg);
    
    setTimeout(function() {
      errorMsg.remove();
    }, 5000);
  });
}
<?php endif; ?>
</script>

<?php endif; ?>


