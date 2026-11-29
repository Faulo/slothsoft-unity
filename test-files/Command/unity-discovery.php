<?php
declare(strict_types = 1);

$arguments = array_slice($argv, 1);
$script = basename($argv[0]);
if (in_array($script, ['version', 'editors', 'install-path', 'install', 'releases'], true)) {
    array_unshift($arguments, $script);
}

$mode = 'cli';
if (($arguments[0] ?? null) === 'legacy') {
    $mode = 'legacy';
    array_shift($arguments);
}

$outputs = json_decode((string) file_get_contents('discovery.json'), true, flags: JSON_THROW_ON_ERROR);
if ($mode === 'cli' && $arguments === ['version', '--format', 'json']) {
    file_put_contents('version-probes', '.', FILE_APPEND);
    echo json_encode(['data' => ['version' => $outputs['cli']['version'] ?? '1.0.0-beta.13']], JSON_THROW_ON_ERROR);
    exit(0);
}

$command = $arguments[0] ?? '';
if ($mode === 'cli' && $command === 'editors' && ($arguments[1] ?? null) === 'module') {
    $command = 'module-add';
}

$expectedArguments = match ($command) {
    'editors' => ['editors', '--installed'],
    'releases' => ['releases', '--limit', '250'],
    'install' => $mode === 'cli'
        ? ['install', '6000.3.16f1', '--changeset', '123456789abc', '--non-interactive']
        : ['install', '--version', '6000.3.16f1', '--changeset', '123456789abc'],
    'install-path' => ['install-path', '--get'],
    'module-add' => ['editors', 'module', 'add', '6000.3.16f1', '--child-modules', '--accept-eula', '--non-interactive', '--module', 'webgl', 'linux-il2cpp'],
    'install-modules' => ['install-modules', '--version', '6000.3.16f1', '--childModules', '--module', 'webgl', '--module', 'linux-il2cpp'],
    default => [$command]
};
if ($command === 'install' && isset($outputs[$mode]['install-with-modules'])) {
    array_push($expectedArguments, ...($mode === 'cli'
        ? ['--accept-eula', '--cm', '--module', 'webgl', 'linux-il2cpp']
        : ['--childModules', '--module', 'webgl', '--module', 'linux-il2cpp']));
}
if ($mode === 'cli' && in_array($command, ['editors', 'install-path', 'releases'], true)) {
    array_push($expectedArguments, '--format', 'json', '--non-interactive');
}
if ($arguments !== $expectedArguments) {
    exit(2);
}

if ($mode === 'cli' && $command === 'install-path' && is_file('slow-install-path')) {
    sleep(3);
}

$output = $outputs[$mode][$command] ?? null;
if (! is_string($output)) {
    exit(2);
}

$exitCode = (int) ($outputs[$mode][$command . '-exit'] ?? 0);
if ($command === 'install' && $exitCode === 0) {
    touch('Installed Unity Editor');
}
if ($command === 'releases') {
    file_put_contents('release-probes', '.', FILE_APPEND);
}
echo $output;
exit($exitCode);
