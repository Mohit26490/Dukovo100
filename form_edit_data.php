<?php
declare(strict_types=1);
ini_set('display_errors', '0');
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__.'/db.php';
require_once __DIR__.'/engine/renderer/helpers.php';
require_once __DIR__.'/engine/renderer/OptionProvider.php';
require_once __DIR__.'/engine/renderer/ChildFormLoader.php';
require_once __DIR__.'/engine/renderer/GroupRenderer.php';
require_once __DIR__.'/engine/renderer/RepeaterRenderer.php';
require_once __DIR__.'/engine/renderer/FieldRenderer.php';

$formKey = $_GET['form_key'] ?? '';
$id      = (int)($_GET['id'] ?? 0);
if (!$formKey || !$id) { http_response_code(400); exit('form_key and id required.'); }

$table = 'form_' . $formKey;
if (!preg_match('/^form_[a-z0-9_]+$/', $table)) { http_response_code(400); exit('Invalid form key.'); }

// Load form meta
$formStmt = $db->prepare("SELECT * FROM forms WHERE form_key=? LIMIT 1");
$formStmt->execute([$formKey]);
$form = $formStmt->fetch(PDO::FETCH_ASSOC);
if (!$form) { http_response_code(404); exit('Form not found.'); }
$formId = (int)$form['id'];

// Load record
$recStmt = $db->prepare("SELECT * FROM {$table} WHERE id=? LIMIT 1");
$recStmt->execute([$id]);
$record = $recStmt->fetch(PDO::FETCH_ASSOC);
if (!$record) { http_response_code(404); exit("Record not found (ID: {$id})"); }

// Load fields
$fieldStmt = $db->prepare("SELECT * FROM form_fields WHERE form_id=? AND (is_deleted=0 OR is_deleted IS NULL) ORDER BY sort_order ASC, id ASC");
$fieldStmt->execute([$formId]);
$allFields = $fieldStmt->fetchAll(PDO::FETCH_ASSOC);

// Load steps
$stepStmt = $db->prepare("SELECT * FROM form_steps WHERE form_id=? AND (is_deleted=0 OR is_deleted IS NULL) ORDER BY sort_order ASC");
$stepStmt->execute([$formId]);
$steps = $stepStmt->fetchAll(PDO::FETCH_ASSOC);

$systemFields = ['id','created_by','created_at','updated_at','updated_by','project_id','is_deleted'];

if (empty($steps)) {
    $steps = [['step_key'=>'__default','label'=>'','icon'=>'','description'=>'']];
    foreach ($allFields as &$f) { $f['step_key'] = '__default'; }
    unset($f);
}

// Group by step, skip system/hidden/pw fields
$byStep = [];
foreach ($allFields as $field) {
    if (in_array($field['field_key'], $systemFields)) continue;
    if (in_array($field['field_type'], ['hidden','session','password','confirm_password'])) continue;
    if (!empty($field['is_system_generated'])) continue;
    $sk = $field['step_key'] ?? '__default';
    $byStep[$sk][] = $field;
}

