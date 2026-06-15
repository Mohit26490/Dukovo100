<?php
declare(strict_types=1);

if (!isset($db) || !isset($formKey)) return;

/* ================= SESSION ================= */

$actor     = $_SESSION['actor_key'] ?? '';
$userId    = $_SESSION['user_id']   ?? null;
$projectId = $_SESSION['project_id'] ?? null;

if (!$actor) return;

$systemFields = ['id','created_by','created_at','updated_at','updated_by','project_id','is_deleted'];

/* ── VISIBILITY HELPER ──────────────────────────────────────────────────────
   visibility column: null/'' = public (all actors)
                      JSON array like '["admin","Seller"]' = restricted actors
   is_system_field:   1 = field is a system/internal field
                      system fields ARE shown in records view (value is stored in DB)
                      but are NOT shown in the public form (renderer hides them)
   So in records view: show all fields the current actor is allowed to see.
   System fields are visible — just like any other field — subject to visibility rules.
─────────────────────────────────────────────────────────────────────────── */
function canActorSeeField(array $field, string $currentActor): bool {
    $vis = $field['visibility'] ?? null;

    // null / '' / '[]' → public, anyone can see
    if ($vis === null || $vis === '' || $vis === '[]' || $vis === 'public') return true;

    // Parse JSON array
    if (is_string($vis)) {
        $allowed = json_decode($vis, true);
    } else {
        $allowed = (array)$vis;
    }

    if (!is_array($allowed) || count($allowed) === 0) return true;

    return in_array($currentActor, $allowed, true);
}

/* ================= PERMISSION ================= */

$permStmt = $db->prepare("
    SELECT * FROM form_form_role_permissions p
    JOIN form_form_roles r ON r.id = p.form_role_id
    WHERE r.form_key=? AND r.actor_key=? AND r.is_active=1
    LIMIT 1
");
$permStmt->execute([$formKey, $actor]);
$permission = $permStmt->fetch(PDO::FETCH_ASSOC);

if (!$permission || empty($permission['can_read'])) return;

/* ================= FORM META ================= */

$formStmt = $db->prepare("SELECT id FROM forms WHERE form_key=?");
$formStmt->execute([$formKey]);
$formId = (int)$formStmt->fetchColumn();

$table = "form_" . $formKey;
if (!preg_match('/^[a-z0-9_]+$/', $table)) return;

/* ================= FIELD META ================= */

$fieldStmt = $db->prepare("SELECT * FROM form_fields WHERE form_id=? ORDER BY sort_order ASC");
$fieldStmt->execute([$formId]);
$fieldMeta = $fieldStmt->fetchAll(PDO::FETCH_ASSOC);

$fieldMap = [];
foreach ($fieldMeta as $f) {
    $fieldMap[$f['field_key']] = $f;
}

/* ================= VISIBLE COLUMNS ================= */

$visibleColumns = [];
foreach ($fieldMeta as $field) {
    $key = $field['field_key'];
    // Skip DB system columns (id, created_at, etc.) — shown separately in meta
    if (in_array($key, $systemFields)) continue;
    // is_system_field=1: shown in records view (not in form) — visibility controls who sees it
    // e.g. business_status: never in owner's form, but visible in records per visibility rules
    if (!canActorSeeField($field, $actor)) continue;
    $visibleColumns[] = $key;
}

/* ================= REQUEST PARAMS ================= */

$search     = trim($_GET['search'] ?? '');
$page       = max(1, (int)($_GET['page'] ?? 1));
$limit      = max(5, min(100, (int)($_GET['limit'] ?? 10)));
$sortCol    = $_GET['sort'] ?? 'id';
$sortDir    = strtoupper($_GET['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';
$offset     = ($page - 1) * $limit;
$hiddenCols = array_filter(explode(',', $_GET['hide'] ?? ''));

$activeFilters = $_GET['flt'] ?? [];
if (!is_array($activeFilters)) $activeFilters = [];

$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo   = trim($_GET['date_to']   ?? '');

$allowedSort = array_merge(['id', 'created_at'], $visibleColumns);
if (!in_array($sortCol, $allowedSort)) $sortCol = 'id';

/* ================= OPTION CACHE ================= */

$optionCache = [];
foreach ($fieldMap as $key => $meta) {
    $optSrc = $meta['options_source'] ?? 'table';

    // Static JSON source
    if ($optSrc === 'static' && !empty($meta['options_static'])) {
        $staticOpts = json_decode($meta['options_static'], true);
        if (is_array($staticOpts)) {
            $optionCache[$key] = [];
            foreach ($staticOpts as $so) {
                $optionCache[$key][$so['value'] ?? $so['id'] ?? ''] = $so['label'] ?? $so['name'] ?? '';
            }
        }
        continue;
    }

    if (!empty($meta['options_table'])) {
        // 'view' source: options_table mein raw view/table name stored hai
        // 'table' source: options_table mein form_xxx name stored hai
        $tbl = $meta['options_table'];
        if (!preg_match('/^[a-z0-9_]+$/', $tbl)) continue;
        $val      = $meta['options_value'] ?? 'id';
        $lab      = $meta['options_label'] ?? 'name';
        $whereOpt = $meta['options_where'] ?? '';
        $sql      = "SELECT $val,$lab FROM $tbl";
        $conds    = [];
        if ($whereOpt) $conds[] = $whereOpt;
        // is_deleted guard sirf form_ tables ke liye (views mein nahi hoti yeh column)
        if ($optSrc !== 'view' && str_starts_with($tbl, 'form_')) {
            $conds[] = "(is_deleted=0 OR is_deleted IS NULL)";
        }
        if ($conds) $sql .= " WHERE " . implode(' AND ', $conds);
        try {
            $m = $db->query($sql);
            $optionCache[$key] = $m->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $e) {}
    }
    if (!empty($meta['options_json'])) {
        $opts = json_decode($meta['options_json'], true);
        if (is_array($opts)) $optionCache[$key] = $opts;
    }
}

/* ================= WHERE CLAUSE ================= */

$where  = " WHERE is_deleted=0 ";
$params = [];

switch ($permission['view_scope'] ?? 'all') {
    case 'own':
        $where   .= " AND created_by=?";
        $params[] = $userId;
        break;
    case 'project':
        $where   .= " AND project_id=?";
        $params[] = $projectId;
        break;
}

/* ================= SESSION AUTO-FILTERS (field-driven) ================= */

try {
    $tableColumns = array_column(
        $db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
} catch (Throwable $e) {
    $tableColumns = [];
}

foreach ($fieldMap as $colKey => $fmeta) {
    $defaultVal = trim($fmeta['default_value'] ?? '');

    if (strpos($defaultVal, ':session.') !== 0) continue;

    $sessionKey = substr($defaultVal, strlen(':session.'));
    if (empty($sessionKey)) continue;

    if (!isset($_SESSION[$sessionKey]) || $_SESSION[$sessionKey] === '') continue;

    if (!in_array($colKey, $tableColumns)) continue;

    if (isset($activeFilters[$colKey]) && $activeFilters[$colKey] !== '') continue;

    $where   .= " AND $colKey = ?";
    $params[] = $_SESSION[$sessionKey];
}

if ($search) {
    $likeParts = [];
    foreach (array_keys($fieldMap) as $c) {
        $ftype = $fieldMap[$c]['field_type'] ?? 'text';
        if ($ftype === 'repeater') continue; // skip repeater in global search
        $likeParts[] = "$c LIKE ?";
        $params[]    = "%$search%";
    }
    if ($likeParts) {
        $where .= " AND (" . implode(' OR ', $likeParts) . ")";
    }
}

foreach ($activeFilters as $fk => $fv) {
    if (!isset($fieldMap[$fk])) continue;
    $ftype = $fieldMap[$fk]['field_type'] ?? 'text';
    if ($ftype === 'repeater') continue;

    if (in_array($ftype, ['number','integer','decimal','currency']) && is_array($fv)) {
        if (!empty($fv['min']) && is_numeric($fv['min'])) { $where .= " AND $fk >= ?"; $params[] = $fv['min']; }
        if (!empty($fv['max']) && is_numeric($fv['max'])) { $where .= " AND $fk <= ?"; $params[] = $fv['max']; }
        continue;
    }
    if (is_array($fv)) continue;
    if ($fv === '') continue;

    if (in_array($ftype, ['select','searchable_dropdown','radio','dropdown','checkbox'])) {
        $where .= " AND $fk = ?"; $params[] = $fv;
    } elseif ($ftype === 'date') {
        $where .= " AND $fk = ?"; $params[] = $fv;
    } else {
        $where .= " AND $fk LIKE ?"; $params[] = "%$fv%";
    }
}

if ($dateFrom) { $where .= " AND DATE(created_at) >= ?"; $params[] = $dateFrom; }
if ($dateTo)   { $where .= " AND DATE(created_at) <= ?"; $params[] = $dateTo;   }

/* ================= COUNT + FETCH ================= */

$countStmt = $db->prepare("SELECT COUNT(*) FROM $table $where");
$countStmt->execute($params);
$totalRows  = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $limit));
$GLOBALS['__form_total_rows'] = $totalRows;

$sql  = "SELECT * FROM $table $where ORDER BY $sortCol $sortDir LIMIT $limit OFFSET $offset";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* ================= SUMMARY STATS ================= */

$statsData = [];
foreach ($visibleColumns as $col) {
    $ftype = $fieldMap[$col]['field_type'] ?? 'text';
    if ($ftype === 'repeater') continue;

    if (in_array($ftype, ['number','integer','decimal','currency'])) {
        $stStmt = $db->prepare("SELECT COUNT($col),SUM($col),AVG($col),MIN($col),MAX($col) FROM $table $where");
        $stStmt->execute($params);
        $r = $stStmt->fetch(PDO::FETCH_NUM);
        $statsData[$col] = ['type'=>'numeric','count'=>(int)$r[0],'sum'=>round((float)$r[1],2),'avg'=>round((float)$r[2],2),'min'=>$r[3],'max'=>$r[4]];
    } elseif (in_array($ftype, ['select','searchable_dropdown','radio','dropdown'])) {
        $stStmt = $db->prepare("SELECT $col, COUNT(*) as cnt FROM $table $where GROUP BY $col ORDER BY cnt DESC LIMIT 5");
        $stStmt->execute($params);
        $dist = [];
        foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $dist[$optionCache[$col][$r[$col]] ?? $r[$col]] = (int)$r['cnt'];
        }
        $statsData[$col] = ['type'=>'distribution','data'=>$dist];
    }
}

/* ================= STEPS ================= */

$stepStmt = $db->prepare("SELECT * FROM form_steps WHERE form_id=? AND is_deleted=0 ORDER BY sort_order ASC");
$stepStmt->execute([$formId]);
$steps = $stepStmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($steps)) {
    $steps = [['step_key' => '__default', 'label' => '']];
    foreach ($fieldMeta as &$field) { $field['step_key'] = '__default'; }
    unset($field);
}

