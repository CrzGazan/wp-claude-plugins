<?php
declare(strict_types=1);

// Copies shared/findings.json to the scanner folder (the skill reads text from scan results).
$root = dirname(__DIR__);
$src = $root . '/shared/findings.json';
$targets = [
    $root . '/scanner/findings.json',
];
foreach ($targets as $t) {
    if (!copy($src, $t)) {
        fwrite(STDERR, "Could not write $t\n");
        exit(1);
    }
    echo "Synced $t\n";
}
