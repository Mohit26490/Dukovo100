<?php
declare(strict_types=1);
session_start();
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__.'/db.php';
require_once __DIR__.'/core/WorkflowEngine.php';

$formId = (int)($_GET['form_id'] ?? 0);
if (!$formId) { http_response_code(400); exit('Invalid form'); }

/* ══════════════════════════════════════════════
   FILE UPLOAD HELPER
══════════════════════════════════════════════ */
function handleFileUpload(array $file, array $field, string $formKey, int $recordId): string {
    if ($file['error'] !== UPLOAD_ERR_OK) throw new Exception("File upload error: " . $file['error']);

    $ext   = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $accept = $field['accept'] ?? $field['allowed_types'] ?? '';
    $maxKb  = (int)($field['max_size_kb'] ?? $field['max_size'] ?? 0);

    if ($accept) {
        $allowed = array_map('trim', explode(',', strtolower($accept)));
        $extOk   = false;
        foreach ($allowed as $a) {
            if ($a === '*' || $a === '*/*') { $extOk = true; break; }
            if (str_ends_with($a, '/*')) {
                $mime = mime_content_type($file['tmp_name']);
                if (str_starts_with($mime, rtrim(substr($a, 0, -2), '/'))) { $extOk = true; break; }
            }
            if ($a === ".$ext" || $a === $ext) { $extOk = true; break; }
        }
        if (!$extOk) throw new Exception("Invalid file type: .{$ext}");
    }

    if ($maxKb > 0 && $file['size'] > $maxKb * 1024) {
        throw new Exception("File too large. Max: {$maxKb}KB");
    }

    $dir = __DIR__ . "/uploads/{$formKey}/{$recordId}/";
    if (!is_dir($dir)) mkdir($dir, 0777, true);

    $safeName = $field['field_key'] . '_' . time() . '.' . $ext;
    $dest     = $dir . $safeName;
    if (!move_uploaded_file($file['tmp_name'], $dest)) throw new Exception("Upload failed.");

    return "uploads/{$formKey}/{$recordId}/{$safeName}";
}

/* ══════════════════════════════════════════════
   ACTIVITY LOG
══════════════════════════════════════════════ */
function logActivity(PDO $db, string $table, int $recordId, string $action): void {
    try {
        $db->prepare("INSERT INTO form_activity_logs
            (table_name,record_id,action_type,created_by,actor_key,project_id,ip_address,meta_json,created_at,is_deleted)
            VALUES (?,?,?,?,?,?,?,?,?,0)")->execute([
            $table, $recordId, $action,
            $_SESSION['user_id']    ?? 0,
            $_SESSION['actor_key']  ?? 'guest',
            $_SESSION['project_id'] ?? 0,
            $_SERVER['REMOTE_ADDR'] ?? '',
            json_encode(array_map(fn($v) => is_string($v) ? substr($v, 0, 200) : $v, $_POST)),
            date('Y-m-d H:i:s'),
        ]);
    } catch (Throwable) {}
}

