<?php

declare(strict_types=1);

/*
 * A TLS server with a throwaway self-signed certificate, for the tests that need a
 * handshake whose certificate no CA signed. It accepts one connection, completes the
 * handshake (or fails it, as the client aborts), and exits.
 *
 *   php tls-server.php <pem file>   the caller owns the file (it holds the private key) and removes it; prints "listening <port>" once ready
 */

$key = openssl_pkey_new(['private_key_bits' => 2048]);
$csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key);
$certificate = openssl_csr_sign($csr, null, $key, 1);
$pem = $argv[1] ?? throw new InvalidArgumentException('usage: php tls-server.php <pem file to write>');
openssl_x509_export($certificate, $certPem);
openssl_pkey_export($key, $keyPem);
touch($pem);
chmod($pem, 0600);
file_put_contents($pem, $certPem.$keyPem);

$server = stream_socket_server('tls://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $pem, 'verify_peer' => false]]));

if ($server === false) {
    fwrite(STDERR, "cannot listen: {$error}\n");
    exit(1);
}

$port = (int) substr((string) stream_socket_get_name($server, false), (int) strrpos((string) stream_socket_get_name($server, false), ':') + 1);
echo "listening {$port}\n";
fflush(STDOUT);

$connection = @stream_socket_accept($server, 10);

if ($connection !== false) {
    @fread($connection, 4096);
    @fclose($connection);
}
