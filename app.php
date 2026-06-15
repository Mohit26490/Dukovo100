<?php
require_once __DIR__.'/core/helpers.php';

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

require_once __DIR__.'/db.php';

/* ================= GET ROUTE ================= */

$route = $_GET['route'] ?? '';

if (!$route) {
    http_response_code(400);
    exit('Route missing');
}

/* ================= LOAD PAGE ================= */

$stmt = $db->prepare("
    SELECT *
    FROM form_project_page
    WHERE route_path = ?
      AND is_active = 1
    LIMIT 1
");
$stmt->execute([$route]);

$page = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$page) {

    /* ================= SYSTEM ROUTES ================= */

    switch ($route) {

        case '/form/delete':
            require __DIR__ . '/form_delete_controller.php';
            exit;

       // case '/form/store':
         //   require __DIR__ . '/form_store_controller.php';
           // exit;

        //case '/form/update':
          //  require __DIR__ . '/form_update_controller.php';
            // exit;
    }

    http_response_code(404);
    exit('Page not found');
}

$actor = '';

/* ================= ACTOR CHECK ================= */
$isPublic = (int)$page['is_public'] === 1;
if (!$isPublic) {
    $actor = $_SESSION['actor_key'] ?? '';

    if (!$actor) {
        http_response_code(403);
        exit('Login required');
    }

    $chk = $db->prepare("
        SELECT 1
        FROM form_page_actor_map
        WHERE page_key = ?
          AND actor_key = ?
          AND can_access = 1
          AND is_active = 1
        LIMIT 1
    ");
    $chk->execute([$page['page_key'], $actor]);

    if (!$chk->fetchColumn()) {
        http_response_code(403);
        exit('Access denied');
    }
}

/* ================= BUSINESS SWITCH ================= */

if (isset($_POST['switch_business'])) {
    $_SESSION['business_id'] = (int)$_POST['business_id'];
    $_SESSION['branch_id'] = null;
    header("Location: ?route=".$route);
    exit;
}

/* ================= BRANCH SWITCH ================= */

if (isset($_POST['switch_branch'])) {
    $_SESSION['branch_id'] = (int)$_POST['branch_id'];
    header("Location: ?route=".$route);
    exit;
}

/* ================= LOAD BUSINESSES ================= */

$businessStmt = $db->prepare("
    SELECT id, business_name
    FROM form_business_add
    WHERE owner_id = ?
      AND is_deleted = 0
");
$businessStmt->execute([$_SESSION['user_id'] ?? 0]);
$businesses = $businessStmt->fetchAll(PDO::FETCH_ASSOC);

$currentBusiness = $_SESSION['business_id'] ?? ($businesses[0]['id'] ?? 0);

/* ================= LOAD BRANCHES ================= */

$branchStmt = $db->prepare("
    SELECT id, name
    FROM form_branch_management
    WHERE business_id = ?
      AND is_deleted = 0
");
$branchStmt->execute([$currentBusiness]);
$branches = $branchStmt->fetchAll(PDO::FETCH_ASSOC);

$currentBranch = $_SESSION['branch_id'] ?? ($branches[0]['id'] ?? 0);

/* ================= RENDER PAGE ================= */

$pageType = (int)$page['page_type'];
$formKey  = $page['form_key'];

/* ================= LOAD SIDEBAR MODULES ================= */

$menuStmt = $db->prepare("
    SELECT m.module_key,
           m.label AS module_label,
           p.label AS page_label,
           p.route_path,
           p.icon_key
    FROM form_project_modules m
    JOIN form_project_page p
      ON p.module_key = m.module_key
     AND p.is_active = 1
    JOIN form_page_actor_map map
      ON map.page_key = p.page_key
     AND map.actor_key = ?
     AND map.can_access = 1
     AND map.is_active = 1
     and p.is_deleted=0
     and map.is_deleted=0
    ORDER BY m.sort_order, p.sort_order
");

$menuStmt->execute([$actor]);
$menuData = $menuStmt->fetchAll(PDO::FETCH_ASSOC);

$modules = [];
foreach ($menuData as $row) {
    $modules[$row['module_label']][] = [
        'label' => $row['page_label'],
        'route' => $row['route_path'],
        'icon'  => $row['icon_key'] ?? ''
    ];
}

/* ================= HELPER FORMAT ================= */
function formatValue($col, $val, $fieldMap, $optionCache) {
    if (isset($optionCache[$col][$val])) {
        return e($optionCache[$col][$val]);
    }
    if (is_numeric($val) && ($val === '0' || $val === '1')) {
        return $val == '1'
            ? "<span class='badge badge-success'>Active</span>"
            : "<span class='badge badge-danger'>Inactive</span>";
    }
    return e($val);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?= htmlspecialchars($page['label']) ?> — Dukovo</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
/* ============================================================
   DUKOVO GOD MODE — LIGHT THEME v2.0
   Complete design system, zero data loss, max power
   ============================================================ */

:root {
  /* — Core Palette — */
  --bg:          #f4f6fb;
  --bg-2:        #edf0f7;
  --surface:     #ffffff;
  --surface-2:   #f8faff;
  --border:      #e4e8f0;
  --border-2:    #d1d9e8;

  /* — Text — */
  --text:        #111827;
  --text-2:      #374151;
  --muted:       #6b7280;
  --muted-2:     #9ca3af;

  /* — Brand — */
  --primary:     #4361ee;
  --primary-dark:#3651d4;
  --primary-glow:rgba(67,97,238,0.18);
  --primary-pale:#eef0ff;

  /* — Semantic — */
  --success:     #10b981;
  --success-pale:#ecfdf5;
  --warning:     #f59e0b;
  --warning-pale:#fffbeb;
  --danger:      #ef4444;
  --danger-pale: #fef2f2;
  --info:        #3b82f6;
  --info-pale:   #eff6ff;

  /* — Sidebar — */
  --sidebar-w:   260px;
  --sidebar-bg:  #ffffff;
  --sidebar-active-bg: var(--primary-pale);
  --sidebar-active-color: var(--primary);

  /* — Topbar — */
  --topbar-h:    58px;
  --topbar-bg:   #ffffff;

  /* — Spacing & Shape — */
  --radius-sm:   8px;
  --radius:      12px;
  --radius-lg:   16px;
  --radius-xl:   20px;
  --shadow-sm:   0 1px 3px rgba(0,0,0,.06), 0 1px 2px rgba(0,0,0,.04);
  --shadow:      0 4px 12px rgba(0,0,0,.07), 0 1px 3px rgba(0,0,0,.05);
  --shadow-lg:   0 10px 30px rgba(0,0,0,.10), 0 2px 8px rgba(0,0,0,.06);
  --shadow-inset:inset 0 2px 4px rgba(0,0,0,.04);

  /* — Typography — */
  --font: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
  --font-mono: 'SF Mono', 'Fira Code', monospace;
}

/* ============================================================
   RESET + BASE
   ============================================================ */

*, *::before, *::after {
  box-sizing: border-box;
  margin: 0;
  padding: 0;
  -webkit-tap-highlight-color: transparent;
}

html { scroll-behavior: smooth; }

body {
  font-family: var(--font);
  font-size: 14px;
  line-height: 1.6;
  background: var(--bg);
  color: var(--text);
  -webkit-font-smoothing: antialiased;
}

a { text-decoration: none; color: inherit; }
img { max-width: 100%; }
button { cursor: pointer; font-family: inherit; }

/* ============================================================
   SCROLLBAR
   ============================================================ */

::-webkit-scrollbar { width: 6px; height: 6px; }
::-webkit-scrollbar-track { background: transparent; }
::-webkit-scrollbar-thumb { background: var(--border-2); border-radius: 99px; }
::-webkit-scrollbar-thumb:hover { background: var(--muted-2); }

/* ============================================================
   LAYOUT
   ============================================================ */

.app-layout {
  display: flex;
  min-height: 100vh;
}

/* ============================================================
   SIDEBAR
   ============================================================ */

.sidebar {
  width: var(--sidebar-w);
  background: var(--sidebar-bg);
  border-right: 1px solid var(--border);
  position: fixed;
  top: 0;
  left: 0;
  height: 100vh;
  overflow-y: auto;
  overflow-x: hidden;
  z-index: 200;
  display: flex;
  flex-direction: column;
  transition: transform 0.28s cubic-bezier(.4,0,.2,1),
              box-shadow 0.28s ease;
}

/* Sidebar brand */
.sidebar-brand {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 20px 18px 16px;
  border-bottom: 1px solid var(--border);
  flex-shrink: 0;
}

.sidebar-brand-icon {
  width: 34px;
  height: 34px;
  background: linear-gradient(135deg, var(--primary), #7c3aed);
  border-radius: var(--radius-sm);
  display: flex;
  align-items: center;
  justify-content: center;
  color: white;
  font-size: 16px;
  box-shadow: 0 4px 10px var(--primary-glow);
  flex-shrink: 0;
}

.sidebar-brand-name {
  font-size: 16px;
  font-weight: 800;
  color: var(--text);
  letter-spacing: -0.3px;
}

.sidebar-brand-sub {
  font-size: 11px;
  color: var(--muted);
  font-weight: 500;
  margin-top: 1px;
}

/* Sidebar switchers */
.sidebar-switcher {
  padding: 14px 14px 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
  flex-shrink: 0;
}

.switcher-label {
  font-size: 10px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .8px;
  color: var(--muted-2);
  margin-bottom: 3px;
  margin-left: 4px;
}

.sidebar-switch-form { width: 100%; }

.sidebar-switch-select {
  width: 100%;
  padding: 9px 12px;
  border-radius: var(--radius);
  border: 1.5px solid var(--border);
  background: var(--surface-2);
  font-size: 13px;
  font-weight: 600;
  color: var(--text);
  cursor: pointer;
  transition: border-color .2s, box-shadow .2s, background .2s;
  appearance: none;
  -webkit-appearance: none;
  background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%236b7280' stroke-width='2.5'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
  background-repeat: no-repeat;
  background-position: right 10px center;
  padding-right: 28px;
}

.sidebar-switch-select:hover {
  border-color: var(--primary);
  background-color: var(--surface);
}

.sidebar-switch-select:focus {
  outline: none;
  border-color: var(--primary);
  box-shadow: 0 0 0 3px var(--primary-glow);
  background-color: var(--surface);
}

.sidebar-divider {
  border: none;
  border-top: 1px solid var(--border);
  margin: 14px 0 0;
}

/* Sidebar nav */
.sidebar-nav {
  flex: 1;
  padding: 10px 10px 10px;
  overflow-y: auto;
}

/* Module group */
.nav-module { margin-bottom: 4px; }

.nav-module-heading {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  cursor: pointer;
  user-select: none;
  transition: background .15s;
  gap: 6px;
}

.nav-module-heading:hover { background: var(--bg); }

.nav-module-title {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .7px;
  color: var(--muted);
  flex: 1;
}

.nav-module-arrow {
  font-size: 11px;
  color: var(--muted-2);
  transition: transform .25s cubic-bezier(.4,0,.2,1);
  flex-shrink: 0;
}

.nav-module.open .nav-module-arrow {
  transform: rotate(180deg);
}

.nav-module-pages {
  display: none;
  padding: 2px 0 6px 4px;
}

.nav-module.open .nav-module-pages {
  display: block;
}

.nav-link {
  display: flex;
  align-items: center;
  gap: 9px;
  padding: 9px 10px 9px 12px;
  border-radius: var(--radius-sm);
  color: var(--text-2);
  font-size: 13.5px;
  font-weight: 500;
  margin-bottom: 2px;
  transition: background .15s, color .15s;
  position: relative;
}

.nav-link-icon {
  width: 18px;
  text-align: center;
  color: var(--muted);
  font-size: 13px;
  flex-shrink: 0;
  transition: color .15s;
}

.nav-link:hover {
  background: var(--bg);
  color: var(--text);
}

.nav-link:hover .nav-link-icon { color: var(--primary); }

.nav-link.active {
  background: var(--primary-pale);
  color: var(--primary);
  font-weight: 600;
}

.nav-link.active .nav-link-icon {
  color: var(--primary);
}

.nav-link.active::before {
  content: '';
  position: absolute;
  left: 0;
  top: 25%;
  bottom: 25%;
  width: 3px;
  background: var(--primary);
  border-radius: 0 3px 3px 0;
}

/* Sidebar automation section */
.nav-automation-section {
  border-top: 1px solid var(--border);
  padding: 12px 10px 10px;
  flex-shrink: 0;
}

.nav-automation-link {
  display: flex;
  align-items: center;
  gap: 9px;
  padding: 9px 10px;
  border-radius: var(--radius-sm);
  color: var(--muted);
  font-size: 13px;
  font-weight: 500;
  transition: background .15s, color .15s;
}

.nav-automation-link:hover {
  background: var(--primary-pale);
  color: var(--primary);
}

/* Sidebar footer */
.sidebar-footer {
  padding: 12px 14px;
  border-top: 1px solid var(--border);
  flex-shrink: 0;
}

.sidebar-logout {
  display: flex;
  align-items: center;
  gap: 9px;
  padding: 9px 10px;
  border-radius: var(--radius-sm);
  color: var(--danger);
  font-size: 13px;
  font-weight: 600;
  transition: background .15s;
  width: 100%;
}

.sidebar-logout:hover {
  background: var(--danger-pale);
}

.sidebar-overlay {
  display: block;
  opacity: 0;
  pointer-events: none;   /* 🔥 IMPORTANT */
}

.sidebar-overlay.visible {
  opacity: 1;
  pointer-events: auto;   /* 🔥 ONLY when open */
}

/* ============================================================
   TOPBAR
   ============================================================ */

.topbar {
  position: fixed;
  left: var(--sidebar-w);
  right: 0;
  top: 0;
  height: var(--topbar-h);
  background: var(--topbar-bg);
  border-bottom: 1px solid var(--border);
  display: flex;
  align-items: center;
  padding: 0 20px;
  gap: 12px;
  z-index: 100;
  box-shadow: var(--shadow-sm);
  transition: left .28s cubic-bezier(.4,0,.2,1);
}

.topbar-burger {
  display: none;
  width: 36px;
  height: 36px;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-sm);
  border: none;
  background: transparent;
  color: var(--text);
  font-size: 18px;
  flex-shrink: 0;
  transition: background .15s;
}

.topbar-burger:hover { background: var(--bg); }

.topbar-title {
  flex: 1;
  font-size: 15px;
  font-weight: 700;
  color: var(--text);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.topbar-breadcrumb {
  font-size: 12px;
  color: var(--muted);
  font-weight: 500;
}

.topbar-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}

.topbar-badge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  background: var(--primary-pale);
  color: var(--primary);
  padding: 5px 12px;
  border-radius: 99px;
  font-size: 12px;
  font-weight: 700;
  border: 1px solid rgba(67,97,238,.2);
}

.topbar-badge i { font-size: 11px; }

.topbar-btn {
  width: 34px;
  height: 34px;
  border-radius: var(--radius-sm);
  border: 1.5px solid var(--border);
  background: var(--surface);
  color: var(--muted);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 14px;
  transition: border-color .15s, color .15s, background .15s;
}

.topbar-btn:hover {
  border-color: var(--primary);
  color: var(--primary);
  background: var(--primary-pale);
}

/* ============================================================
   MAIN CONTENT
   ============================================================ */

.main-content {
  margin-left: var(--sidebar-w);
  margin-top: var(--topbar-h);
  flex: 1;
  min-height: calc(100vh - var(--topbar-h));
  overflow-x: auto;
  padding: 24px;
  background: var(--bg);
  transition: margin-left .28s cubic-bezier(.4,0,.2,1);
}

/* ============================================================
   PAGE CARD (content wrapper)
   ============================================================ */

.page-card {
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  padding: 24px;
  box-shadow: var(--shadow-sm);
}

/* ============================================================
   SECTION TITLE
   ============================================================ */

.section-title {
  font-size: 18px;
  font-weight: 700;
  color: var(--text);
  margin-bottom: 20px;
  display: flex;
  align-items: center;
  gap: 10px;
}

.section-title::before {
  content: '';
  display: block;
  width: 4px;
  height: 18px;
  background: linear-gradient(180deg, var(--primary), #7c3aed);
  border-radius: 2px;
  flex-shrink: 0;
}

/* ============================================================
   ADD NEW BUTTON
   ============================================================ */

.add-wrapper {
  margin-bottom: 20px;
  display: flex;
  justify-content: flex-end;
}

.add-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  background: linear-gradient(135deg, var(--primary), var(--primary-dark));
  color: #fff;
  padding: 10px 20px;
  border-radius: 99px;
  font-size: 13.5px;
  font-weight: 700;
  box-shadow: 0 4px 14px var(--primary-glow);
  transition: transform .2s, box-shadow .2s;
  border: none;
  letter-spacing: .2px;
}

.add-btn:hover {
  transform: translateY(-2px);
  box-shadow: 0 8px 22px var(--primary-glow);
}

.add-btn:active {
  transform: translateY(0);
}

.add-btn i { font-size: 12px; }

/* Mobile FAB */
@media (max-width: 768px) {
  .add-wrapper {
    position: fixed;
    bottom: 22px;
    right: 18px;
    z-index: 150;
    margin: 0;
  }
  .add-btn {
    border-radius: 99px;
    padding: 13px 22px;
    box-shadow: 0 8px 24px var(--primary-glow), 0 2px 8px rgba(0,0,0,.15);
  }
}

/* ============================================================
   TABLE SYSTEM
   ============================================================ */

.table-wrapper {
  overflow-x: auto;
  border-radius: var(--radius);
  border: 1px solid var(--border);
}

table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13.5px;
}

thead { background: var(--surface-2); }

th {
  padding: 11px 14px;
  text-align: left;
  font-size: 11.5px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .6px;
  color: var(--muted);
  border-bottom: 1.5px solid var(--border);
  white-space: nowrap;
}

td {
  padding: 12px 14px;
  border-bottom: 1px solid var(--border);
  color: var(--text-2);
  vertical-align: middle;
}

tr:last-child td { border-bottom: none; }

tbody tr {
  transition: background .12s;
}

tbody tr:hover { background: var(--surface-2); }

/* ============================================================
   BADGES
   ============================================================ */

.badge {
  display: inline-flex;
  align-items: center;
  padding: 3px 9px;
  border-radius: 99px;
  font-size: 11.5px;
  font-weight: 600;
  line-height: 1;
  gap: 4px;
}

.badge-success { background: var(--success-pale); color: var(--success); }
.badge-danger  { background: var(--danger-pale);  color: var(--danger);  }
.badge-warning { background: var(--warning-pale); color: var(--warning); }
.badge-info    { background: var(--info-pale);    color: var(--info);    }
.badge-primary { background: var(--primary-pale); color: var(--primary); }
.badge-neutral { background: var(--bg-2);         color: var(--muted);   }

/* ============================================================
   DASHBOARD CARDS
   ============================================================ */

.dashboard-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
  gap: 18px;
  margin-bottom: 24px;
}

.card {
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  padding: 20px;
  box-shadow: var(--shadow-sm);
  transition: box-shadow .2s, transform .2s;
}

.card:hover {
  box-shadow: var(--shadow);
  transform: translateY(-1px);
}

.stat-icon {
  width: 42px;
  height: 42px;
  border-radius: var(--radius);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 18px;
  margin-bottom: 14px;
}

.stat-icon-primary { background: var(--primary-pale); color: var(--primary); }
.stat-icon-success { background: var(--success-pale); color: var(--success); }
.stat-icon-warning { background: var(--warning-pale); color: var(--warning); }
.stat-icon-danger  { background: var(--danger-pale);  color: var(--danger);  }

.stat-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--muted);
  text-transform: uppercase;
  letter-spacing: .5px;
  margin-bottom: 6px;
}