// ── HANDLE UPDATE ──
$successMsg = '';
$errorMsg   = '';
$fieldErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $setCols = []; $vals = [];

        foreach ($allFields as $f) {
            $k = $f['field_key'];
            if (in_array($k, $systemFields)) continue;
            if (in_array($f['field_type'], ['hidden','session','password','confirm_password'])) continue;
            if (!empty($f['is_system_generated'])) continue;

            // Server-side validation
            if (!empty($f['validation_rules']) && array_key_exists($k, $_POST)) {
                $rules = is_string($f['validation_rules']) ? (json_decode($f['validation_rules'],true)??[]) : $f['validation_rules'];
                $val   = $_POST[$k];
                foreach ($rules as $rule) {
                    $r = $rule['rule']; $p = $rule['param']??''; $m = $rule['message']??'';
                    if ($r==='required' && trim((string)$val)==='') { $fieldErrors[$k] = $m ?: ($f['label'].' is required.'); break; }
                    if ($r==='email' && $val && !filter_var($val,FILTER_VALIDATE_EMAIL)) { $fieldErrors[$k] = $m ?: 'Invalid email.'; break; }
                    if ($r==='min_length' && $val && mb_strlen($val)<(int)$p) { $fieldErrors[$k] = $m ?: "Min {$p} chars."; break; }
                    if ($r==='max_length' && $val && mb_strlen($val)>(int)$p) { $fieldErrors[$k] = $m ?: "Max {$p} chars."; break; }
                    if ($r==='regex' && $val && !preg_match("/{$p}/",$val)) { $fieldErrors[$k] = $m ?: 'Invalid format.'; break; }
                }
            }

            if (in_array($f['field_type'], ['multiselect','checkbox_group'])) {
                $arr    = $_POST[$k] ?? [];
                $vals[] = json_encode(array_values((array)$arr));
            } elseif ($f['field_type'] === 'checkbox' || $f['field_type'] === 'toggle') {
                $vals[] = isset($_POST[$k]) ? (string)$_POST[$k] : '0';
            } elseif ($f['field_type'] === 'file') {
                if (isset($_FILES[$k]) && $_FILES[$k]['error'] === UPLOAD_ERR_OK) {
                    $ext  = strtolower(pathinfo($_FILES[$k]['name'], PATHINFO_EXTENSION));
                    $dir  = __DIR__ . "/uploads/{$formKey}/{$id}/";
                    if (!is_dir($dir)) mkdir($dir, 0777, true);
                    $fn   = $k . '_' . time() . '.' . $ext;
                    move_uploaded_file($_FILES[$k]['tmp_name'], $dir . $fn);
                    $vals[] = "uploads/{$formKey}/{$id}/{$fn}";
                } else {
                    continue; // keep existing value
                }
            } elseif ($f['field_type'] === 'slug' && isset($_POST[$k])) {
                $vals[] = strtolower(preg_replace('/[^a-z0-9]+/i','-',trim($_POST[$k])));
            } elseif (isset($_POST[$k])) {
                $vals[] = $_POST[$k];
            } else {
                continue;
            }

            $setCols[] = "`{$k}` = ?";
        }

        if ($fieldErrors) throw new \Exception('Validation failed.');

        if ($setCols) {
            $vals[] = date('Y-m-d H:i:s');
            $vals[] = $id;
            $db->prepare("UPDATE {$table} SET " . implode(', ', $setCols) . ", updated_at=? WHERE id=?")->execute($vals);
            $successMsg = 'Record updated successfully ✅';
            $recStmt->execute([$id]);
            $record = $recStmt->fetch(PDO::FETCH_ASSOC);
        } else {
            $successMsg = 'No changes to save.';
        }

    } catch (\Throwable $e) {
        $errorMsg = $fieldErrors ? 'Please fix validation errors.' : ('Error: ' . $e->getMessage());
    }
}

// Inject record values into old_input so FieldRenderer prefills them
$GLOBALS['__form_key'] = $formKey;
$_SESSION['old_input'] = array_merge($record, $_POST ?: []);

