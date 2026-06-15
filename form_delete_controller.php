<?php
declare(strict_types=1);

require __DIR__ . '/db.php';
session_start();

/* ================= INPUT ================= */

$formKey = $_POST['form_key'] ?? $_GET['form_key'] ?? '';
$id      = (int)($_POST['id'] ?? $_GET['id'] ?? 0);

if (!$formKey || !$id) {
    http_response_code(400);
    exit('Invalid request');
}

/* ================= SECURITY ================= */

if (!preg_match('/^[a-z0-9_]+$/', $formKey)) {
    http_response_code(400);
    exit('Invalid form key');
}

$table = "form_" . $formKey;

/* ================= SESSION ================= */

$actor     = $_SESSION['actor_key'] ?? '';
$userId    = $_SESSION['user_id'] ?? 0;
$projectId = $_SESSION['project_id'] ?? 0;

if (!$actor) {
    http_response_code(403);
    exit('Login required');
}

/* ================= CSRF ================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!$csrf || $csrf !== ($_SESSION['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Invalid CSRF token');
    }
}

/* ================= PERMISSION ================= */

$permStmt = $db->prepare("
    SELECT p.*
    FROM form_form_role_permissions p
    JOIN form_form_roles r ON r.id = p.form_role_id
    WHERE r.form_key = ?
      AND r.actor_key = ?
      AND r.is_active = 1
    LIMIT 1
");
$permStmt->execute([$formKey, $actor]);
$permission = $permStmt->fetch(PDO::FETCH_ASSOC);

if (!$permission || empty($permission['can_delete'])) {
    http_response_code(403);
    exit('Permission denied');
}

/* ================= RECORD CHECK ================= */

$recStmt = $db->prepare("
    SELECT *
    FROM $table
    WHERE id = ?
      AND is_deleted = 0
    LIMIT 1
");
$recStmt->execute([$id]);
$record = $recStmt->fetch(PDO::FETCH_ASSOC);

if (!$record) {
    http_response_code(404);
    exit('Record not found');
}

/* ================= VIEW SCOPE ================= */

$viewScope = $permission['view_scope'] ?? 'all';

if ($viewScope === 'own' && isset($record['created_by'])) {
    if ($record['created_by'] != $userId) {
        http_response_code(403);
        exit('Not allowed');
    }
}

if ($viewScope === 'project' && isset($record['project_id'])) {
    if ($record['project_id'] != $projectId) {
        http_response_code(403);
        exit('Not allowed');
    }
}

/* ================= DELETE (SOFT) ================= */

$stmt = $db->prepare("
    UPDATE $table
    SET is_deleted = 1,
        updated_at = NOW(),
        updated_by = ?
    WHERE id = ?
");
$stmt->execute([$userId, $id]);

/* ================= AUDIT LOG ================= */

try {
    $db->prepare("
        INSERT INTO form_action_logs
        (form_key, record_id, action, actor, user_id, created_at)
        VALUES (?, ?, 'delete', ?, ?, NOW())
    ")->execute([$formKey, $id, $actor, $userId]);
} catch (Throwable $e) {
    // silently ignore if table not present
}

/* ================= RESPONSE ================= */

$isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
          strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

if ($isAjax) {
    echo json_encode([
        'success' => true,
        'message' => 'Record deleted successfully'
    ]);
    exit;
}

/* ================= REDIRECT ================= */

header("Location: app.php?route=/form/list/$formKey&msg=deleted");
exit;