.stat-value {
  font-size: 28px;
  font-weight: 800;
  color: var(--text);
  letter-spacing: -1px;
  line-height: 1;
}

.stat-change {
  margin-top: 8px;
  font-size: 12px;
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: 4px;
}

.stat-change.up   { color: var(--success); }
.stat-change.down { color: var(--danger);  }

/* ============================================================
   FORMS (in page context)
   ============================================================ */

.form-group {
  margin-bottom: 18px;
}

.form-label {
  display: block;
  font-size: 13px;
  font-weight: 600;
  color: var(--text-2);
  margin-bottom: 7px;
}

.form-label .req {
  color: var(--danger);
  margin-left: 2px;
}

.form-control {
  width: 100%;
  padding: 10px 13px;
  border: 1.5px solid var(--border);
  border-radius: var(--radius);
  font-size: 14px;
  font-family: var(--font);
  color: var(--text);
  background: var(--surface);
  transition: border-color .2s, box-shadow .2s, background .2s;
  outline: none;
}

.form-control:hover { border-color: var(--border-2); }

.form-control:focus {
  border-color: var(--primary);
  box-shadow: 0 0 0 3px var(--primary-glow);
  background: var(--surface);
}

.form-control::placeholder { color: var(--muted-2); }

select.form-control {
  appearance: none;
  -webkit-appearance: none;
  background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%236b7280' stroke-width='2.5'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
  background-repeat: no-repeat;
  background-position: right 12px center;
  padding-right: 32px;
}