/* ================= GROUP FIELDS BY STEP ================= */

$fieldsByStep = [];
foreach ($fieldMeta as $field) {
    // Skip DB system columns (id, created_at, etc.)
    if (in_array($field['field_key'], $systemFields)) continue;
    // is_system_field=1: appears in records view, not in form
    // visibility controls which actor sees it in records
    if (!canActorSeeField($field, $actor)) continue;
    $fieldsByStep[$field['step_key'] ?? 'default'][] = $field;
}

/* ================= FK SESSION STORE ================= */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['fk_store_key'], $_POST['fk_store_val'], $_POST['fk_redirect'])
) {
    $fkKey = preg_replace('/[^a-z0-9_]/', '', $_POST['fk_store_key']);
    if (isset($fieldMap[$fkKey])) {
        $_SESSION['fk_filter_key']   = $fkKey;
        $_SESSION['fk_filter_val']   = (int)$_POST['fk_store_val'];
        $_SESSION['fk_filter_label'] = $optionCache[$fkKey][$_POST['fk_store_val']] ?? $_POST['fk_store_val'];
        $_SESSION['fk_filter_form']  = $fieldMap[$fkKey]['options_form_key'] ?? '';
    }
    header('Location: ' . $_POST['fk_redirect']);
    exit;
}

/* ================= BULK POST ACTIONS ================= */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['bulk_action'], $_POST['bulk_ids'])
) {
    $bulkAction = $_POST['bulk_action'];
    $bulkIds    = array_filter(array_map('intval', (array)$_POST['bulk_ids']));

    if ($bulkIds && $bulkAction === 'delete' && !empty($permission['can_delete'])) {
        $ph = implode(',', array_fill(0, count($bulkIds), '?'));
        $db->prepare("UPDATE $table SET is_deleted=1 WHERE id IN ($ph)")->execute($bulkIds);
        header('Location: ' . $_SERVER['REQUEST_URI']);
        exit;
    }

    if ($bulkIds && $bulkAction === 'export_csv' && !empty($permission['can_read'])) {
        $ph      = implode(',', array_fill(0, count($bulkIds), '?'));
        $expStmt = $db->prepare("SELECT * FROM $table WHERE id IN ($ph) AND is_deleted=0");
        $expStmt->execute($bulkIds);
        $expRows = $expStmt->fetchAll(PDO::FETCH_ASSOC);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $formKey . '_bulk_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        $h = ['ID'];
        foreach ($visibleColumns as $c) {
            $ftype = $fieldMap[$c]['field_type'] ?? 'text';
            if ($ftype === 'repeater') continue;
            $h[] = $fieldMap[$c]['label'] ?? $c;
        }
        $h[] = 'Created At';
        fputcsv($out, $h);
        foreach ($expRows as $row) {
            $csvRow = [$row['id']];
            foreach ($visibleColumns as $c) {
                $ftype = $fieldMap[$c]['field_type'] ?? 'text';
                if ($ftype === 'repeater') continue;
                $raw = $row[$c] ?? '';
                if (!empty($optionCache[$c][$raw])) $raw = $optionCache[$c][$raw];
                $csvRow[] = $raw;
            }
            $csvRow[] = $row['created_at'] ?? '';
            fputcsv($out, $csvRow);
        }
        fclose($out);
        exit;
    }
}

/* ================= EXPORT ALL CSV ================= */

