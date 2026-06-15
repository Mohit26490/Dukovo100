<?php
/**
 * ============================================================
 *  LocalEngine — Test File
 *  Place: Dukovo100 root folder mein (db.php ke saath)
 *  Run : http://yoursite/test_local_engine.php
 * ============================================================
 */

declare(strict_types=1);
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/core/ai/LocalEngine.php';
require_once __DIR__ . '/core/ai/AIEngineFactory.php';

// ─── Helper: box print ────────────────────────────────────────
function box(string $title, string $content, string $color = '#1a1a2e'): void {
    echo "<div style='margin:16px 0;border:1px solid #ddd;border-radius:8px;overflow:hidden;font-family:monospace'>";
    echo "<div style='background:{$color};color:#fff;padding:10px 16px;font-weight:bold;font-size:13px'>{$title}</div>";
    echo "<pre style='margin:0;padding:16px;background:#f9f9f9;font-size:13px;white-space:pre-wrap;word-break:break-word'>";
    echo htmlspecialchars($content);
    echo "</pre></div>";
}

function pass(string $label): void {
    echo "<div style='color:green;font-family:monospace;margin:4px 0'>✅ PASS — {$label}</div>";
}

function fail(string $label, string $err): void {
    echo "<div style='color:red;font-family:monospace;margin:4px 0'>❌ FAIL — {$label}: {$err}</div>";
}
?>
<!DOCTYPE html>
<html lang="hi">
<head>
<meta charset="UTF-8">
<title>LocalEngine Test</title>
<style>
  body { font-family: Arial, sans-serif; padding: 24px; max-width: 900px; margin: auto; background: #f4f4f4; }
  h1   { color: #1a1a2e; }
  h2   { color: #444; margin-top: 32px; border-bottom: 2px solid #ddd; padding-bottom: 6px; }
</style>
</head>
<body>

<h1>🧪 LocalEngine Test Panel</h1>
<p style="color:#666">Yeh file LocalEngine ke saare features test karti hai — koi AI API call nahi hoti.</p>

<?php

// ============================================================
// STEP 1: Engine banao
// ============================================================
echo "<h2>Step 1: Engine Initialize</h2>";
try {
    $engine = new LocalEngine($db);
    pass("new LocalEngine(\$db) — successfully initialized");
} catch (Throwable $e) {
    fail("LocalEngine init", $e->getMessage());
    exit("<p style='color:red'>Engine bana nahi — baaki tests band.</p>");
}


// ============================================================
// STEP 2: Intent Detection
// ============================================================
echo "<h2>Step 2: Intent Detection</h2>";

$intentTests = [
    "Show me all branches"                  => 'list',
    "Add a new staff member named Rahul"    => 'create',
    "Delete service ID 42"                  => 'delete',
    "Update the service price"              => 'update',
    "Search for services in category 3"    => 'search',
    "What workflows run after I submit?"    => 'workflow',
    "Show dashboard stats"                  => 'dashboard',
    "Validate the form fields"              => 'validate',
    "Analyze branch data"                   => 'analyze',
    "Navigate to the services page"         => 'navigate',
    "kuch bhi random text"                  => 'help',
];

$intentResults = [];
foreach ($intentTests as $input => $expected) {
    $got = $engine->detectIntent($input);
    $intentResults[] = sprintf("  %-45s → %-12s %s", "\"$input\"", $got, $got === $expected ? '✅' : "❌ (expected: $expected)");
    if ($got === $expected) pass("detectIntent: '{$input}' → '{$got}'");
    else fail("detectIntent", "Got '{$got}', expected '{$expected}'");
}


// ============================================================
// STEP 3: getAllEntityKeys
// ============================================================
echo "<h2>Step 3: getAllEntityKeys()</h2>";
try {
    $keys = $engine->getAllEntityKeys();
    if (count($keys) > 0) {
        pass("getAllEntityKeys() — " . count($keys) . " entities mili");
        box("Entity Keys (pehli 10)", implode("\n", array_slice($keys, 0, 10)) . "\n... aur " . max(0, count($keys)-10) . " aur", '#2d6a4f');
    } else {
        fail("getAllEntityKeys", "Koi entity nahi mili — DB mein forms table empty hai?");
    }
} catch (Throwable $e) {
    fail("getAllEntityKeys", $e->getMessage());
}


// ============================================================
// STEP 4: getEntitySchema
// ============================================================
echo "<h2>Step 4: getEntitySchema()</h2>";

// DB se pehla available form_key lo
$testFormKey = null;
try {
    $keys = $engine->getAllEntityKeys();
    // Prefer common ones
    foreach (['manage_services', 'branch_management', 'staff_master', 'business_add'] as $try) {
        if (in_array($try, $keys, true)) { $testFormKey = $try; break; }
    }
    if (!$testFormKey && !empty($keys)) $testFormKey = $keys[0];
} catch (Throwable $e) {}

if ($testFormKey) {
    try {
        $schema = $engine->getEntitySchema($testFormKey);
        if (!empty($schema['form_key'])) {
            pass("getEntitySchema('{$testFormKey}') — {$schema['form_name']} | " . count($schema['fields']) . " fields");
            $preview = "form_key : {$schema['form_key']}\n";
            $preview .= "form_name: {$schema['form_name']}\n";
            $preview .= "db_table : {$schema['db_table']}\n";
            $preview .= "fields   : " . count($schema['fields']) . "\n\n";
            foreach (array_slice($schema['fields'], 0, 5) as $f) {
                $preview .= "  • {$f['field_key']} ({$f['label']}) — {$f['field_type']}\n";
            }
            box("Schema: {$testFormKey}", $preview, '#1d3557');
        } else {
            fail("getEntitySchema", "Empty response mila");
        }
    } catch (Throwable $e) {
        fail("getEntitySchema('{$testFormKey}')", $e->getMessage());
    }
} else {
    fail("getEntitySchema", "Koi valid form_key nahi mila test ke liye");
}


// ============================================================
// STEP 5: getContext
// ============================================================
echo "<h2>Step 5: getContext()</h2>";
try {
    $ctx = $engine->getContext('admin', $testFormKey);
    $keys_in_ctx = array_keys($ctx);
    pass("getContext() — keys: " . implode(', ', $keys_in_ctx));
    $preview = "system.project_name : " . ($ctx['system']['project_name'] ?? '?') . "\n";
    $preview .= "system.total_entities: " . ($ctx['system']['total_entities'] ?? '?') . "\n";
    $preview .= "actor.actor_key      : " . ($ctx['actor']['actor_key'] ?? '?') . "\n";
    $preview .= "actor.label          : " . ($ctx['actor']['label'] ?? '?') . "\n";
    if (!empty($ctx['entities']['form_key'])) {
        $preview .= "entities.form_key    : " . $ctx['entities']['form_key'] . "\n";
        $preview .= "entities.form_name   : " . $ctx['entities']['form_name'] . "\n";
        $preview .= "entities.fields count: " . count($ctx['entities']['fields'] ?? []) . "\n";
        $preview .= "entities.rules count : " . count($ctx['entities']['business_rules'] ?? []) . "\n";
    }
    box("Context Packet (admin + {$testFormKey})", $preview, '#4a1942');
} catch (Throwable $e) {
    fail("getContext", $e->getMessage());
}


// ============================================================
// STEP 6: ask() — Har intent test karo
// ============================================================
echo "<h2>Step 6: ask() — Har Intent Test</h2>";

$intentsToTest = [
    'create'    => 'Naya record banana chahta hoon',
    'update'    => 'Record update karna hai',
    'delete'    => 'Record delete karna hai',
    'list'      => 'Saare records dikhao',
    'search'    => 'Search karna hai',
    'validate'  => 'Validation rules batao',
    'workflow'  => 'Workflow kya hai',
    'analyze'   => 'Analysis chahiye',
    'navigate'  => 'Navigation dikhao',
    'dashboard' => 'Dashboard kya hai',
    'help'      => 'Madad chahiye',
];

foreach ($intentsToTest as $intent => $sampleInput) {
    try {
        $reply = $engine->ask($intent, $sampleInput, 'admin', $testFormKey);
        if (!empty(trim($reply))) {
            pass("ask('{$intent}') — " . strlen($reply) . " chars ka response mila");
            box("Intent: {$intent}", $reply, '#023e8a');
        } else {
            fail("ask('{$intent}')", "Empty response");
        }
    } catch (Throwable $e) {
        fail("ask('{$intent}')", $e->getMessage());
    }
}


// ============================================================
// STEP 7: chat() — Auto-intent detection se
// ============================================================
echo "<h2>Step 7: chat() — Auto Intent Detection</h2>";

$chatTests = [
    "Show me all services"                      => 'list',
    "What fields are required to add a service" => 'create',
    "What workflows run after submit"           => 'workflow',
];

foreach ($chatTests as $input => $expectedIntent) {
    try {
        $detectedIntent = $engine->detectIntent($input);
        $reply = $engine->chat($input, 'admin', $testFormKey);
        if (!empty(trim($reply))) {
            pass("chat('{$input}') — intent: {$detectedIntent} — " . strlen($reply) . " chars");
            box("Chat: \"{$input}\"", $reply, '#1b4332');
        } else {
            fail("chat('{$input}')", "Empty response");
        }
    } catch (Throwable $e) {
        fail("chat('{$input}')", $e->getMessage());
    }
}


// ============================================================
// STEP 8: Error Handling — Galat form_key
// ============================================================
echo "<h2>Step 8: Error Handling</h2>";
try {
    $schema = $engine->getEntitySchema('yeh_exist_nahi_karta_xyz');
    if (isset($schema['error'])) {
        pass("getEntitySchema (invalid key) — error gracefully handle hua: " . $schema['error']);
    } else {
        fail("getEntitySchema (invalid key)", "Error expect tha, mila nahi");
    }
} catch (Throwable $e) {
    fail("getEntitySchema (invalid key)", "Exception: " . $e->getMessage());
}

try {
    $reply = $engine->ask('create', '', 'admin', 'yeh_exist_nahi_karta_xyz');
    pass("ask() with invalid form_key — gracefully handled (" . strlen($reply) . " chars)");
    box("Invalid formKey response", $reply, '#6c757d');
} catch (Throwable $e) {
    fail("ask() invalid form_key", "Exception: " . $e->getMessage());
}


// ============================================================
// STEP 9: RuntimeEngine Tests
// ============================================================
echo "<h2>Step 9: RuntimeEngine Tests</h2>";
try {
    $runtime = AIEngineFactory::createRuntimeEngine($db);
    pass("AIEngineFactory::createRuntimeEngine(\$db) initialized");

    $invalid = $runtime->run([]);
    if (($invalid['error'] ?? '') === 'validation_failed') {
        pass("RuntimeEngine::run([]) validation check works");
        box("RuntimeEngine validation", json_encode($invalid, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), '#6a4c93');
    } else {
        fail("RuntimeEngine::run([])", "Expected validation_failed");
    }

    $dry = $runtime->dryRun([
        'message' => 'show workflows',
        'actor_key' => 'admin',
    ]);
    if (($dry['dry_run'] ?? false) === true) {
        pass("RuntimeEngine::dryRun() returned dry-run packet");
        box("RuntimeEngine dryRun", json_encode($dry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), '#3a5a40');
    } else {
        fail("RuntimeEngine::dryRun()", "Dry run flag missing");
    }

    $valid = $runtime->run([
        'message' => 'list workflows',
        'actor_key' => 'admin',
        'form_key' => $testFormKey ?: '',
    ]);
    if (!isset($valid['error'])) {
        pass("RuntimeEngine::run(valid request) executed without runtime error");
        box("RuntimeEngine run(valid)", json_encode($valid, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), '#264653');
    } else {
        fail("RuntimeEngine::run(valid request)", (string)$valid['error']);
    }
} catch (Throwable $e) {
    fail("RuntimeEngine tests", $e->getMessage());
}

// ============================================================
// SUMMARY
// ============================================================
echo "<h2>✅ Test Complete</h2>";
echo "<p style='font-family:monospace;font-size:14px;color:#333'>";
echo "Agar upar saare tests green hain — LocalEngine bilkul sahi kaam kar raha hai.<br>";
echo "Koi <span style='color:red'>❌ FAIL</span> dikh raha hai toh us step ki error dekho aur check karo ki <br>";
echo "&nbsp;&nbsp;• <code>core/ai/LocalEngine.php</code> exist karta hai<br>";
echo "&nbsp;&nbsp;• <code>core/ai/MetadataReader.php</code> exist karta hai<br>";
echo "&nbsp;&nbsp;• <code>core/ai/ContextBuilder.php</code> exist karta hai<br>";
echo "&nbsp;&nbsp;• <code>db.php</code> sahi DB connection de raha hai<br>";
echo "</p>";
?>

</body>
</html>