textarea.form-control {
  resize: vertical;
  min-height: 90px;
}

/* ============================================================
   BUTTONS (global)
   ============================================================ */

.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 7px;
  padding: 9px 18px;
  border-radius: var(--radius);
  font-size: 13.5px;
  font-weight: 600;
  font-family: var(--font);
  border: 1.5px solid transparent;
  cursor: pointer;
  transition: all .2s;
  white-space: nowrap;
}

.btn-primary {
  background: linear-gradient(135deg, var(--primary), var(--primary-dark));
  color: white;
  border-color: transparent;
  box-shadow: 0 3px 10px var(--primary-glow);
}

.btn-primary:hover {
  transform: translateY(-1px);
  box-shadow: 0 6px 18px var(--primary-glow);
}

.btn-secondary {
  background: var(--surface);
  color: var(--text);
  border-color: var(--border);
}

.btn-secondary:hover {
  background: var(--surface-2);
  border-color: var(--border-2);
}

.btn-danger {
  background: var(--danger-pale);
  color: var(--danger);
  border-color: transparent;
}

.btn-danger:hover {
  background: var(--danger);
  color: white;
}

.btn-sm {
  padding: 6px 12px;
  font-size: 12.5px;
  border-radius: var(--radius-sm);
}

/* ============================================================
   ALERTS
   ============================================================ */