/* ══════════════════════════════════════════════
   SERVER-SIDE VALIDATION ENGINE
══════════════════════════════════════════════ */
function validateField(array $f, $value): ?string {
    $rules = [];
    if (!empty($f['validation_rules'])) {
        $raw   = $f['validation_rules'];
        $rules = is_string($raw) ? (json_decode($raw, true) ?? []) : $raw;
    }
    // Also check 'validation' column (same data, mirrored)
    if (empty($rules) && !empty($f['validation'])) {
        $raw   = $f['validation'];
        $rules = is_string($raw) ? (json_decode($raw, true) ?? []) : $raw;
    }

    $label = $f['label'] ?? $f['field_key'];
    $val   = is_array($value) ? $value : trim((string)$value);

    foreach ($rules as $rule) {
        $r   = $rule['rule'] ?? '';
        $p   = $rule['param'] ?? '';
        $msg = $rule['message'] ?? '';

        switch ($r) {
            case 'required':
                if ($val === '' || $val === null || $val === [])
                    return $msg ?: "{$label} is required.";
                break;
            case 'email':
                if ($val !== '' && !filter_var($val, FILTER_VALIDATE_EMAIL))
                    return $msg ?: "Invalid email address.";
                break;
            case 'numeric':
                if ($val !== '' && !is_numeric($val))
                    return $msg ?: "{$label} must be numeric.";
                break;
            case 'integer':
                if ($val !== '' && !ctype_digit(ltrim((string)$val, '-')))
                    return $msg ?: "{$label} must be an integer.";
                break;
            case 'decimal':
                if ($val !== '' && !preg_match('/^-?\d+(\.\d+)?$/', (string)$val))
                    return $msg ?: "{$label} must be a decimal number.";
                break;
            case 'alpha':
                if ($val !== '' && !ctype_alpha($val))
                    return $msg ?: "{$label} must contain only letters.";
                break;
            case 'alpha_numeric':
                if ($val !== '' && !ctype_alnum($val))
                    return $msg ?: "{$label} must be alphanumeric.";
                break;
            case 'min_length':
                if ($val !== '' && mb_strlen((string)$val) < (int)$p)
                    return $msg ?: "{$label} must be at least {$p} characters.";
                break;
            case 'max_length':
                if ($val !== '' && mb_strlen((string)$val) > (int)$p)
                    return $msg ?: "{$label} cannot exceed {$p} characters.";
                break;
            case 'min_value':
                if ($val !== '' && (float)$val < (float)$p)
                    return $msg ?: "{$label} must be at least {$p}.";
                break;
            case 'max_value':
                if ($val !== '' && (float)$val > (float)$p)
                    return $msg ?: "{$label} cannot exceed {$p}.";
                break;
            case 'regex':
                if ($val !== '' && !preg_match("/{$p}/", (string)$val))
                    return $msg ?: "{$label} format is invalid.";
                break;
            case 'match_field':
                $otherVal = $_POST[$p] ?? '';
                if ($val !== $otherVal)
                    return $msg ?: "{$label} does not match.";
                break;
            case 'password_strength':
                if ($val !== '') {
                    $errs = [];
                    if (strlen($val) < 8)                    $errs[] = '8+ chars';
                    if (!preg_match('/[A-Z]/', $val))         $errs[] = 'uppercase';
                    if (!preg_match('/[a-z]/', $val))         $errs[] = 'lowercase';
                    if (!preg_match('/[0-9]/', $val))         $errs[] = 'number';
                    if (!preg_match('/[^a-zA-Z0-9]/', $val)) $errs[] = 'symbol';
                    if ($errs) return $msg ?: "Password needs: " . implode(', ', $errs) . ".";
                }
                break;
            case 'phone':
                if ($val !== '' && !preg_match('/^[+]?[\d\s\-().]{7,20}$/', (string)$val))
                    return $msg ?: "Invalid phone number.";
                break;
            case 'url':
                if ($val !== '' && !filter_var($val, FILTER_VALIDATE_URL))
                    return $msg ?: "Invalid URL.";
                break;
            case 'date_after':
                if ($val !== '') {
                    $cmp = $p === 'today' ? date('Y-m-d') : $p;
                    if ($val <= $cmp) return $msg ?: "{$label} must be after {$cmp}.";
                }
                break;
            case 'date_before':
                if ($val !== '') {
                    $cmp = $p === 'today' ? date('Y-m-d') : $p;
                    if ($val >= $cmp) return $msg ?: "{$label} must be before {$cmp}.";
                }
                break;
        }
    }

    // JSON field validate
    if ($f['field_type'] === 'json_field' && $val !== '' && $val !== '{}') {
        json_decode($val);
        if (json_last_error() !== JSON_ERROR_NONE) return "{$label}: Invalid JSON.";
    }

    return null;
}

