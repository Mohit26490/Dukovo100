<?php
declare(strict_types=1);
ini_set('display_errors', '0');
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__.'/db.php';

$formKey = $_GET['key'] ?? '';

$stmt = $db->prepare("SELECT * FROM forms WHERE form_key=? AND status IN ('published','active') LIMIT 1");
$stmt->execute([$formKey]);
$form = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$form) { http_response_code(404); exit('Form not found'); }

require_once __DIR__.'/engine/renderer/helpers.php';
require_once __DIR__.'/engine/renderer/OptionProvider.php';
require_once __DIR__.'/engine/renderer/ChildFormLoader.php';
require_once __DIR__.'/engine/renderer/GroupRenderer.php';
require_once __DIR__.'/engine/renderer/RepeaterRenderer.php';
require_once __DIR__.'/engine/renderer/FieldRenderer.php';
require_once __DIR__.'/engine/renderer/StepRenderer.php';
require_once __DIR__.'/engine/renderer/FormRenderer.php';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?= htmlspecialchars($form['form_name']) ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="assets/css/forms.css?v=<?= filemtime('assets/css/forms.css') ?>">
</head>
<body>
<div class="container">
<h2><?= htmlspecialchars($form['form_name']) ?></h2>

<?php if (!empty($form['description'])): ?>
<p style="color:var(--muted);font-size:14px;margin-bottom:16px"><?= htmlspecialchars($form['description']) ?></p>
<?php endif; ?>

<?php
/* ── System error ── */
if (!empty($_SESSION['form_error'])) {
    $err = $_SESSION['form_error'];
    echo "<div class='alert alert-danger'><strong>Error:</strong> " . htmlspecialchars(is_array($err) ? ($err['message']??'Unknown') : $err) . "</div>";
    unset($_SESSION['form_error']);
}

/* ── Per-field validation errors from server ── */
$fieldErrors = $_SESSION['form_errors'] ?? [];
if ($fieldErrors) {
    echo "<div class='alert alert-danger'><strong>Please fix these errors:</strong><ul style='margin:6px 0 0;padding-left:18px'>";
    foreach ($fieldErrors as $key => $msg) {
        echo "<li>" . htmlspecialchars($msg) . "</li>";
    }
    echo "</ul></div>";
    // Pass to JS via data attribute for inline highlighting
    echo "<script>window.__fieldErrors = " . json_encode($fieldErrors) . ";</script>";
    unset($_SESSION['form_errors']);
}
?>

<?php
/* ── Progress bar (for multi-step) ── */
$stepCount = $db->prepare("SELECT COUNT(*) FROM form_steps WHERE form_id=?");
$stepCount->execute([$form['id']]);
$nSteps = (int)$stepCount->fetchColumn();
if ($nSteps > 1):
?>
<div class="form-progress-wrap">
    <div id="form-progress-bar" style="width:<?= round(100/$nSteps) ?>%"></div>
</div>
<div id="form-progress-label" style="font-size:11px;color:var(--muted);font-weight:600;text-align:right;margin-bottom:12px">Step 1 of <?= $nSteps ?></div>
<?php endif; ?>

<?php FormRenderer::render($db, $form); ?>

</div>

<?php unset($_SESSION['old_input']); ?>

<script src="engine/renderer/repeater.js?v=<?= filemtime('engine/renderer/repeater.js') ?>"></script>
<script src="engine/renderer/steps.js?v=<?= filemtime('engine/renderer/steps.js') ?>"></script>
<?php if ($formKey === 'service_bookings'): ?>
<script>
    window.BOOKING_FORM_KEY = 'service_bookings';
    window.SLOT_API_URL     = '/api/get-slots.php';
</script>
<script src="assets/js/booking-slots.js?v=<?= filemtime(__DIR__ . '/assets/js/booking-slots.js') ?>"></script>
<?php endif; ?>
<script>
// Highlight fields with server-side errors
if (window.__fieldErrors) {
    Object.entries(window.__fieldErrors).forEach(([key, msg]) => {
        const inp = document.querySelector(`[name="${key}"]`);
        if (inp) {
            inp.classList.add('input-error');
            const errEl = document.getElementById('ferr_' + key);
            if (errEl) { errEl.textContent = msg; errEl.style.display = 'block'; }
        }
    });
}
</script>
</body>
</html>