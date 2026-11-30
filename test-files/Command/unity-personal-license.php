<?php
declare(strict_types = 1);

$arguments = array_slice($argv, 1);
$script = basename($argv[0]);
if (in_array($script, ['version', 'license', 'auth'], true)) {
    array_unshift($arguments, $script);
}

$activationFile = (string) getenv('SLOTHSOFT_UNITY_TEST_ACTIVATION_FILE');
if ($arguments === ['version', '--format', 'json']) {
    file_put_contents($activationFile . '.version', '.', FILE_APPEND);
    echo json_encode(['data' => ['version' => getenv('SLOTHSOFT_UNITY_TEST_CLI_VERSION')]], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($arguments === ['license', 'status', '--format', 'json', '--non-interactive']) {
    $active = is_file($activationFile);
    file_put_contents($activationFile . '.license-status', '.', FILE_APPEND);
    echo json_encode(['success' => $active, 'data' => ['active' => $active]], JSON_THROW_ON_ERROR);
    exit($active ? 0 : 4);
}

if ($arguments === ['auth', 'login', '--format', 'json', '--non-interactive']) {
    file_put_contents($activationFile . '.login', '.', FILE_APPEND);
    echo '{"message":"auth_url=https://example.invalid/unity"}' . PHP_EOL;
    exit(3);
}

if ($arguments === ['license', 'activate', '--personal', '--accept-eula', '--non-interactive']) {
    touch($activationFile . '.cli');
    $exitCode = (int) getenv('SLOTHSOFT_UNITY_TEST_ACTIVATION_EXIT');
    if ($exitCode !== 0) {
        exit($exitCode);
    }
    exit(touch($activationFile) ? 0 : 97);
}

if (in_array('-createManualActivationFile', $arguments, true)) {
    exit(touch($activationFile . '.legacy') ? 0 : 97);
}

if (($arguments[0] ?? null) === '-batchmode' && in_array('-quit', $arguments, true)) {
    if (is_file($activationFile)) {
        file_put_contents($activationFile . '.editor', "licensed\n", FILE_APPEND);
        exit(0);
    }
    file_put_contents($activationFile . '.editor', "unlicensed\n", FILE_APPEND);
    fwrite(STDOUT, "No valid Unity Editor license found. Please activate your license.\n");
    exit(198);
}

exit(97);
