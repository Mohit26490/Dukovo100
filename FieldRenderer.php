<?php
declare(strict_types=1);

final class FieldRenderer {

    public static function renderRepeaterField(PDO $db, array $f, string $name, int $index = 0): string {
        $f2 = $f;
        $f2['field_key'] = "{$name}[{$index}][{$f['field_key']}]";
        return self::render($db, $f2);
    }

    /**
     * Get the current session actor_key.
     * Falls back to 'guest' if no actor in session.
     * 'admin' constant (ADMIN_CONTEXT defined) always overrides.
     */
    public static function getCurrentActor(): string {
        if (defined('ADMIN_CONTEXT')) return 'admin';
        return trim((string)($_SESSION['actor_key'] ?? 'guest'));
    }

    /**
     * Check if a field is visible to the current actor.
     *
     * visibility column (form_fields) can be:
     *   null | '' | '[]'          → public (visible to all)
     *   '["admin","Seller"]'      → JSON array of allowed actor_keys
     *
     * Returns true  = show the field
     * Returns false = hide the field (return '' silently)
     */
    public static function isVisibleToActor(array $f): bool {
        $raw = $f['visibility'] ?? null;

        // null / empty string / empty array → public, visible to all
        if ($raw === null || $raw === '' || $raw === '[]' || $raw === '{}') return true;

        // Parse JSON array of actor_keys
        if (is_string($raw)) {
            $allowed = json_decode($raw, true);
        } else {
            $allowed = (array)$raw;
        }

        // Not a valid array or empty → treat as public
        if (!is_array($allowed) || count($allowed) === 0) return true;

        $currentActor = self::getCurrentActor();

        // admin with ADMIN_CONTEXT defined can always see everything
        if (defined('ADMIN_CONTEXT')) return true;

        return in_array($currentActor, $allowed, true);
    }

