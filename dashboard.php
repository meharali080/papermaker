<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();
require_once __DIR__ . '/includes/functions.php';
$role = current_role() ?? '';
if ($role === 'super_admin') {
    header('Location: ' . base_url('admin/dashboard'));
} elseif ($role === 'teacher') {
    header('Location: ' . base_url('teacher'));
} else {
    header('Location: ' . base_url('school'));
}
exit;


