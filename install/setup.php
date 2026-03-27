<?php
/**
 * install/setup.php
 * One-time installer:
 * - Creates initial super admin if not exists
 * - Creates a demo school + school_admin + a class/subject/chapter/questions (optional)
 *
 * SECURITY:
 * Delete the /install directory after running this once.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: text/html; charset=utf-8');

function ensure_user(string $name, string $username, string $password, string $role, ?int $school_id): void
{
    $stmt = db()->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
    $stmt->execute([$username]);
    if ($stmt->fetch()) {
        echo '<li>User <strong>' . e($username) . '</strong> already exists.</li>';
        return;
    }

    $hash = password_hash($password, PASSWORD_BCRYPT);
    $ins = db()->prepare("INSERT INTO users (name, username, password, role, school_id) VALUES (?,?,?,?,?)");
    $ins->execute([$name, $username, $hash, $role, $school_id]);
    echo '<li>Created user <strong>' . e($username) . '</strong> (role: ' . e($role) . ')</li>';
}

echo '<h1>PaperMaker Setup</h1>';
echo '<p>Import <code>sql/schema.sql</code> first, then run this page once.</p>';
echo '<ul>';

// 1) Super admin
ensure_user('Super Admin', 'superadmin', 'admin123', 'super_admin', null);

// 2) Optional demo tenant + data (skip if already exists)
$stmt = db()->prepare("SELECT id FROM schools WHERE school_name = ? LIMIT 1");
$stmt->execute(['Demo School']);
$school = $stmt->fetch();
if (!$school) {
    db()->prepare("INSERT INTO schools (school_name, logo, address) VALUES (?,?,?)")
        ->execute(['Demo School', null, 'Demo Address']);
    $school_id = (int)db()->lastInsertId();
    echo '<li>Created demo school <strong>Demo School</strong></li>';

    ensure_user('Demo Admin', 'demo_admin', 'admin123', 'school_admin', $school_id);
    ensure_user('Demo Teacher', 'demo_teacher', 'admin123', 'teacher', $school_id);

    // Demo class, subject, chapter, questions
    db()->prepare("INSERT INTO classes (school_id, class_name) VALUES (?,?)")->execute([$school_id, 'Class 10']);
    $class_id = (int)db()->lastInsertId();
    db()->prepare("INSERT INTO subjects (school_id, class_id, subject_name) VALUES (?,?,?)")->execute([$school_id, $class_id, 'Mathematics']);
    $subject_id = (int)db()->lastInsertId();
    db()->prepare("INSERT INTO syllabus (school_id, class_id, subject_id, chapter_title, chapter_no) VALUES (?,?,?,?,?)")
        ->execute([$school_id, $class_id, $subject_id, 'Algebra', 1]);
    $chapter_id = (int)db()->lastInsertId();

    $qIns = db()->prepare("INSERT INTO questions (school_id, subject_id, class_id, chapter_id, question_text, marks, difficulty, type) VALUES (?,?,?,?,?,?,?,?)");
    $qIns->execute([$school_id, $subject_id, $class_id, $chapter_id, 'Solve for x: 2x + 5 = 17', 2, 'easy', 'short']);
    $qIns->execute([$school_id, $subject_id, $class_id, $chapter_id, 'Factorize: x^2 - 9', 2, 'easy', 'short']);
    $qIns->execute([$school_id, $subject_id, $class_id, $chapter_id, 'Prove: (a+b)^2 = a^2 + 2ab + b^2', 5, 'medium', 'long']);
    $qIns->execute([$school_id, $subject_id, $class_id, $chapter_id, 'If y = 3x - 2, find y when x = 4.', 1, 'easy', 'short']);
    $qIns->execute([$school_id, $subject_id, $class_id, $chapter_id, 'Simplify: (x^2y)(3xy^2)', 2, 'medium', 'short']);
    echo '<li>Inserted demo class/subject/chapter/questions</li>';
} else {
    echo '<li>Demo School already exists. Skipping demo tenant creation.</li>';
}

echo '</ul>';
echo '<div style="margin-top:16px;padding:12px;border:1px solid #ddd;background:#fff">';
echo '<h3>Next steps</h3>';
echo '<ol>';
echo '<li>Login: <strong>superadmin</strong> / <strong>admin123</strong></li>';
echo '<li>Demo Teacher login: <strong>demo_teacher</strong> / <strong>admin123</strong></li>';
echo '<li><strong>Delete the /install folder</strong> after setup.</li>';
echo '</ol>';
echo '</div>';