/* ══════════════════════════════════════════════
   AUTO-GENERATE VALUE ENGINE
   Supports: uuid, serial, barcode, sequence,
             token, hash, slug, timestamp,
             formula, copy_session, qrcode, random
══════════════════════════════════════════════ */
function generateAutoValue(PDO $db, string $formKey, array $f, array $postData): ?string
{
    // Parse config
    $cfg = [];
    if (!empty($f['autogen_config'])) {
        $raw = $f['autogen_config'];
        $cfg = is_string($raw) ? (json_decode($raw, true) ?? []) : (array)$raw;
    }

    $type   = $f['autogen_type'] ?? $cfg['type'] ?? '';
    $prefix = $cfg['prefix'] ?? '';
    $suffix = $cfg['suffix'] ?? '';

    switch ($type) {

        /* ── UUID ── */
        case 'uuid':
            $uuid = sprintf(
                '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                mt_rand(0, 0xffff), mt_rand(0, 0xffff),
                mt_rand(0, 0xffff),
                mt_rand(0, 0x0fff) | 0x4000,
                mt_rand(0, 0x3fff) | 0x8000,
                mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
            );
            return $prefix . $uuid . $suffix;

        /* ── SERIAL (numeric auto-increment based on MAX id) ── */
        case 'serial':
        case 'barcode':
            $table = 'form_' . $formKey;
            $pad   = (int)($cfg['pad']   ?? 4);
            $start = (int)($cfg['start'] ?? 1);
            try {
                $last = $db->query("SELECT MAX(id) FROM `{$table}`")->fetchColumn();
                $next = max((int)$last + 1, $start);
            } catch (Throwable) {
                $next = $start;
            }
            return $prefix . str_pad((string)$next, $pad, '0', STR_PAD_LEFT) . $suffix;

        /* ── SEQUENCE (prefix + padded counter + suffix, with optional reset) ── */
        case 'sequence':
            $table    = 'form_' . $formKey;
            $pad      = (int)($cfg['pad']       ?? 4);
            $start    = (int)($cfg['start']     ?? 1);
            $resetPer = $cfg['reset_per']        ?? ''; // day | month | year | ''

            // Build WHERE for reset scope
            $whereReset = '';
            if ($resetPer === 'day')   $whereReset = " AND DATE(created_at) = CURDATE()";
            if ($resetPer === 'month') $whereReset = " AND DATE_FORMAT(created_at,'%Y-%m') = DATE_FORMAT(NOW(),'%Y-%m')";
            if ($resetPer === 'year')  $whereReset = " AND YEAR(created_at) = YEAR(NOW())";

            try {
                $last = $db->query("SELECT COUNT(*) FROM `{$table}` WHERE is_deleted=0{$whereReset}")->fetchColumn();
                $next = max((int)$last + 1, $start);
            } catch (Throwable) {
                $next = $start;
            }
            return $prefix . str_pad((string)$next, $pad, '0', STR_PAD_LEFT) . $suffix;

        /* ── TOKEN (random alphanumeric string) ── */
        case 'token':
            $len   = (int)($cfg['length'] ?? 32);
            $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
            $result = '';
            for ($i = 0; $i < $len; $i++) {
                $result .= $chars[random_int(0, strlen($chars) - 1)];
            }
            return $prefix . $result . $suffix;

        /* ── HASH (md5 / sha1 / sha256 of a source field) ── */
        case 'hash':
            $algo      = $cfg['algorithm']    ?? 'md5';
            $sourceKey = $cfg['source_field'] ?? '';
            $sourceVal = $sourceKey ? ($postData[$sourceKey] ?? '') : uniqid('', true);
            $hashed    = match ($algo) {
                'sha256' => hash('sha256', $sourceVal),
                'sha1'   => sha1($sourceVal),
                default  => md5($sourceVal),
            };
            return $prefix . $hashed . $suffix;

        /* ── SLUG (URL-friendly from another field) ── */
        case 'slug':
            $sourceKey = $cfg['source_field'] ?? '';
            $sourceVal = $sourceKey ? ($postData[$sourceKey] ?? '') : '';
            if ($sourceVal === '') return null;
            $slug = mb_strtolower(trim((string)$sourceVal));
            $slug = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $slug);  // keep letters, numbers, spaces, hyphens
            $slug = preg_replace('/[\s_]+/', '-', $slug);              // spaces/underscores → hyphen
            $slug = preg_replace('/-+/', '-', $slug);                  // collapse multiple hyphens
            $slug = trim($slug, '-');
            return $prefix . $slug . $suffix;

        /* ── TIMESTAMP ── */
        case 'timestamp':
            $format = $cfg['format'] ?? 'YmdHis';
            return $prefix . date($format) . $suffix;

        /* ── FORMULA (replace {field_key} tokens with POST values) ── */
        case 'formula':
            $expr = $cfg['expression'] ?? '';
            if ($expr === '') return null;
            // Replace {field_key} with actual POST values (numeric only for safety)
            $expr = preg_replace_callback('/\{([a-z0-9_]+)\}/i', function ($m) use ($postData) {
                $v = $postData[$m[1]] ?? '0';
                return is_numeric($v) ? $v : '0';
            }, $expr);
            // Only allow safe math characters
            if (!preg_match('/^[\d\s\+\-\*\/\.\(\)]+$/', $expr)) return null;
            try {
                $result = @eval("return ({$expr});");
                return ($result !== false && $result !== null) ? $prefix . (string)$result . $suffix : null;
            } catch (Throwable) {
                return null;
            }

        /* ── COPY FROM SESSION ── */
        case 'copy_session':
            $sessionKey = $cfg['session_key'] ?? '';
            $val        = $sessionKey ? ($_SESSION[$sessionKey] ?? null) : null;
            return $val !== null ? $prefix . $val . $suffix : null;

        /* ── QR CODE (store source value; frontend renders QR) ── */
        case 'qrcode':
            $sourceKey = $cfg['source_field'] ?? '';
            $sourceVal = $sourceKey ? ($postData[$sourceKey] ?? '') : uniqid('qr_', true);
            return $prefix . $sourceVal . $suffix;

        /* ── RANDOM (legacy alias) ── */
        case 'random':
            $len     = (int)($cfg['length'] ?? 8);
            $pattern = $cfg['pattern'] ?? 'alphanumeric';
            $chars   = match ($pattern) {
                'alpha'   => 'abcdefghijklmnopqrstuvwxyz',
                'numeric' => '0123456789',
                'upper'   => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
                default   => 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789',
            };
            $result = '';
            for ($i = 0; $i < $len; $i++) {
                $result .= $chars[random_int(0, strlen($chars) - 1)];
            }
            return $prefix . $result . $suffix;
    }

    return null;
}