.alert {
  padding: 13px 16px;
  border-radius: var(--radius);
  font-size: 13.5px;
  font-weight: 500;
  margin-bottom: 16px;
  display: flex;
  align-items: flex-start;
  gap: 10px;
  border: 1px solid transparent;
}

.alert-success { background: var(--success-pale); color: #065f46; border-color: #a7f3d0; }
.alert-danger  { background: var(--danger-pale);  color: #991b1b; border-color: #fca5a5; }
.alert-warning { background: var(--warning-pale); color: #92400e; border-color: #fcd34d; }
.alert-info    { background: var(--info-pale);    color: #1e40af; border-color: #93c5fd; }

.alert i { font-size: 15px; flex-shrink: 0; margin-top: 1px; }

/* ============================================================
   DIVIDER
   ============================================================ */

.divider {
  height: 1px;
  background: var(--border);
  margin: 20px 0;
}

/* ============================================================
   SEARCH BAR
   ============================================================ */

.search-bar {
  display: flex;
  gap: 10px;
  align-items: center;
  margin-bottom: 18px;
  flex-wrap: wrap;
}

.search-input-wrap {
  position: relative;
  flex: 1;
  min-width: 200px;
}

.search-input-wrap i {
  position: absolute;
  left: 12px;
  top: 50%;
  transform: translateY(-50%);
  color: var(--muted);
  font-size: 13px;
  pointer-events: none;
}

.search-input-wrap input {
  width: 100%;
  padding: 9px 13px 9px 36px;
  border: 1.5px solid var(--border);
  border-radius: var(--radius);
  font-size: 13.5px;
  font-family: var(--font);
  color: var(--text);
  background: var(--surface);
  outline: none;
  transition: border-color .2s, box-shadow .2s;
}

.search-input-wrap input:focus {
  border-color: var(--primary);
  box-shadow: 0 0 0 3px var(--primary-glow);
}

/* ============================================================
   PAGINATION
   ============================================================ */

.pagination {
  display: flex;
  gap: 6px;
  align-items: center;
  justify-content: flex-end;
  margin-top: 18px;
  flex-wrap: wrap;
}

.page-btn {
  min-width: 34px;
  height: 34px;
  border-radius: var(--radius-sm);
  border: 1.5px solid var(--border);
  background: var(--surface);
  color: var(--text);
  font-size: 13px;
  font-weight: 600;
  font-family: var(--font);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 0 8px;
  cursor: pointer;
  transition: all .15s;
  text-decoration: none;
}

.page-btn:hover {
  border-color: var(--primary);
  color: var(--primary);
  background: var(--primary-pale);
}

.page-btn.active {
  background: var(--primary);
  border-color: var(--primary);
  color: white;
  box-shadow: 0 2px 8px var(--primary-glow);
}

.page-btn:disabled,
.page-btn.disabled {
  opacity: .45;
  pointer-events: none;
}

/* ============================================================
   TAGS FIELD
   ============================================================ */

.tags-field {
  border: 1.5px solid var(--border);
  border-radius: var(--radius);
  padding: 8px 10px;
  background: var(--surface);
  transition: border-color .2s, box-shadow .2s;
}

.tags-field:focus-within {
  border-color: var(--primary);
  box-shadow: 0 0 0 3px var(--primary-glow);
}

.tags-box {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  margin-bottom: 6px;
}

.tag-chip {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  background: var(--primary-pale);
  color: var(--primary);
  padding: 3px 10px;
  border-radius: 99px;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
  transition: background .15s;
}

.tag-chip:hover { background: rgba(67,97,238,.25); }

.tags-input {
  border: none;
  outline: none;
  font-family: var(--font);
  font-size: 13.5px;
  color: var(--text);
  width: 100%;
  background: transparent;
}

/* ============================================================
   EMPTY STATE
   ============================================================ */

.empty-state {
  text-align: center;
  padding: 60px 20px;
  color: var(--muted);
}

.empty-state-icon {
  font-size: 42px;
  margin-bottom: 14px;
  color: var(--muted-2);
}

.empty-state-title {
  font-size: 16px;
  font-weight: 700;
  color: var(--text-2);
  margin-bottom: 8px;
}

.empty-state-desc {
  font-size: 13.5px;
  color: var(--muted);
  max-width: 320px;
  margin: 0 auto 20px;
}

/* ============================================================
   LOADING SHIMMER
   ============================================================ */

@keyframes shimmer {
  0%   { background-position: -400px 0; }
  100% { background-position: 400px 0;  }
}

.shimmer {
  background: linear-gradient(
    90deg,
    var(--bg-2) 25%,
    var(--surface) 50%,
    var(--bg-2) 75%
  );
  background-size: 800px 100%;
  animation: shimmer 1.6s infinite;
  border-radius: var(--radius-sm);
}

/* ============================================================
   NOTIFICATION TOAST
   ============================================================ */

#toast-container {
  position: fixed;
  bottom: 24px;
  right: 24px;
  z-index: 9999;
  display: flex;
  flex-direction: column;
  gap: 10px;
  pointer-events: none;
}

.toast {
  display: flex;
  align-items: center;
  gap: 10px;
  background: var(--text);
  color: white;
  padding: 13px 18px;
  border-radius: var(--radius);
  font-size: 13.5px;
  font-weight: 500;
  box-shadow: var(--shadow-lg);
  pointer-events: auto;
  transform: translateX(120%);
  transition: transform .35s cubic-bezier(.4,0,.2,1);
  max-width: 360px;
}

.toast.show { transform: translateX(0); }
.toast-success { background: var(--success); }
.toast-danger  { background: var(--danger);  }
.toast-warning { background: var(--warning); color: var(--text); }

/* ============================================================
   MOBILE
   ============================================================ */

@media (max-width: 768px) {

  .sidebar {
    transform: translateX(-100%);
    box-shadow: none;
  }

  .sidebar.open {
    transform: translateX(0);
    box-shadow: var(--shadow-lg);
  }

  .sidebar-overlay { display: block; }

  .topbar {
    left: 0;
  }

  .topbar-burger { display: flex; }

  .main-content {
    margin-left: 0;
    padding: 14px;
  }

  .dashboard-grid {
    grid-template-columns: repeat(2, 1fr);
    gap: 12px;
  }

  .page-card {
    padding: 16px;
  }
}

@media (max-width: 480px) {
  .dashboard-grid {
    grid-template-columns: 1fr;
  }
}

/* ============================================================
   PRINT
   ============================================================ */

@media print {
  .sidebar, .topbar, .add-btn { display: none !important; }
  .main-content { margin: 0 !important; padding: 0 !important; }
}

/* ============================================================
   UTILITY
   ============================================================ */

.d-flex { display: flex; }
.align-center { align-items: center; }
.gap-8  { gap: 8px;  }
.gap-12 { gap: 12px; }
.mt-4   { margin-top: 4px;  }
.mt-8   { margin-top: 8px;  }
.mt-16  { margin-top: 16px; }
.mb-16  { margin-bottom: 16px; }
.text-muted { color: var(--muted); }
.text-sm    { font-size: 12.5px;  }
.fw-600     { font-weight: 600;   }
.fw-700     { font-weight: 700;   }
.truncate   { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

/* ── Searchable Dropdown ── */
.dkv-sd-wrap { position: relative; }
.dkv-sd-input-wrap { display: flex; align-items: center; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--surface); transition: border-color .2s; }
.dkv-sd-input-wrap:focus-within { border-color: var(--primary, #4f46e5); box-shadow: 0 0 0 3px rgba(79,70,229,.15); }
.dkv-sd-search { flex: 1; border: none; background: transparent; padding: 8px 10px; font-size: 14px; outline: none; color: var(--text1); min-width: 0; }
.dkv-sd-arrow { padding: 0 10px; cursor: pointer; color: var(--text3); user-select: none; font-size: 11px; transition: transform .15s; }
.dkv-sd-list { position: absolute; z-index: 1050; top: calc(100% + 2px); left: 0; right: 0; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-sm); max-height: 220px; overflow-y: auto; margin: 0; padding: 4px 0; list-style: none; box-shadow: 0 6px 18px rgba(0,0,0,.12); }
.dkv-sd-item { padding: 7px 12px; cursor: pointer; font-size: 13px; color: var(--text1); line-height: 1.4; }
.dkv-sd-item:hover, .dkv-sd-item.dkv-sd-focused { background: var(--surface2, #f3f4f6); }
.dkv-sd-item.dkv-sd-selected { font-weight: 600; color: var(--primary, #4f46e5); }
.dkv-sd-no-result { padding: 8px 12px; color: var(--text3); font-size: 13px; font-style: italic; }

</style>
</head>

<body>

<!-- ============================================================
     SIDEBAR OVERLAY (mobile)
     ============================================================ -->
<div class="sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<!-- ============================================================
     SIDEBAR
     ============================================================ -->
<aside class="sidebar" id="sidebar">

  <!-- Brand -->
  <div class="sidebar-brand">
    <div class="sidebar-brand-icon">
      <i class="fa-solid fa-bolt"></i>
    </div>
    <div>
      <div class="sidebar-brand-name">D</div>
      <div class="sidebar-brand-sub">God Mode ⚡</div>
    </div>
  </div>


 
 
<!-- ══════════════════════════════════════
     1. CSS  →  existing <style> ke andar add karo
        (purana .sidebar-switcher block replace karo)
     ══════════════════════════════════════ -->
<style>
.sidebar-switcher {
  padding: 10px 10px 0;
  display: flex;
  flex-direction: column;
  gap: 5px;
}
 
.sw-row {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 5px 8px;
  border-radius: var(--radius-sm);
  border: 1.5px solid var(--border);
  background: var(--surface-2);
  cursor: pointer;
  user-select: none;
  position: relative;
  transition: border-color .15s, background .15s;
}
 
.sw-row:hover { border-color: var(--border-2); background: var(--surface); }
.sw-row.open  { border-color: var(--primary);  background: var(--surface); }
 
.sw-dot {
  width: 18px; height: 18px;
  border-radius: 5px;
  font-size: 8.5px;
  display: flex; align-items: center; justify-content: center;
  flex-shrink: 0;
}
.sw-dot-biz    { background: var(--primary-pale); color: var(--primary); }
.sw-dot-branch { background: var(--success-pale); color: var(--success); }
 
.sw-name {
  font-size: 12px;
  font-weight: 600;
  color: var(--text);
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
 
.sw-badge {
  font-size: 9.5px;
  font-weight: 700;
  color: var(--muted-2);
  background: var(--bg-2);
  padding: 1px 5px;
  border-radius: 99px;
  flex-shrink: 0;
}
 
.sw-chev {
  font-size: 9px;
  color: var(--muted-2);
  flex-shrink: 0;
  transition: transform .2s cubic-bezier(.4,0,.2,1);
}
.sw-row.open .sw-chev { transform: rotate(180deg); }
 
/* Dropdown */
.sw-drop {
  display: none;
  position: absolute;
  top: calc(100% + 5px);
  left: 0; right: 0;
  background: var(--surface);
  border: 1.5px solid var(--primary);
  border-radius: var(--radius-sm);
  overflow: hidden;
  z-index: 300;
  box-shadow: var(--shadow);
}
.sw-row.open .sw-drop { display: block; }
 
.sw-opt {
  display: flex;
  align-items: center;
  gap: 7px;
  padding: 7px 10px;
  font-size: 12px;
  font-weight: 500;
  color: var(--text-2);
  border: none;
  background: transparent;
  width: 100%;
  text-align: left;
  cursor: pointer;
  font-family: var(--font);
  border-bottom: 1px solid var(--border);
  transition: background .1s, color .1s;
}
.sw-opt:last-child { border-bottom: none; }
.sw-opt:hover  { background: var(--primary-pale); color: var(--primary); }
.sw-opt.active { color: var(--primary); font-weight: 700; }
 
.sw-opt-dot {
  width: 5px; height: 5px;
  border-radius: 50%;
  background: var(--border-2);
  flex-shrink: 0;
  transition: background .1s;
}
.sw-opt.active .sw-opt-dot,
.sw-opt:hover  .sw-opt-dot { background: var(--primary); }
 
.sw-opt-name {
  flex: 1; overflow: hidden;
  text-overflow: ellipsis; white-space: nowrap;
}
</style>
 
 
<!-- ══════════════════════════════════════
     2. HTML  →  purana .sidebar-switcher <div> replace karo
     ══════════════════════════════════════ -->
 
<div class="sidebar-switcher">
 
  <?php if (!empty($businesses)): ?>
  <?php
    $activeBiz = current(array_filter($businesses, fn($b) => $b['id'] == $currentBusiness))
                 ?: $businesses[0];
    $initials  = strtoupper(mb_substr($activeBiz['business_name'], 0, 2));
  ?>
  <div class="sw-row" id="swBiz" onclick="swTog('swBiz')">
    <div class="sw-dot sw-dot-biz">
      <i class="fa-solid fa-store" style="font-size:8px"></i>
    </div>
    <span class="sw-name"><?= htmlspecialchars($activeBiz['business_name']) ?></span>
    <span class="sw-badge"><?= count($businesses) ?></span>
    <i class="fa-solid fa-chevron-down sw-chev"></i>
 
    <div class="sw-drop" onclick="event.stopPropagation()">
      <?php foreach ($businesses as $b): ?>
        <form method="POST" style="margin:0;padding:0">
          <input type="hidden" name="switch_business" value="1">
          <input type="hidden" name="business_id"    value="<?= $b['id'] ?>">
          <button type="submit"
                  class="sw-opt <?= $b['id'] == $currentBusiness ? 'active' : '' ?>"
                  title="<?= htmlspecialchars($b['business_name']) ?>">
            <span class="sw-opt-dot"></span>
            <span class="sw-opt-name"><?= htmlspecialchars($b['business_name']) ?></span>
          </button>
        </form>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
 
 
  <?php if (!empty($branches)): ?>
  <?php
    $activeBranch = current(array_filter($branches, fn($br) => $br['id'] == $currentBranch))
                    ?: $branches[0];
  ?>
  <div class="sw-row" id="swBranch" onclick="swTog('swBranch')">
    <div class="sw-dot sw-dot-branch">
      <i class="fa-solid fa-location-dot" style="font-size:8px"></i>
    </div>
    <span class="sw-name"><?= htmlspecialchars($activeBranch['name']) ?></span>
    <span class="sw-badge"><?= count($branches) ?></span>
    <i class="fa-solid fa-chevron-down sw-chev"></i>
 
    <div class="sw-drop" onclick="event.stopPropagation()">
      <?php foreach ($branches as $br): ?>
        <form method="POST" style="margin:0;padding:0">
          <input type="hidden" name="switch_branch" value="1">
          <input type="hidden" name="branch_id"    value="<?= $br['id'] ?>">
          <button type="submit"
                  class="sw-opt <?= $br['id'] == $currentBranch ? 'active' : '' ?>"
                  title="<?= htmlspecialchars($br['name']) ?>">
            <span class="sw-opt-dot"></span>
            <span class="sw-opt-name"><?= htmlspecialchars($br['name']) ?></span>
          </button>
        </form>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
 
</div>

  <hr class="sidebar-divider">

  <!-- Navigation -->
  <nav class="sidebar-nav">

    <?php foreach ($modules as $moduleName => $pages): ?>
    <div class="nav-module" data-module="<?= htmlspecialchars($moduleName) ?>">

      <div class="nav-module-heading" onclick="toggleModule(this)">
        <span class="nav-module-title"><?= htmlspecialchars($moduleName) ?></span>
        <i class="fa-solid fa-chevron-down nav-module-arrow"></i>
      </div>

      <div class="nav-module-pages">
        <?php foreach ($pages as $p): ?>
          <?php
            $isActive = ($route === $p['route']);
            $iconClass = !empty($p['icon']) ? $p['icon'] : 'fa-solid fa-circle-dot';
          ?>
          <a href="?route=<?= urlencode($p['route']) ?>"
             class="nav-link <?= $isActive ? 'active' : '' ?>">
            <span class="nav-link-icon"><i class="<?= htmlspecialchars($iconClass) ?>"></i></span>
            <?= htmlspecialchars($p['label']) ?>
          </a>
        <?php endforeach; ?>
      </div>

    </div>
    <?php endforeach; ?>

  </nav>

   <?php if (!empty($_SESSION['actor_key']) && $_SESSION['actor_key'] === 'admin'): ?>
  
  <!-- Automation -->
  <div class="nav-automation-section">
    
    <a href="/admin/forms/index.php" class="nav-automation-link">
      <i class="fa-solid fa-wand-magic-sparkles"></i>
      Forms Engine
    </a>

    <a href="/sqlite_console.php" class="nav-automation-link">
      <i class="fa-solid fa-database"></i>
      SQLite Console
    </a>

    <a href="/inspect_db.php" class="nav-automation-link">
      <i class="fa-solid fa-magnifying-glass"></i>
      Inspect DB
    </a>

  </div>

<?php endif; ?>

  <!-- Logout -->
  <div class="sidebar-footer">
    <a href="/admin/logout.php" class="sidebar-logout">
      <i class="fa-solid fa-arrow-right-from-bracket"></i>
      Logout
    </a>
  </div>

</aside>

<!-- ============================================================
     TOPBAR
     ============================================================ -->
<header class="topbar" id="topbar">

  <button class="topbar-burger" id="burgerBtn" onclick="openSidebar()" aria-label="Menu">
    <i class="fa-solid fa-bars"></i>
  </button>

  <div class="topbar-title"><?= htmlspecialchars($page['label']) ?></div>

  <div class="topbar-actions">

    <?php if ($actor): ?>
    <div class="topbar-badge">
      <i class="fa-solid fa-user-circle"></i>
      <?= htmlspecialchars($actor) ?>
    </div>
    <?php endif; ?>

    <a href="/admin/forms/index.php" class="topbar-btn" title="Forms Engine">
      <i class="fa-solid fa-wand-magic-sparkles"></i>
    </a>

  </div>

</header>

<!-- ============================================================
     MAIN CONTENT
     ============================================================ -->
<main class="main-content" id="mainContent">
  <div class="page-card">

    <?php
    require_once __DIR__.'/core/DashboardEngine.php';

    switch ($pageType) {

      /* ---- TYPE 1: Form only ---- */
      case 1:
        $_GET['key'] = $formKey;
        include __DIR__.'/form.php';
        break;

      /* ---- TYPE 2: Form + Records ---- */
     case 2:
    $_GET['key'] = $formKey;

    // ✅ DIRECT COUNT QUERY (no include hack)
    $table = "form_" . $formKey;

    $countStmt = $db->prepare("SELECT COUNT(*) FROM $table WHERE is_deleted=0");
    $countStmt->execute();
    $total = (int)$countStmt->fetchColumn();

    if ($total == 0) {
        include __DIR__.'/form.php';
    } else {
        $routeEnc = urlencode($_GET['route'] ?? '');

        echo '<div class="add-wrapper">
            <a href="?route='.$routeEnc.'&action=create" class="add-btn">
                <i class="fa-solid fa-plus"></i> Add New
            </a>
        </div>';

        if (isset($_GET['action']) && $_GET['action'] === 'create') {
            echo "<div class='divider'></div>";
            include __DIR__.'/form.php';
        }

        // ✅ ONLY ONE INCLUDE
        include __DIR__.'/form_records.php';
    }
    break;

      /* ---- TYPE 3: Records only ---- */
      case 3:
        $_GET['key'] = $formKey;
        include __DIR__.'/form_records.php';
        break;

      /* ---- TYPE 4: Dashboard ---- */
      case 4:
        echo "<div class='section-title'>Dashboard</div>";
        DashboardEngine::render(
          $db,
          $actor,
          [
            'user_id'   => $_SESSION['user_id'] ?? 0,
            'actor_key' => $actor
          ]
        );
        break;

      /* ---- TYPE 6: Custom Page (Page Builder / CustomPageRenderer) ---- */
      case 6:
        require_once __DIR__.'/CustomPageRenderer.php';
        CustomPageRenderer::render($db, $page, $actor, [
          'user_id'   => $_SESSION['user_id'] ?? 0,
          'business_id' => $currentBusiness,
          'branch_id'   => $currentBranch,
          'actor_key'   => $actor,
        ]);
        break;

      default:
        echo "<div class='empty-state'>
          <div class='empty-state-icon'><i class='fa-solid fa-triangle-exclamation'></i></div>
          <div class='empty-state-title'>Unknown Page Type</div>
          <div class='empty-state-desc'>Page type {$pageType} is not configured.</div>
        </div>";
        break;
    }
    ?>

  </div>
</main>

<!-- Toast container -->
<div id="toast-container"></div>

<!-- ============================================================
     JAVASCRIPT
     ============================================================ -->
<script>

/* ---- Sidebar ---- */
function openSidebar() {
  document.getElementById('sidebar').classList.add('open');
  const overlay = document.getElementById('sidebarOverlay');
  overlay.classList.add('visible');
  document.body.style.overflow = 'hidden';
}

function closeSidebar() {
  document.getElementById('sidebar').classList.remove('open');
  const overlay = document.getElementById('sidebarOverlay');
  overlay.classList.remove('visible');
  document.body.style.overflow = '';
}

/* ---- Module collapsible ---- */
function toggleModule(heading) {
  const module = heading.closest('.nav-module');
  module.classList.toggle('open');
}

/* Auto-open active module on load */
document.addEventListener('DOMContentLoaded', function () {

  // Open module containing active link
  document.querySelectorAll('.nav-link.active').forEach(function (link) {
    const module = link.closest('.nav-module');
    if (module) module.classList.add('open');
  });

  // If no active, open first module
  const first = document.querySelector('.nav-module');
  if (first && !document.querySelector('.nav-module.open')) {
    first.classList.add('open');
  }

});

/* ---- Toast system ---- */
function showToast(message, type = 'default', duration = 3500) {
  const container = document.getElementById('toast-container');
  const toast = document.createElement('div');
  toast.className = 'toast' + (type !== 'default' ? ' toast-' + type : '');

  const icons = {
    success: 'fa-circle-check',
    danger:  'fa-circle-xmark',
    warning: 'fa-triangle-exclamation',
    default: 'fa-bell'
  };

  toast.innerHTML = `<i class="fa-solid ${icons[type] || icons.default}"></i> ${message}`;
  container.appendChild(toast);

  requestAnimationFrame(() => {
    requestAnimationFrame(() => toast.classList.add('show'));
  });

  setTimeout(() => {
    toast.classList.remove('show');
    setTimeout(() => toast.remove(), 400);
  }, duration);
}

/* ---- Dependent dropdowns ---- */
/* Handled entirely by steps.js → initDependentDropdowns() + loadDependentOptions()
   Duplicate handler removed — dono fire hone se double API call hoti thi */

/* ---- Tags field engine ---- */
/* ---- Tags field engine ---- */
(function () {
  function initTags(wrapper) {
    if (wrapper._tagsInit) return;
    wrapper._tagsInit = true;

    const input  = wrapper.querySelector('.tags-input');
    const hidden = wrapper.querySelector('.tags-hidden');
    const box    = wrapper.querySelector('.tags-box');

    if (!input || !hidden || !box) return;

    // Session se ya pehle se saved value restore karo
    let tags = [];
    try {
      const saved = hidden.value.trim();
      if (saved) {
        const parsed = JSON.parse(saved);
        if (Array.isArray(parsed)) tags = parsed;
      }
    } catch (e) { tags = []; }

    function renderTags() {
      box.innerHTML = '';
      tags.forEach((t, i) => {
        const el = document.createElement('span');
        el.className = 'tag-chip';
        el.textContent = t;
        const x = document.createElement('i');
        x.className = 'fa-solid fa-xmark';
        x.style.fontSize = '10px';
        el.appendChild(x);
        el.onclick = () => {
          tags.splice(i, 1);
          hidden.value = JSON.stringify(tags);
          renderTags();
        };
        box.appendChild(el);
      });
    }

    // Agar tags hain toh chips turant render karo
    if (tags.length) renderTags();

    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ',') {
        e.preventDefault();
        const val = this.value.trim();
        if (val && !tags.includes(val)) {
          tags.push(val);
          hidden.value = JSON.stringify(tags);
          renderTags();
          this.value = '';
        }
      }
    });

    // Backspace to remove last tag
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Backspace' && !this.value && tags.length) {
        tags.pop();
        hidden.value = JSON.stringify(tags);
        renderTags();
      }
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.tags-field').forEach(initTags);
  });

  // Repeater support
  document.addEventListener('click', function (e) {
    if (e.target.classList.contains('add-row') || e.target.closest('.add-row')) {
      setTimeout(() => {
        document.querySelectorAll('.tags-field').forEach(initTags);
      }, 200);
    }
  });
})();
/* ---- Keyboard shortcut: ESC closes sidebar on mobile ---- */
document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape') closeSidebar();
});

</script>
<!-- ══════════════════════════════════════
     3. JS  →  existing <script> ke andar add karo
     ══════════════════════════════════════ -->
<script>
function swTog(id) {
  var row  = document.getElementById(id);
  var rows = document.querySelectorAll('.sw-row');
  rows.forEach(function(r) { if (r.id !== id) r.classList.remove('open'); });
  row.classList.toggle('open');
}
 
document.addEventListener('click', function(e) {
  if (!e.target.closest('.sw-row')) {
    document.querySelectorAll('.sw-row').forEach(function(r) {
      r.classList.remove('open');
    });
  }
});
</script>
 
</body>
</html>