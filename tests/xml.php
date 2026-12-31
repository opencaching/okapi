<?php

// Checks that every XML file of OKAPI (docs, attributes, changelog, ...) is well-formed.
//
//   php tests/xml.php
//
// Exit code 0 = all files are fine, 1 = at least one is broken, 2 = no files found.

if (PHP_SAPI !== 'cli') {
    exit;
}

$root = dirname(__DIR__);
$files = [];
foreach (['okapi', 'etc'] as $dir) {
    $tree = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)
    );
    foreach ($tree as $file) {
        if (strtolower($file->getExtension()) === 'xml') {
            $files[] = $file->getPathname();
        }
    }
}
sort($files);

if (!$files) {
    echo "no XML files found below $root\n";
    exit(2);
}

libxml_use_internal_errors(true);
$broken = 0;
foreach ($files as $path) {
    $dom = new DOMDocument();
    $xml = (string) file_get_contents($path);
    $ok = $xml !== '' && $dom->loadXML($xml);
    $errors = libxml_get_errors();
    libxml_clear_errors();
    if ($ok && !$errors) {
        continue;
    }
    $broken++;
    $name = substr($path, strlen($root) + 1);
    if (!$errors) {
        echo "✗ $name: empty or unreadable\n";
    }
    foreach ($errors as $error) {
        echo "✗ $name:$error->line: " . trim($error->message) . "\n";
    }
}

echo count($files) . " XML files checked, $broken broken\n";
exit($broken ? 1 : 0);