if (isset($_GET['export']) && $_GET['export'] === 'csv' && !empty($permission['can_read'])) {
    $allStmt = $db->prepare("SELECT * FROM $table $where ORDER BY $sortCol $sortDir");
    $allStmt->execute($params);
    $allRows = $allStmt->fetchAll(PDO::FETCH_ASSOC);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $formKey . '_export_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    $h = ['ID'];
    foreach ($visibleColumns as $c) {
        $ftype = $fieldMap[$c]['field_type'] ?? 'text';
        if ($ftype === 'repeater') continue;
        $h[] = $fieldMap[$c]['label'] ?? $c;
    }
    $h[] = 'Created At';
    fputcsv($out, $h);
    foreach ($allRows as $row) {
        $csvRow = [$row['id']];
        foreach ($visibleColumns as $c) {
            $ftype = $fieldMap[$c]['field_type'] ?? 'text';
            if ($ftype === 'repeater') continue;
            $raw = $row[$c] ?? '';
            if (!empty($optionCache[$c][$raw])) $raw = $optionCache[$c][$raw];
            $csvRow[] = $raw;
        }
        $csvRow[] = $row['created_at'] ?? '';
        fputcsv($out, $csvRow);
    }
    fclose($out);
    exit;
}

/* ================= HELPERS ================= */

if (!function_exists('buildUrl')) {
    function buildUrl(array $overrides = []): string {
        $p = array_merge($_GET, $overrides);
        unset($p['export']);
        return '?' . http_build_query($p);
    }
}
if (!function_exists('sortArrow')) {
    function sortArrow(string $col, string $cur, string $dir): string {
        if ($col !== $cur) return '<span style="opacity:.3">↕</span>';
        return $dir === 'ASC' ? '▲' : '▼';
    }
}

/* ================= REPEATER META ================= */
// For each repeater field, load its sub-fields from form_fields with parent_field_id
$repeaterMeta       = [];   // [ repeater_field_key => [ sub-field-meta, ... ] ]
$repeaterOptionCache = [];  // [ repeater_field_key => [ sub_field_key => [ val=>label, ... ] ] ]

