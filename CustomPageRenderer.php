<?php
/**
 * CustomPageRenderer.php  — v3  (Page Builder output renderer — universal)
 * ─────────────────────────────────────────────────────────────
 * Reads the layout built in page-json-manager (sections → rows → columns)
 * and renders each column on the frontend.
 *
 * A column can render in three ways (checked in this order):
 *
 *   1. component_key = "form__<form_key>"
 *        → embed form.php / form_records.php for that form
 *
 *   2. component_key matches a row in form_component_registry whose
 *      component_type is a known PRIMITIVE (heading, text, image, button,
 *      divider, spacer, html, video, icon, ...)
 *        → rendered directly using the column's own `column_config`
 *          (label/src/url/etc. entered via the inspector's
 *          "Column Config (JSON)" field)
 *
 *   3. component_key matches a row in form_component_registry that points
 *      to a custom file (file_path/php_file) or inline template
 *      (template_html/render_html)
 *        → included / echoed as before
 *
 *   4. Anything else (missing/garbage key) → safe placeholder, never fatal.
 *
 * Falls back to design_config tabs if no builder layout exists.
 */

class CustomPageRenderer
{
    /** component_type values that are rendered directly from column_config */
    private const PRIMITIVE_TYPES = [
        'heading', 'text', 'paragraph', 'image', 'button',
        'divider', 'spacer', 'html', 'video', 'icon', 'link', 'badge',
    ];