$backUrl = $_SERVER['HTTP_REFERER'] ?? 'javascript:history.back()';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Edit — <?= esc($form['form_name']) ?> #<?= $id ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="assets/css/forms.css">
<style>
body{background:#f4f6fb}
.ph{background:#fff;border-bottom:1px solid var(--border);padding:13px 20px;display:flex;align-items:center;gap:10px;position:sticky;top:0;z-index:20;box-shadow:0 1px 6px rgba(0,0,0,.06)}
.ph h1{font-size:16px;font-weight:800;color:var(--text);flex:1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.back-btn{display:inline-flex;align-items:center;gap:5px;padding:7px 14px;background:var(--surface-2);border-radius:var(--radius);text-decoration:none;color:var(--muted);font-size:12px;font-weight:700;border:1px solid var(--border);flex-shrink:0}
.back-btn:hover{background:var(--bg);color:var(--text)}
.id-badge{background:var(--primary-pale);color:var(--primary);font-size:11px;font-weight:700;padding:3px 10px;border-radius:99px;flex-shrink:0}
.pb{max-width:820px;margin:0 auto;padding:20px 14px 100px}
.meta-row{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:12px 16px;display:flex;flex-wrap:wrap;gap:20px;margin-bottom:18px}
.meta-item .ml{font-size:10px;color:var(--muted-2);font-weight:700;text-transform:uppercase;letter-spacing:.5px;display:block}
.meta-item .mv{font-size:13px;color:var(--text);font-weight:600}
.edit-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-lg);box-shadow:var(--shadow);overflow:hidden;margin-bottom:18px}
.edit-card-head{background:var(--surface-2);border-bottom:1px solid var(--border);padding:11px 18px}
.edit-card-head h3{font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.6px}
.edit-card-body{padding:20px;display:grid;gap:16px;grid-template-columns:1fr 1fr}
@media(max-width:560px){.edit-card-body{grid-template-columns:1fr}}
.sb{position:fixed;bottom:0;left:0;right:0;background:#fff;border-top:1px solid var(--border);padding:12px 20px;display:flex;gap:10px;align-items:center;box-shadow:0 -4px 20px rgba(0,0,0,.08);z-index:20}
.ef-error input,.ef-error select,.ef-error textarea{border-color:var(--danger)!important}
.ef-err-msg{font-size:12px;color:var(--danger);margin-top:3px}
</style>
</head>
<body>

<div class="ph">
    <a href="<?= htmlspecialchars($backUrl) ?>" class="back-btn">← Back</a>
    <h1><?= esc($form['form_name']) ?></h1>
    <span class="id-badge">ID #<?= $id ?></span>
</div>

<div class="pb">

<?php if ($successMsg): ?>
<div class="alert alert-success" style="margin-bottom:16px"><?= htmlspecialchars($successMsg) ?></div>
<?php endif; ?>
<?php if ($errorMsg): ?>
<div class="alert alert-danger" style="margin-bottom:16px">⚠️ <?= htmlspecialchars($errorMsg) ?></div>
<?php endif; ?>

<!-- Meta info strip -->
<div class="meta-row">
    <div class="meta-item"><span class="ml">ID</span><span class="mv">#<?= $id ?></span></div>
    <?php if (!empty($record['created_at'])): ?>
    <div class="meta-item"><span class="ml">Created</span><span class="mv"><?= esc($record['created_at']) ?></span></div>
    <?php endif; ?>
    <?php if (!empty($record['updated_at'])): ?>
    <div class="meta-item"><span class="ml">Updated</span><span class="mv"><?= esc($record['updated_at']) ?></span></div>
    <?php endif; ?>
    <?php if (!empty($record['created_by'])): ?>
    <div class="meta-item"><span class="ml">By</span><span class="mv"><?= esc($record['created_by']) ?></span></div>
    <?php endif; ?>
</div>

<form method="post" enctype="multipart/form-data" novalidate>

<?php foreach ($steps as $step):
    $sk = $step['step_key'] ?? '__default';
    $stepFields = $byStep[$sk] ?? [];
    if (empty($stepFields)) continue;
    $icon = !empty($step['icon']) ? esc($step['icon']) . ' ' : '';
    $desc = !empty($step['description']) ? "<p style='font-size:12px;color:var(--muted);margin:2px 0 0'>" . esc($step['description']) . "</p>" : '';
?>
<div class="edit-card">
    <?php if (!empty($step['label']) || $sk !== '__default'): ?>
    <div class="edit-card-head">
        <h3><?= $icon . esc($step['label'] ?? $sk) ?></h3><?= $desc ?>
    </div>
    <?php endif; ?>
    <div class="edit-card-body">
        <?php foreach ($stepFields as $field):
            $k   = $field['field_key'];
            $hasErr = !empty($fieldErrors[$k]);
        ?>
        <div class="<?= $hasErr ? 'ef-error' : '' ?>">
            <?= FieldRenderer::render($db, $field) ?>
            <?php if ($hasErr): ?>
            <div class="ef-err-msg">⚠ <?= esc($fieldErrors[$k]) ?></div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endforeach; ?>

<div class="sb">
    <a href="<?= htmlspecialchars($backUrl) ?>" style="display:inline-flex;align-items:center;gap:5px;padding:10px 18px;background:var(--surface-2);border:1px solid var(--border);border-radius:var(--radius);font-size:13px;font-weight:600;color:var(--muted);text-decoration:none">Cancel</a>
    <button type="submit" style="background:var(--primary);color:#fff;border:none;padding:10px 28px;border-radius:var(--radius);font-size:13px;font-weight:700;cursor:pointer;transition:.15s;font-family:var(--font)">
        💾 Update Record
    </button>
    <span id="saving" style="display:none;font-size:12px;color:var(--muted);margin-left:auto">Saving…</span>
</div>

</form>
</div>

<?php
// Clear old_input after render
unset($_SESSION['old_input']);
?>

<script src="engine/renderer/steps.js"></script>
<script>
// Highlight field errors
<?php if ($fieldErrors): ?>
const fe = <?= json_encode($fieldErrors) ?>;
Object.keys(fe).forEach(k => {
    const inp = document.querySelector(`[name="${k}"]`);
    if (inp) inp.classList.add('input-error');
});
<?php endif; ?>

// Submit loading state
document.querySelector('form').addEventListener('submit', () => {
    document.getElementById('saving').style.display = 'block';
});
</script>
</body>
</html>