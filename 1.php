<?php
declare(strict_types=1);

session_start();

echo "<h2>Active Session Data</h2>";

if (empty($_SESSION)) {
    echo "<p>No session variables found.</p>";
    exit;
}

echo "<table border='1' cellpadding='8' cellspacing='0'>";
echo "<tr><th>Session Key</th><th>Session Value</th></tr>";

foreach ($_SESSION as $key => $value) {

    echo "<tr>";
    echo "<td>" . htmlspecialchars((string)$key) . "</td>";
    
    if (is_array($value)) {
        echo "<td><pre>" . htmlspecialchars(print_r($value, true)) . "</pre></td>";
    } else {
        echo "<td>" . htmlspecialchars((string)$value) . "</td>";
    }

    echo "</tr>";
}

echo "</table>";
