<?php
declare(strict_types = 1);

['commands' => $commands, 'tls' => $tls, 'rejectCertificate' => $rejectCertificate] = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$context = stream_context_create();
if ($tls !== null) {
    $certificate = tempnam(sys_get_temp_dir(), 'unity-imap-');
    if ($certificate === false) {
        exit(1);
    }
    register_shutdown_function(static function () use ($certificate): void {
        unlink($certificate);
    });
    $config = ['config' => __DIR__ . '/openssl.cnf', 'private_key_bits' => 2048];
    $key = openssl_pkey_new($config);
    $request = $key === false ? false : openssl_csr_new(['commonName' => 'localhost'], $key, $config);
    $signed = $request === false ? false : openssl_csr_sign($request, null, $key, 1, $config);
    if ($signed === false || ! openssl_x509_export($signed, $certPem) || ! openssl_pkey_export($key, $keyPem, null, $config)) {
        fwrite(STDERR, "Could not create the IMAP fixture certificate.\n");
        exit(1);
    }
    file_put_contents($certificate, $certPem . $keyPem);
    stream_context_set_option($context, 'ssl', 'local_cert', $certificate);
}
$server = stream_socket_server('tcp://127.0.0.1:0', context: $context);
if ($server === false) {
    exit(1);
}

fwrite(STDOUT, stream_socket_get_name($server, false) . PHP_EOL);
fflush(STDOUT);
$client = stream_socket_accept($server, 30);
if ($client === false) {
    exit(1);
}
// The client can load the MIME parser between fetches on a cold Windows worker.
stream_set_timeout($client, 45);
if ($tls !== 'implicit') {
    fwrite($client, "* OK IMAP fixture ready\r\n");
}

if ($tls === 'implicit') {
    negotiateTls($client, $rejectCertificate);
    fwrite($client, "* OK IMAP fixture ready\r\n");
}

foreach ($commands as $index => [$command, $reply]) {
    $line = fgets($client);
    if ($line === false) {
        $reason = stream_get_meta_data($client)['timed_out'] ? 'timed out' : 'connection closed';
        fwrite(STDERR, "Missing IMAP command at step $index ($command): $reason.\n");
        exit(1);
    }
    [$tag, $actual] = explode(' ', rtrim($line, "\r\n"), 2);
    if ($actual !== $command) {
        fwrite(STDERR, "Unexpected IMAP command at step $index. Expected $command, received $actual.\n");
        exit(1);
    }
    fwrite($client, $reply . "$tag OK completed\r\n");
    if ($command === 'STARTTLS') {
        negotiateTls($client, $rejectCertificate);
    }
}

if (fgets($client) !== false || stream_get_meta_data($client)['timed_out']) {
    fwrite(STDERR, "The IMAP client did not close the connection after logout.\n");
    exit(1);
}
fclose($client);
fclose($server);

/** @param resource $client */
function negotiateTls($client, bool $rejectCertificate): void {
    $crypto = @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
    if ($rejectCertificate) {
        // Some TLS versions report the client's trust failure on the next read.
        if ($crypto === true && (fgets($client) !== false || stream_get_meta_data($client)['timed_out'])) {
            fwrite(STDERR, "The IMAP client did not reject the untrusted certificate.\n");
            exit(1);
        }
        exit(0);
    }
    if ($crypto !== true) {
        fwrite(STDERR, "The fixture could not negotiate TLS.\n");
        exit(1);
    }
}