foreach ($fieldMap as $key => $meta) {
    if (($meta['field_type'] ?? '') !== 'repeater') continue;
    try {
        $rStmt = $db->prepare("
            SELECT * FROM form_fields
            WHERE parent_field_id=? AND form_id=? AND is_deleted=0
            ORDER BY sort_order ASC
        ");
        $rStmt->execute([$meta['id'], $formId]);
        $subFields = $rStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($subFields) {
            $repeaterMeta[$key] = $subFields;

            // Build option cache for each sub-field that references an options_table
            foreach ($subFields as $sf) {
                $sfKey = $sf['field_key'];
                if (!empty($sf['options_table'])) {
                    $sTbl  = $sf['options_table'];
                    if (!preg_match('/^[a-z0-9_]+$/', $sTbl)) continue;
                    $sVal  = $sf['options_value'] ?? 'id';
                    $sLab  = $sf['options_label'] ?? 'name';
                    $sWhere = $sf['options_where'] ?? '';
                    $sSql  = "SELECT $sVal,$sLab FROM $sTbl";
                    if ($sWhere) $sSql .= " WHERE $sWhere";
                    try {
                        $sm = $db->query($sSql);
                        $repeaterOptionCache[$key][$sfKey] = $sm->fetchAll(PDO::FETCH_KEY_PAIR);
                    } catch (Throwable $e) {}
                }
                if (!empty($sf['options_json'])) {
                    $sOpts = json_decode($sf['options_json'], true);
                    if (is_array($sOpts)) $repeaterOptionCache[$key][$sfKey] = $sOpts;
                }
            }
        }
    } catch (Throwable $e) {}
}

$activeFilterCount = count(array_filter($activeFilters, fn($v) => $v !== '' && (!is_array($v) || array_filter($v))));
if ($dateFrom || $dateTo) $activeFilterCount++;

?>
<style>
:root{--fr-bg:#f8fafc;--fr-white:#fff;--fr-border:#e2e8f0;--fr-primary:#2563eb;--fr-primary-h:#1e40af;--fr-danger:#dc2626;--fr-success:#16a34a;--fr-warning:#d97706;--fr-text:#1e293b;--fr-muted:#64748b;--fr-radius:12px;--fr-shadow:0 4px 12px rgba(0,0,0,.06)}

/* toolbar */
.fr-toolbar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:12px}
.fr-search-box{display:flex;flex:1 1 200px;background:var(--fr-white);border:1px solid var(--fr-border);border-radius:var(--fr-radius);overflow:hidden;box-shadow:var(--fr-shadow);transition:border-color .2s}
.fr-search-box:focus-within{border-color:var(--fr-primary)}
.fr-search-box input{flex:1;border:none;outline:none;padding:9px 14px;font-size:14px;background:transparent;color:var(--fr-text)}
.fr-search-box button{background:var(--fr-primary);color:#fff;border:none;padding:8px 16px;font-size:13px;cursor:pointer;transition:background .2s}
.fr-search-box button:hover{background:var(--fr-primary-h)}

/* buttons */
.fr-btn{display:inline-flex;align-items:center;gap:5px;padding:8px 14px;border-radius:8px;font-size:13px;font-weight:600;text-decoration:none;border:none;cursor:pointer;transition:all .2s;white-space:nowrap}
.fr-btn-outline{background:var(--fr-white);border:1px solid var(--fr-border);color:var(--fr-text);box-shadow:var(--fr-shadow)}
.fr-btn-outline:hover{border-color:var(--fr-primary);color:var(--fr-primary)}
.fr-btn-export{background:var(--fr-success);color:#fff}
.fr-btn-export:hover{filter:brightness(1.1)}
.fr-btn-danger{background:var(--fr-danger);color:#fff}
.fr-btn-danger:hover{filter:brightness(1.1)}
.fr-badge-count{display:inline-flex;align-items:center;justify-content:center;background:var(--fr-danger);color:#fff;border-radius:50%;width:18px;height:18px;font-size:11px;font-weight:700;margin-left:2px}

/* per-page */
.fr-perpage{display:flex;align-items:center;gap:6px;font-size:13px;color:var(--fr-muted)}
.fr-perpage select{border:1px solid var(--fr-border);border-radius:7px;padding:4px 8px;font-size:13px;outline:none;cursor:pointer;background:var(--fr-white)}

/* col toggle */
.fr-col-toggle{position:relative;display:inline-block}
.fr-col-panel{display:none;position:absolute;top:calc(100% + 6px);left:0;background:var(--fr-white);border:1px solid var(--fr-border);border-radius:var(--fr-radius);box-shadow:0 8px 24px rgba(0,0,0,.1);padding:12px;z-index:200;min-width:180px;max-height:280px;overflow-y:auto}
.fr-col-panel label{display:flex;align-items:center;gap:8px;padding:4px 0;font-size:13px;cursor:pointer}
.fr-col-panel.open{display:block}

/* FILTER PANEL */
.fr-filter-bar{background:var(--fr-white);border:1px solid var(--fr-border);border-radius:var(--fr-radius);padding:16px;margin-bottom:14px;box-shadow:var(--fr-shadow);display:none}
.fr-filter-bar.open{display:block}
.fr-filter-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:12px;margin-bottom:12px}
.fr-filter-item label{display:block;font-size:11px;font-weight:700;color:var(--fr-muted);text-transform:uppercase;letter-spacing:.4px;margin-bottom:4px}
.fr-filter-item input,.fr-filter-item select{width:100%;box-sizing:border-box;border:1px solid var(--fr-border);border-radius:8px;padding:7px 10px;font-size:13px;outline:none;background:var(--fr-white);color:var(--fr-text);transition:border-color .2s}
.fr-filter-item input:focus,.fr-filter-item select:focus{border-color:var(--fr-primary)}
.fr-filter-range{display:flex;gap:6px}
.fr-filter-range input{flex:1}
.fr-filter-actions{display:flex;gap:8px}

/* STATS */
.fr-stats-wrap{display:none;margin-bottom:16px}
.fr-stats-wrap.open{display:block}
.fr-stats-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px}
.fr-stat-card{background:var(--fr-white);border:1px solid var(--fr-border);border-radius:var(--fr-radius);padding:14px 16px;box-shadow:var(--fr-shadow)}
.fr-stat-title{font-size:11px;font-weight:700;color:var(--fr-muted);text-transform:uppercase;letter-spacing:.4px;margin-bottom:8px}
.fr-stat-row{display:flex;justify-content:space-between;font-size:13px;color:var(--fr-text);padding:2px 0}
.fr-stat-row span:first-child{color:var(--fr-muted)}
.fr-stat-row span:last-child{font-weight:600}
.fr-dist-bar{display:flex;align-items:center;gap:8px;font-size:12px;margin:3px 0}
.fr-dist-bar-fill{height:8px;border-radius:4px;background:var(--fr-primary);opacity:.7;min-width:4px}
.fr-dist-label{flex:1;color:var(--fr-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.fr-dist-count{color:var(--fr-muted);font-weight:600;min-width:28px;text-align:right}

/* meta bar */
.fr-meta{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-bottom:14px;font-size:13px;color:var(--fr-muted)}
.fr-badge{padding:3px 10px;border-radius:20px;font-size:12px;font-weight:600;background:#e0e7ff;color:var(--fr-primary)}

/* BULK BAR */
.fr-bulk-bar{display:none;align-items:center;gap:10px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:var(--fr-radius);padding:10px 14px;margin-bottom:12px;font-size:13px;font-weight:600;color:var(--fr-primary)}
.fr-bulk-bar.visible{display:flex}
.fr-bulk-bar select{border:1px solid var(--fr-border);border-radius:7px;padding:6px 10px;font-size:13px;outline:none;background:var(--fr-white);cursor:pointer}

/* Sticky actions col */
.fr-table td.fr-act-col,
.fr-table th.fr-act-col{position:sticky;left:0;background:var(--fr-white);z-index:2;border-right:2px solid var(--fr-border);white-space:nowrap;min-width:100px}
.fr-table thead tr:first-child th.fr-act-col{background:#f1f5f9}
.fr-table thead tr:last-child th.fr-act-col{background:var(--fr-white)}
.fr-table tbody tr:hover td.fr-act-col{background:#f8fafc}
.fr-table tbody tr.fr-selected td.fr-act-col{background:#eff6ff}

/* MOBILE cards */
.fr-cards{display:block}
.fr-table-wrap{display:none}
.fr-card{background:var(--fr-white);border:1px solid var(--fr-border);border-radius:16px;padding:18px 18px 14px;margin-bottom:14px;box-shadow:var(--fr-shadow);position:relative;transition:transform .2s,box-shadow .2s}
.fr-card:hover{transform:translateY(-2px);box-shadow:0 10px 24px rgba(0,0,0,.08)}
.fr-card-actions{display:flex;gap:6px;margin-bottom:10px;flex-wrap:wrap}
.fr-card-actions a,.fr-card-actions button{font-size:12px;padding:5px 12px;border-radius:6px;text-decoration:none;font-weight:600;color:#fff;border:none;cursor:pointer}
.fr-edit-btn{background:var(--fr-primary)}
.fr-delete-btn{background:var(--fr-danger)}
.fr-field-label{font-size:11px;color:var(--fr-muted);margin-top:8px;text-transform:uppercase;letter-spacing:.4px}
.fr-field-value{font-size:14px;color:var(--fr-text);margin-bottom:2px;display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.fr-step-heading{font-size:12px;font-weight:700;color:var(--fr-primary);text-transform:uppercase;letter-spacing:.6px;margin:12px 0 4px;padding-bottom:4px;border-bottom:1px solid var(--fr-border)}
.fr-card-select{margin-right:8px;vertical-align:middle}

/* FK button */
.fr-fk-btn{display:inline-flex;align-items:center;gap:3px;background:none;border:1px solid var(--fr-primary);color:var(--fr-primary);border-radius:5px;padding:1px 7px;font-size:11px;cursor:pointer;font-weight:600;transition:all .15s;white-space:nowrap}
.fr-fk-btn:hover{background:var(--fr-primary);color:#fff}
.fr-fk-form{display:inline}

/* REPEATER */
.fr-repeater-btn{display:inline-flex;align-items:center;gap:4px;background:#f0fdf4;border:1px solid #86efac;color:#16a34a;border-radius:6px;padding:2px 9px;font-size:11px;cursor:pointer;font-weight:600;transition:all .15s;white-space:nowrap}
.fr-repeater-btn:hover{background:#16a34a;color:#fff}

/* Repeater Modal */
.fr-modal-overlay{display:none;position:fixed;inset:0;background:rgba(15,23,42,.45);backdrop-filter:blur(3px);z-index:1000;align-items:center;justify-content:center}
.fr-modal-overlay.open{display:flex}
.fr-modal{background:var(--fr-white);border-radius:18px;box-shadow:0 24px 60px rgba(0,0,0,.18);width:92%;max-width:860px;max-height:85vh;display:flex;flex-direction:column;overflow:hidden}
.fr-modal-head{display:flex;align-items:center;justify-content:space-between;padding:16px 22px;border-bottom:1px solid var(--fr-border);background:#f8fafc}
.fr-modal-head h3{font-size:15px;font-weight:700;color:var(--fr-text);margin:0}
.fr-modal-close{background:none;border:none;font-size:20px;cursor:pointer;color:var(--fr-muted);line-height:1;padding:0 4px;transition:color .15s}
.fr-modal-close:hover{color:var(--fr-danger)}
.fr-modal-body{padding:20px 22px;overflow-y:auto;flex:1}

/* Repeater table inside modal */
.fr-rep-table{width:100%;border-collapse:collapse;font-size:13px}
.fr-rep-table th{background:#f1f5f9;padding:8px 12px;text-align:left;font-size:11px;font-weight:700;color:var(--fr-primary);text-transform:uppercase;letter-spacing:.4px;border-bottom:2px solid var(--fr-border)}
.fr-rep-table td{padding:8px 12px;border-bottom:1px solid var(--fr-border);color:var(--fr-text);vertical-align:top}
.fr-rep-table tr:last-child td{border-bottom:none}
.fr-rep-table tr:hover td{background:#f8fafc}
.fr-rep-empty{color:var(--fr-muted);font-size:13px;padding:20px 0;text-align:center}

/* DESKTOP table */
@media(min-width:768px){
.fr-cards{display:none}
.fr-table-wrap{display:block;overflow-x:auto}
.fr-table{width:100%;border-collapse:collapse;font-size:14px}
.fr-table th,.fr-table td{padding:10px 14px;border-bottom:1px solid var(--fr-border);text-align:left;white-space:nowrap}
.fr-table thead tr:first-child th{background:#f1f5f9;font-size:11px;font-weight:700;color:var(--fr-primary);text-transform:uppercase;letter-spacing:.5px}
.fr-table thead tr:last-child th{background:var(--fr-white);color:var(--fr-text);cursor:pointer;user-select:none;font-weight:600}
.fr-table thead tr:last-child th:hover{background:#f8fafc}
.fr-table tbody tr:hover{background:#f8fafc}
.fr-table tbody tr.fr-selected{background:#eff6ff}
.fr-cb-col{width:36px;cursor:default !important;text-align:center !important}
}

/* Pagination */
.fr-pagination{display:flex;flex-wrap:wrap;align-items:center;gap:4px;margin-top:20px}
.fr-pagination a,.fr-pagination span{padding:6px 12px;border-radius:8px;font-size:13px;font-weight:600;text-decoration:none;background:var(--fr-white);border:1px solid var(--fr-border);color:var(--fr-text);transition:all .15s}
.fr-pagination a:hover{border-color:var(--fr-primary);color:var(--fr-primary)}
.fr-pagination .active{background:var(--fr-primary);color:#fff;border-color:var(--fr-primary)}
.fr-pagination .disabled{opacity:.4;pointer-events:none}

/* empty */
.fr-empty{text-align:center;padding:50px 20px;color:var(--fr-muted)}
.fr-empty svg{opacity:.3;margin-bottom:12px}
</style>

<!-- REPEATER MODAL -->
<div class="fr-modal-overlay" id="frRepeaterModal" onclick="frCloseModal(event)">
    <div class="fr-modal">
        <div class="fr-modal-head">
            <h3 id="frModalTitle">Repeater Data</h3>
            <button class="fr-modal-close" onclick="document.getElementById('frRepeaterModal').classList.remove('open')">✕</button>
        </div>
        <div class="fr-modal-body" id="frModalBody">
            <p class="fr-rep-empty">Loading…</p>
        </div>
    </div>
</div>

<!-- TOOLBAR -->
<form class="fr-toolbar" method="GET" id="frSearchForm">
    <?php foreach ($_GET as $k => $v): if (in_array($k, ['search','page','flt','date_from','date_to'])) continue; ?>
        <?php if (is_array($v)): foreach ($v as $vk => $vv): ?>
            <input type="hidden" name="<?=e($k)?>[<?=e($vk)?>]" value="<?=e($vv)?>">
        <?php endforeach; else: ?>
            <input type="hidden" name="<?=e($k)?>" value="<?=e($v)?>">
        <?php endif; ?>
    <?php endforeach; ?>

    <div class="fr-search-box">
        <input type="text" name="search" value="<?=e($search)?>" placeholder="Search records…">
        <button type="submit">Search</button>
    </div>

    <button type="button" class="fr-btn fr-btn-outline" onclick="togglePanel('frFilterBar')">
        🔍 Filters<?php if ($activeFilterCount): ?><span class="fr-badge-count"><?=$activeFilterCount?></span><?php endif; ?>
    </button>

    <?php if ($statsData): ?>
    <button type="button" class="fr-btn fr-btn-outline" onclick="togglePanel('frStatsWrap')">📊 Stats</button>
    <?php endif; ?>

    <div class="fr-col-toggle">
        <button type="button" class="fr-btn fr-btn-outline" onclick="toggleColPanel()">⚙ Columns</button>
        <div class="fr-col-panel" id="frColPanel">
            <?php foreach ($visibleColumns as $col): ?>
                <label>
                    <input type="checkbox" <?=!in_array($col,$hiddenCols)?'checked':''?>
                           onchange="toggleCol('<?=e($col)?>')">
                    <?=e($fieldMap[$col]['label'] ?? $col)?>
                </label>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="fr-perpage">
        Show
        <select onchange="location.href=buildUrl({limit:this.value,page:1})">
            <?php foreach ([5,10,25,50,100] as $n): ?>
                <option value="<?=$n?>" <?=$limit==$n?'selected':''?>><?=$n?></option>
            <?php endforeach; ?>
        </select>
        rows
    </div>

    <?php if (!empty($permission['can_read'])): ?>
        <a href="<?=buildUrl(['export'=>'csv'])?>" class="fr-btn fr-btn-export">⬇ Export CSV</a>
    <?php endif; ?>
</form>

<!-- ADVANCED FILTER PANEL -->
<div class="fr-filter-bar <?=$activeFilterCount?'open':''?>" id="frFilterBar">
    <form method="GET" id="frFilterForm">
        <?php
        // Preserve ALL current GET params except filter-specific ones (route included)
        $skipFilterKeys = ['flt', 'date_from', 'date_to', 'page'];
        foreach ($_GET as $k => $v):
            if (in_array($k, $skipFilterKeys)) continue;
        ?>
            <?php if (is_array($v)): foreach ($v as $vk => $vv): ?>
                <input type="hidden" name="<?=e($k)?>[<?=e($vk)?>]" value="<?=e($vv)?>">
            <?php endforeach; else: ?>
                <input type="hidden" name="<?=e($k)?>" value="<?=e($v)?>">
            <?php endif; ?>
        <?php endforeach; ?>

        <div class="fr-filter-grid">
            <div class="fr-filter-item">
                <label>📅 Created From</label>
                <input type="date" name="date_from" value="<?=e($dateFrom)?>">
            </div>
            <div class="fr-filter-item">
                <label>📅 Created To</label>
                <input type="date" name="date_to" value="<?=e($dateTo)?>">
            </div>

            <?php foreach ($visibleColumns as $col):
                $fmeta  = $fieldMap[$col] ?? [];
                $ftype  = $fmeta['field_type'] ?? 'text';
                if ($ftype === 'repeater') continue;
                $label  = $fmeta['label'] ?? $col;
                $curVal = $activeFilters[$col] ?? '';
            ?>

            <?php if (in_array($ftype, ['select','searchable_dropdown','radio','dropdown'])): ?>
                <div class="fr-filter-item">
                    <label><?=e($label)?></label>
                    <select name="flt[<?=e($col)?>]">
                        <option value="">— Any —</option>
                        <?php foreach ($optionCache[$col] ?? [] as $ov => $ol): ?>
                            <option value="<?=e($ov)?>" <?=$curVal==$ov?'selected':''?>><?=e($ol)?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

            <?php elseif (in_array($ftype, ['number','integer','decimal','currency'])): ?>
                <div class="fr-filter-item">
                    <label><?=e($label)?> (Range)</label>
                    <div class="fr-filter-range">
                        <input type="number" name="flt[<?=e($col)?>][min]" placeholder="Min"
                               value="<?=e(is_array($curVal)?($curVal['min']??''):'')?>" step="any">
                        <input type="number" name="flt[<?=e($col)?>][max]" placeholder="Max"
                               value="<?=e(is_array($curVal)?($curVal['max']??''):'')?>" step="any">
                    </div>
                </div>

            <?php elseif ($ftype === 'date'): ?>
                <div class="fr-filter-item">
                    <label><?=e($label)?></label>
                    <input type="date" name="flt[<?=e($col)?>]" value="<?=e(is_string($curVal)?$curVal:'')?>">
                </div>

            <?php elseif (in_array($ftype, ['text','textarea','email','tel','phone','url',''])): ?>
                <div class="fr-filter-item">
                    <label><?=e($label)?></label>
                    <input type="text" name="flt[<?=e($col)?>]" placeholder="Contains…"
                           value="<?=e(is_string($curVal)?$curVal:'')?>">
                </div>
            <?php endif; ?>

            <?php endforeach; ?>
        </div>

        <div class="fr-filter-actions">
            <button type="submit" class="fr-btn fr-btn-export">Apply Filters</button>
            <a href="<?=buildUrl(['flt'=>[],'date_from'=>'','date_to'=>'','page'=>1])?>"
               class="fr-btn fr-btn-outline">Clear All</a>
        </div>
    </form>
</div>

<!-- SUMMARY STATS -->
<?php if ($statsData): ?>
<div class="fr-stats-wrap" id="frStatsWrap">
    <div class="fr-stats-grid">
    <?php foreach ($statsData as $col => $stat): ?>
        <div class="fr-stat-card">
            <div class="fr-stat-title"><?=e($fieldMap[$col]['label'] ?? $col)?></div>
            <?php if ($stat['type'] === 'numeric'): ?>
                <div class="fr-stat-row"><span>Sum</span><span><?=number_format($stat['sum'])?></span></div>
                <div class="fr-stat-row"><span>Average</span><span><?=number_format($stat['avg'],2)?></span></div>
                <div class="fr-stat-row"><span>Min</span><span><?=$stat['min']?></span></div>
                <div class="fr-stat-row"><span>Max</span><span><?=$stat['max']?></span></div>
                <div class="fr-stat-row"><span>Count</span><span><?=number_format($stat['count'])?></span></div>
            <?php elseif ($stat['type'] === 'distribution'): ?>
                <?php $maxC = max(array_values($stat['data']) ?: [1]);
                foreach ($stat['data'] as $lbl => $cnt): $pct = round($cnt/$maxC*80); ?>
                <div class="fr-dist-bar">
                    <div class="fr-dist-label"><?=e($lbl ?: '(empty)')?></div>
                    <div class="fr-dist-bar-fill" style="width:<?=$pct?>px"></div>
                    <div class="fr-dist-count"><?=$cnt?></div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- META BAR -->
<div class="fr-meta">
    <span class="fr-badge"><?=$totalRows?> Records</span>
    <?php if ($search): ?>
        <span>Search: <strong><?=e($search)?></strong> &nbsp;
            <a href="<?=buildUrl(['search'=>'','page'=>1])?>" style="color:var(--fr-danger);text-decoration:none">✕</a>
        </span>
    <?php endif; ?>
    <?php if ($activeFilterCount): ?>
        <span style="color:var(--fr-warning)">⚡ <?=$activeFilterCount?> filter<?=$activeFilterCount>1?'s':''?> active</span>
    <?php endif; ?>
    <span style="margin-left:auto">Page <?=$page?> / <?=$totalPages?></span>
</div>

<!-- BULK ACTION BAR + FORM WRAPPER -->
<?php $hasBulk = !empty($permission['can_delete']) || !empty($permission['can_read']); ?>
<?php if ($hasBulk): ?>
<form method="POST" id="frBulkForm">
    <?php
    // Preserve route and other GET params as hidden inputs for POST
    foreach ($_GET as $k => $v) {
        if (is_array($v)) continue;
        echo '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    ?>
    <div class="fr-bulk-bar" id="frBulkBar">
        <span id="frBulkCount">0 selected</span>
        <select name="bulk_action">
            <?php if (!empty($permission['can_delete'])): ?>
                <option value="delete">🗑 Delete Selected</option>
            <?php endif; ?>
            <?php if (!empty($permission['can_read'])): ?>
                <option value="export_csv">⬇ Export Selected CSV</option>
            <?php endif; ?>
        </select>
        <button type="submit" class="fr-btn fr-btn-danger" onclick="return confirmBulk(this.form)">Apply</button>
        <button type="button" class="fr-btn fr-btn-outline" onclick="clearSelection()">Clear</button>
    </div>
<?php endif; ?>

<?php if (!$records): ?>
<div class="fr-empty">
    <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
        <path d="M9 17H7A5 5 0 0 1 7 7h2"/><path d="M15 7h2a5 5 0 0 1 0 10h-2"/>
        <line x1="8" y1="12" x2="16" y2="12"/>
    </svg>
    <p>No records found<?=$search?' for "'.e($search).'"':''?></p>
</div>
<?php if ($hasBulk) echo '</form>'; return; endif; ?>

<?php
/*
 * ─────────────────────────────────────────────
 *  HELPER: render a single cell value
 *  Returns HTML string (already escaped inside)
 * ─────────────────────────────────────────────
 */
function frRenderCell(
    string $fieldKey,
    $rawVal,
    array $fieldMap,
    array $optionCache,
    array $repeaterMeta,
    array $repeaterOptionCache = []
): string {
    $fmeta = $fieldMap[$fieldKey] ?? [];
    $ftype = $fmeta['field_type'] ?? 'text';

    /* ── REPEATER ── */
    if ($ftype === 'repeater') {
        $rows = is_string($rawVal) ? json_decode($rawVal, true) : (is_array($rawVal) ? $rawVal : []);
        if (!is_array($rows) || empty($rows)) {
            return '<span style="color:var(--fr-muted);font-size:12px">—</span>';
        }
        $count = count($rows);
        $label = e($fmeta['label'] ?? $fieldKey);

        // Build subCols with options meta for the modal
        $subCols = [];
        if (!empty($repeaterMeta[$fieldKey])) {
            foreach ($repeaterMeta[$fieldKey] as $sf) {
                $col = [
                    'key'          => $sf['field_key'],
                    'label'        => $sf['label'] ?? $sf['field_key'],
                    'options_form_key' => $sf['options_form_key'] ?? '',
                ];
                // Embed option map so JS can resolve labels
                if (!empty($repeaterOptionCache[$fieldKey][$sf['field_key']])) {
                    $col['options'] = $repeaterOptionCache[$fieldKey][$sf['field_key']];
                }
                $subCols[] = $col;
            }
        } else {
            // Infer columns from first row
            if (!empty($rows[0]) && is_array($rows[0])) {
                foreach (array_keys($rows[0]) as $k) {
                    $subCols[] = [
                        'key'          => $k,
                        'label'        => ucfirst(str_replace('_', ' ', $k)),
                        'options_form_key' => '',
                    ];
                }
            }
        }

        // NOTE: JSON_HEX_QUOT must NOT be used — it converts " to \u0022 which corrupts
        // JSON property-name delimiters. e() (ENT_QUOTES) then encodes the & in \u0022
        // to &amp; making \u0026quot; — JSON.parse() fails. Use JSON_HEX_APOS only so
        // single quotes are safe, and let e() encode " as &quot; which the browser
        // automatically decodes back to " when reading the data-* attribute.
        $jsonData    = e(json_encode($rows,     JSON_HEX_APOS));
        $subColsJson = e(json_encode($subCols,  JSON_HEX_APOS));

        return '<button type="button" class="fr-repeater-btn"
                    onclick="frShowRepeater(this)"
                    data-label="'.$label.'"
                    data-rows="'.$jsonData.'"
                    data-cols="'.$subColsJson.'">
                    📋 '.$count.' row'.($count===1?'':'s').'
                </button>';
    }

    /* ── SYSTEM / INTERNAL FIELD TYPES ─────────────────────────────────────
       hidden and session fields store internal values (e.g. session IDs,
       foreign keys, auto-generated tokens). Show their raw value with a
       subtle 'sys' badge so admins/staff can see what's stored.
    ── */
    // hidden/session types store raw internal values (tokens, IDs) — show with monospace + sys badge
    // is_system_field fields (e.g. business_status) have readable values — render normally below
    if (in_array($ftype, ['hidden', 'session'])) {
        $raw = htmlspecialchars((string)$rawVal, ENT_QUOTES);
        if ($raw === '' || $rawVal === null) {
            return '<span style="color:var(--fr-muted);font-size:12px">—</span>';
        }
        return '<span style="font-family:monospace;font-size:11px;background:var(--fr-surface2,#f1f5f9);'
             . 'border:1px solid var(--fr-border);border-radius:4px;padding:2px 6px;color:var(--fr-text2,#475569)">'
             . $raw
             . '</span>'
             . ' <span style="font-size:9px;background:#e0e7ff;color:#4338ca;border-radius:3px;'
             . 'padding:1px 4px;font-weight:700;vertical-align:middle">sys</span>';
    }

    /* ── FK with options_table ── */
    $displayVal = formatValue($fieldKey, $rawVal, $fieldMap, $optionCache);

    if (!empty($fmeta['options_table']) && !empty($fmeta['options_form_key']) && $rawVal !== '' && $rawVal !== null) {
        $targetForm  = e($fmeta['options_form_key']);
        $targetRoute = urlencode('/form/list/' . $fmeta['options_form_key']);
        $displayVal .= ' <form method="POST" class="fr-fk-form">
            <input type="hidden" name="fk_store_key" value="'.e($fieldKey).'">
            <input type="hidden" name="fk_store_val" value="'.e($rawVal).'">
            <input type="hidden" name="fk_redirect"  value="app.php?route='.$targetRoute.'">
            <button type="submit" class="fr-fk-btn" title="View in '.$targetForm.'">🔗 View</button>
        </form>';
    }

    return $displayVal;
}
?>

<!-- MOBILE CARDS -->
<div class="fr-cards">
<?php foreach ($records as $row): ?>
<div class="fr-card">
    <?php if (!empty($permission['can_delete']) || !empty($permission['can_update'])): ?>
    <div class="fr-card-actions">
        <?php if (!empty($permission['can_delete'])): ?>
            <input type="checkbox" class="fr-cb fr-card-select"
                   name="bulk_ids[]" value="<?=$row['id']?>" onchange="updateBulkBar()">
        <?php endif; ?>
        <?php if (!empty($permission['can_update'])): ?>
            <a href="form_edit_data.php?form_key=<?=e($formKey)?>&id=<?=e($row['id'])?>" class="fr-edit-btn">✏ Edit</a>
        <?php endif; ?>
        <?php if (!empty($permission['can_delete'])): ?>
            <form method="POST" action="app.php?route=/form/delete" style="display:inline">
    <input type="hidden" name="form_key" value="<?=e($formKey)?>">
    <input type="hidden" name="id" value="<?=e($row['id'])?>">
    <button type="submit"
        onclick="return confirm('Delete this record?')">
        🗑 Delete
    </button>
</form>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php foreach ($steps as $step): ?>
        <?php if (empty($fieldsByStep[$step['step_key']])) continue; ?>
        <?php if ($step['label']): ?><div class="fr-step-heading"><?=e($step['label'])?></div><?php endif; ?>
        <?php foreach ($fieldsByStep[$step['step_key']] as $field): ?>
            <?php if (in_array($field['field_key'], $hiddenCols)) continue; ?>
            <div class="fr-field-label"><?=e($field['label'])?></div>
            <div class="fr-field-value">
                <?=frRenderCell($field['field_key'], $row[$field['field_key']] ?? '', $fieldMap, $optionCache, $repeaterMeta, $repeaterOptionCache)?>
            </div>
        <?php endforeach; ?>
    <?php endforeach; ?>
</div>
<?php endforeach; ?>
</div>

<!-- DESKTOP TABLE -->
<div class="fr-table-wrap">
<table class="fr-table">
<thead>
<tr>
    <?php if (!empty($permission['can_delete'])): ?><th class="fr-cb-col"></th><?php endif; ?>
    <!-- Actions sticky header (spans 1 col) -->
    <?php if (!empty($permission['can_update']) || !empty($permission['can_delete'])): ?>
        <th class="fr-act-col">Actions</th>
    <?php endif; ?>
    <?php foreach ($steps as $step):
        $cc = 0;
        foreach ($fieldsByStep[$step['step_key']] ?? [] as $f) {
            if (!in_array($f['field_key'], $hiddenCols)) $cc++;
        }
        if (!$cc) continue;
    ?><th colspan="<?=$cc?>"><?=e($step['label'])?></th><?php endforeach; ?>
</tr>
<tr>
    <?php if (!empty($permission['can_delete'])): ?>
        <th class="fr-cb-col" onclick="event.stopPropagation()">
            <input type="checkbox" id="frSelectAll" onchange="selectAll(this.checked)">
        </th>
    <?php endif; ?>
    <?php if (!empty($permission['can_update']) || !empty($permission['can_delete'])): ?>
        <th class="fr-act-col" style="cursor:default"><!-- sub-header --></th>
    <?php endif; ?>
    <?php foreach ($steps as $step): ?>
        <?php foreach ($fieldsByStep[$step['step_key']] ?? [] as $field): ?>
            <?php if (in_array($field['field_key'], $hiddenCols)) continue; ?>
            <?php $col=$field['field_key']; $ftype=$fieldMap[$col]['field_type']??'text';
                  $sortable = ($ftype !== 'repeater');
                  $nd = ($sortCol===$col && $sortDir==='ASC') ? 'DESC' : 'ASC'; ?>
            <th <?=$sortable?"onclick=\"location.href='".buildUrl(['sort'=>$col,'dir'=>$nd,'page'=>1])."'\"":''?>>
                <?=e($field['label'])?> <?=$sortable?sortArrow($col,$sortCol,$sortDir):''?>
            </th>
        <?php endforeach; ?>
    <?php endforeach; ?>
</tr>
</thead>
<tbody>
<?php foreach ($records as $row): ?>
<tr>
    <?php if (!empty($permission['can_delete'])): ?>
        <td class="fr-cb-col" onclick="event.stopPropagation()">
            <input type="checkbox" class="fr-cb" name="bulk_ids[]"
                   value="<?=$row['id']?>" onchange="updateBulkBar()">
        </td>
    <?php endif; ?>

    <!-- ACTIONS — sticky first data column -->
    <?php if (!empty($permission['can_update']) || !empty($permission['can_delete'])): ?>
    <td class="fr-act-col">
        <?php if (!empty($permission['can_update'])): ?>
            <a href="form_edit_data.php?form_key=<?=e($formKey)?>&id=<?=e($row['id'])?>"
               style="margin-right:6px;color:var(--fr-primary);font-weight:600;font-size:13px;text-decoration:none">✏ Edit</a>
        <?php endif; ?>
        <?php if (!empty($permission['can_delete'])): ?>
            <a href="form_delete.php?form_key=<?=e($formKey)?>&id=<?=e($row['id'])?>"
               style="color:var(--fr-danger);font-weight:600;font-size:13px;text-decoration:none"
               onclick="return confirm('Delete this record?')">🗑 Del</a>
        <?php endif; ?>
    </td>
    <?php endif; ?>

    <?php foreach ($steps as $step): ?>
        <?php foreach ($fieldsByStep[$step['step_key']] ?? [] as $field): ?>
            <?php if (in_array($field['field_key'], $hiddenCols)) continue; ?>
            <td><?=frRenderCell($field['field_key'], $row[$field['field_key']] ?? '', $fieldMap, $optionCache, $repeaterMeta, $repeaterOptionCache)?></td>
        <?php endforeach; ?>
    <?php endforeach; ?>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>

<?php if ($hasBulk): ?></form><?php endif; ?>

<!-- PAGINATION -->
<div class="fr-pagination">
    <?php if ($page>1): ?><a href="<?=buildUrl(['page'=>$page-1])?>">← Prev</a>
    <?php else: ?><span class="disabled">← Prev</span><?php endif; ?>
    <?php
    $win=[]; for($i=1;$i<=$totalPages;$i++) if($i===1||$i===$totalPages||abs($i-$page)<=2) $win[]=$i;
    $prev=null;
    foreach($win as $i):
        if($prev!==null && $i-$prev>1) echo '<span>…</span>';
        if($i===$page) echo '<span class="active">'.$i.'</span>';
        else echo '<a href="'.buildUrl(['page'=>$i]).'">'.$i.'</a>';
        $prev=$i;
    endforeach; ?>
    <?php if ($page<$totalPages): ?><a href="<?=buildUrl(['page'=>$page+1])?>">Next →</a>
    <?php else: ?><span class="disabled">Next →</span><?php endif; ?>
</div>

<!-- JS -->
<script>
function buildUrl(overrides){
    const p=new URLSearchParams(window.location.search);
    for(const[k,v]of Object.entries(overrides)) p.set(k,v);
    p.delete('export');
    return'?'+p.toString();
}
function togglePanel(id){ document.getElementById(id).classList.toggle('open'); }
function toggleColPanel(){ document.getElementById('frColPanel').classList.toggle('open'); }
document.addEventListener('click',function(e){
    const panel=document.getElementById('frColPanel');
    if(panel&&!panel.closest('.fr-col-toggle').contains(e.target)) panel.classList.remove('open');
});
function toggleCol(col){
    const p=new URLSearchParams(window.location.search);
    let h=(p.get('hide')||'').split(',').filter(Boolean);
    h=h.includes(col)?h.filter(c=>c!==col):[...h,col];
    p.set('hide',h.join(','));p.set('page',1);
    window.location.search=p.toString();
}
function updateBulkBar(){
    const checked=document.querySelectorAll('.fr-cb:checked');
    const bar=document.getElementById('frBulkBar');
    const counter=document.getElementById('frBulkCount');
    if(!bar) return;
    if(checked.length>0){ bar.classList.add('visible'); counter.textContent=checked.length+' selected'; }
    else bar.classList.remove('visible');
    const all=document.querySelectorAll('.fr-cb');
    const sa=document.getElementById('frSelectAll');
    if(sa) sa.checked=all.length>0&&checked.length===all.length;
}
function selectAll(checked){
    document.querySelectorAll('.fr-cb').forEach(cb=>{
        cb.checked=checked;
        const row=cb.closest('tr');
        if(row) row.classList.toggle('fr-selected',checked);
    });
    updateBulkBar();
}
document.addEventListener('change',function(e){
    if(e.target.classList.contains('fr-cb')){
        const row=e.target.closest('tr');
        if(row) row.classList.toggle('fr-selected',e.target.checked);
        updateBulkBar();
    }
});
function clearSelection(){
    document.querySelectorAll('.fr-cb').forEach(cb=>cb.checked=false);
    const sa=document.getElementById('frSelectAll');
    if(sa) sa.checked=false;
    document.querySelectorAll('tr.fr-selected').forEach(r=>r.classList.remove('fr-selected'));
    updateBulkBar();
}
function confirmBulk(form){
    const action=form.querySelector('[name="bulk_action"]').value;
    const count=document.querySelectorAll('.fr-cb:checked').length;
    if(!count){ alert('No records selected.'); return false; }
    if(action==='delete') return confirm('Delete '+count+' record(s)? This cannot be undone.');
    return true;
}

/* ── REPEATER MODAL ── */
function frShowRepeater(btn) {
    const label = btn.dataset.label || 'Repeater';
    const rows  = JSON.parse(btn.dataset.rows || '[]');
    const cols  = JSON.parse(btn.dataset.cols  || '[]');

    document.getElementById('frModalTitle').textContent = label;

    let html = '';
    if (!rows.length) {
        html = '<p class="fr-rep-empty">No rows found.</p>';
    } else {
        // Build column list from meta or first row
        const colList = cols.length ? cols :
            Object.keys(rows[0]).map(k => ({
                key: k,
                label: k.replace(/_/g,' ').replace(/\b\w/g,c=>c.toUpperCase()),
                options_form_key: '',
                options: null
            }));

        html += '<div style="overflow-x:auto"><table class="fr-rep-table"><thead><tr>';
        html += '<th>#</th>';
        colList.forEach(c => { html += '<th>' + frEsc(c.label) + '</th>'; });
        html += '</tr></thead><tbody>';

        rows.forEach((row, idx) => {
            html += '<tr><td style="color:var(--fr-muted);font-size:12px">' + (idx+1) + '</td>';
            colList.forEach(c => {
                const rawVal = row[c.key] ?? '';

                // Resolve label from options map if available
                let displayVal = String(rawVal);
                if (c.options && rawVal !== '' && rawVal !== null) {
                    const resolved = c.options[rawVal] ?? c.options[String(rawVal)];
                    if (resolved !== undefined) displayVal = String(resolved);
                }

                let cellHtml = frEsc(displayVal);

                // Add FK View link if options_form_key is set and raw value is non-empty
                if (c.options_form_key && rawVal !== '' && rawVal !== null) {
                    const targetRoute = encodeURIComponent('/form/list/' + c.options_form_key);
                    cellHtml += ' <button type="button" class="fr-fk-btn" style="vertical-align:middle"'
                        + ' onclick="frFkNavigate(' + JSON.stringify(c.key) + ',' + JSON.stringify(String(rawVal)) + ',' + JSON.stringify(c.options_form_key) + ',\'' + targetRoute + '\')"'
                        + ' title="View in ' + frEsc(c.options_form_key) + '">🔗 View</button>';
                }

                html += '<td>' + cellHtml + '</td>';
            });
            html += '</tr>';
        });
        html += '</tbody></table></div>';
        html += '<div style="margin-top:10px;font-size:12px;color:var(--fr-muted)">' + rows.length + ' row' + (rows.length===1?'':'s') + ' total</div>';
    }

    document.getElementById('frModalBody').innerHTML = html;
    document.getElementById('frRepeaterModal').classList.add('open');
}

/* FK navigate from inside repeater modal — POST via a temp form */
function frFkNavigate(fieldKey, rawVal, formKey, targetRoute) {
    const f = document.createElement('form');
    f.method = 'POST';
    f.style.display = 'none';

    const add = (n, v) => { const i = document.createElement('input'); i.type='hidden'; i.name=n; i.value=v; f.appendChild(i); };
    add('fk_store_key', fieldKey);
    add('fk_store_val', rawVal);
    add('fk_redirect',  'app.php?route=' + targetRoute);

    document.body.appendChild(f);
    f.submit();
}

function frCloseModal(e) {
    if (e.target === document.getElementById('frRepeaterModal')) {
        document.getElementById('frRepeaterModal').classList.remove('open');
    }
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') document.getElementById('frRepeaterModal').classList.remove('open');
});

function frEsc(str) {
    return str.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
</script>