<?php
declare(strict_types=1);

/**
 * Downloads the Wordfence Intelligence feed and builds the sharded index in var/vulns/current/.
 * Options: --var-dir=<path> --from-file=<path> --min-records=<n>
 * The API key is read from var/config.php and is never printed.
 */

use JsonMachine\Items;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use SiteDoctor\Vulns\IndexBuilder;

require __DIR__ . '/../vendor/autoload.php';

const FEED_URL = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/production';

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)=(.*)$/s', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    }
}
$varDir = rtrim($opts['var-dir'] ?? __DIR__ . '/../var', '/');
$minRecords = (int) ($opts['min-records'] ?? 10000);
$fromFile = $opts['from-file'] ?? null;
$dir = $varDir . '/vulns';
$feed = $dir . '/feed.tmp';
$build = $dir . '/build.tmp';
$old = $dir . '/old.tmp';

$rmTree = static function (string $path) use (&$rmTree): void {
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    foreach (glob($path . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
        if (basename($f) !== '.' && basename($f) !== '..') {
            $rmTree($f);
        }
    }
    @rmdir($path);
};

$fail = static function (string $msg) use ($feed, $build, $rmTree, $fromFile): never {
    fwrite(STDERR, $msg . "\n");
    if ($fromFile === null && is_file($feed)) {
        @unlink($feed);
    }
    if (is_dir($build)) {
        $rmTree($build);
    }
    exit(1);
};

if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
    $fail('Cannot create ' . $dir);
}

$lock = fopen($dir . '/update.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another update is already running\n");
    exit(1);
}

if ($fromFile !== null) {
    $source = $fromFile;
} else {
    $configFile = $varDir . '/config.php';
    $config = is_file($configFile) ? include $configFile : [];
    $key = is_array($config) ? (string) ($config['wordfence_api_key'] ?? '') : '';
    if ($key === '') {
        $fail('No wordfence_api_key in var/config.php');
    }
    $fh = fopen($feed, 'wb');
    if ($fh === false) {
        $fail('Cannot write ' . $feed);
    }
    $ch = curl_init(FEED_URL);
    curl_setopt_array($ch, [
        CURLOPT_FILE => $fh,
        CURLOPT_TIMEOUT => 300,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_ENCODING => '',
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Accept: application/json'],
    ]);
    $ok = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    fclose($fh);
    if ($ok === false || $status !== 200) {
        $fail('Feed download failed (HTTP ' . $status . ')');
    }
    $source = $feed;
}

$builder = new IndexBuilder();
$sample = null;
try {
    foreach (Items::fromFile($source, ['decoder' => new ExtJsonDecoder(true)]) as $id => $record) {
        if (!is_array($record)) {
            continue;
        }
        $before = $builder->count();
        $builder->add((string) $id, $record);
        if ($sample === null && $builder->count() > $before) {
            $sample = (string) ($record['title'] ?? '');
        }
    }
} catch (\Throwable $e) {
    $fail('Feed could not be read: ' . get_class($e));
}

if ($builder->count() < $minRecords) {
    $fail('Refusing to write index: only ' . $builder->count() . ' records, need at least ' . $minRecords);
}

$parts = $builder->toShards();
if (is_dir($build)) {
    $rmTree($build);
}
if (!@mkdir($build, 0775, true) && !is_dir($build)) {
    $fail('Cannot create ' . $build);
}
$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
foreach ($parts['shards'] as $name => $shard) {
    $json = json_encode($shard, $flags);
    if ($json === false || file_put_contents($build . '/' . $name . '.json', $json) === false) {
        $fail('Cannot write the index');
    }
}
unset($parts['shards']);
$json = json_encode($parts['meta'], $flags);
if ($json === false || file_put_contents($build . '/meta.json', $json) === false) {
    $fail('Cannot write the index');
}

// Swap: the old index stays in place until the new one is complete.
if (is_dir($old)) {
    $rmTree($old);
}
if (is_dir($dir . '/current') && !rename($dir . '/current', $old)) {
    $fail('Cannot replace the index');
}
if (!rename($build, $dir . '/current')) {
    if (is_dir($old)) {
        @rename($old, $dir . '/current');
    }
    $fail('Cannot replace the index');
}
if (is_dir($old)) {
    $rmTree($old);
}
if (is_file($dir . '/index.json')) {
    @unlink($dir . '/index.json');
}
if ($fromFile === null) {
    @unlink($feed);
}
echo 'Index written: ' . $builder->count() . " records\n";
echo 'Sample: ' . $sample . "\n";
exit(0);
