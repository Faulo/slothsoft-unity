<?php
declare(strict_types = 1);

$arguments = array_slice($argv, 1);
$script = basename($argv[0]);
if (in_array($script, ['version', 'editors', 'install-path'], true)) {
    array_unshift($arguments, $script);
}

$mode = 'cli';
if (($arguments[0] ?? null) === 'legacy') {
    $mode = 'legacy';
    array_shift($arguments);
}
if ($mode === 'cli' && $arguments === ['version', '--format', 'json']) {
    file_put_contents('version-probes', '.', FILE_APPEND);
    echo '{"data":{"version":"1.0.0-beta.13"}}';
    exit(0);
}

$command = $arguments[0] ?? '';
$options = match ($command) {
    'editors' => ['--installed'],
    'install-path' => ['--get'],
    default => []
};
if ($mode === 'cli') {
    array_push($options, '--format', 'json', '--non-interactive');
}
if ($arguments !== [$command, ...$options]) {
    exit(2);
}

if ($mode === 'cli' && $command === 'install-path' && is_file('slow-install-path')) {
    sleep(3);
}

$outputs = json_decode((string) file_get_contents('discovery.json'), true, flags: JSON_THROW_ON_ERROR);
$output = $outputs[$mode][$command] ?? null;
if (! is_string($output)) {
    exit(2);
}

echo $output;