/* ══════════════════════════════════════════════
   HELPER: Is this field auto-generated?
══════════════════════════════════════════════ */
function isAutogenField(array $f): bool {
    return !empty($f['autogen_type']) || !empty($f['is_system_generated']);
}

/* ══════════════════════════════════════════════
   LOAD FORM
══════════════════════════════════════════════ */
$formStmt = $db->prepare("SELECT * FROM forms WHERE id=?");
$formStmt->execute([$formId]);
$form = $formStmt->fetch(PDO::FETCH_ASSOC);
if (!$form) { http_response_code(404); exit('Form not found'); }
$formKey = $form['form_key'];

/* ══════════════════════════════════════════════
   LOAD FIELDS
══════════════════════════════════════════════ */
$fieldsStmt = $db->prepare("SELECT * FROM form_fields WHERE form_id=? ORDER BY sort_order,id");
$fieldsStmt->execute([$formId]);
$fields = $fieldsStmt->fetchAll(PDO::FETCH_ASSOC);

/* ══════════════════════════════════════════════
   ACTOR VISIBILITY HELPER
   visibility column = JSON array of allowed actor_keys
   e.g. ["admin","Seller"] or null/[] for public
══════════════════════════════════════════════ */
function getCurrentActor(): string {
    if (defined('ADMIN_CONTEXT')) return 'admin';
    return trim((string)($_SESSION['actor_key'] ?? 'guest'));
}

function isVisibleToActor(array $f): bool {
    $raw = $f['visibility'] ?? null;

    // null / '' / '[]' → public
    if ($raw === null || $raw === '' || $raw === '[]') return true;

    if (is_string($raw)) {
        $allowed = json_decode($raw, true);
    } else {
        $allowed = (array)$raw;
    }

    if (!is_array($allowed) || count($allowed) === 0) return true;

    // ADMIN_CONTEXT defined → always allow (admin panel submit)
    if (defined('ADMIN_CONTEXT')) return true;

    return in_array(getCurrentActor(), $allowed, true);
}

/* ══════════════════════════════════════════════
   CONDITION EVALUATOR (server-side)
   Mirrors FieldRenderer::evaluateCondition()
   Returns true  = field IS visible / active
   Returns false = field is hidden (condition not met) → skip from insert
══════════════════════════════════════════════ */
function isFieldVisible(array $f, array $postData): bool {
    if (empty($f['condition_json'])) return true; // no condition → always visible

    $cond = json_decode($f['condition_json'], true);
    if (!$cond || empty($cond['field'])) return true;

    $fieldKey  = $cond['field'];
    $operator  = $cond['operator'] ?? 'eq';
    $condValue = $cond['value']    ?? '';

    // Read from submitted POST data (source of truth at submit time)
    $actual = $postData[$fieldKey] ?? $_SESSION[$fieldKey] ?? null;
    if ($actual === null) return false;

    switch ($operator) {
        case 'eq':        return (string)$actual === (string)$condValue;
        case 'neq':       return (string)$actual !== (string)$condValue;
        case 'gt':        return (float)$actual >  (float)$condValue;
        case 'lt':        return (float)$actual <  (float)$condValue;
        case 'gte':       return (float)$actual >= (float)$condValue;
        case 'lte':       return (float)$actual <= (float)$condValue;
        case 'empty':     return $actual === '' || $actual === null;
        case 'not_empty': return $actual !== '' && $actual !== null;
        case 'in':
            $list = is_array($condValue) ? $condValue : array_map('trim', explode(',', (string)$condValue));
            return in_array((string)$actual, $list, true);
        case 'not_in':
            $list = is_array($condValue) ? $condValue : array_map('trim', explode(',', (string)$condValue));
            return !in_array((string)$actual, $list, true);
        default: return true;
    }
}

