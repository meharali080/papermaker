<?php
/**
 * Central route map for the persistent sidebar app shell.
 */

declare(strict_types=1);

function pm_app_routes(): array
{
    return [
        'home' => [
            'title' => 'Dashboard - PaperMaker | Automated Paper Generation System',
            'file' => __DIR__ . '/../pages/home.php',
            'roles' => ['super_admin','school_admin','teacher'],
            'meta_description' => 'PaperMaker Dashboard - Generate exam papers automatically with our intelligent paper generation system. Manage questions, create custom papers, and streamline your educational workflow.',
        ],
        'paper_generator_demo' => [
            'title' => 'Paper Generator (Demo) - PaperMaker',
            'file' => __DIR__ . '/../pages/paper_generator_demo.php',
            'roles' => ['school_admin','teacher'],
        ],
        'manual_paper' => [
            'title' => 'Manual Paper Generator - PaperMaker',
            'file' => __DIR__ . '/../generate_paper.php',
            'roles' => ['school_admin','teacher'],
        ],
        'automatic_paper' => [
            'title' => 'Automatic Paper Generator - PaperMaker',
            'file' => __DIR__ . '/../pages/automatic_paper_demo.php',
            'roles' => ['school_admin','teacher'],
        ],
        'paper_history' => [
            'title' => 'Generated Paper History - PaperMaker',
            'file' => __DIR__ . '/../pages/paper_history.php',
            'roles' => ['school_admin','teacher'],
        ],
        'paper_pattern' => [
            'title' => 'Paper Pattern - PaperMaker',
            'file' => __DIR__ . '/../pages/paper_pattern_demo.php',
            'roles' => ['school_admin','teacher','super_admin'],
        ],
        'paper_format' => [
            'title' => 'Paper Format Elements - PaperMaker',
            'file' => __DIR__ . '/../pages/paper_format_demo.php',
            'roles' => ['school_admin','teacher','super_admin'],
        ],
        'saved_papers' => [
            'title' => 'Saved Papers - PaperMaker',
            'file' => __DIR__ . '/../pages/saved_papers.php',
            'roles' => ['school_admin','teacher','super_admin'],
        ],
        'admin_manual_paper' => [
            'title' => 'Manual Paper Generator (Admin) - PaperMaker',
            'file' => __DIR__ . '/../pages/admin_manual_paper_demo.php',
            'roles' => ['super_admin'],
        ],
        'admin_automatic_paper' => [
            'title' => 'Automatic Paper Generator (Admin) - PaperMaker',
            'file' => __DIR__ . '/../pages/admin_automatic_paper_demo.php',
            'roles' => ['super_admin'],
        ],
        'admin_generate_paper' => [
            'title' => 'Generate Paper - PaperMaker',
            'file' => __DIR__ . '/../generate_paper.php',
            'roles' => ['super_admin'],
        ],
        'admin_paper_history' => [
            'title' => 'Generated Paper History (Admin) - PaperMaker',
            'file' => __DIR__ . '/../pages/admin_paper_history.php',
            'roles' => ['super_admin'],
        ],
        'my_question_bank_demo' => [
            'title' => 'My Question Bank (Demo) - PaperMaker',
            'file' => __DIR__ . '/../pages/my_question_bank_demo.php',
            'roles' => ['teacher'],
        ],
        'question_bank_demo' => [
            'title' => 'Question Bank (Demo) - PaperMaker',
            'file' => __DIR__ . '/../pages/question_bank_demo.php',
            'roles' => ['school_admin'],
        ],
        'classes_subjects_demo' => [
            'title' => 'Classes & Subjects - PaperMaker',
            'file' => __DIR__ . '/../pages/classes_subjects_demo.php',
            'roles' => ['school_admin','super_admin'],
        ],
        'org_profile_demo' => [
            'title' => 'Organization Profile - PaperMaker',
            'file' => __DIR__ . '/../pages/org_profile_demo.php',
            'roles' => ['school_admin'],
        ],
        'schools_register' => [
            'title' => 'Schools Register - PaperMaker',
            'file' => __DIR__ . '/../admin/school_register.php',
            'roles' => ['super_admin'],
        ],
        'contact_queries_demo' => [
            'title' => 'Contact Queries - PaperMaker',
            'file' => __DIR__ . '/../pages/contact_queries_demo.php',
            'roles' => ['super_admin'],
        ],
        'support_contact' => [
            'title' => 'Contact Support - PaperMaker',
            'file' => __DIR__ . '/../pages/support_contact.php',
            'roles' => ['school_admin','teacher'],
        ],
        'global_question_bank_demo' => [
            'title' => 'Global Question Bank - PaperMaker',
            'file' => __DIR__ . '/../pages/global_question_bank_demo.php',
            'roles' => ['super_admin'],
        ],
        'news_alerts_demo' => [
            'title' => 'News Alerts - PaperMaker',
            'file' => __DIR__ . '/../pages/news_alerts_demo.php',
            'roles' => ['super_admin'],
        ],
        'stats_demo' => [
            'title' => 'Revenue / Stats - PaperMaker',
            'file' => __DIR__ . '/../pages/stats_demo.php',
            'roles' => ['super_admin'],
        ],
        'manage_units_questions' => [
            'title' => 'Manage Units & Questions - PaperMaker',
            'file' => __DIR__ . '/../pages/manage_units_questions.php',
            'roles' => ['super_admin'],
        ],
    ];
}

function pm_app_can_access(array $route, string $role, ?int $school_id): bool
{
    if (!in_array($role, $route['roles'], true)) {
        return false;
    }

    // Super admin routes are global; others are tenant scoped.
    if ($role !== 'super_admin' && $school_id === null) {
        return false;
    }

    // NOTE: permissions are intentionally NOT enforced here.
    // The Super Admin can hide/show sidebar items per school, but access is controlled only by role.
    return true;
}


