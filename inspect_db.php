<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require 'db.php';

if (!isset($pdo)) {
    die("PDO connection not found");
}

$driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

/* ---------------------------
   GET ALL TABLES
---------------------------- */
if ($driver === 'sqlite') {
    $allTables = $pdo->query("
        SELECT name FROM sqlite_master 
        WHERE type='table' AND name NOT LIKE 'sqlite_%'
    ")->fetchAll(PDO::FETCH_COLUMN);
} else {
    $allTables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
}

$jsonOutput = "";

/* ---------------------------
   HANDLE FORM SUBMIT
---------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $tables = $_POST['tables'] ?? [];
    $includeData = isset($_POST['include_data']);
    $includeRelations = isset($_POST['include_relations']);
    $includeIndexes = isset($_POST['include_indexes']);

    $output = [
        'project' => 'Dukovo',
        'export_type' => 'advanced_schema_export',
        'generated_at' => date('c'),
        'database_driver' => $driver,
        'options' => [
            'include_data' => $includeData,
            'include_relations' => $includeRelations,
            'include_indexes' => $includeIndexes
        ],
        'tables' => []
    ];

    foreach ($tables as $table) {

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) continue;

        /* ---- Columns ---- */
        if ($driver === 'sqlite') {
            $cols = $pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC);
            $columns = [];
            foreach ($cols as $c) {
                $columns[] = [
                    'name' => $c['name'],
                    'type' => $c['type'],
                    'nullable' => !$c['notnull']
                ];
            }
        } else {
            $cols = $pdo->query("DESCRIBE `$table`")->fetchAll(PDO::FETCH_ASSOC);
            $columns = [];
            foreach ($cols as $c) {
                $columns[] = [
                    'name' => $c['Field'],
                    'type' => $c['Type'],
                    'nullable' => ($c['Null'] === 'YES')
                ];
            }
        }

        /* ---- Row Count ---- */
        $rowCount = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();

        /* ---- Foreign Keys ---- */
        $foreignKeys = [];

        if ($driver === 'sqlite') {
            $fkRows = $pdo->query("PRAGMA foreign_key_list($table)")
                          ->fetchAll(PDO::FETCH_ASSOC);

            foreach ($fkRows as $fk) {
                $foreignKeys[] = [
                    'column' => $fk['from'],
                    'references' => $fk['table'] . '.' . $fk['to']
                ];
            }
        } else {
            $sql = "
            SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
            FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND REFERENCED_TABLE_NAME IS NOT NULL
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([$table]);

            while ($fk = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $foreignKeys[] = [
                    'column' => $fk['COLUMN_NAME'],
                    'references' => $fk['REFERENCED_TABLE_NAME'] . '.' . $fk['REFERENCED_COLUMN_NAME']
                ];
            }
        }

        /* ---- Indexes ---- */
        $indexes = [];
        if ($includeIndexes) {
            if ($driver === 'sqlite') {
                $idx = $pdo->query("PRAGMA index_list($table)")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($idx as $i) {
                    $indexes[] = $i['name'];
                }
            } else {
                $idx = $pdo->query("SHOW INDEX FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($idx as $i) {
                    $indexes[] = $i['Key_name'];
                }
                $indexes = array_unique($indexes);
            }
        }

        /* ---- Data ---- */
        $data = [];
        if ($includeData) {
            $stmt = $pdo->query("SELECT * FROM `$table` LIMIT 100");
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        /* ---- Relations ---- */
        $related = [];
        if ($includeRelations) {
            foreach ($foreignKeys as $fk) {
                list($refTable, $refCol) = explode('.', $fk['references']);
                if (preg_match('/^[a-zA-Z0-9_]+$/', $refTable)) {
                    $related[$refTable] = [
                        'sample_data' => $pdo->query("SELECT * FROM `$refTable` LIMIT 5")
                                             ->fetchAll(PDO::FETCH_ASSOC)
                    ];
                }
            }
        }

        $output['tables'][] = [
            'table' => $table,
            'row_count' => $rowCount,
            'columns' => $columns,
            'foreign_keys' => $foreignKeys,
            'indexes' => $indexes,
            'data' => $data,
            'related_tables' => $related
        ];
    }

    $jsonOutput = json_encode($output, JSON_PRETTY_PRINT);
}
?>

<!DOCTYPE html>
<html>
<head>
    <title>Dukovo Smart Export Engine</title>
    <style>
        body { background:#0f172a; color:#fff; font-family:Arial; padding:30px; }
        .box { background:#1e293b; padding:20px; border-radius:10px; max-width:700px; }
        select { width:100%; height:200px; margin-bottom:15px; }
        button { padding:10px 20px; background:#22c55e; border:none; color:#fff; cursor:pointer; margin-top:10px; }
        label { display:block; margin:10px 0; }
        pre {
            background:#020617;
            padding:15px;
            border-radius:10px;
            max-height:400px;
            overflow:auto;
            font-size:12px;
            margin-top:10px;
        }
    </style>
</head>
<body>
 <?php include 'admin/header.php'; ?>
<div class="box">
   
    <h2>🔥 Smart Export Engine</h2>

    <form method="POST">

        <label>Select Tables:</label>
        <select name="tables[]" multiple>
            <?php foreach ($allTables as $t): ?>
                <option value="<?= htmlspecialchars($t) ?>">
                    <?= htmlspecialchars($t) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label><input type="checkbox" name="include_data"> Include Data</label>
        <label><input type="checkbox" name="include_relations"> Include Relations</label>
        <label><input type="checkbox" name="include_indexes"> Include Indexes</label>

        <button type="submit">Export JSON</button>
    </form>

    <?php if (!empty($jsonOutput)): ?>
        <h3>📦 JSON Output</h3>

        <button onclick="copyJSON()">📋 Copy JSON</button>

        <pre id="jsonBox"><?= htmlspecialchars($jsonOutput) ?></pre>

        <p id="copyMsg" style="color:lightgreen; display:none;">Copied!</p>
    <?php endif; ?>

</div>

<script>
function copyJSON() {
    const text = document.getElementById("jsonBox").innerText;

    navigator.clipboard.writeText(text).then(() => {
        const msg = document.getElementById("copyMsg");
        msg.style.display = "block";

        setTimeout(() => {
            msg.style.display = "none";
        }, 2000);
    });
}
</script>

</body>
</html>