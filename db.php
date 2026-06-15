<?php
// db.php
$dbfile = __DIR__ . '/booking.sqlite';
if (!file_exists($dbfile)) {
    die("Database not found. Run create_sqlite_db.php first.\n");
}
try {
    $pdo = new PDO('sqlite:' . $dbfile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON;');
} catch (Exception $e) {
    die("DB error: " . $e->getMessage());
}
$db = $pdo;

/* ═══════════════════════════════════════════════════
   AUTO-MIGRATION — Missing columns ko silently add karo
   Naya column chahiye? Bas neeche list mein add karo.
═══════════════════════════════════════════════════ */
(function(PDO $db): void {
    // [ table => [ column => 'SQL TYPE DEFAULT ...' ] ]
    $migrations = [
        'form_fields' => [
            'autogen_type'     => "VARCHAR(50) NULL",
            'autogen_config'   => "TEXT NULL",
            'is_system_field'  => "INTEGER DEFAULT 0",
            'is_system_generated' => "INTEGER DEFAULT 0",
            'is_unique'        => "INTEGER DEFAULT 0",
            'is_multiple'      => "INTEGER DEFAULT 0",
            'dependent_col'    => "VARCHAR(100) NULL",
            'options_source'   => "VARCHAR(20) NULL",
            'options_static'   => "TEXT NULL",
            'options_api_url'  => "VARCHAR(500) NULL",
            'options_api_key'  => "VARCHAR(100) NULL",
            'validation_rules' => "TEXT NULL",
            'tooltip'          => "VARCHAR(500) NULL",
            'css_class'        => "VARCHAR(200) NULL",
            'group_label'      => "VARCHAR(200) NULL",
            'min_value'        => "VARCHAR(50) NULL",
            'max_value'        => "VARCHAR(50) NULL",
            'min_length'       => "INTEGER NULL",
            'max_length'       => "INTEGER NULL",
            'step_size'        => "VARCHAR(20) NULL",
            'accept'           => "VARCHAR(200) NULL",
            'accept_types'     => "VARCHAR(200) NULL",
            'max_size_kb'      => "INTEGER NULL",
            'sync_table'       => "VARCHAR(100) NULL",
            'sync_column'      => "VARCHAR(100) NULL",
        ],
        'form_workflows' => [
            'form_key' => "VARCHAR(100) NULL",
        ],
        'form_service_bookings' => [
            'customer_id'          => "INTEGER NULL",
            'resource_id'          => "INTEGER NULL",
            'package_id'           => "INTEGER NULL",
            'membership_id'        => "INTEGER NULL",
            'timezone_id'          => "INTEGER NULL",
            'pricing_rule_ids'     => "TEXT NULL",
            'pricing_snapshot_id'  => "INTEGER NULL",
            'workflow_instance_id' => "INTEGER NULL",
            'group_booking_id'     => "INTEGER NULL",
            'group_size'           => "INTEGER DEFAULT 1",
            'waitlisted'           => "TEXT DEFAULT '0'",
            'waitlist_position'    => "INTEGER NULL",
            'consent_given'        => "TEXT DEFAULT '0'",
            'consent_text'         => "TEXT NULL",
            'reminder_sent'        => "TEXT DEFAULT '0'",
            'reminder_sent_at'     => "DATETIME NULL",
            'review_requested'     => "TEXT DEFAULT '0'",
            'check_in_at'          => "DATETIME NULL",
            'check_out_at'         => "DATETIME NULL",
            'no_show_marked_at'    => "DATETIME NULL",
            'staff_notes'          => "TEXT NULL",
            'rating'               => "INTEGER NULL",
            'review_id'            => "INTEGER NULL",
        ],
        'forms' => [
            'description'  => "TEXT NULL",
            'version'      => "VARCHAR(20) NULL",
            'is_locked'    => "INTEGER DEFAULT 0",
            'success_redirect' => "VARCHAR(500) NULL",
        ],
    ];

    foreach ($migrations as $table => $columns) {
        try {
            $existing = [];
            foreach ($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC) as $col) {
                $existing[] = $col['name'];
            }
            foreach ($columns as $col => $def) {
                if (!in_array($col, $existing, true)) {
                    $db->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$def}");
                }
            }
        } catch (Throwable) {
            // Migration fail hone pe app band nahi hogi
        }
    }
})($db);
/* ═══════════════════════════════════════════════════ */

function genRef($len = 6) {
    return strtoupper(substr(bin2hex(random_bytes(ceil($len/2))), 0, $len));
}