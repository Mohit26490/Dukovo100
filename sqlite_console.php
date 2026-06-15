<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

require 'db.php';

if (!isset($_SESSION['admin_id'])) {
    http_response_code(403);
    die('Access Denied');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['csrf_token'];

// Extended danger patterns
$dangerPatterns = [
    '/\bDROP\s+DATABASE\b/i',
    '/\bATTACH\s+DATABASE\b/i',
    '/\bDETACH\s+DATABASE\b/i',
    '/\bPRAGMA\s+writable_schema\s*=\s*1\b/i',
    '/\bPRAGMA\s+writable_schema\s*=\s*ON\b/i',
    '/\bPRAGMA\s+writable_schema\s*=\s*YES\b/i',
    '/\bLOAD_EXTENSION\b/i',
];

$writeKeywords = '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE|VACUUM|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE|REINDEX|ANALYZE)\b/i';
$readKeywords  = '/^\s*(SELECT|PRAGMA|WITH|EXPLAIN|EXPLAIN\s+QUERY\s+PLAN)\b/i';

$result   = [];
$error    = null;
$success  = null;
$query    = $_POST['query'] ?? '';
$mode     = $_POST['mode'] ?? 'safe';
$time     = null;
$rowCount = 0;

// ── VIEW MANAGER ACTIONS ─────────────────────────────────
$viewAction  = $_POST['view_action'] ?? '';
$viewError   = null;
$viewSuccess = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $viewAction) {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $viewError = 'Invalid CSRF token.';
    } else {
        try {
            if ($viewAction === 'create_view') {
                $vName = trim($_POST['view_name'] ?? '');
                $vSql  = trim($_POST['view_sql'] ?? '');
                $vReplace = isset($_POST['view_replace']) ? 'OR REPLACE' : '';
                if (!$vName || !$vSql) throw new RuntimeException('View name and SELECT query are required.');
                if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $vName)) throw new RuntimeException('Invalid view name. Use letters, numbers, underscores only.');
                $pdo->exec("CREATE $vReplace VIEW \"$vName\" AS $vSql");
                $viewSuccess = "View '$vName' created successfully.";
            } elseif ($viewAction === 'drop_view') {
                $vName = trim($_POST['drop_view_name'] ?? '');
                if (!$vName) throw new RuntimeException('No view name specified.');
                $pdo->exec("DROP VIEW IF EXISTS \"$vName\"");
                $viewSuccess = "View '$vName' dropped successfully.";
            }
        } catch (Throwable $e) {
            $viewError = $e->getMessage();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$viewAction) {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $error = 'Invalid CSRF token. Refresh page and try again.';
    } elseif (!trim($query)) {
        $error = 'Please enter a SQL query first.';
    } else {
        foreach ($dangerPatterns as $pattern) {
            if (preg_match($pattern, $query)) {
                $error = 'Dangerous query blocked by the protection layer.';
                break;
            }
        }

        if (!$error) {
            try {
                $start   = microtime(true);
                $queries = array_values(array_filter(array_map('trim', explode(';', $query))));

                foreach ($queries as $q) {
                    if (!$q) continue;
                    $isRead  = preg_match($readKeywords, $q);
                    $isWrite = preg_match($writeKeywords, $q);

                    if (!$isRead && !$isWrite) {
                        throw new RuntimeException('Unsupported or unrecognised statement: ' . htmlspecialchars($q));
                    }

                    if ($mode === 'safe' && $isWrite) {
                        throw new RuntimeException('Safe mode is ON. Write queries are blocked. Switch to Power Mode to continue.');
                    }

                    if ($isRead) {
                        $stmt = $pdo->query($q);
                        $data = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                        $rowCount += count($data);
                        $result[] = ['type' => 'table', 'data' => $data, 'query' => $q];
                    } else {
                        $affected  = $pdo->exec($q);
                        $rowCount += (int)$affected;
                        $result[] = [
                            'type'  => 'message',
                            'msg'   => 'Executed successfully. Rows affected: ' . (int)$affected,
                            'query' => $q,
                        ];
                    }
                }

                $time    = round((microtime(true) - $start) * 1000, 2);
                $success = 'All ' . count($queries) . ' statement(s) executed in ' . $time . ' ms.';
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    }
}

// Sidebar metadata
$tables   = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$views    = $pdo->query("SELECT name,sql FROM sqlite_master WHERE type='view' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$viewNames = array_column($views, 'name');
$triggers = $pdo->query("SELECT name FROM sqlite_master WHERE type='trigger' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$indexes  = $pdo->query("SELECT name,tbl_name FROM sqlite_master WHERE type='index' AND name NOT LIKE 'sqlite_%' ORDER BY tbl_name,name")->fetchAll(PDO::FETCH_ASSOC);

// SQLite version
$sqliteVer = $pdo->query('SELECT sqlite_version()')->fetchColumn();

// View details for manager
$viewDetails = [];
foreach ($views as $v) {
    try {
        $cols = $pdo->query("PRAGMA table_info(\"{$v['name']}\")")->fetchAll(PDO::FETCH_ASSOC);
        $cnt  = $pdo->query("SELECT count(*) FROM \"{$v['name']}\"")->fetchColumn();
        $viewDetails[$v['name']] = ['cols' => $cols, 'count' => $cnt, 'sql' => $v['sql']];
    } catch(Throwable $e) {
        $viewDetails[$v['name']] = ['cols' => [], 'count' => '?', 'sql' => $v['sql']];
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1">
<title>⚡ God Mode DB Console</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;600;700&family=Syne:wght@600;800&display=swap" rel="stylesheet">
<style>
/* ─── TOKENS ─────────────────────────────────────── */
:root{
    --bg:       #050810;
    --surface:  #0c1120;
    --surface2: #111827;
    --border:   #1e2d42;
    --border2:  #2a3f5a;
    --text:     #e2eaf7;
    --muted:    #607898;
    --accent:   #00e5ff;
    --accent2:  #7c3aed;
    --green:    #10d98a;
    --red:      #f23d5c;
    --amber:    #f5a623;
    --violet:   #a78bfa;
    --font-ui:  'Syne', sans-serif;
    --font-code:'JetBrains Mono', monospace;
    --radius:   12px;
    --shadow:   0 4px 24px rgba(0,0,0,.5);
}

/* ─── RESET ──────────────────────────────────────── */
*{box-sizing:border-box;margin:0;padding:0;}
html,body{height:100%;background:var(--bg);color:var(--text);font-family:var(--font-ui);font-size:15px;line-height:1.6;}
::selection{background:var(--accent);color:#000;}
::-webkit-scrollbar{width:6px;height:6px;}
::-webkit-scrollbar-track{background:var(--surface);}
::-webkit-scrollbar-thumb{background:var(--border2);border-radius:99px;}

/* ─── LAYOUT ─────────────────────────────────────── */
.app{display:flex;flex-direction:column;height:100vh;overflow:hidden;}
.topbar{
    flex-shrink:0;
    display:flex;align-items:center;gap:12px;
    padding:10px 16px;
    background:var(--surface);
    border-bottom:1px solid var(--border);
    position:relative;z-index:50;
}
.topbar-logo{
    font-family:var(--font-ui);font-weight:800;font-size:17px;
    background:linear-gradient(90deg,var(--accent),var(--accent2));
    -webkit-background-clip:text;-webkit-text-fill-color:transparent;
    white-space:nowrap;
}
.topbar-sub{font-size:11px;color:var(--muted);font-family:var(--font-code);}
.topbar-spacer{flex:1;}
.topbar-pill{
    font-size:11px;font-family:var(--font-code);
    padding:4px 10px;border-radius:99px;
    background:rgba(0,229,255,.08);border:1px solid rgba(0,229,255,.2);
    color:var(--accent);
}
/* Tab nav in topbar */
.topbar-tabs{display:flex;gap:4px;margin-left:12px;}
.tab-btn{
    font-family:var(--font-ui);font-size:12px;font-weight:600;
    padding:6px 14px;border-radius:8px;border:1px solid var(--border);
    background:transparent;color:var(--muted);cursor:pointer;
    transition:all .2s;
}
.tab-btn:hover{color:var(--text);border-color:var(--border2);}
.tab-btn.active{
    background:linear-gradient(135deg,rgba(0,229,255,.15),rgba(124,58,237,.15));
    border-color:var(--accent);color:var(--accent);
}
.tab-btn .tab-icon{margin-right:5px;}

.btn-sidebar-toggle{
    display:none;
    background:var(--surface2);border:1px solid var(--border2);
    color:var(--text);padding:7px 10px;border-radius:9px;cursor:pointer;font-size:16px;
}
.body-wrap{display:flex;flex:1;overflow:hidden;}

/* ─── SIDEBAR ────────────────────────────────────── */
.sidebar{
    width:240px;flex-shrink:0;
    background:var(--surface);border-right:1px solid var(--border);
    overflow-y:auto;display:flex;flex-direction:column;
    transition:transform .25s ease;
}
.sidebar-inner{padding:12px 10px;flex:1;}
.sb-section{margin-bottom:18px;}
.sb-head{
    font-size:10px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;
    color:var(--muted);padding:0 6px 6px;
    display:flex;align-items:center;gap:6px;
}
.sb-head svg{opacity:.6;}
.sb-item{
    display:flex;align-items:center;gap:8px;
    padding:7px 8px;border-radius:8px;cursor:pointer;
    font-family:var(--font-code);font-size:12px;color:#b0c4de;
    transition:background .15s,color .15s;
}
.sb-item:hover{background:#172035;color:var(--accent);}
.sb-item-icon{width:16px;text-align:center;font-size:12px;flex-shrink:0;}
.sb-empty{font-size:11px;color:var(--muted);padding:4px 8px;}
.sb-badge{
    margin-left:auto;font-size:10px;
    background:rgba(0,229,255,.1);color:var(--accent);
    padding:1px 6px;border-radius:99px;border:1px solid rgba(0,229,255,.2);
}
.sb-badge-violet{
    background:rgba(167,139,250,.12);color:var(--violet);
    border:1px solid rgba(167,139,250,.25);
}

/* ─── MAIN ───────────────────────────────────────── */
.main{flex:1;display:flex;flex-direction:column;overflow:hidden;}

/* Tab panels */
.tab-panel{display:none;flex:1;flex-direction:column;overflow:hidden;}
.tab-panel.active{display:flex;}

/* ─── SQL CONSOLE (existing) ─────────────────────── */
.editor-wrap{
    flex-shrink:0;
    padding:14px 16px 10px;
    border-bottom:1px solid var(--border);
    background:var(--surface);
}
.editor-label{font-size:11px;color:var(--muted);margin-bottom:6px;font-family:var(--font-code);letter-spacing:.05em;}
.query-editor{
    width:100%;resize:vertical;
    background:var(--bg);color:var(--text);
    border:1px solid var(--border2);border-radius:10px;
    padding:12px 14px;
    font-family:var(--font-code);font-size:13px;line-height:1.65;
    min-height:130px;max-height:320px;
    outline:none;
    transition:border-color .2s,box-shadow .2s;
    tab-size:2;
}
.query-editor:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(0,229,255,.1);}
.toolbar{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;align-items:center;}
.btn{
    display:inline-flex;align-items:center;gap:6px;
    padding:8px 13px;border-radius:9px;border:none;
    font-family:var(--font-ui);font-size:13px;font-weight:600;
    cursor:pointer;transition:opacity .15s,transform .1s,box-shadow .15s;
    white-space:nowrap;
}
.btn:active{transform:scale(.97);}
.btn-ghost{background:var(--surface2);color:var(--text);border:1px solid var(--border2);}
.btn-ghost:hover{border-color:var(--accent);color:var(--accent);}
.btn-run{
    background:linear-gradient(135deg,var(--accent),#00b8cc);
    color:#001a1f;box-shadow:0 0 20px rgba(0,229,255,.25);
}
.btn-run:hover{box-shadow:0 0 28px rgba(0,229,255,.45);}
.btn-violet{
    background:linear-gradient(135deg,var(--accent2),#9333ea);
    color:#fff;box-shadow:0 0 16px rgba(124,58,237,.3);
}
.btn-violet:hover{box-shadow:0 0 24px rgba(124,58,237,.5);}
.btn-danger{background:rgba(242,61,92,.15);color:var(--red);border:1px solid rgba(242,61,92,.3);}
.btn-danger:hover{background:rgba(242,61,92,.25);border-color:var(--red);}
.btn-sm{padding:5px 10px;font-size:12px;}
.mode-block{
    margin-left:auto;display:flex;align-items:center;gap:10px;
    background:var(--surface2);border:1px solid var(--border);
    border-radius:10px;padding:5px 10px;
}
.mode-block label{font-size:11px;color:var(--muted);}
.mode-select{
    background:var(--bg);color:var(--text);
    border:1px solid var(--border2);border-radius:8px;
    padding:5px 8px;font-family:var(--font-code);font-size:12px;
    cursor:pointer;outline:none;
}
.mode-select:focus{border-color:var(--accent);}
.mode-badge{
    font-size:10px;padding:3px 8px;border-radius:99px;
    font-family:var(--font-code);font-weight:600;
}
.mode-safe{background:rgba(16,217,138,.12);color:var(--green);border:1px solid rgba(16,217,138,.3);}
.mode-power{background:rgba(245,166,35,.12);color:var(--amber);border:1px solid rgba(245,166,35,.3);}

/* ─── RESULTS PANE ───────────────────────────────── */
.results{flex:1;overflow-y:auto;padding:14px 16px;}
.alert{
    display:flex;align-items:flex-start;gap:10px;
    padding:11px 14px;border-radius:10px;margin-bottom:12px;
    font-size:13px;font-family:var(--font-code);line-height:1.5;
}
.alert-error{background:rgba(242,61,92,.1);border:1px solid rgba(242,61,92,.35);color:#fca5a5;}
.alert-ok{background:rgba(16,217,138,.08);border:1px solid rgba(16,217,138,.3);color:#6ee7b7;}
.meta-bar{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:14px;}
.pill{
    font-size:11px;padding:4px 10px;border-radius:99px;
    background:var(--surface2);border:1px solid var(--border2);
    color:#94a3b8;font-family:var(--font-code);
    display:flex;align-items:center;gap:5px;
}
.pill-accent{color:var(--accent);border-color:rgba(0,229,255,.25);background:rgba(0,229,255,.07);}
.pill-violet{color:var(--violet);border-color:rgba(167,139,250,.25);background:rgba(167,139,250,.07);}
.result-block{margin-bottom:24px;}
.result-qlabel{
    font-family:var(--font-code);font-size:11px;
    color:var(--accent);margin-bottom:8px;
    background:rgba(0,229,255,.05);border:1px solid rgba(0,229,255,.12);
    border-radius:7px;padding:6px 10px;
    word-break:break-all;
}
.result-qlabel span{color:var(--muted);}
.table-wrap{
    overflow:auto;border:1px solid var(--border);
    border-radius:10px;max-height:420px;
}
table{width:100%;border-collapse:collapse;background:var(--surface);font-family:var(--font-code);font-size:12px;min-width:480px;}
thead{position:sticky;top:0;z-index:2;}
th{
    background:#0d1626;padding:9px 12px;
    text-align:left;color:var(--muted);font-weight:600;letter-spacing:.06em;font-size:11px;
    border-bottom:1px solid var(--border2);white-space:nowrap;
}
td{padding:8px 12px;border-bottom:1px solid var(--border);vertical-align:top;color:#cfe0f7;}
tr:last-child td{border-bottom:none;}
tr:hover td{background:rgba(255,255,255,.025);}
.null-cell{color:var(--muted);font-style:italic;}
.empty-hint{
    color:var(--muted);font-size:13px;font-family:var(--font-code);
    padding:36px 20px;text-align:center;
    border:1px dashed var(--border);border-radius:10px;
}
.result-actions{display:flex;gap:8px;margin-top:8px;}

/* ─── QUICK-SNIPPETS DRAWER ──────────────────────── */
.snippets-bar{
    flex-shrink:0;
    padding:8px 16px;
    background:var(--surface);border-top:1px solid var(--border);
    display:flex;gap:6px;overflow-x:auto;align-items:center;
}
.snippets-bar::-webkit-scrollbar{height:3px;}
.snip-label{font-size:11px;color:var(--muted);white-space:nowrap;margin-right:4px;}
.snip{
    font-family:var(--font-code);font-size:11px;
    padding:5px 10px;border-radius:7px;cursor:pointer;white-space:nowrap;
    background:var(--surface2);border:1px solid var(--border2);color:#93c5fd;
    transition:background .15s,color .15s;flex-shrink:0;
}
.snip:hover{background:#172035;color:var(--accent);}

/* ───────────────────────────────────────────────────
   VIEW MANAGER PANEL
─────────────────────────────────────────────────── */
.vm-wrap{flex:1;overflow-y:auto;padding:18px 20px;display:flex;flex-direction:column;gap:20px;}

/* Two-column layout */
.vm-grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;}
@media(max-width:900px){.vm-grid{grid-template-columns:1fr;}}

.vm-card{
    background:var(--surface);border:1px solid var(--border);
    border-radius:14px;padding:18px;
    display:flex;flex-direction:column;gap:14px;
}
.vm-card-head{
    display:flex;align-items:center;gap:10px;
    border-bottom:1px solid var(--border);padding-bottom:12px;
}
.vm-card-icon{
    width:34px;height:34px;border-radius:9px;
    display:flex;align-items:center;justify-content:center;font-size:16px;
    flex-shrink:0;
}
.vm-card-icon-violet{background:rgba(124,58,237,.18);border:1px solid rgba(124,58,237,.3);}
.vm-card-icon-green{background:rgba(16,217,138,.12);border:1px solid rgba(16,217,138,.25);}
.vm-card-icon-red{background:rgba(242,61,92,.12);border:1px solid rgba(242,61,92,.25);}
.vm-card-icon-amber{background:rgba(245,166,35,.12);border:1px solid rgba(245,166,35,.25);}
.vm-card-title{font-size:14px;font-weight:700;}
.vm-card-sub{font-size:11px;color:var(--muted);font-family:var(--font-code);margin-top:1px;}

.form-row{display:flex;flex-direction:column;gap:5px;}
.form-label{font-size:11px;color:var(--muted);font-family:var(--font-code);letter-spacing:.06em;text-transform:uppercase;}
.form-input,.form-select,.form-textarea{
    background:var(--bg);color:var(--text);
    border:1px solid var(--border2);border-radius:9px;
    padding:9px 12px;
    font-family:var(--font-code);font-size:13px;
    outline:none;
    transition:border-color .2s,box-shadow .2s;
    width:100%;
}
.form-input:focus,.form-select:focus,.form-textarea:focus{
    border-color:var(--violet);
    box-shadow:0 0 0 3px rgba(124,58,237,.12);
}
.form-textarea{resize:vertical;min-height:90px;line-height:1.6;}
.form-checkbox-row{display:flex;align-items:center;gap:8px;font-size:13px;color:#94a3b8;}
.form-checkbox-row input[type=checkbox]{accent-color:var(--violet);width:15px;height:15px;}

/* View list */
.views-list{display:flex;flex-direction:column;gap:10px;}
.view-card{
    background:var(--bg);border:1px solid var(--border);
    border-radius:11px;overflow:hidden;
    transition:border-color .2s;
}
.view-card:hover{border-color:var(--border2);}
.view-card-header{
    display:flex;align-items:center;gap:10px;
    padding:11px 14px;cursor:pointer;
    user-select:none;
}
.view-card-header:hover{background:rgba(255,255,255,.02);}
.view-name{font-family:var(--font-code);font-size:13px;font-weight:600;color:var(--violet);}
.view-meta{margin-left:auto;display:flex;align-items:center;gap:8px;}
.view-rows-pill{
    font-size:10px;padding:3px 8px;border-radius:99px;
    background:rgba(167,139,250,.1);color:var(--violet);
    border:1px solid rgba(167,139,250,.2);font-family:var(--font-code);
}
.view-cols-pill{
    font-size:10px;padding:3px 8px;border-radius:99px;
    background:rgba(0,229,255,.07);color:var(--accent);
    border:1px solid rgba(0,229,255,.15);font-family:var(--font-code);
}
.chevron{font-size:12px;color:var(--muted);transition:transform .2s;}
.chevron.open{transform:rotate(180deg);}
.view-body{
    display:none;
    border-top:1px solid var(--border);
    padding:12px 14px;
    flex-direction:column;gap:10px;
}
.view-body.open{display:flex;}
.view-sql-block{
    font-family:var(--font-code);font-size:11px;color:#93c5fd;
    background:#020508;border:1px solid var(--border);
    border-radius:8px;padding:10px 12px;
    white-space:pre-wrap;word-break:break-all;
    max-height:160px;overflow-y:auto;
}
.view-col-list{display:flex;flex-wrap:wrap;gap:6px;}
.view-col-chip{
    font-family:var(--font-code);font-size:11px;
    padding:3px 9px;border-radius:99px;
    background:var(--surface);border:1px solid var(--border2);
    color:#b0c4de;
}
.view-col-chip .col-type{color:var(--muted);font-size:10px;margin-left:4px;}
.view-actions-row{display:flex;gap:8px;flex-wrap:wrap;}
.view-preview-table{overflow:auto;border-radius:8px;border:1px solid var(--border);max-height:240px;}
.view-preview-table table{min-width:300px;}

/* Stats banner */
.vm-stats{
    display:flex;gap:12px;flex-wrap:wrap;
}
.vm-stat{
    flex:1;min-width:120px;
    background:var(--surface);border:1px solid var(--border);
    border-radius:12px;padding:14px 16px;
    display:flex;flex-direction:column;gap:4px;
}
.vm-stat-val{font-size:28px;font-weight:800;font-family:var(--font-ui);}
.vm-stat-val.violet{background:linear-gradient(90deg,var(--violet),var(--accent2));-webkit-background-clip:text;-webkit-text-fill-color:transparent;}
.vm-stat-val.green{background:linear-gradient(90deg,var(--green),#00e5b0);-webkit-background-clip:text;-webkit-text-fill-color:transparent;}
.vm-stat-val.amber{background:linear-gradient(90deg,var(--amber),#f87171);-webkit-background-clip:text;-webkit-text-fill-color:transparent;}
.vm-stat-label{font-size:11px;color:var(--muted);font-family:var(--font-code);}

/* Preview loading state */
.preview-loading{
    font-family:var(--font-code);font-size:12px;
    color:var(--muted);padding:14px;text-align:center;
    animation:pulse 1.5s ease infinite;
}
@keyframes pulse{0%,100%{opacity:.5}50%{opacity:1}}

/* Full-width view manager section */
.vm-full-section{
    background:var(--surface);border:1px solid var(--border);
    border-radius:14px;padding:18px;
}
.vm-section-head{
    display:flex;align-items:center;justify-content:space-between;
    margin-bottom:14px;
}
.vm-section-title{font-size:14px;font-weight:700;display:flex;align-items:center;gap:8px;}
.vm-empty{
    color:var(--muted);font-size:13px;font-family:var(--font-code);
    padding:28px 20px;text-align:center;
    border:1px dashed var(--border);border-radius:10px;
}

/* ─── MODAL ──────────────────────────────────────── */
.modal-overlay{
    position:fixed;inset:0;background:rgba(5,8,16,.88);
    display:none;align-items:center;justify-content:center;
    padding:16px;z-index:200;
}
.modal-overlay.open{display:flex;}
.modal-box{
    width:min(680px,100%);max-height:80vh;overflow:auto;
    background:var(--surface2);border:1px solid var(--border2);
    border-radius:14px;padding:18px;box-shadow:var(--shadow);
}
.modal-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;}
.modal-head h3{font-size:15px;}
.modal-close{background:none;border:none;color:var(--muted);font-size:20px;cursor:pointer;line-height:1;}
.history-item{
    background:var(--bg);border:1px solid var(--border);border-radius:8px;
    padding:10px;margin-bottom:8px;
}
.history-sql{font-family:var(--font-code);font-size:12px;color:#b0c4de;white-space:pre-wrap;word-break:break-all;margin-bottom:8px;}
.history-row{display:flex;gap:6px;justify-content:flex-end;}

/* Confirm drop modal */
#dropConfirmModal .modal-box{max-width:420px;}
.modal-body{font-size:13px;color:#94a3b8;line-height:1.7;margin-bottom:16px;}
.modal-body strong{color:var(--red);}
.modal-footer{display:flex;gap:8px;justify-content:flex-end;}

/* ─── MOBILE ─────────────────────────────────────── */
@media(max-width:768px){
    .btn-sidebar-toggle{display:block;}
    .sidebar{
        position:fixed;top:0;left:0;height:100%;z-index:100;
        transform:translateX(-100%);box-shadow:var(--shadow);
        width:260px;
    }
    .sidebar.open{transform:translateX(0);}
    .topbar-sub{display:none;}
    .mode-block{margin-left:0;width:100%;}
    .toolbar{gap:6px;}
    .btn{padding:8px 11px;font-size:12px;}
    .topbar-tabs{gap:3px;}
    .tab-btn{padding:5px 10px;font-size:11px;}
    .tab-btn .tab-icon{display:none;}
}
@media(max-width:480px){
    .topbar{padding:8px 12px;flex-wrap:wrap;}
    .topbar-logo{font-size:15px;}
    .results{padding:10px 12px;}
    .editor-wrap{padding:10px 12px 8px;}
    .snippets-bar{padding:7px 12px;}
    table{font-size:11px;}
    th,td{padding:7px 9px;}
    .vm-wrap{padding:12px;}
    .vm-stat-val{font-size:22px;}
}
</style>
</head>
<body>
<div class="app">
<?php //include 'admin/header.php'; ?>
  <!-- ── TOP BAR ──────────────────────────────────── -->
  <header class="topbar">
    <button class="btn-sidebar-toggle" onclick="toggleSidebar()" title="Toggle Sidebar">☰</button>
    <div>
      <div class="topbar-logo">⚡ God Mode DB</div>
      <div class="topbar-sub">SQLite <?=htmlspecialchars($sqliteVer)?></div>
    </div>

    <!-- Tab navigation -->
    <div class="topbar-tabs">
      <button class="tab-btn active" id="tab-sql-btn" onclick="switchTab('sql')">
        <span class="tab-icon">🖥</span>SQL Console
      </button>
      <button class="tab-btn" id="tab-views-btn" onclick="switchTab('views')">
        <span class="tab-icon">👁</span>Views
        <?php if(count($views)>0): ?>
          <span style="margin-left:4px;font-size:10px;background:rgba(167,139,250,.2);color:var(--violet);padding:1px 6px;border-radius:99px;border:1px solid rgba(167,139,250,.3);"><?=count($views)?></span>
        <?php endif; ?>
      </button>
    </div>

    <div class="topbar-spacer"></div>
    <div class="topbar-pill"><?=count($tables)?> tables</div>
  </header>

  <div class="body-wrap">

    <!-- ── SIDEBAR ──────────────────────────────────── -->
    <aside class="sidebar" id="sidebar">
      <div class="sidebar-inner">

        <?php foreach([
            ['icon'=>'📋','label'=>'Tables',  'items'=>array_map(fn($n)=>['name'=>$n,'sub'=>''],  $tables),  'click'=>true, 'badge_class'=>'sb-badge'],
            ['icon'=>'👁','label'=>'Views',   'items'=>array_map(fn($n)=>['name'=>$n,'sub'=>''],  $viewNames),'click'=>'view', 'badge_class'=>'sb-badge sb-badge-violet'],
            ['icon'=>'⚡','label'=>'Indexes', 'items'=>array_map(fn($r)=>['name'=>$r['name'],'sub'=>$r['tbl_name']], $indexes), 'click'=>false, 'badge_class'=>'sb-badge'],
            ['icon'=>'🔔','label'=>'Triggers','items'=>array_map(fn($n)=>['name'=>$n,'sub'=>''],  $triggers),'click'=>false, 'badge_class'=>'sb-badge'],
        ] as $section): ?>
          <div class="sb-section">
            <div class="sb-head">
              <?=$section['icon']?>
              <?=htmlspecialchars($section['label'])?>
              <span class="<?=$section['badge_class']?>"><?=count($section['items'])?></span>
            </div>
            <?php if($section['items']): ?>
              <?php foreach($section['items'] as $item): ?>
                <div class="sb-item"
                  <?php if($section['click']==='view'): ?>
                    onclick='switchTab("views");highlightView(<?=json_encode($item['name'])?>)'
                  <?php elseif($section['click']): ?>
                    onclick='quickLoad(<?=json_encode($item['name'])?>)'
                  <?php endif; ?>>
                  <span class="sb-item-icon"><?=$section['click']?'○':'·'?></span>
                  <?=htmlspecialchars($item['name'])?>
                  <?php if($item['sub']): ?>
                    <small style="margin-left:auto;font-size:10px;color:var(--muted)"><?=htmlspecialchars($item['sub'])?></small>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            <?php else: ?>
              <div class="sb-empty">None found</div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>

        <!-- PRAGMA quick-links -->
        <div class="sb-section">
          <div class="sb-head">⚙️ PRAGMA</div>
          <?php foreach(['table_info','index_info','foreign_key_list','journal_mode','page_size','cache_size','wal_checkpoint','integrity_check','quick_check','optimize'] as $pr): ?>
            <div class="sb-item" onclick='insertPragma(<?=json_encode($pr)?>)'>
              <span class="sb-item-icon">›</span><?=htmlspecialchars($pr)?>
            </div>
          <?php endforeach; ?>
        </div>

      </div>
    </aside>
    <div id="sidebar-backdrop" onclick="closeSidebar()"
      style="display:none;position:fixed;inset:0;z-index:99;background:rgba(0,0,0,.5)"></div>

    <!-- ── MAIN ─────────────────────────────────────── -->
    <div class="main">

      <!-- ══════════════════════════════════════════════
           TAB 1: SQL CONSOLE
      ════════════════════════════════════════════════ -->
      <div class="tab-panel active" id="panel-sql">

        <!-- Editor -->
        <div class="editor-wrap">
          <div class="editor-label">SQL QUERY</div>
          <form method="post" id="qform" onsubmit="saveHistory(this.query.value)">
            <input type="hidden" name="csrf" value="<?=htmlspecialchars($csrf)?>">
            <textarea
              id="queryarea"
              class="query-editor"
              name="query"
              placeholder="SELECT * FROM users LIMIT 20;&#10;&#10;-- Multi-statement supported, separate with ;"
              spellcheck="false"
              autocomplete="off"
              autocorrect="off"
              autocapitalize="off"
            ><?=htmlspecialchars($query)?></textarea>

            <div class="toolbar">
              <button class="btn btn-run" type="submit">▶ Run</button>
              <button class="btn btn-ghost" type="button" onclick="openHistory()">📜 History</button>
              <button class="btn btn-ghost" type="button" onclick="formatSQL()">✨ Format</button>
              <button class="btn btn-ghost" type="button" onclick="clearEditor()">✕ Clear</button>

              <div class="mode-block">
                <label for="modesel">Mode</label>
                <select class="mode-select" id="modesel" name="mode">
                  <option value="safe"  <?=$mode==='safe' ?'selected':''?>>🔒 Safe (read-only)</option>
                  <option value="power" <?=$mode==='power'?'selected':''?>>⚡ Power (write)</option>
                </select>
                <span class="mode-badge <?=$mode==='safe'?'mode-safe':'mode-power'?>" id="modebadge">
                  <?=$mode==='safe'?'SAFE':'POWER'?>
                </span>
              </div>
            </div>
          </form>
        </div>

        <!-- Quick snippets -->
        <div class="snippets-bar">
          <span class="snip-label">Quick:</span>
          <?php
          $snippets = [
              'Show Tables'         => "SELECT name FROM sqlite_master WHERE type='table';",
              'Schema'              => "SELECT sql FROM sqlite_master WHERE type='table';",
              'DB Size'             => "SELECT page_count * page_size AS size_bytes FROM pragma_page_count(), pragma_page_size();",
              'WAL Mode'            => "PRAGMA journal_mode=WAL;",
              'Integrity Check'     => "PRAGMA integrity_check;",
              'Foreign Keys ON'     => "PRAGMA foreign_keys=ON;",
              'User Version'        => "PRAGMA user_version;",
              'Table Count'         => "SELECT count(*) AS tables FROM sqlite_master WHERE type='table';",
              'Auto Vacuum'         => "PRAGMA auto_vacuum;",
              'Encoding'            => "PRAGMA encoding;",
              'List Views'          => "SELECT name,sql FROM sqlite_master WHERE type='view';",
          ];
          foreach($snippets as $label => $sql): ?>
            <div class="snip" onclick='setQuery(<?=json_encode($sql)?>,true)'><?=htmlspecialchars($label)?></div>
          <?php endforeach; ?>
        </div>

        <!-- Results -->
        <div class="results">

          <?php if($error): ?>
            <div class="alert alert-error">
              <span>❌</span>
              <div><?=htmlspecialchars($error)?></div>
            </div>
          <?php endif; ?>

          <?php if($success): ?>
            <div class="alert alert-ok">
              <span>✅</span>
              <div><?=htmlspecialchars($success)?></div>
            </div>
          <?php endif; ?>

          <?php if($time !== null): ?>
            <div class="meta-bar">
              <div class="pill pill-accent">⏱ <?=htmlspecialchars((string)$time)?> ms</div>
              <div class="pill"><?=count($result)?> statement(s)</div>
              <div class="pill"><?=(int)$rowCount?> row(s) total</div>
              <div class="pill">Mode: <?=htmlspecialchars(strtoupper($mode))?></div>
            </div>
          <?php endif; ?>

          <?php foreach($result as $idx => $res): ?>
            <div class="result-block">
              <div class="result-qlabel"><span>#<?=($idx+1)?> ›</span> <?=htmlspecialchars($res['query'])?></div>

              <?php if($res['type']==='message'): ?>
                <div class="alert alert-ok"><span>✅</span><div><?=htmlspecialchars($res['msg'])?></div></div>

              <?php elseif($res['type']==='table'): ?>
                <?php if(!count($res['data'])): ?>
                  <div class="empty-hint">— 0 rows returned —</div>
                <?php else: ?>
                  <div class="table-wrap">
                    <table>
                      <thead>
                        <tr>
                          <?php foreach(array_keys($res['data'][0]) as $col): ?>
                            <th><?=htmlspecialchars($col)?></th>
                          <?php endforeach; ?>
                        </tr>
                      </thead>
                      <tbody>
                        <?php foreach($res['data'] as $row): ?>
                          <tr>
                            <?php foreach($row as $v): ?>
                              <?php if($v === null): ?>
                                <td class="null-cell">NULL</td>
                              <?php else: ?>
                                <td><?=htmlspecialchars((string)$v)?></td>
                              <?php endif; ?>
                            <?php endforeach; ?>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                  <div class="result-actions">
                    <button class="btn btn-ghost" onclick='exportCSV(<?=json_encode($res["data"])?>,"result_<?=$idx?>")'>⬇ CSV</button>
                    <button class="btn btn-ghost" onclick='exportJSON(<?=json_encode($res["data"])?>,"result_<?=$idx?>")'>⬇ JSON</button>
                    <span class="pill" style="align-self:center;"><?=count($res['data'])?> rows</span>
                  </div>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>

          <?php if(!$result && !$error): ?>
            <div class="empty-hint" style="margin-top:24px;">
              ✦ Run a query to see results here<br>
              <small style="font-size:11px;color:var(--muted);margin-top:8px;display:block;">
                Tip: Click any table in the sidebar, or use the Quick snippets above
              </small>
            </div>
          <?php endif; ?>

        </div><!-- /results -->
      </div><!-- /panel-sql -->


      <!-- ══════════════════════════════════════════════
           TAB 2: VIEW MANAGER
      ════════════════════════════════════════════════ -->
      <div class="tab-panel" id="panel-views">
        <div class="vm-wrap">

          <!-- View action feedback -->
          <?php if($viewError): ?>
            <div class="alert alert-error"><span>❌</span><div><?=htmlspecialchars($viewError)?></div></div>
          <?php endif; ?>
          <?php if($viewSuccess): ?>
            <div class="alert alert-ok"><span>✅</span><div><?=htmlspecialchars($viewSuccess)?></div></div>
          <?php endif; ?>

          <!-- Stats -->
          <div class="vm-stats">
            <div class="vm-stat">
              <div class="vm-stat-val violet"><?=count($views)?></div>
              <div class="vm-stat-label">Total Views</div>
            </div>
            <div class="vm-stat">
              <div class="vm-stat-val green"><?=count($tables)?></div>
              <div class="vm-stat-label">Base Tables</div>
            </div>
            <div class="vm-stat">
              <div class="vm-stat-val amber"><?=array_sum(array_map(fn($v)=>count($v['cols']),$viewDetails))?></div>
              <div class="vm-stat-label">Total View Columns</div>
            </div>
            <div class="vm-stat">
              <div class="vm-stat-val" style="color:var(--accent);-webkit-text-fill-color:var(--accent);"><?=htmlspecialchars($sqliteVer)?></div>
              <div class="vm-stat-label">SQLite Version</div>
            </div>
          </div>

          <!-- Two-column: Create view + Quick tools -->
          <div class="vm-grid">

            <!-- CREATE VIEW FORM -->
            <div class="vm-card">
              <div class="vm-card-head">
                <div class="vm-card-icon vm-card-icon-violet">👁</div>
                <div>
                  <div class="vm-card-title">Create View</div>
                  <div class="vm-card-sub">Define a new virtual table from a SELECT</div>
                </div>
              </div>

              <form method="post" id="createViewForm">
                <input type="hidden" name="csrf" value="<?=htmlspecialchars($csrf)?>">
                <input type="hidden" name="view_action" value="create_view">

                <div style="display:flex;flex-direction:column;gap:12px;">
                  <div class="form-row">
                    <label class="form-label">View Name</label>
                    <input type="text" class="form-input" name="view_name" id="viewNameInput"
                      placeholder="e.g. active_users" autocomplete="off" spellcheck="false"
                      pattern="[a-zA-Z_][a-zA-Z0-9_]*" title="Letters, numbers, underscores only">
                  </div>

                  <div class="form-row">
                    <label class="form-label">SELECT Query</label>
                    <textarea class="form-textarea" name="view_sql" id="viewSqlInput"
                      placeholder="SELECT id, name, email FROM users WHERE active = 1"
                      spellcheck="false" autocomplete="off" rows="5"></textarea>
                  </div>

                  <div class="form-checkbox-row">
                    <input type="checkbox" name="view_replace" id="viewReplaceChk">
                    <label for="viewReplaceChk">Replace existing view (CREATE OR REPLACE)</label>
                  </div>

                  <div style="display:flex;gap:8px;">
                    <button type="submit" class="btn btn-violet">✦ Create View</button>
                    <button type="button" class="btn btn-ghost" onclick="previewViewSQL()">👁 Preview SQL</button>
                    <button type="button" class="btn btn-ghost" onclick="clearCreateForm()">✕ Clear</button>
                  </div>
                </div>
              </form>
            </div>

            <!-- QUICK TOOLS: use existing view SQL / table picker -->
            <div class="vm-card">
              <div class="vm-card-head">
                <div class="vm-card-icon vm-card-icon-amber">⚡</div>
                <div>
                  <div class="vm-card-title">Quick Tools</div>
                  <div class="vm-card-sub">Generate view SQL from a table</div>
                </div>
              </div>

              <div style="display:flex;flex-direction:column;gap:12px;">
                <div class="form-row">
                  <label class="form-label">Source Table</label>
                  <select class="form-select" id="quickTableSel">
                    <option value="">— pick a table —</option>
                    <?php foreach($tables as $t): ?>
                      <option value="<?=htmlspecialchars($t)?>"><?=htmlspecialchars($t)?></option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div style="display:flex;flex-wrap:wrap;gap:8px;">
                  <button class="btn btn-ghost btn-sm" onclick="genViewAll()">Select All</button>
                  <button class="btn btn-ghost btn-sm" onclick="genViewCount()">Count View</button>
                  <button class="btn btn-ghost btn-sm" onclick="genViewDistinct()">Distinct View</button>
                  <button class="btn btn-ghost btn-sm" onclick="genViewLatest()">Latest 100</button>
                </div>

                <div class="form-row" style="margin-top:4px;">
                  <label class="form-label">Generated SQL Preview</label>
                  <textarea class="form-textarea" id="quickSqlPreview" rows="4" readonly
                    placeholder="Generated SQL will appear here…" style="color:var(--accent);opacity:.8;"></textarea>
                </div>

                <div style="display:flex;gap:8px;">
                  <button class="btn btn-ghost btn-sm" onclick="copyQuickSQL()">📋 Copy</button>
                  <button class="btn btn-ghost btn-sm" onclick="sendQuickToCreate()">→ Send to Create Form</button>
                  <button class="btn btn-ghost btn-sm" onclick="sendQuickToConsole()">→ SQL Console</button>
                </div>
              </div>
            </div>

          </div><!-- /vm-grid -->

          <!-- VIEWS LIST -->
          <div class="vm-full-section">
            <div class="vm-section-head">
              <div class="vm-section-title">
                <span>👁</span>
                All Views
                <span class="pill pill-violet" style="font-size:11px;"><?=count($views)?> total</span>
              </div>
              <?php if(count($views)>0): ?>
                <button class="btn btn-ghost btn-sm" onclick="expandAllViews()">Expand All</button>
              <?php endif; ?>
            </div>

            <?php if(!count($views)): ?>
              <div class="vm-empty">
                No views found in this database.<br>
                <span style="font-size:11px;margin-top:6px;display:block;">Use the "Create View" form above to define your first view.</span>
              </div>
            <?php else: ?>
              <div class="views-list" id="viewsList">
                <?php foreach($viewDetails as $vname => $vinfo): ?>
                  <div class="view-card" id="viewcard-<?=htmlspecialchars($vname)?>">
                    <div class="view-card-header" onclick="toggleView(<?=json_encode($vname)?>)">
                      <span style="font-size:14px;">👁</span>
                      <span class="view-name"><?=htmlspecialchars($vname)?></span>
                      <div class="view-meta">
                        <span class="view-cols-pill"><?=count($vinfo['cols'])?> cols</span>
                        <span class="view-rows-pill"><?=number_format((int)$vinfo['count'])?> rows</span>
                        <span class="chevron" id="chev-<?=htmlspecialchars($vname)?>">▾</span>
                      </div>
                    </div>
                    <div class="view-body" id="vbody-<?=htmlspecialchars($vname)?>">

                      <!-- SQL Definition -->
                      <div>
                        <div class="form-label" style="margin-bottom:6px;">Definition</div>
                        <div class="view-sql-block"><?=htmlspecialchars($vinfo['sql'] ?? '')?></div>
                      </div>

                      <!-- Columns -->
                      <?php if(count($vinfo['cols'])): ?>
                        <div>
                          <div class="form-label" style="margin-bottom:6px;">Columns (<?=count($vinfo['cols'])?>)</div>
                          <div class="view-col-list">
                            <?php foreach($vinfo['cols'] as $col): ?>
                              <span class="view-col-chip">
                                <?=htmlspecialchars($col['name'])?>
                                <span class="col-type"><?=htmlspecialchars($col['type'] ?: 'any')?></span>
                              </span>
                            <?php endforeach; ?>
                          </div>
                        </div>
                      <?php endif; ?>

                      <!-- Actions -->
                      <div class="view-actions-row">
                        <button class="btn btn-ghost btn-sm" onclick='queryView(<?=json_encode($vname)?>)'>▶ Query in Console</button>
                        <button class="btn btn-ghost btn-sm" onclick='previewViewData(<?=json_encode($vname)?>)'>👁 Preview Data</button>
                        <button class="btn btn-ghost btn-sm" onclick='editView(<?=json_encode($vname)?>,<?=json_encode($vinfo["sql"])?>)'>✏ Edit (Recreate)</button>
                        <button class="btn btn-ghost btn-sm" onclick='copyViewSQL(<?=json_encode($vinfo["sql"])?>)'>📋 Copy SQL</button>
                        <button class="btn btn-ghost btn-sm" onclick='exportViewSQL(<?=json_encode($vname)?>,<?=json_encode($vinfo["sql"])?>)'>⬇ Export SQL</button>
                        <button class="btn btn-danger btn-sm" onclick='confirmDrop(<?=json_encode($vname)?>)'>🗑 Drop</button>
                      </div>

                      <!-- Inline preview area -->
                      <div id="preview-<?=htmlspecialchars($vname)?>" style="display:none;"></div>

                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>

        </div><!-- /vm-wrap -->
      </div><!-- /panel-views -->

    </div><!-- /main -->
  </div><!-- /body-wrap -->
</div><!-- /app -->

<!-- ── HISTORY MODAL ─────────────────────────────── -->
<div class="modal-overlay" id="historyModal" onclick="if(event.target===this)closeHistory()">
  <div class="modal-box">
    <div class="modal-head">
      <h3>📜 Query History</h3>
      <button class="modal-close" onclick="closeHistory()">✕</button>
    </div>
    <div id="historyList"></div>
  </div>
</div>

<!-- ── PREVIEW SQL MODAL ─────────────────────────── -->
<div class="modal-overlay" id="previewSQLModal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal-box">
    <div class="modal-head">
      <h3>👁 CREATE VIEW Preview</h3>
      <button class="modal-close" onclick="document.getElementById('previewSQLModal').classList.remove('open')">✕</button>
    </div>
    <pre id="previewSQLContent" style="font-family:var(--font-code);font-size:12px;color:var(--accent);background:var(--bg);border:1px solid var(--border);border-radius:9px;padding:14px;white-space:pre-wrap;word-break:break-all;"></pre>
    <div style="margin-top:12px;display:flex;gap:8px;justify-content:flex-end;">
      <button class="btn btn-ghost" onclick="copyPreviewSQL()">📋 Copy</button>
      <button class="btn btn-ghost" onclick="sendPreviewToConsole()">→ SQL Console</button>
    </div>
  </div>
</div>

<!-- ── DROP CONFIRM MODAL ─────────────────────────── -->
<div class="modal-overlay" id="dropConfirmModal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal-box">
    <div class="modal-head">
      <h3>🗑 Drop View</h3>
      <button class="modal-close" onclick="document.getElementById('dropConfirmModal').classList.remove('open')">✕</button>
    </div>
    <div class="modal-body">
      You are about to drop the view <strong id="dropViewNameDisplay"></strong>.<br>
      This action <strong>cannot be undone</strong>. The underlying table data is not affected.
    </div>
    <div class="modal-footer">
      <button class="btn btn-ghost" onclick="document.getElementById('dropConfirmModal').classList.remove('open')">Cancel</button>
      <form method="post" style="display:inline" id="dropForm">
        <input type="hidden" name="csrf" value="<?=htmlspecialchars($csrf)?>">
        <input type="hidden" name="view_action" value="drop_view">
        <input type="hidden" name="drop_view_name" id="dropViewNameInput">
        <button type="submit" class="btn btn-danger">🗑 Confirm Drop</button>
      </form>
    </div>
  </div>
</div>

<script>
/* ─────────────────────────────────────────────
   TAB SWITCHING
───────────────────────────────────────────── */
function switchTab(tab) {
    ['sql','views'].forEach(t => {
        document.getElementById('panel-'+t).classList.toggle('active', t===tab);
        document.getElementById('tab-'+t+'-btn').classList.toggle('active', t===tab);
    });
    closeSidebar();
}

/* ─────────────────────────────────────────────
   HISTORY (localStorage)
───────────────────────────────────────────── */
const HIST_KEY = 'godmode_qhist_v3';

function saveHistory(q){
    const c = q.trim();
    if(!c) return;
    let h = JSON.parse(localStorage.getItem(HIST_KEY)||'[]');
    h = [c, ...h.filter(x=>x!==c)].slice(0,30);
    localStorage.setItem(HIST_KEY, JSON.stringify(h));
}

function openHistory(){
    const list = document.getElementById('historyList');
    list.innerHTML = '';
    const h = JSON.parse(localStorage.getItem(HIST_KEY)||'[]');
    if(!h.length){
        list.innerHTML = '<div class="empty-hint">No history yet.</div>';
    } else {
        h.forEach((q,i)=>{
            const d = document.createElement('div');
            d.className = 'history-item';
            d.innerHTML = `<div class="history-sql">${q.replace(/</g,'&lt;')}</div>
              <div class="history-row">
                <button class="btn btn-ghost" style="font-size:12px" onclick="useHistory(${i})">Use</button>
                <button class="btn btn-ghost" style="font-size:12px;color:var(--red)" onclick="deleteHistory(${i})">Delete</button>
              </div>`;
            list.appendChild(d);
        });
    }
    document.getElementById('historyModal').classList.add('open');
}

function closeHistory(){ document.getElementById('historyModal').classList.remove('open'); }

function useHistory(i){
    const h = JSON.parse(localStorage.getItem(HIST_KEY)||'[]');
    document.getElementById('queryarea').value = h[i]||'';
    closeHistory();
    switchTab('sql');
}

function deleteHistory(i){
    let h = JSON.parse(localStorage.getItem(HIST_KEY)||'[]');
    h.splice(i,1);
    localStorage.setItem(HIST_KEY, JSON.stringify(h));
    openHistory();
}

/* ─────────────────────────────────────────────
   EDITOR HELPERS
───────────────────────────────────────────── */
function setQuery(sql, autoRun){
    document.getElementById('queryarea').value = sql;
    if(autoRun){
        switchTab('sql');
        document.getElementById('qform').submit();
    }
}

function quickLoad(table){
    document.getElementById('queryarea').value = `SELECT * FROM "${table.replaceAll('"','')}" LIMIT 50;`;
    switchTab('sql');
    closeSidebar();
}

function insertPragma(name){
    const tableNeeds = ['table_info','index_info','foreign_key_list'];
    const tbl = tableNeeds.includes(name) ? `("YOUR_TABLE")` : ';';
    setQuery(`PRAGMA ${name}${tbl}`, false);
    switchTab('sql');
    closeSidebar();
}

function clearEditor(){
    document.getElementById('queryarea').value='';
    document.getElementById('queryarea').focus();
}

function formatSQL(){
    const ta = document.getElementById('queryarea');
    const kw = ['SELECT','FROM','WHERE','JOIN','LEFT JOIN','RIGHT JOIN','INNER JOIN','OUTER JOIN','ON','GROUP BY','ORDER BY','HAVING','LIMIT','OFFSET','INSERT INTO','VALUES','UPDATE','SET','DELETE FROM','CREATE TABLE','CREATE INDEX','DROP TABLE','ALTER TABLE','PRAGMA','WITH','UNION','EXCEPT','INTERSECT'];
    let sql = ta.value;
    kw.forEach(k=>{
        const re = new RegExp('\\b'+k+'\\b','gi');
        sql = sql.replace(re, '\n'+k+' ');
    });
    sql = sql.replace(/\n{2,}/g,'\n').trim();
    ta.value = sql;
}

/* ─────────────────────────────────────────────
   VIEW MANAGER – ACCORDION
───────────────────────────────────────────── */
function toggleView(name){
    const body  = document.getElementById('vbody-'+name);
    const chev  = document.getElementById('chev-'+name);
    const isOpen = body.classList.contains('open');
    body.classList.toggle('open', !isOpen);
    chev.classList.toggle('open', !isOpen);
}

function expandAllViews(){
    document.querySelectorAll('.view-body').forEach(b=>{
        b.classList.add('open');
    });
    document.querySelectorAll('.chevron').forEach(c=>c.classList.add('open'));
}

function highlightView(name){
    // Scroll to & expand
    const card = document.getElementById('viewcard-'+name);
    if(card){
        card.scrollIntoView({behavior:'smooth',block:'center'});
        const body = document.getElementById('vbody-'+name);
        const chev = document.getElementById('chev-'+name);
        body.classList.add('open');
        chev.classList.add('open');
        card.style.borderColor='var(--violet)';
        setTimeout(()=>card.style.borderColor='',2000);
    }
}

/* ─────────────────────────────────────────────
   VIEW MANAGER – ACTIONS
───────────────────────────────────────────── */
function queryView(name){
    setQuery(`SELECT * FROM "${name.replaceAll('"','')}";`, false);
    switchTab('sql');
}

function previewViewData(name){
    const container = document.getElementById('preview-'+name);
    container.style.display = 'block';
    container.innerHTML = '<div class="preview-loading">⟳ Loading preview…</div>';

    // Use the inline fetch approach — POST a hidden form to get data
    // Since we can't do AJAX without a separate endpoint, we open console with SELECT
    // and show a notice. For full AJAX, a separate endpoint is needed.
    // We'll provide a "send to console" UX here:
    container.innerHTML = `
        <div style="background:rgba(167,139,250,.07);border:1px solid rgba(167,139,250,.2);border-radius:9px;padding:12px 14px;font-family:var(--font-code);font-size:12px;color:var(--violet);">
            <div style="margin-bottom:8px;color:var(--muted);">▸ Query to preview this view:</div>
            <code>SELECT * FROM "${name.replaceAll('"','')}" LIMIT 20;</code>
            <div style="margin-top:10px;display:flex;gap:8px;">
                <button class="btn btn-ghost btn-sm" onclick='setQuery(\`SELECT * FROM "${name.replaceAll('`','')}" LIMIT 20;\`,true)'>▶ Run in Console</button>
                <button class="btn btn-ghost btn-sm" onclick='document.getElementById("preview-${name}").style.display="none"'>✕ Close</button>
            </div>
        </div>`;
}

function editView(name, sql){
    // Parse the existing SQL to extract the SELECT part
    const match = sql ? sql.match(/AS\s+([\s\S]+)/i) : null;
    const selectPart = match ? match[1].trim() : '';
    document.getElementById('viewNameInput').value = name;
    document.getElementById('viewSqlInput').value = selectPart;
    document.getElementById('viewReplaceChk').checked = true;
    document.getElementById('createViewForm').scrollIntoView({behavior:'smooth'});
    document.getElementById('viewNameInput').focus();
}

function clearCreateForm(){
    document.getElementById('viewNameInput').value = '';
    document.getElementById('viewSqlInput').value = '';
    document.getElementById('viewReplaceChk').checked = false;
}

function previewViewSQL(){
    const name    = document.getElementById('viewNameInput').value.trim();
    const sql     = document.getElementById('viewSqlInput').value.trim();
    const replace = document.getElementById('viewReplaceChk').checked;
    if(!name||!sql){alert('Please enter a view name and SELECT query first.');return;}
    const full = `CREATE ${replace?'OR REPLACE ':''  }VIEW "${name}" AS\n${sql};`;
    document.getElementById('previewSQLContent').textContent = full;
    document.getElementById('previewSQLModal').classList.add('open');
}

function copyViewSQL(sql){
    navigator.clipboard.writeText(sql).then(()=>{showToast('SQL copied!')});
}

function copyPreviewSQL(){
    const txt = document.getElementById('previewSQLContent').textContent;
    navigator.clipboard.writeText(txt).then(()=>{showToast('Copied!')});
}

function sendPreviewToConsole(){
    const txt = document.getElementById('previewSQLContent').textContent;
    document.getElementById('queryarea').value = txt;
    document.getElementById('previewSQLModal').classList.remove('open');
    switchTab('sql');
}

function exportViewSQL(name, sql){
    download(sql,'text/plain',name+'_view.sql');
}

function confirmDrop(name){
    document.getElementById('dropViewNameDisplay').textContent = '"'+name+'"';
    document.getElementById('dropViewNameInput').value = name;
    document.getElementById('dropConfirmModal').classList.add('open');
}

/* ─────────────────────────────────────────────
   VIEW MANAGER – QUICK TOOLS
───────────────────────────────────────────── */
function getQuickTable(){
    const t = document.getElementById('quickTableSel').value;
    if(!t){alert('Please select a table first.');return null;}
    return t;
}

function genViewAll(){
    const t = getQuickTable(); if(!t)return;
    document.getElementById('quickSqlPreview').value = `SELECT * FROM "${t}";`;
}

function genViewCount(){
    const t = getQuickTable(); if(!t)return;
    document.getElementById('quickSqlPreview').value = `SELECT count(*) AS row_count FROM "${t}";`;
}

function genViewDistinct(){
    const t = getQuickTable(); if(!t)return;
    document.getElementById('quickSqlPreview').value = `SELECT DISTINCT * FROM "${t}";`;
}

function genViewLatest(){
    const t = getQuickTable(); if(!t)return;
    document.getElementById('quickSqlPreview').value = `SELECT * FROM "${t}" ORDER BY rowid DESC LIMIT 100;`;
}

function copyQuickSQL(){
    const v = document.getElementById('quickSqlPreview').value;
    if(!v){alert('Generate SQL first.');return;}
    navigator.clipboard.writeText(v).then(()=>showToast('Copied!'));
}

function sendQuickToCreate(){
    const v = document.getElementById('quickSqlPreview').value.trim().replace(/;$/,'');
    if(!v){alert('Generate SQL first.');return;}
    document.getElementById('viewSqlInput').value = v;
    document.getElementById('createViewForm').scrollIntoView({behavior:'smooth'});
}

function sendQuickToConsole(){
    const v = document.getElementById('quickSqlPreview').value;
    if(!v){alert('Generate SQL first.');return;}
    setQuery(v, false);
    switchTab('sql');
}

/* ─────────────────────────────────────────────
   TOAST
───────────────────────────────────────────── */
function showToast(msg){
    let t = document.getElementById('toast');
    if(!t){
        t = document.createElement('div');
        t.id = 'toast';
        t.style.cssText = `position:fixed;bottom:24px;right:24px;z-index:999;
            background:var(--surface2);border:1px solid var(--border2);
            color:var(--green);font-family:var(--font-code);font-size:12px;
            padding:10px 16px;border-radius:10px;box-shadow:var(--shadow);
            transition:opacity .3s;pointer-events:none;`;
        document.body.appendChild(t);
    }
    t.textContent = '✓ ' + msg;
    t.style.opacity = '1';
    clearTimeout(t._tid);
    t._tid = setTimeout(()=>t.style.opacity='0', 2000);
}

/* ─────────────────────────────────────────────
   EXPORT
───────────────────────────────────────────── */
function exportCSV(data, fname){
    if(!data||!data.length){alert('No data.');return;}
    const headers = Object.keys(data[0]);
    let csv = headers.join(',')+'\n';
    data.forEach(r=>{
        csv += headers.map(k=>{
            const v=(r[k]??'').toString().replaceAll('"','""');
            return `"${v}"`;
        }).join(',') + '\n';
    });
    download(csv,'text/csv',fname+'.csv');
}

function exportJSON(data, fname){
    if(!data||!data.length){alert('No data.');return;}
    download(JSON.stringify(data,null,2),'application/json',fname+'.json');
}

function download(content, mime, filename){
    const blob = new Blob([content],{type:mime+';charset=utf-8;'});
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = filename;
    a.click();
    URL.revokeObjectURL(a.href);
}

/* ─────────────────────────────────────────────
   SIDEBAR (mobile)
───────────────────────────────────────────── */
function toggleSidebar(){
    const s = document.getElementById('sidebar');
    const b = document.getElementById('sidebar-backdrop');
    if(s.classList.contains('open')){closeSidebar();}
    else{s.classList.add('open');b.style.display='block';}
}
function closeSidebar(){
    document.getElementById('sidebar').classList.remove('open');
    document.getElementById('sidebar-backdrop').style.display='none';
}

/* ─────────────────────────────────────────────
   MODE BADGE live update
───────────────────────────────────────────── */
document.getElementById('modesel').addEventListener('change',function(){
    const b = document.getElementById('modebadge');
    b.textContent = this.value === 'safe' ? 'SAFE' : 'POWER';
    b.className = 'mode-badge ' + (this.value==='safe'?'mode-safe':'mode-power');
});

/* ─────────────────────────────────────────────
   KEYBOARD SHORTCUTS
───────────────────────────────────────────── */
document.addEventListener('keydown',function(e){
    if((e.ctrlKey||e.metaKey)&&e.key==='Enter'){
        e.preventDefault();
        saveHistory(document.getElementById('queryarea').value);
        document.getElementById('qform').submit();
    }
    if(e.key==='Escape'){
        closeHistory();
        closeSidebar();
        document.getElementById('previewSQLModal').classList.remove('open');
        document.getElementById('dropConfirmModal').classList.remove('open');
    }
});

document.getElementById('queryarea').addEventListener('keydown',function(e){
    if(e.key==='Tab'){
        e.preventDefault();
        const s=this.selectionStart,en=this.selectionEnd;
        this.value=this.value.substring(0,s)+'  '+this.value.substring(en);
        this.selectionStart=this.selectionEnd=s+2;
    }
});

/* Auto-switch to views tab if there were view action results */
<?php if($viewAction): ?>
switchTab('views');
<?php endif; ?>
</script>
</body>
</html>