/* ══════════════════════════════════════════════
   FORMULA EVALUATOR (server-side)
   Handles calculated / formula fields at insert time.
   Only allows safe math expressions.
══════════════════════════════════════════════ */
function evaluateFormula(string $expr, array $postData): ?string {
    if ($expr === '') return null;
    $expr = preg_replace_callback('/\{([a-z0-9_]+)\}/i', function ($m) use ($postData) {
        $v = $postData[$m[1]] ?? '0';
        return is_numeric($v) ? $v : '0';
    }, $expr);
    if (!preg_match('/^[\d\s\+\-\*\/\.\(\)]+$/', $expr)) return null;
    try {
        $result = @eval("return ({$expr});");
        return ($result !== false && $result !== null) ? (string)$result : null;
    } catch (Throwable) {
        return null;
    }
}

/* ── Before Submit Workflow ── */
WorkflowEngine::execute($db, $formId, $formKey, 'before_submit', 0, $_POST);

$db->beginTransaction();

try {

    /* ══════════════════════════════════════════
       STEP 1 — SERVER-SIDE VALIDATION
       Skip: confirm_password, repeater, hidden,
             session, calculated, autogen fields
    ══════════════════════════════════════════ */
    $validationErrors = [];

    foreach ($fields as $f) {
        $skipTypes = ['confirm_password', 'repeater', 'hidden', 'session'];
        if (in_array($f['field_type'], $skipTypes, true)) continue;
        if (!empty($f['calculated']))   continue;
        if (isAutogenField($f))         continue;

        // ── SYSTEM FIELD: never validate from POST — system fills these ──
        if (!empty($f['is_system_field'])) continue;
        // ── VISIBILITY: skip fields not visible to current actor ──
        if (!isVisibleToActor($f)) continue;
        // ── CONDITION: skip hidden conditional fields (don't validate them) ──
        if (!isFieldVisible($f, $_POST)) continue;

        $key   = $f['field_key'];
        $value = $_POST[$key] ?? null;

      // Required check (supports string + array)
if (!empty($f['is_required'])) {

    $isEmpty = false;

    if (is_array($value)) {
        // Array empty ya sab values blank
        $isEmpty = empty($value) || count(array_filter($value, function($v) {
            return trim((string)$v) !== '';
        })) === 0;
    } else {
        // String / scalar
        $isEmpty = ($value === null || trim((string)$value) === '');
    }

    if ($isEmpty) {
        $validationErrors[$key] = ($f['label'] ?? $key) . " is required.";
        continue;
    }
}

        if ($value !== null && $value !== '') {
            $err = validateField($f, $value);
            if ($err) $validationErrors[$key] = $err;
        }
    }

    if ($validationErrors) {
        $_SESSION['form_errors'] = $validationErrors;
        $_SESSION['old_input']   = $_POST;
        $db->rollBack();
        header("Location: form.php?key={$formKey}");
        exit;
    }

    /* ══════════════════════════════════════════
       STEP 2 — DUPLICATE / UNIQUE CHECK
       Skip autogen fields (uuid/token are always unique)
    ══════════════════════════════════════════ */
    $dupCols = [];
    $dupVals = [];

    foreach ($fields as $f) {
        if (empty($f['is_unique']))  continue;
        if (isAutogenField($f))      continue; // autogen values are inherently unique
        $key = $f['field_key'];
        if (!array_key_exists($key, $_POST)) continue;
        $dupCols[] = "`{$key}` = ?";
        $dupVals[] = $_POST[$key];
    }

    if ($dupCols) {
        $dup = $db->prepare(
            "SELECT 1 FROM `form_{$formKey}`
             WHERE is_deleted = 0
               AND " . implode(' AND ', $dupCols) . " LIMIT 1"
        );
        $dup->execute($dupVals);
        if ($dup->fetchColumn()) {
            throw new Exception('Duplicate record already exists.');
        }
    }

    /* ══════════════════════════════════════════
       STEP 3 — BUILD INSERT
    ══════════════════════════════════════════ */
    $cols = [];
    $vals = [];
    $bind = [];

    foreach ($fields as $f) {
        $skipTypes = ['confirm_password', 'repeater'];
        if (in_array($f['field_type'], $skipTypes, true)) continue;

        $key = $f['field_key'];

        // ── SYSTEM FIELD: never accept from POST — server sets these ──────────
        // (e.g. business_status is set by admin, not submitted by owner)
        // Exception: autogen fields are also system but handled below with generateAutoValue()
        if (!empty($f['is_system_field']) && !isAutogenField($f)) continue;

        // ── AUTO-GENERATED fields bypass visibility/condition checks ──────────
        // They are server-generated, not user-submitted, so actor/condition
        // restrictions should never prevent them from being inserted.
        if (!isAutogenField($f)) {
            // ── VISIBILITY: strip fields not visible to current actor ────────
            if (!isVisibleToActor($f)) continue;
            // ── CONDITION: skip fields whose condition was not met ───────────
            if (!isFieldVisible($f, $_POST)) continue;
        }

        // ── CALCULATED / FORMULA fields ─────────────────────────────────────
        // These are never user-submitted — compute them server-side now.
        if (!empty($f['calculated'])) {
            $formula = $f['formula'] ?? '';
            if ($formula === '') continue; // no formula defined → skip
            $computed = evaluateFormula($formula, $_POST);
            if ($computed === null) continue; // evaluation failed → skip
            $cols[] = "`{$key}`";
            $vals[] = '?';
            $bind[] = $computed;
            continue;
        }

        // ── IS_READONLY: re-derive from default_value / DB; ignore POST ─────
        // Prevents client-side bypass of read-only fields.
        if (!empty($f['is_readonly']) && !defined('ADMIN_CONTEXT')) {
            // For readonly fields, use the server-authoritative default value
            // (same logic as hidden fields — do not trust $_POST).
            $dv = $f['default_value'] ?? '';
            if ($dv === ':now' || strtoupper($dv) === 'NOW()') {
                $value = date('Y-m-d H:i:s');
            } elseif (preg_match('/^:session\.([a-zA-Z0-9_]+)$/', $dv, $m)) {
                $value = $_SESSION[$m[1]] ?? null;
            } elseif ($dv !== '') {
                $value = $dv;
            } else {
                continue; // no server value — skip column entirely
            }
            $cols[] = "`{$key}`";
            $vals[] = '?';
            $bind[] = $value;
            continue;
        }

        $value = null;

        /* ── hidden / session fields ── */
        if ($f['field_type'] === 'hidden' || $f['field_type'] === 'session') {

            // FIX: autogen fields ka field_type aksar 'hidden' hota hai.
            // Pehle autogen check karo — warna empty default_value pe field
            // silently skip ho jaati thi aur generate kabhi nahi hota tha.
            if (isAutogenField($f)) {
                $value = generateAutoValue($db, $formKey, $f, $_POST);
                if ($value === null) {
                    if (!empty($f['is_required'])) {
                        throw new Exception("Auto-generation failed for required field: {$key}");
                    }
                    continue; // optional autogen — skip column
                }
            } else {
                $dv = $f['default_value'] ?? '';
                if ($dv === ':now' || strtoupper($dv) === 'NOW()') {
                    $value = date('Y-m-d H:i:s');
                } elseif (preg_match('/^:session\.([a-zA-Z0-9_]+)$/', $dv, $m)) {
                    $value = $_SESSION[$m[1]] ?? null;
                } elseif ($f['field_type'] === 'session') {
                    $value = $_SESSION[$key] ?? null;
                } elseif ($dv !== '') {
                    $value = $dv;
                } elseif (array_key_exists($key, $_POST)) {
                    $value = $_POST[$key];
                }
            }

        /* ── AUTO-GENERATED fields (non-hidden type) ── */
        } elseif (isAutogenField($f)) {
            $value = generateAutoValue($db, $formKey, $f, $_POST);
            if ($value === null) {
                // If generation failed and field is required, throw
                if (!empty($f['is_required'])) {
                    throw new Exception("Auto-generation failed for required field: {$key}");
                }
                continue; // optional autogen — skip column
            }

        /* ── Normal user-input fields ── */
        } else {
            if (!array_key_exists($key, $_POST)) continue;
            $value = $_POST[$key];
        }

        /* ── Password hashing ── */
        if ($f['field_type'] === 'password' && $value !== null && $value !== '') {
            $value = password_hash((string)$value, PASSWORD_DEFAULT);
        }

        /* ── Array → JSON (multiselect, checkbox_group, tags, location) ── */
        if (is_array($value)) {
            if (isset($value['lat']) || isset($value['lng'])) {
                $lat  = trim((string)($value['lat']     ?? ''));
                $lng  = trim((string)($value['lng']     ?? ''));
                $addr = trim((string)($value['address'] ?? ''));
                if ($lat === '' && $lng === '') continue;
                $value = json_encode(
                    ['lat' => (float)$lat, 'lng' => (float)$lng, 'address' => $addr],
                    JSON_UNESCAPED_UNICODE
                );
            } else {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE);
            }
        }

        /* ── Slug field type ── */
        if ($f['field_type'] === 'slug' && $value !== null && $value !== '') {
            $value = mb_strtolower(trim((string)$value));
            $value = preg_replace('/[\s_]+/', '-', $value);
            $value = preg_replace('/[^a-z0-9\-]/', '', $value);
            $value = trim($value, '-');
        }

        if ($value === null) continue;

        $cols[] = "`{$key}`";
        $vals[] = '?';
        $bind[] = $value;
    }

    if (!$cols) throw new Exception('No valid fields to insert.');

    /* ── System columns ── */
    $systemCols = [
        'created_by'  => $_SESSION['user_id']    ?? 0,
        'project_id'  => $_SESSION['project_id'] ?? 0,
        'created_at'  => date('Y-m-d H:i:s'),
        'is_deleted'  => 0,
    ];
    foreach ($systemCols as $sc => $sv) {
        $cols[] = "`{$sc}`";
        $vals[] = '?';
        $bind[] = $sv;
    }

    $sql  = "INSERT INTO `form_{$formKey}` (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ")";
    $stmt = $db->prepare($sql);
    $stmt->execute($bind);
    $parentId = (int)$db->lastInsertId();

    /* ══════════════════════════════════════════
       STEP 4 — FILE UPLOADS
    ══════════════════════════════════════════ */
    foreach ($fields as $f) {
        if (!in_array($f['field_type'], ['file', 'media_gallery'], true)) continue;
        $key = $f['field_key'];
        if (!isset($_FILES[$key]) || $_FILES[$key]['error'] === UPLOAD_ERR_NO_FILE) continue;

        if ($f['field_type'] === 'media_gallery' && is_array($_FILES[$key]['name'])) {
            $paths = [];
            foreach ($_FILES[$key]['name'] as $i => $nm) {
                if ($_FILES[$key]['error'][$i] !== UPLOAD_ERR_OK) continue;
                $fileData = [
                    'name'     => $nm,
                    'tmp_name' => $_FILES[$key]['tmp_name'][$i],
                    'error'    => $_FILES[$key]['error'][$i],
                    'size'     => $_FILES[$key]['size'][$i],
                ];
                $paths[] = handleFileUpload($fileData, $f, $formKey, $parentId);
            }
            if ($paths) {
                $db->prepare("UPDATE `form_{$formKey}` SET `{$key}`=? WHERE id=?")
                   ->execute([json_encode($paths), $parentId]);
            }
        } else {
            if ($_FILES[$key]['error'] !== UPLOAD_ERR_OK) continue;
            $path = handleFileUpload($_FILES[$key], $f, $formKey, $parentId);
            $db->prepare("UPDATE `form_{$formKey}` SET `{$key}`=? WHERE id=?")
               ->execute([$path, $parentId]);
        }
    }

    /* ══════════════════════════════════════════
       STEP 5 — SYNC TO OTHER TABLES
    ══════════════════════════════════════════ */
    foreach ($fields as $f) {
        if (empty($f['sync_table']) || empty($f['sync_column'])) continue;
        $key = $f['field_key'];
        if (!array_key_exists($key, $_POST)) continue;
        try {
            $tbl = preg_replace('/[^a-z0-9_]/i', '', $f['sync_table']);
            $col = preg_replace('/[^a-z0-9_]/i', '', $f['sync_column']);
            $db->prepare("UPDATE `{$tbl}` SET `{$col}`=? WHERE id=?")
               ->execute([$_POST[$key], $_SESSION['user_id'] ?? 0]);
        } catch (Throwable) {}
    }

    logActivity($db, "form_{$formKey}", $parentId, 'create');

    /* ══════════════════════════════════════════
       STEP 6 — REPEATER DATA
    ══════════════════════════════════════════ */
    foreach ($fields as $f) {
        if ($f['field_type'] !== 'repeater') continue;
        $repKey   = $f['field_key'];
        $repTable = $f['options_table'] ?? '';
        if (!$repTable || empty($_POST[$repKey])) continue;

        foreach ($_POST[$repKey] as $idx => $row) {
            $rCols = ['`parent_id`', '`created_by`', '`project_id`', '`created_at`', '`is_deleted`'];
            $rVals = ['?', '?', '?', '?', '?'];
            $rBind = [
                $parentId,
                $_SESSION['user_id']    ?? 0,
                $_SESSION['project_id'] ?? 0,
                date('Y-m-d H:i:s'),
                0,
            ];

            foreach ($row as $k => $v) {
                if (!preg_match('/^[a-z0-9_]+$/i', $k)) continue;

                // File inside repeater row
                if (
                    isset($_FILES[$repKey]['name'][$idx][$k]) &&
                    $_FILES[$repKey]['error'][$idx][$k] === UPLOAD_ERR_OK
                ) {
                    $fileData = [
                        'name'     => $_FILES[$repKey]['name'][$idx][$k],
                        'tmp_name' => $_FILES[$repKey]['tmp_name'][$idx][$k],
                        'error'    => $_FILES[$repKey]['error'][$idx][$k],
                        'size'     => $_FILES[$repKey]['size'][$idx][$k],
                    ];
                    $v = handleFileUpload(
                        $fileData,
                        ['field_key' => $k, 'accept' => ''],
                        $formKey,
                        $parentId
                    );
                }

                $rCols[] = "`{$k}`";
                $rVals[] = '?';
                $rBind[] = is_array($v) ? json_encode($v) : $v;
            }

            $db->prepare(
                "INSERT INTO `{$repTable}` (" . implode(', ', $rCols) . ")
                 VALUES (" . implode(', ', $rVals) . ")"
            )->execute($rBind);
        }
    }

    $db->commit();

    // Clear session drafts
    unset($_SESSION['form_draft'], $_SESSION['form_errors'], $_SESSION['old_input']);

    /* ══════════════════════════════════════════
       STEP 7 — AFTER SUBMIT WORKFLOW
    ══════════════════════════════════════════ */
    WorkflowEngine::execute($db, $formId, $formKey, 'after_submit', $parentId, $_POST);

    /* ══════════════════════════════════════════
       STEP 8 — BOOKING LIFECYCLE TRIGGERS
       Agar yeh booking form hai to booking_created
       trigger fire karo. Status change pe bhi
       relevant trigger fire hoga.
    ══════════════════════════════════════════ */
    if ($formKey === 'service_bookings') {
        // Fire booking_created
        WorkflowEngine::execute($db, $formId, $formKey, 'booking_created', $parentId, $_POST);

        // Agar status already confirmed hai to booking_confirmed bhi fire karo
        $statusId = (int)($_POST['booking_status_id'] ?? 0);
        if ($statusId) {
            $statusStmt = $db->prepare("SELECT status_code FROM form_booking_status_master WHERE id = ? LIMIT 1");
            $statusStmt->execute([$statusId]);
            $statusCode = $statusStmt->fetchColumn();
            if ($statusCode) {
                $triggerMap = [
                    'confirmed'   => 'booking_confirmed',
                    'completed'   => 'booking_completed',
                    'cancelled'   => 'booking_cancelled',
                    'no_show'     => 'booking_no_show',
                    'rescheduled' => 'booking_rescheduled',
                ];
                if (isset($triggerMap[$statusCode])) {
                    WorkflowEngine::execute($db, $formId, $formKey, $triggerMap[$statusCode], $parentId, $_POST);
                }
            }
        }
    }

    $redirect = $form['success_redirect'] ?? '';
    if ($redirect) {
        header("Location: {$redirect}");
        exit;
    }

    echo "Form submitted successfully (ID: {$parentId})";

} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    $_SESSION['form_error'] = [
        'message' => $e->getMessage(),
        'type'    => get_class($e),
        'file'    => basename($e->getFile()),
        'line'    => $e->getLine(),
    ];
    $_SESSION['old_input'] = $_POST;
    header("Location: form.php?key={$formKey}");
    exit;
}