    /**
     * Evaluate a condition_json rule against current POST/session values.
     * Format: {"field":"key","operator":"eq|neq|gt|lt|gte|lte|in|not_in|empty|not_empty","value":"..."}
     */
    public static function evaluateCondition(string $conditionJson): bool {
        $cond = json_decode($conditionJson, true);
        if (!$cond || empty($cond['field'])) return true;

        $fieldKey  = $cond['field'];
        $operator  = $cond['operator'] ?? 'eq';
        $condValue = $cond['value']    ?? '';

        $actual = $_SESSION['old_input'][$fieldKey]
               ?? $_POST[$fieldKey]
               ?? $_SESSION[$fieldKey]
               ?? null;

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

    public static function render(PDO $db, array $f): string {
        // ── SYSTEM FIELD HARD BLOCK ─────────────────────────────────────────────
        // is_system_field = 1 → NEVER render in any form, for any actor.
        // These fields are filled by system/admin (e.g. business_status, created_by).
        // They appear in records view only — controlled separately by visibility.
        if (!empty($f['is_system_field'])) {
            return '';
        }

        // ── VISIBILITY CHECK (multi-actor) ──────────────────────────────────────
        // visibility column stores a JSON array of allowed actor_keys, e.g.:
        //   null / "" / []      → visible to everyone (public)
        //   ["admin"]           → only admin
        //   ["admin","Seller"]  → admin and Seller
        //   ["business_owner"]  → only business_owner
        //
        // Current actor comes from $_SESSION['actor_key'].
        // If no actor in session → treat as guest/public.
        if (!self::isVisibleToActor($f)) {
            return ''; // silently skip — don't leak field existence
        }

        $req   = !empty($f['is_required']) ? 'required' : '';
        $name  = esc($f['field_key']);
        $label = esc($f['label'] ?? '');
        $type  = $f['field_type'] ?? 'text';

        // ── Value priority: old_input → form_draft → GET → default_value ──
        $old    = $_SESSION['old_input'] ?? [];
        $oldVal = $old[$f['field_key']] ?? null;

        if ($oldVal === null) {
            $formKey = $GLOBALS['__form_key'] ?? '';
            $stepKey = $f['step_key'] ?? '';
            if ($formKey !== '' && $stepKey !== '') {
                $oldVal = $_SESSION['form_draft'][$formKey][$stepKey][$f['field_key']] ?? null;
            }
        }
        if ($oldVal === null && isset($_GET[$f['field_key']])) {
            $oldVal = $_GET[$f['field_key']];
        }
        if ($oldVal === null && !empty($f['default_value'])) {
            $dv = $f['default_value'];
            if ($dv === ':now' || strtoupper($dv) === 'NOW()') $oldVal = date('Y-m-d');
            elseif (preg_match('/^:session\.([a-zA-Z0-9_]+)$/', $dv, $m)) $oldVal = $_SESSION[$m[1]] ?? null;
            else $oldVal = $dv;
        }

        // ── Extra HTML attributes from JSON schema ──
        $extra = '';
        if (!empty($f['placeholder']))  $extra .= " placeholder='" . esc($f['placeholder']) . "'";
        if (!empty($f['min_value']))    $extra .= " min='" . esc((string)$f['min_value']) . "'";
        if (!empty($f['max_value']))    $extra .= " max='" . esc((string)$f['max_value']) . "'";
        if (!empty($f['min_length']))   $extra .= " minlength='" . esc((string)$f['min_length']) . "'";
        if (!empty($f['max_length']))   $extra .= " maxlength='" . esc((string)$f['max_length']) . "'";
        if (!empty($f['is_readonly']))  $extra .= " readonly";
        if (!empty($f['validation_rules'])) {
            $vr = is_string($f['validation_rules']) ? $f['validation_rules'] : json_encode($f['validation_rules']);
            $extra .= " data-validation='" . esc($vr) . "'";
        }

        // ── Wrapper + conditional logic ──
        $wrapId    = 'fw_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $f['field_key']);
        $condAttr  = '';
        $wrapStyle = '';
        if (!empty($f['condition_json'])) {
            $condAttr  = " data-field-condition='" . esc($f['condition_json']) . "'";
            $wrapStyle = " style='display:none'";
        }
        $cssClass = !empty($f['css_class']) ? ' ' . esc($f['css_class']) : '';
        $html = "<div class='form-field-wrap{$cssClass}' id='{$wrapId}'{$condAttr}{$wrapStyle}>";

        // ── HIDDEN ──
        if ($type === 'hidden') {
            $val = $f['default_value'] ?? '';
            if (preg_match('/^:session\.([a-zA-Z0-9_]+)$/', (string)$val, $m)) $val = $_SESSION[$m[1]] ?? '';
            $html .= "<input type='hidden' name='{$name}' value='" . htmlspecialchars((string)$val, ENT_QUOTES) . "'>";
            return $html . "</div>";
        }

        // ── SESSION ──
        if ($type === 'session') {
            $sk = trim($f['placeholder'] ?? $f['field_key']);
            $val = $sk !== '' && isset($_SESSION[$sk]) ? htmlspecialchars((string)$_SESSION[$sk], ENT_QUOTES) : '';
            $html .= "<input type='hidden' name='{$name}' value='{$val}' {$req}>";
            return $html . "</div>";
        }

        // ── Label ──
        if (!in_array($type, ['checkbox', 'toggle'])) {
            $reqMark = !empty($f['is_required']) ? " <span style='color:var(--danger)'>*</span>" : '';
            $html .= "<label for='inp_{$name}'>{$label}{$reqMark}</label>";
            // help_text takes priority over placeholder as the visible hint
            $hintText = $f['help_text'] ?? $f['tooltip'] ?? $f['placeholder'] ?? '';
            if ($hintText !== '') $html .= "<div class='field-hint'>" . esc($hintText) . "</div>";
        }

        switch ($type) {

            case 'text': case 'email': case 'number': case 'decimal':
            case 'date': case 'datetime': case 'time': case 'url':
            case 'phone': case 'slug': case 'otp':
                $itype = match($type) {
                    'decimal'=>'number','phone'=>'tel','datetime'=>'datetime-local',
                    'slug'=>'text','otp'=>'text', default=>$type
                };
                if ($type==='decimal') $extra .= " step='0.01'";
                if ($type==='otp')     $extra .= " maxlength='6' inputmode='numeric' autocomplete='one-time-code'";
                if ($type==='phone')   $extra .= " inputmode='tel'";
                if ($type==='slug')    $extra .= " data-slug='1'";
                $safe = htmlspecialchars((string)($oldVal ?? ''), ENT_QUOTES);
                $html .= "<input type='{$itype}' id='inp_{$name}' name='{$name}' value='{$safe}' {$req}{$extra}>";
                break;

            case 'textarea':
                $safe = htmlspecialchars((string)($oldVal ?? ''), ENT_QUOTES);
                $rows = (!empty($f['max_length']) && (int)$f['max_length'] > 500) ? 6 : 4;
                $html .= "<textarea id='inp_{$name}' name='{$name}' rows='{$rows}' {$req}{$extra}>{$safe}</textarea>";
                if (!empty($f['max_length'])) {
                    $curr = mb_strlen((string)($oldVal ?? ''));
                    $html .= "<div class='field-hint char-count' data-max='{$f['max_length']}' data-for='inp_{$name}'>{$curr}/{$f['max_length']}</div>";
                }
                break;

            case 'password': case 'confirm_password':
                $html .= "<div style='position:relative'>
                    <input type='password' id='inp_{$name}' name='{$name}' {$req}{$extra} class='pw-field'>
                    <button type='button' onclick='togglePw(\"inp_{$name}\",this)' style='position:absolute;right:12px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--muted);font-size:15px'>👁</button>
                </div>";
                if ($type==='password') {
                    $html .= "<div style='height:3px;margin-top:4px;border-radius:99px;background:var(--border);overflow:hidden'>
                        <div id='pwstr_{$name}' style='height:100%;width:0;background:var(--danger);transition:.3s'></div></div>
                    <div id='pwlbl_{$name}' class='field-hint' style='min-height:14px'></div>";
                }
                break;

            case 'searchable_dropdown':
                $attrs = "id='inp_{$name}'";

                if (!empty($f['dependent_on'])) {
                    $dp     = esc($f['dependent_on']);
                    $dtbl   = esc($f['options_table'] ?? '');
                    $dval   = esc($f['options_value']  ?? 'id');
                    $dlbl   = esc($f['options_label']  ?? 'name');
                    $depCol = esc($f['dependent_col'] ?? $f['dependent_on']);
                    $dwhere = esc($f['options_where']  ?? '');

                    $attrs .= " data-dependent='{$dp}'"
                            . " data-table='{$dtbl}'"
                            . " data-value='{$dval}'"
                            . " data-label='{$dlbl}'"
                            . " data-dependent-col='{$depCol}'"
                            . " data-parent='{$dp}'";
                    if ($dwhere !== '') {
                        $attrs .= " data-where='{$dwhere}'";
                    }
                }

                $pv = null;
                if (!empty($f['dependent_on'])) {
                    $pf = $f['dependent_on'];
                    $fk = $GLOBALS['__form_key'] ?? '';
                    $sk = $f['step_key'] ?? '';
                    $pv = $old[$pf]
                       ?? ($_SESSION['form_draft'][$fk][$sk][$pf] ?? null)
                       ?? $_POST[$pf]
                       ?? $_SESSION[$pf]
                       ?? null;
                }

                $opts = OptionProvider::fromField($db, $f, $pv);
                $ph   = !empty($f['placeholder']) ? esc($f['placeholder']) : 'Search or select...';
                $selectedLabel = '';
                $selectedVal   = $oldVal ?? '';

                foreach ($opts as $o) {
                    if ((string)$o['value'] === (string)$selectedVal) {
                        $selectedLabel = $o['label'];
                        break;
                    }
                }

                // Build options JSON for JS
                // JSON_HEX_APOS encodes single quotes as \u0027 so data-options='...' is safe
                // NOTE: JSON_HEX_QUOT must NOT be used — it converts " to \u0022 which breaks
                // the JSON structure (property keys lose their double-quote delimiters).
                // htmlspecialchars with ENT_QUOTES encodes remaining " as &quot; which the
                // browser automatically decodes back to " when reading dataset.options,
                // so JSON.parse() receives valid JSON.
                $optsJson = htmlspecialchars(
                    json_encode(
                        array_map(fn($o) => ['value' => (string)$o['value'], 'label' => (string)$o['label']], $opts),
                        JSON_HEX_APOS | JSON_UNESCAPED_UNICODE
                    ),
                    ENT_QUOTES, 'UTF-8'
                );
                // Remove id from $attrs — id goes on hidden input only, not the wrapper div
                $dataAttrs = preg_replace("/id='[^']*'/", '', $attrs);

                $html .= "
<div class='dkv-sd-wrap' id='sdwrap_{$name}' data-options='{$optsJson}' {$dataAttrs}>
  <input type='hidden' name='{$name}' id='inp_{$name}' value='" . esc($selectedVal) . "' {$req}>
  <div class='dkv-sd-input-wrap'>
    <input type='text' class='dkv-sd-search' id='sdsearch_{$name}'
           placeholder='" . esc($ph) . "'
           value='" . esc($selectedLabel) . "'
           autocomplete='off'
           aria-autocomplete='list'
           aria-controls='sdlist_{$name}'>
    <span class='dkv-sd-arrow'>▾</span>
  </div>
  <ul class='dkv-sd-list' id='sdlist_{$name}' role='listbox' style='display:none'></ul>
</div>";
                break;

            case 'select':
                $attrs = "id='inp_{$name}'";

                if (!empty($f['dependent_on'])) {
                    $dp         = esc($f['dependent_on']);   // parent form field key (listen karne ke liye)
                    $dtbl       = esc($f['options_table'] ?? '');
                    $dval       = esc($f['options_value']  ?? 'id');
                    $dlbl       = esc($f['options_label']  ?? 'name');
                    // dependent_col = options table ka woh column jo parent value se match hoga
                    // fallback: agar dependent_col nahi hai to dependent_on use karo (backward compat)
                    $depCol     = esc($f['dependent_col'] ?? $f['dependent_on']);
                    $dwhere     = esc($f['options_where']  ?? '');

                    $attrs .= " data-dependent='{$dp}'"       // parent field key (JS event listener)
                            . " data-table='{$dtbl}'"          // options table
                            . " data-value='{$dval}'"          // value column
                            . " data-label='{$dlbl}'"          // label column
                            . " data-dependent-col='{$depCol}'"// match column in options table ✅
                            . " data-parent='{$dp}'";          // legacy alias (backward compat)
                    if ($dwhere !== '') {
                        $attrs .= " data-where='{$dwhere}'";
                    }
                }

                // Server-side: resolve parent value for initial render
                $pv = null;
                if (!empty($f['dependent_on'])) {
                    $pf = $f['dependent_on'];
                    $fk = $GLOBALS['__form_key'] ?? '';
                    $sk = $f['step_key'] ?? '';
                    $pv = $old[$pf]
                       ?? ($_SESSION['form_draft'][$fk][$sk][$pf] ?? null)
                       ?? $_POST[$pf]
                       ?? $_SESSION[$pf]
                       ?? null;
                }

                $opts = OptionProvider::fromField($db, $f, $pv);
                $ph   = !empty($f['placeholder']) ? esc($f['placeholder']) : '-- Select --';
                $html .= "<select name='{$name}' {$req} {$attrs}><option value=''>{$ph}</option>";
                foreach ($opts as $o) {
                    $sel   = ((string)$o['value'] === (string)($oldVal ?? '')) ? 'selected' : '';
                    $html .= "<option value='" . esc($o['value']) . "' {$sel}>" . esc($o['label']) . "</option>";
                }
                $html .= "</select>";
                break;

            case 'multiselect':
                $opts = OptionProvider::fromField($db, $f, null);
                $om   = is_array($oldVal) ? $oldVal : (is_string($oldVal) && $oldVal ? json_decode($oldVal,true)??[] : []);
                $html .= "<select id='inp_{$name}' name='{$name}[]' multiple {$req} style='min-height:110px'>";
                foreach ($opts as $o) {
                    $sel   = in_array((string)$o['value'], array_map('strval',$om)) ? 'selected' : '';
                    $html .= "<option value='" . esc($o['value']) . "' {$sel}>" . esc($o['label']) . "</option>";
                }
                $html .= "</select><div class='field-hint'>Ctrl/Cmd + click to select multiple</div>";
                break;

            case 'radio':
                $attrs = "id='inp_{$name}'";

                if (!empty($f['dependent_on'])) {
                    $dp         = esc($f['dependent_on']);   // parent form field key (listen karne ke liye)
                    $dtbl       = esc($f['options_table'] ?? '');
                    $dval       = esc($f['options_value']  ?? 'id');
                    $dlbl       = esc($f['options_label']  ?? 'name');
                    // dependent_col = options table ka woh column jo parent value se match hoga
                    // fallback: agar dependent_col nahi hai to dependent_on use karo (backward compat)
                    $depCol     = esc($f['dependent_col'] ?? $f['dependent_on']);
                    $dwhere     = esc($f['options_where']  ?? '');

                    $attrs .= " data-dependent='{$dp}'"       // parent field key (JS event listener)
                            . " data-table='{$dtbl}'"          // options table
                            . " data-value='{$dval}'"          // value column
                            . " data-label='{$dlbl}'"          // label column
                            . " data-dependent-col='{$depCol}'"// match column in options table ✅
                            . " data-parent='{$dp}'";          // legacy alias (backward compat)
                    if ($dwhere !== '') {
                        $attrs .= " data-where='{$dwhere}'";
                    }
                }

                // Server-side: resolve parent value for initial render
                $pv = null;
                if (!empty($f['dependent_on'])) {
                    $pf = $f['dependent_on'];
                    $fk = $GLOBALS['__form_key'] ?? '';
                    $sk = $f['step_key'] ?? '';
                    $pv = $old[$pf]
                       ?? ($_SESSION['form_draft'][$fk][$sk][$pf] ?? null)
                       ?? $_POST[$pf]
                       ?? $_SESSION[$pf]
                       ?? null;
                }

                $opts = OptionProvider::fromField($db, $f, $pv);
                $html .= "<div {$attrs}>";
                foreach ($opts as $o) {
                    $chk   = ((string)$o['value']===(string)($oldVal??'')) ? 'checked' : '';
                    $html .= "<label style='display:flex;align-items:center;gap:8px;margin-bottom:8px;cursor:pointer;font-weight:400'>
                        <input type='radio' name='{$name}' value='" . esc($o['value']) . "' {$req} {$chk} style='width:auto;margin:0;accent-color:var(--primary)'>
                        " . esc($o['label']) . "</label>";
                }
                $html .= "</div>";
                break;

            case 'checkbox':
                $chk   = ($oldVal!==null) ? ($oldVal=='1'?'checked':'') : (!empty($f['default_value'])&&$f['default_value']=='1'?'checked':'');
                $tip   = !empty($f['placeholder']) ? " <span class='field-hint' style='margin:0;font-weight:400'>— " . esc($f['placeholder']) . "</span>" : '';
                $html .= "<label style='display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:500;margin-top:4px'>
                    <input type='hidden' name='{$name}' value='0'>
                    <input type='checkbox' id='inp_{$name}' name='{$name}' value='1' {$req} {$chk} style='width:auto;margin:0;accent-color:var(--primary)'>
                    {$label}{$tip}</label>";
                break;

            case 'toggle':
                $chk  = ($oldVal!==null) ? ($oldVal=='1'?'checked':'') : (!empty($f['default_value'])&&$f['default_value']=='1'?'checked':'');
                $tid  = 'tgl_'  . preg_replace('/[^a-zA-Z0-9_]/','_',$name);
                $thid = 'thid_' . preg_replace('/[^a-zA-Z0-9_]/','_',$name);
                $html .= "<div style='display:flex;align-items:center;gap:10px;margin-top:4px'>
                    <input type='hidden' name='{$name}' value='0' id='{$thid}' class='toggle-hidden-inp'>
                    <label style='position:relative;display:inline-block;width:44px;height:24px;flex-shrink:0' class='tgl-wrap'>
                        <input type='checkbox' id='{$tid}' class='tgl-cb' value='1' {$chk} {$req}
                               style='opacity:0;width:0;height:0;position:absolute'
                               onchange=\"document.getElementById('{$thid}').value=this.checked?'1':'0'\">
                        <span class='tgl-track' style='position:absolute;inset:0;background:" . ($chk ? 'var(--primary)' : '#cbd5e1') . ";border-radius:99px;cursor:pointer;transition:.2s'>
                            <span class='tgl-knob' id='tglk_{$tid}' style='position:absolute;width:18px;height:18px;left:3px;top:3px;background:#fff;border-radius:50%;transition:.2s;box-shadow:0 1px 3px rgba(0,0,0,.2);transform:" . ($chk ? 'translateX(20px)' : 'translateX(0)') . "'></span>
                        </span>
                    </label>
                    <label for='{$tid}' style='cursor:pointer;font-weight:600;margin:0'>{$label}</label>
                </div>";
                break;

            case 'checkbox_group':
                $opts = OptionProvider::fromField($db, $f, null);
                $om   = is_array($oldVal) ? $oldVal : (is_string($oldVal)&&$oldVal ? json_decode($oldVal,true)??[] : []);
                $html .= "<div id='inp_{$name}'>";
                foreach ($opts as $o) {
                    $chk   = in_array((string)$o['value'],array_map('strval',$om)) ? 'checked' : '';
                    $html .= "<label style='display:flex;align-items:center;gap:8px;margin-bottom:8px;cursor:pointer;font-weight:400'>
                        <input type='checkbox' name='{$name}[]' value='" . esc($o['value']) . "' {$chk} style='width:auto;margin:0;accent-color:var(--primary)'>
                        " . esc($o['label']) . "</label>";
                }
                $html .= "</div>";
                break;

            case 'tags':
                $tid  = 'tags_' . preg_replace('/[^a-zA-Z0-9_]/','_',$name);
                $ph   = esc($f['placeholder']??'Type and press Enter');
                if (is_array($oldVal))        $tj = htmlspecialchars(json_encode($oldVal,JSON_UNESCAPED_UNICODE),ENT_QUOTES);
                elseif (is_string($oldVal)&&$oldVal) { $d=json_decode($oldVal,true); $tj=htmlspecialchars(is_array($d)?json_encode($d,JSON_UNESCAPED_UNICODE):$oldVal,ENT_QUOTES); }
                else $tj='[]';
                $html .= "<div class='tags-field' id='{$tid}_wrap' data-name='{$name}'
                     style='border:1.5px solid var(--border);padding:8px 10px;border-radius:var(--radius);background:var(--surface);min-height:44px;cursor:text;transition:border-color .2s'
                     onclick=\"document.getElementById('{$tid}_inp').focus()\">
                    <div class='tags-box' id='{$tid}_tags' style='display:flex;flex-wrap:wrap;gap:5px;margin-bottom:4px'></div>
                    <input type='text' id='{$tid}_inp' class='tags-input' placeholder='{$ph}'
                           style='border:none;outline:none;font-size:13px;background:transparent;width:100%;min-width:100px'>
                    <input type='hidden' name='{$name}' id='{$tid}_hid' class='tags-hidden' value='{$tj}'>
                </div>";
                break;

            case 'file':
                $accept   = esc($f['accept'] ?? $f['allowed_types'] ?? '');
                $multiple = !empty($f['is_multiple']) ? 'multiple' : '';
                $maxKb    = (int)($f['max_size_kb'] ?? $f['max_size'] ?? 0);
                $nm       = $multiple ? "{$name}[]" : $name;
                $html .= "<div class='file-drop' style='border:2px dashed var(--border);border-radius:var(--radius);padding:20px;text-align:center;background:var(--surface-2);cursor:pointer;transition:.2s'
                     ondragover=\"this.style.borderColor='var(--primary)';event.preventDefault()\"
                     ondrop=\"handleDrop(event,'{$name}')\"
                     ondragleave=\"this.style.borderColor='var(--border)'\">
                    <input type='file' id='inp_{$name}' name='{$nm}' {$multiple} {$req}" . ($accept ? " accept='{$accept}'" : '') . "
                           style='display:none' onchange='showFileName(this)'>
                    <label for='inp_{$name}' style='cursor:pointer;display:block'>
                        <span style='font-size:28px;display:block'>📎</span>
                        <span style='font-size:13px;font-weight:600;color:var(--primary)'>Click to upload or drag & drop</span>
                        <span style='font-size:11px;color:var(--muted);display:block;margin-top:3px'>"
                        . ($accept ? esc($accept) : 'Any file')
                        . ($maxKb ? " · Max " . round($maxKb/1024,1) . "MB" : '') . "</span>
                    </label>
                    <div id='fn_{$name}' style='margin-top:6px;font-size:12px;color:var(--text-2);font-weight:600'></div>
                </div>";
                break;

            case 'media_gallery':
                $accept = esc($f['accept'] ?? 'image/*');
                $html .= "<div>
                    <input type='file' id='inp_{$name}' name='{$name}[]' multiple accept='{$accept}' {$req}
                           style='border:2px dashed var(--border);padding:12px;border-radius:var(--radius);width:100%;background:var(--surface-2);cursor:pointer'
                           onchange='previewGallery(this,\"gp_{$name}\")'>
                    <div id='gp_{$name}' style='display:flex;flex-wrap:wrap;gap:8px;margin-top:8px'></div>
                </div>";
                break;

            case 'color':
                $safe = htmlspecialchars((string)($oldVal??'#4361ee'),ENT_QUOTES);
                $html .= "<div style='display:flex;align-items:center;gap:10px'>
                    <input type='color' id='inp_{$name}' name='{$name}' value='{$safe}' {$req}
                           style='width:52px;height:40px;padding:2px;border:1.5px solid var(--border);border-radius:var(--radius-sm);cursor:pointer'
                           oninput=\"document.getElementById('chx_{$name}').value=this.value\">
                    <input type='text' id='chx_{$name}' value='{$safe}' maxlength='7' placeholder='#4361ee'
                           style='width:110px;font-family:monospace;font-size:13px'
                           oninput=\"if(/^#[0-9A-Fa-f]{6}$/.test(this.value))document.getElementById('inp_{$name}').value=this.value\">
                    <div id='csw_{$name}' style='width:32px;height:32px;border-radius:var(--radius-sm);border:1px solid var(--border);background:{$safe}'></div>
                </div>";
                break;

            case 'rating':
                $cur  = (int)($oldVal ?? 0);
                $max  = (int)($f['max_value'] ?? 5);
                $html .= "<div class='rating-wrap' id='rw_{$name}' data-name='{$name}' style='display:flex;gap:3px;align-items:center'>";
                for ($i = 1; $i <= $max; $i++) {
                    $fc    = $i <= $cur ? '#f59e0b' : '#d1d5db';
                    $html .= "<span onclick='setRating(\"{$name}\",{$i},{$max})' data-v='{$i}'
                              style='font-size:26px;cursor:pointer;color:{$fc};transition:transform .1s;line-height:1'
                              onmouseover='hoverRating(\"{$name}\",{$i},{$max})'
                              onmouseout='resetRatingHover(\"{$name}\",{$max})'>★</span>";
                }
                $html .= "<input type='hidden' id='inp_{$name}' name='{$name}' value='{$cur}' {$req}>
                          <span id='rlbl_{$name}' style='margin-left:8px;font-size:12px;color:var(--muted)'>" . ($cur ? "{$cur}/{$max}" : '') . "</span>
                </div>";
                break;

            case 'range':
                $min  = $f['min_value'] ?? 0;
                $max  = $f['max_value'] ?? 100;
                $step = $f['step_size'] ?? 1;
                $safe = (int)($oldVal ?? $min);
                $html .= "<div style='display:flex;align-items:center;gap:12px'>
                    <input type='range' id='inp_{$name}' name='{$name}' value='{$safe}'
                           min='{$min}' max='{$max}' step='{$step}' {$req}
                           style='flex:1;accent-color:var(--primary)'
                           oninput=\"document.getElementById('rv_{$name}').textContent=this.value\">
                    <span id='rv_{$name}' style='min-width:36px;text-align:center;font-weight:700;color:var(--primary)'>{$safe}</span>
                </div>
                <div class='field-hint' style='display:flex;justify-content:space-between'><span>{$min}</span><span>{$max}</span></div>";
                break;

            case 'json_field':
                $safe = htmlspecialchars((string)($oldVal??'{}'),ENT_QUOTES);
                $html .= "<textarea id='inp_{$name}' name='{$name}' rows='5' {$req}
                          style='font-family:monospace;font-size:12px;background:#f8fafc'
                          class='json-field-raw' oninput='validateJsonField(this)'>{$safe}</textarea>
                <div id='jferr_{$name}' class='field-hint' style='min-height:14px'></div>";
                break;

            case 'location':
                // Parse stored value: "lat,lng" or JSON {"lat":..,"lng":..,"address":..}
                $locLat = ''; $locLng = ''; $locAddr = '';
                if ($oldVal) {
                    if (is_string($oldVal) && str_starts_with(trim($oldVal), '{')) {
                        $lj = json_decode($oldVal, true);
                        $locLat  = $lj['lat']     ?? '';
                        $locLng  = $lj['lng']     ?? '';
                        $locAddr = $lj['address'] ?? '';
                    } elseif (is_string($oldVal) && str_contains($oldVal, ',')) {
                        [$locLat, $locLng] = explode(',', $oldVal, 2);
                    }
                }
                $uid      = 'loc_' . preg_replace('/[^a-zA-Z0-9_]/','_',$name);
                $safeLat  = htmlspecialchars((string)$locLat,  ENT_QUOTES);
                $safeLng  = htmlspecialchars((string)$locLng,  ENT_QUOTES);
                $safeAddr = htmlspecialchars((string)$locAddr, ENT_QUOTES);
                $html .= "
                <div class='loc-picker' id='{$uid}_wrap' style='border:1.5px solid var(--border);border-radius:var(--radius);overflow:hidden;background:var(--surface)'>

                  <!-- Search bar -->
                  <div style='display:flex;gap:0;border-bottom:1px solid var(--border)'>
                    <input type='text' id='{$uid}_search'
                           placeholder='📍 Search location or click map...'
                           value='{$safeAddr}'
                           style='flex:1;border:none;outline:none;padding:10px 12px;font-size:13px;background:var(--surface)'
                           oninput='locDebounceSearch(\"{$uid}\",this.value)'
                           onkeydown='if(event.key===\"Enter\"){event.preventDefault();locDoSearch(\"{$uid}\");}'>
                    <button type='button' onclick='locDoSearch(\"{$uid}\")'
                            style='padding:0 14px;border:none;border-left:1px solid var(--border);background:var(--surface);cursor:pointer;font-size:16px;color:var(--primary)' title='Search'>🔍</button>
                    <button type='button' onclick='locGPS(\"{$uid}\")'
                            style='padding:0 14px;border:none;border-left:1px solid var(--border);background:var(--surface);cursor:pointer;font-size:16px' title='Use my location'>📡</button>
                    <button type='button' onclick='locClear(\"{$uid}\")'
                            style='padding:0 14px;border:none;border-left:1px solid var(--border);background:var(--surface);cursor:pointer;font-size:16px;color:var(--danger)' title='Clear'>✕</button>
                  </div>

                  <!-- Search suggestions dropdown -->
                  <div id='{$uid}_sugg' style='display:none;max-height:180px;overflow-y:auto;border-bottom:1px solid var(--border);font-size:13px'></div>

                  <!-- Map -->
                  <div id='{$uid}_map' style='height:240px;width:100%;background:#e8eaf0;position:relative'>
                    <div style='position:absolute;inset:0;display:flex;align-items:center;justify-content:center;color:#94a3b8;font-size:13px;pointer-events:none' id='{$uid}_placeholder'>
                      🗺️ Click map or search to pin location
                    </div>
                    <!-- Leaflet renders here -->
                  </div>

                  <!-- Coordinates strip -->
                  <div style='display:flex;gap:8px;padding:8px 10px;background:var(--surface-2,#f8fafc);border-top:1px solid var(--border);font-size:12px;align-items:center;flex-wrap:wrap'>
                    <span style='color:var(--muted);font-weight:600'>📌 Lat:</span>
                    <input type='text' id='{$uid}_lat_disp' value='{$safeLat}' readonly
                           style='width:110px;font-family:monospace;font-size:12px;border:1px solid var(--border);border-radius:4px;padding:3px 6px;background:#fff'>
                    <span style='color:var(--muted);font-weight:600'>Lng:</span>
                    <input type='text' id='{$uid}_lng_disp' value='{$safeLng}' readonly
                           style='width:110px;font-family:monospace;font-size:12px;border:1px solid var(--border);border-radius:4px;padding:3px 6px;background:#fff'>
                    <span id='{$uid}_status' style='margin-left:auto;color:var(--muted);font-size:11px'></span>
                  </div>
                </div>

                <!-- Hidden inputs submitted with form -->
                <input type='hidden' id='{$uid}_lat' name='{$name}[lat]' value='{$safeLat}' {$req}>
                <input type='hidden' id='{$uid}_lng' name='{$name}[lng]' value='{$safeLng}'>
                <input type='hidden' id='{$uid}_addr' name='{$name}[address]' value='{$safeAddr}'>

                <!-- Leaflet CSS+JS (loaded once) -->
                <link rel='stylesheet' href='https://unpkg.com/leaflet@1.9.4/dist/leaflet.css' crossorigin=''>
                <script>
                if(!window.__leafletLoaded){
                  window.__leafletLoaded=true;
                  var s=document.createElement('script');
                  s.src='https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
                  s.crossOrigin='';
                  s.onload=function(){
                    window.__leafletReady=true;
                    // Init all pending location fields after Leaflet loads
                    document.querySelectorAll('[data-loc-init]').forEach(function(el){
                      locInitMap(el.dataset.locInit);
                    });
                  };
                  document.head.appendChild(s);
                }
                // Define locInitMap globally ONCE — NOT inside IIFE, NOT with || (avoids overwrite)
                if(!window.locInitMap){
                  window.locInitMap=function(id){
                    var el=document.getElementById(id+'_map');
                    if(!el||!window.L) return;
                    // Prevent double-init on same field
                    if(window['__locMap_'+id]) return;
                    var phEl=document.getElementById(id+'_placeholder');
                    if(phEl) phEl.style.display='none';
                    var latVal=document.getElementById(id+'_lat').value;
                    var lngVal=document.getElementById(id+'_lng').value;
                    var hasPin=(latVal!==''&&lngVal!=='');
                    var lat=hasPin?parseFloat(latVal):20.5937;
                    var lng=hasPin?parseFloat(lngVal):78.9629;
                    var map=L.map(id+'_map',{zoomControl:true}).setView([lat,lng],hasPin?14:5);
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{
                      attribution:'© OpenStreetMap',maxZoom:19}).addTo(map);
                    var marker=null;
                    if(hasPin){
                      marker=L.marker([lat,lng],{draggable:true}).addTo(map);
                      marker.on('dragend',function(){ locUpdateFromMarker(id,marker); });
                    }
                    map.on('click',function(e){
                      if(marker) map.removeLayer(marker);
                      marker=L.marker(e.latlng,{draggable:true}).addTo(map);
                      marker.on('dragend',function(){ locUpdateFromMarker(id,marker); });
                      locUpdateFromMarker(id,marker);
                    });
                    // Store map+marker refs keyed by uid
                    window['__locMap_'+id]={map:map,markerRef:function(){return marker;},setMarker:function(m){marker=m;}};
                    // Fix: tiles missing when map was in a hidden step — invalidate after render
                    setTimeout(function(){ map.invalidateSize(); }, 50);
                  };
                }
                </script>
                <div data-loc-init='{$uid}'></div>

                <script>
                // All loc helper functions defined ONCE globally (safe even if rendered multiple times)
                if(!window.__locHelpersReady){
                  window.__locHelpersReady=true;

                  window.locUpdateFromMarker=function(id,m){
                    var ll=m.getLatLng();
                    document.getElementById(id+'_lat').value=ll.lat.toFixed(6);
                    document.getElementById(id+'_lng').value=ll.lng.toFixed(6);
                    document.getElementById(id+'_lat_disp').value=ll.lat.toFixed(6);
                    document.getElementById(id+'_lng_disp').value=ll.lng.toFixed(6);
                    document.getElementById(id+'_status').textContent='📌 Pinned';
                    fetch('https://nominatim.openstreetmap.org/reverse?format=json&lat='+ll.lat+'&lon='+ll.lng)
                      .then(function(r){return r.json();})
                      .then(function(d){
                        var addr=d.display_name||'';
                        document.getElementById(id+'_search').value=addr;
                        document.getElementById(id+'_addr').value=addr;
                      }).catch(function(){});
                  };

                  window.locDoSearch=function(id){
                    var q=document.getElementById(id+'_search').value.trim();
                    if(!q) return;
                    document.getElementById(id+'_status').textContent='🔍 Searching...';
                    fetch('https://nominatim.openstreetmap.org/search?format=json&q='+encodeURIComponent(q)+'&limit=5')
                      .then(function(r){return r.json();})
                      .then(function(results){
                        var sugg=document.getElementById(id+'_sugg');
                        sugg.innerHTML='';
                        if(!results.length){
                          sugg.style.display='none';
                          document.getElementById(id+'_status').textContent='❌ Not found';
                          return;
                        }
                        // Use createElement — avoids ALL quote/escape SyntaxErrors from display_name
                        results.forEach(function(r){
                          var div=document.createElement('div');
                          div.style.cssText='padding:9px 12px;cursor:pointer;border-bottom:1px solid #f1f5f9';
                          div.onmouseover=function(){this.style.background='#f8fafc';};
                          div.onmouseout=function(){this.style.background='';};
                          div.textContent='📍 '+(r.display_name||'');
                          (function(lat,lon,name){ div.onclick=function(){ locPickSugg(id,lat,lon,name); }; })(r.lat,r.lon,r.display_name||'');
                          sugg.appendChild(div);
                        });
                        sugg.style.display='block';
                        document.getElementById(id+'_status').textContent='';
                        // Auto-pick first result
                        locPickSugg(id,results[0].lat,results[0].lon,results[0].display_name||'');
                      }).catch(function(){ document.getElementById(id+'_status').textContent='❌ Error'; });
                  };

                  window.locPickSugg=function(id,lat,lng,addr){
                    lat=parseFloat(lat); lng=parseFloat(lng);
                    var ref=window['__locMap_'+id]; if(!ref) return;
                    var map=ref.map;
                    var marker=ref.markerRef();
                    if(marker) map.removeLayer(marker);
                    var newM=L.marker([lat,lng],{draggable:true}).addTo(map);
                    newM.on('dragend',function(){ locUpdateFromMarker(id,newM); });
                    ref.setMarker(newM);
                    map.setView([lat,lng],15);
                    document.getElementById(id+'_lat').value=lat.toFixed(6);
                    document.getElementById(id+'_lng').value=lng.toFixed(6);
                    document.getElementById(id+'_lat_disp').value=lat.toFixed(6);
                    document.getElementById(id+'_lng_disp').value=lng.toFixed(6);
                    document.getElementById(id+'_addr').value=addr;
                    document.getElementById(id+'_search').value=addr;
                    document.getElementById(id+'_sugg').style.display='none';
                    document.getElementById(id+'_status').textContent='✅ Set';
                  };

                  window.locGPS=function(id){
                    if(!navigator.geolocation){ alert('Geolocation not supported'); return; }
                    document.getElementById(id+'_status').textContent='📡 Getting GPS...';
                    navigator.geolocation.getCurrentPosition(function(pos){
                      locPickSugg(id,pos.coords.latitude,pos.coords.longitude,'Current Location');
                    },function(){ document.getElementById(id+'_status').textContent='❌ GPS denied'; });
                  };

                  window.locClear=function(id){
                    var ref=window['__locMap_'+id]; if(!ref) return;
                    var marker=ref.markerRef();
                    if(marker) ref.map.removeLayer(marker); ref.setMarker(null);
                    ['_lat','_lng','_addr'].forEach(function(s){ document.getElementById(id+s).value=''; });
                    document.getElementById(id+'_lat_disp').value='';
                    document.getElementById(id+'_lng_disp').value='';
                    document.getElementById(id+'_search').value='';
                    document.getElementById(id+'_sugg').style.display='none';
                    document.getElementById(id+'_status').textContent='Cleared';
                  };

                  window.locDebounceSearch=function(id,val){
                    clearTimeout(window['__locTimer_'+id]);
                    if(val.length<3) return;
                    window['__locTimer_'+id]=setTimeout(function(){ locDoSearch(id); },600);
                  };
                }
                </script>
                <script>
                // Per-field init — runs each time a location field is rendered
                (function(){
                  var uid='{$uid}';
                  if(window.__leafletReady) locInitMap(uid);
                  // else: Leaflet onload will call locInitMap for all [data-loc-init] elements
                })();
                </script>";
                break;

            case 'repeater':
                $html .= RepeaterRenderer::render($db, $f, $GLOBALS['__form_key'] ?? '');
                break;

            default:
                $safe  = htmlspecialchars((string)($oldVal??''),ENT_QUOTES);
                $html .= "<input type='text' id='inp_{$name}' name='{$name}' value='{$safe}' {$req}{$extra}>";
        }

        $html .= "<div class='field-error-msg' id='ferr_{$name}' style='display:none;font-size:12px;color:var(--danger);margin-top:4px'></div>";
        $html .= "</div>"; // close .form-field-wrap
        return $html;
    }
}