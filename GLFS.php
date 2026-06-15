<?php

function scanFolder($dir, $level = 0)
{
    if (!is_dir($dir)) return;

    $files = scandir($dir);

    foreach ($files as $file) {

        if ($file == '.' || $file == '..') continue;

        $path = $dir . '/' . $file;

        // Indentation for tree view
        echo str_repeat("│   ", $level);

        if (is_dir($path)) {
            echo "📁 " . $file . "<br>";
            scanFolder($path, $level + 1); // recursion
        } else {
            echo "📄 " . $file . "<br>";
        }
    }
}

// Start directory
$root = __DIR__; // ya koi specific path
scanFolder($root);

?>