    public static function render(PDO $db, array $page, string $actor, array $ctx = []): void
    {
        $baseDir = dirname(__DIR__); // project root (one level up from /core)

        // ── Resolve form_key for this page ──────────────────────────
        $formKey = $page['form_key'] ?? '';

        // If page has no form_key, try deriving from page_key
        if (empty($formKey) && !empty($page['page_key'])) {
            $fkRow = $db->prepare("SELECT form_key FROM form_project_page WHERE page_key=? LIMIT 1");
            $fkRow->execute([$page['page_key']]);
            $formKey = (string)($fkRow->fetchColumn() ?? '');
        }

        // ── Try to load builder layout ───────────────────────────────
        $sections = [];
        if ($formKey) {
            $formRow = $db->prepare("SELECT id FROM forms WHERE form_key=? LIMIT 1");
            $formRow->execute([$formKey]);
            $formId = (int)($formRow->fetchColumn() ?? 0);

            if ($formId) {
                $secStmt = $db->prepare("
                    SELECT * FROM form_section_builder
                    WHERE form_id=? AND (is_deleted=0 OR is_deleted IS NULL) AND is_active=1
                    ORDER BY sort_order
                ");
                $secStmt->execute([$formId]);
                $rawSections = $secStmt->fetchAll(PDO::FETCH_ASSOC);

                // Fetch rows, then fetch each row's columns separately (avoids
                // GROUP_CONCAT delimiter issues entirely — column_config/
                // component_key can contain '|', ',', quotes, anything).
                $rowStmt = $db->prepare("
                    SELECT r.* FROM form_row_builder r
                    WHERE r.form_id=? AND (r.is_deleted=0 OR r.is_deleted IS NULL) AND r.is_active=1
                    ORDER BY r.section_id, r.sort_order
                ");
                $rowStmt->execute([$formId]);
                $rawRows = $rowStmt->fetchAll(PDO::FETCH_ASSOC);

                $colStmt = $db->prepare("
                    SELECT * FROM form_column_builder
                    WHERE row_id=? AND (is_deleted=0 OR is_deleted IS NULL)
                    ORDER BY sort_order
                ");

                // Build row lookup
                $rowsBySection = [];
                foreach ($rawRows as $r) {
                    $colStmt->execute([(int)$r['id']]);
                    $rawCols = $colStmt->fetchAll(PDO::FETCH_ASSOC);

                    $cols = [];
                    foreach ($rawCols as $c) {
                        $cols[] = [
                            'id'            => (int)$c['id'],
                            'component_key' => trim((string)($c['component_key'] ?? '')),
                            'col_span'      => (int)($c['col_span'] ?? 12),
                            'sort_order'    => (int)($c['sort_order'] ?? 0),
                            'column_config' => self::decodeJson($c['column_config'] ?? null),
                        ];
                    }
                    $r['columns'] = $cols;
                    $rowsBySection[(int)$r['section_id']][] = $r;
                }

                foreach ($rawSections as $s) {
                    $s['rows'] = $rowsBySection[(int)$s['id']] ?? [];
                    $sections[] = $s;
                }
            }
        }

        // ── If no builder layout → fallback ─────────────────────────
        if (empty($sections)) {
            self::renderFallback($db, $page, $ctx, $baseDir);
            return;
        }

        // ── Preload component registry (key => row) for primitive lookups ──
        $registry = [];
        try {
            $regStmt = $db->query("SELECT * FROM form_component_registry WHERE (is_deleted=0 OR is_deleted IS NULL) AND is_active=1");
            foreach ($regStmt->fetchAll(PDO::FETCH_ASSOC) as $rrow) {
                $k = trim((string)($rrow['key'] ?? ''));
                if ($k !== '') {
                    $registry[$k] = $rrow;
                }
            }
        } catch (\Throwable $e) {
            // registry table may not exist on some installs; primitives still
            // work via component_type guessing (see guessPrimitiveType)
        }

        // ── Render sections ──────────────────────────────────────────
        foreach ($sections as $sec) {
            $secLabel = htmlspecialchars($sec['label'] ?? $sec['name'] ?? '');
            $secKey   = htmlspecialchars($sec['section_key'] ?? $sec['key'] ?? '');
            $cssClass = htmlspecialchars($sec['css_class'] ?? '');

            echo "<div class=\"cpr-section {$cssClass}\" id=\"sec_{$secKey}\">";
            if ($secLabel) {
                echo "<div class=\"cpr-section-title\">{$secLabel}</div>";
            }

            foreach (($sec['rows'] ?? []) as $row) {
                $rowCss = htmlspecialchars($row['css_class'] ?? '');
                echo "<div class=\"cpr-row {$rowCss}\">";

                $cols = $row['columns'] ?? [];

                foreach ($cols as $col) {
                    $span    = max(1, min(12, (int)($col['col_span'] ?? 12)));
                    $compKey = trim((string)($col['component_key'] ?? ''));
                    $colCfg  = $col['column_config'] ?? [];
                    $widthPct = round(($span / 12) * 100, 2);

                    echo "<div class=\"cpr-col\" style=\"flex:0 0 {$widthPct}%;max-width:{$widthPct}%\">";
                    if ($compKey !== '') {
                        self::renderComponent($db, $compKey, $colCfg, $registry, $page, $ctx, $baseDir);
                    } else {
                        echo "<div class=\"cpr-empty-col\"></div>";
                    }
                    echo "</div>";
                }

                echo "</div>"; // .cpr-row
            }

            echo "</div>"; // .cpr-section
        }

        self::inlineCSS();
    }

    // ── Decode a JSON column safely (returns assoc array, never null) ──
    private static function decodeJson(?string $raw): array
    {
        if (empty($raw)) return [];
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }

    // ── Render a single component by key ────────────────────────────
    private static function renderComponent(
        PDO $db,
        string $compKey,
        array $colCfg,
        array $registry,
        array $page,
        array $ctx,
        string $baseDir
    ): void {
        // 1) FORM component: key = "form__<form_key>"
        if (str_starts_with($compKey, 'form__')) {
            $fk = substr($compKey, 6);
            self::renderFormComponent($db, $fk, $page, $ctx, $baseDir);
            return;
        }

        $reg = $registry[$compKey] ?? null;

        // 2) PRIMITIVE component (heading/text/image/button/etc.)
        //    Determined by registry.component_type, or guessed from the key
        //    itself if the registry row is missing/malformed.
        $type = '';
        if ($reg && !empty($reg['component_type'])) {
            $type = strtolower(trim((string)$reg['component_type']));
        }
        if ($type === '' || !in_array($type, self::PRIMITIVE_TYPES, true)) {
            $type = self::guessPrimitiveType($compKey);
        }

        if (in_array($type, self::PRIMITIVE_TYPES, true)) {
            // Merge registry defaults (schema_json defaults) with the
            // column's own config — column_config wins.
            $defaults = [];
            if ($reg && !empty($reg['schema_json'])) {
                $schema = self::decodeJson($reg['schema_json']);
                $defaults = $schema['defaults'] ?? [];
            }
            $cfg = array_merge($defaults, $colCfg);
            self::renderPrimitive($type, $cfg, $compKey);
            return;
        }

        // 3) Custom component from registry (file-based or inline template)
        if ($reg) {
            $filePath = $reg['file_path'] ?? ($reg['php_file'] ?? '');
            if ($filePath && file_exists($baseDir . '/' . ltrim($filePath, '/'))) {
                $compData  = $reg;
                $compConfig = $colCfg;
                $compCtx   = $ctx;
                include $baseDir . '/' . ltrim($filePath, '/');
                return;
            }

            $html = $reg['template_html'] ?? ($reg['render_html'] ?? '');
            if ($html) {
                echo self::interpolate($html, $colCfg);
                return;
            }
        }

        // 4) Nothing matched → safe placeholder (never fatal, never blank)
        $safeKey = htmlspecialchars(self::shortenKey($compKey));
        echo "<div class=\"cpr-comp-missing\">Component not found or has no renderer: <code>{$safeKey}</code></div>";
    }

    // ── Guess a primitive type from a raw/garbage component_key ────────
    // Handles keys stored as e.g. "heading", "heading:Some Title",
    // "heading \"Some Title\"", "image:/path.jpg", etc.
    private static function guessPrimitiveType(string $compKey): string
    {
        // Take the leading word (letters only) and lowercase it
        if (preg_match('/^([a-zA-Z]+)/', trim($compKey), $m)) {
            $candidate = strtolower($m[1]);
            if (in_array($candidate, self::PRIMITIVE_TYPES, true)) {
                return $candidate;
            }
        }
        return '';
    }

    // ── Trim an overly long / messy key for safe display ───────────────
    private static function shortenKey(string $compKey): string
    {
        $compKey = preg_replace('/\s+/', ' ', $compKey);
        if (mb_strlen($compKey) > 60) {
            $compKey = mb_substr($compKey, 0, 57) . '...';
        }
        return $compKey;
    }

    // ── Render built-in primitive components from column_config ────────
    private static function renderPrimitive(string $type, array $cfg, string $compKey): void
    {
        switch ($type) {

            case 'heading':
                $level = (int)($cfg['level'] ?? 2);
                $level = max(1, min(6, $level));
                $text  = $cfg['text'] ?? $cfg['label'] ?? $cfg['title'] ?? self::extractInlineText($compKey);
                $align = htmlspecialchars($cfg['align'] ?? '');
                $style = $align ? " style=\"text-align:{$align}\"" : '';
                echo "<h{$level} class=\"cpr-heading\"{$style}>" . htmlspecialchars((string)$text) . "</h{$level}>";
                break;

            case 'text':
            case 'paragraph':
                $text = $cfg['text'] ?? $cfg['content'] ?? self::extractInlineText($compKey);
                echo "<div class=\"cpr-text\">" . nl2br(htmlspecialchars((string)$text)) . "</div>";
                break;

            case 'image':
                $src = (string)($cfg['src'] ?? $cfg['url'] ?? $cfg['image'] ?? '');
                $alt = (string)($cfg['alt'] ?? $cfg['title'] ?? '');
                $w   = isset($cfg['width'])  ? ' width="'  . (int)$cfg['width']  . '"' : '';
                $h   = isset($cfg['height']) ? ' height="' . (int)$cfg['height'] . '"' : '';
                if ($src !== '') {
                    echo "<img src=\"" . htmlspecialchars($src) . "\" alt=\"" . htmlspecialchars($alt)
                       . "\" class=\"cpr-image\"{$w}{$h} loading=\"lazy\" />";
                } else {
                    echo "<div class=\"cpr-comp-missing\">Image: no source set in column config</div>";
                }
                break;

            case 'video':
                $src = (string)($cfg['src'] ?? $cfg['url'] ?? '');
                if ($src !== '') {
                    echo "<video class=\"cpr-video\" src=\"" . htmlspecialchars($src) . "\" controls></video>";
                } else {
                    echo "<div class=\"cpr-comp-missing\">Video: no source set in column config</div>";
                }
                break;

            case 'button':
            case 'link':
                $url    = (string)($cfg['url'] ?? $cfg['href'] ?? '#');
                $label  = (string)($cfg['label'] ?? $cfg['text'] ?? 'Click');
                $target = !empty($cfg['new_tab']) ? ' target="_blank" rel="noopener"' : '';
                $cls    = $type === 'link' ? 'cpr-link' : 'cpr-btn';
                echo "<a href=\"" . htmlspecialchars($url) . "\" class=\"{$cls}\"{$target}>"
                   . htmlspecialchars($label) . "</a>";
                break;

            case 'badge':
                $label = (string)($cfg['label'] ?? $cfg['text'] ?? '');
                echo "<span class=\"cpr-badge\">" . htmlspecialchars($label) . "</span>";
                break;

            case 'icon':
                $icon = (string)($cfg['icon'] ?? $cfg['class'] ?? 'fa-solid fa-circle');
                echo "<i class=\"cpr-icon " . htmlspecialchars($icon) . "\"></i>";
                break;

            case 'divider':
                echo "<hr class=\"cpr-divider\" />";
                break;

            case 'spacer':
                $hgt = (int)($cfg['height'] ?? 20);
                echo "<div class=\"cpr-spacer\" style=\"height:{$hgt}px\"></div>";
                break;

            case 'html':
                // Raw HTML stored by the admin — intentionally NOT escaped.
                $raw = (string)($cfg['html'] ?? $cfg['content'] ?? '');
                echo $raw;
                break;

            default:
                echo "<div class=\"cpr-comp-missing\">Unsupported primitive: <code>" . htmlspecialchars($type) . "</code></div>";
        }
    }

    // ── Extract a fallback text label from a messy/legacy component_key ──
    // Handles old data like: heading "ek baar dekh lo aisa kyu aa raha hai'"
    private static function extractInlineText(string $compKey): string
    {
        // Strip the leading type word
        $rest = preg_replace('/^[a-zA-Z]+\s*/', '', $compKey);
        // Strip surrounding/stray quote characters
        $rest = trim($rest, " \t\n\r\0\x0B\"'");
        return $rest;
    }

    // ── Simple {{key}} interpolation for inline template_html ──────────
    private static function interpolate(string $html, array $cfg): string
    {
        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', function ($m) use ($cfg) {
            $val = $cfg[$m[1]] ?? '';
            return htmlspecialchars((string)$val);
        }, $html);
    }

    // ── Render a form as a component ────────────────────────────────
    private static function renderFormComponent(PDO $db, string $fk, array $page, array $ctx, string $baseDir): void
    {
        $_GET['key'] = $fk;
        $routeEnc    = urlencode($_GET['route'] ?? '');
        $action      = $_GET['action'] ?? '';

        // Count records
        $table = 'form_' . $fk;
        $total = 0;
        try {
            $cnt = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE is_deleted=0");
            $cnt->execute();
            $total = (int)$cnt->fetchColumn();
        } catch (\Throwable $e) {}

        if ($total === 0) {
            @include $baseDir . '/form.php';
        } else {
            echo "<div class='add-wrapper'>
              <a href='?route={$routeEnc}&action=create__{$fk}' class='add-btn'>
                <i class='fa-solid fa-plus'></i> Add New
              </a>
            </div>";

            if ($action === 'create__' . $fk) {
                echo "<div class='divider'></div>";
                @include $baseDir . '/form.php';
            }

            @include $baseDir . '/form_records.php';
        }
    }

    // ── Fallback renderer (original design_config tab approach) ─────
    private static function renderFallback(PDO $db, array $page, array $ctx, string $baseDir): void
    {
        $formKey = $page['form_key'] ?? '';
        if (!$formKey) {
            echo "<div class='empty-state'>
              <div class='empty-state-icon'><i class='fa-solid fa-hammer'></i></div>
              <div class='empty-state-title'>Page Not Built Yet</div>
              <div class='empty-state-desc'>Open the Page Builder and add sections/components to this page.</div>
            </div>";
            return;
        }

        // Try design_config tabs
        $designConfig = !empty($page['design_config']) ? json_decode($page['design_config'], true) : null;
        $builderForms = $designConfig['builder_forms'] ?? [];

        if (!empty($builderForms)) {
            self::renderTabs($db, $builderForms, $page, $ctx, $baseDir);
            return;
        }

        // Plain form+records
        $_GET['key'] = $formKey;
        $routeEnc    = urlencode($_GET['route'] ?? '');
        $action      = $_GET['action'] ?? '';
        $table       = 'form_' . $formKey;
        $total       = 0;
        try {
            $cnt = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE is_deleted=0");
            $cnt->execute();
            $total = (int)$cnt->fetchColumn();
        } catch (\Throwable $e) {}

        if ($total === 0) {
            @include $baseDir . '/form.php';
        } else {
            echo "<div class='add-wrapper'>
              <a href='?route={$routeEnc}&action=create' class='add-btn'>
                <i class='fa-solid fa-plus'></i> Add New
              </a>
            </div>";
            if ($action === 'create') {
                echo "<div class='divider'></div>";
                @include $baseDir . '/form.php';
            }
            @include $baseDir . '/form_records.php';
        }
    }

    // ── Tab-based fallback (original logic) ─────────────────────────
    private static function renderTabs(PDO $db, array $builderForms, array $page, array $ctx, string $baseDir): void
    {
        $ph   = implode(',', array_fill(0, count($builderForms), '?'));
        $stmt = $db->prepare("SELECT f.form_key, f.form_name, pp.label AS page_label FROM forms f
            LEFT JOIN form_project_page pp ON pp.form_key = f.form_key AND pp.is_deleted=0
            WHERE f.form_key IN ({$ph}) AND (f.is_deleted=0 OR f.is_deleted IS NULL)");
        $stmt->execute($builderForms);
        $formMap  = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'form_key');
        $tabs     = array_filter(array_map(fn($fk) => $formMap[$fk] ?? null, $builderForms));
        if (empty($tabs)) { self::renderFallback($db, $page, $ctx, $baseDir); return; }

        $tabs      = array_values($tabs);
        $activeTab = $_GET['tab'] ?? $tabs[0]['form_key'];
        $pageRoute = urlencode($_GET['route'] ?? '');

        // Tab bar
        echo '<div class="cpr-tabs" role="tablist">';
        foreach ($tabs as $t) {
            $fk    = $t['form_key'];
            $label = htmlspecialchars($t['page_label'] ?: $t['form_name']);
            $cls   = ($fk === $activeTab) ? 'cpr-tab active' : 'cpr-tab';
            echo "<a href='?route={$pageRoute}&tab=" . urlencode($fk) . "' class='{$cls}'>{$label}</a>";
        }
        echo '</div>';

        // Active tab content
        $active = current(array_filter($tabs, fn($t) => $t['form_key'] === $activeTab)) ?: $tabs[0];
        $_GET['key'] = $active['form_key'];
        $routeEnc = $pageRoute;
        $action   = $_GET['action'] ?? '';
        $table    = 'form_' . $active['form_key'];
        $total    = 0;
        try { $c = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE is_deleted=0"); $c->execute(); $total = (int)$c->fetchColumn(); } catch (\Throwable $e) {}

        if ($total === 0) {
            @include $baseDir . '/form.php';
        } else {
            $tp = urlencode($activeTab);
            echo "<div class='add-wrapper'><a href='?route={$routeEnc}&tab={$tp}&action=create' class='add-btn'><i class='fa-solid fa-plus'></i> Add New</a></div>";
            if ($action === 'create') { echo "<div class='divider'></div>"; @include $baseDir . '/form.php'; }
            @include $baseDir . '/form_records.php';
        }
    }

    // ── CSS ──────────────────────────────────────────────────────────
    private static function inlineCSS(): void
    {
        echo '
<style>
.cpr-section { margin-bottom: 28px; }
.cpr-section-title {
  font-size: 16px; font-weight: 700; color: var(--text);
  margin-bottom: 14px; padding-bottom: 8px;
  border-bottom: 2px solid var(--border);
  display: flex; align-items: center; gap: 8px;
}
.cpr-section-title::before {
  content: ""; display: block; width: 4px; height: 16px;
  background: linear-gradient(180deg, var(--primary), #7c3aed);
  border-radius: 2px; flex-shrink: 0;
}
.cpr-row {
  display: flex; flex-wrap: wrap; gap: 16px; margin-bottom: 16px;
}
.cpr-col { box-sizing: border-box; min-width: 0; }
.cpr-empty-col { min-height: 40px; }
.cpr-comp-missing {
  background: var(--warning-pale); border: 1px dashed var(--warning);
  color: var(--text-2); font-size: 12px; padding: 10px 14px;
  border-radius: var(--radius-sm);
}
.cpr-heading { margin: 0 0 8px; line-height: 1.25; }
.cpr-text { line-height: 1.6; color: var(--text-2); }
.cpr-image { max-width: 100%; height: auto; display: block; border-radius: var(--radius-sm); }
.cpr-video { max-width: 100%; border-radius: var(--radius-sm); }
.cpr-btn {
  display: inline-flex; align-items: center; gap: 6px;
  padding: 10px 18px; border-radius: var(--radius-sm);
  background: var(--primary); color: #fff; font-weight: 600;
  text-decoration: none; font-size: 13px;
}
.cpr-link { color: var(--primary); text-decoration: underline; font-size: 13px; }
.cpr-badge {
  display: inline-block; padding: 2px 10px; border-radius: 999px;
  background: var(--primary-pale); color: var(--primary);
  font-size: 11px; font-weight: 700; letter-spacing: .02em;
}
.cpr-divider { border: none; border-top: 1px solid var(--border); margin: 16px 0; }
.cpr-spacer { width: 100%; }
.cpr-tabs {
  display: flex; gap: 4px; border-bottom: 2px solid var(--border);
  margin-bottom: 22px; overflow-x: auto; flex-wrap: nowrap;
}
.cpr-tab {
  padding: 9px 16px; font-size: 13px; font-weight: 600;
  color: var(--muted); border-radius: var(--radius-sm) var(--radius-sm) 0 0;
  border: 1.5px solid transparent; border-bottom: none;
  text-decoration: none; white-space: nowrap;
  transition: color .15s, background .15s; position: relative; bottom: -2px;
}
.cpr-tab:hover { color: var(--primary); background: var(--primary-pale); }
.cpr-tab.active {
  color: var(--primary); background: var(--surface);
  border-color: var(--border); border-bottom-color: var(--surface); font-weight: 700;
}
@media (max-width: 640px) {
  .cpr-row { gap: 10px; }
  .cpr-col { flex: 0 0 100% !important; max-width: 100% !important; }
}
</style>';
    }
}