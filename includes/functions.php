<?php
/**
 * functions.php
 * - Small shared utilities
 */

declare(strict_types=1);

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function base_url(string $path = ''): string
{
    /**
     * Returns a stable URL rooted at the project directory.
     * Example:
     * - Subdirectory: /papermaker/assets/css/app.css
     * - Root:         /assets/css/app.css   (when installed in web root)
     *
     * This avoids broken links on pretty URLs like /admin/dashboard.
     */
    $base = str_replace('\\', '/', (string)dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    $base = $base === '/' ? '' : rtrim($base, '/');

    $path = ltrim($path, '/');
    if ($path === '') {
        return ($base === '' ? '/' : $base . '/') ;
    }
    return ($base === '' ? '/' : $base . '/') . $path;
}

function redirect(string $path): void
{
    header('Location: ' . $path);
    exit;
}

/**
 * Returns true if a `questions` table column exists.
 * Uses a small static cache to avoid repeated schema checks.
 */
function pm_questions_has_column(string $column, bool $useCache = true): bool
{
    static $cache = [];
    if ($useCache && isset($cache[$column])) {
        return $cache[$column];
    }
    if (!function_exists('db')) {
        $cache[$column] = false;
        return false;
    }
    try {
        // Preferred: SHOW COLUMNS
        $stmt = db()->prepare("SHOW COLUMNS FROM questions LIKE ?");
        $stmt->execute([$column]);
        $row = $stmt->fetch();
        $exists = !empty($row);
        $cache[$column] = $exists;
        return $exists;
    } catch (Throwable $e) {
        // Fallback: INFORMATION_SCHEMA (more reliable across MySQL variants)
        try {
            $schema = defined('DB_NAME') ? (string)DB_NAME : '';
            if ($schema === '') {
                $cache[$column] = false;
                return false;
            }
            $stmt2 = db()->prepare("
                SELECT 1
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = ?
                  AND TABLE_NAME = 'questions'
                  AND COLUMN_NAME = ?
                LIMIT 1
            ");
            $stmt2->execute([$schema, $column]);
            $exists = (bool)$stmt2->fetch();
            $cache[$column] = $exists;
            return $exists;
        } catch (Throwable $e2) {
            $cache[$column] = false;
            return false;
        }
    }
}

/**
 * Best-effort migration for bilingual question text columns.
 * Safe to call multiple times.
 */
function pm_ensure_bilingual_question_columns(): void
{
    static $done = false;
    if ($done || !function_exists('db')) {
        return;
    }
    try {
        $GLOBALS['PM_BILINGUAL_Q_URDU_MIGRATION_ERROR'] = '';
        // Check without cached value, since we may have cached "missing" earlier.
        if (!pm_questions_has_column('question_text_urdu', false)) {
            db()->exec("ALTER TABLE questions ADD COLUMN question_text_urdu TEXT NULL AFTER question_text");
        }
        // Mark as done only after we confirm the column exists.
        if (pm_questions_has_column('question_text_urdu', false)) {
            $done = true;
        }
    } catch (Throwable $e) {
        // Log the real error so we can fix permissions/schema.
        error_log('pm_ensure_bilingual_question_columns failed: ' . $e->getMessage());
        $GLOBALS['PM_BILINGUAL_Q_URDU_MIGRATION_ERROR'] = $e->getMessage();
    }
}

function pm_get_bilingual_question_columns_last_error(): string
{
    // Getter for the last migration error in the current request.
    if (empty($GLOBALS['PM_BILINGUAL_Q_URDU_MIGRATION_ERROR'] ?? '')) {
        // Try to run migration once to populate the error.
        try {
            pm_ensure_bilingual_question_columns();
        } catch (Throwable $e) {}
    }
    return (string)($GLOBALS['PM_BILINGUAL_Q_URDU_MIGRATION_ERROR'] ?? '');
}

function pm_question_types_has_column(string $column, bool $useCache = true): bool
{
    static $cache = [];
    if ($useCache && isset($cache[$column])) return $cache[$column];
    if (!function_exists('db')) {
        $cache[$column] = false;
        return false;
    }
    try {
        $stmt = db()->prepare("SHOW COLUMNS FROM question_types LIKE ?");
        $stmt->execute([$column]);
        $row = $stmt->fetch();
        $exists = !empty($row);
        $cache[$column] = $exists;
        return $exists;
    } catch (Throwable $e) {
        try {
            $schema = defined('DB_NAME') ? (string)DB_NAME : '';
            if ($schema === '') return false;
            $stmt2 = db()->prepare("
                SELECT 1
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = ?
                  AND TABLE_NAME = 'question_types'
                  AND COLUMN_NAME = ?
                LIMIT 1
            ");
            $stmt2->execute([$schema, $column]);
            $exists = (bool)$stmt2->fetch();
            $cache[$column] = $exists;
            return $exists;
        } catch (Throwable $e2) {
            $cache[$column] = false;
            return false;
        }
    }
}

function pm_ensure_question_type_heading_columns(): void
{
    static $done = false;
    if ($done || !function_exists('db')) return;
    try {
        $cols = [
            'heading_en' => "ALTER TABLE question_types ADD COLUMN heading_en VARCHAR(255) NULL AFTER slug",
            'heading_ur' => "ALTER TABLE question_types ADD COLUMN heading_ur VARCHAR(255) NULL AFTER heading_en",
            'instruction_en' => "ALTER TABLE question_types ADD COLUMN instruction_en TEXT NULL AFTER heading_ur",
            'instruction_ur' => "ALTER TABLE question_types ADD COLUMN instruction_ur TEXT NULL AFTER instruction_en",
        ];
        foreach ($cols as $col => $sql) {
            if (!pm_question_types_has_column($col, false)) {
                db()->exec($sql);
            }
        }
        $done = true;
    } catch (Throwable $e) {
        error_log('pm_ensure_question_type_heading_columns failed: ' . $e->getMessage());
    }
}


