<?php

use GuzzleHttp\Psr7\Query;
use RingCentral\SDK\Platform\Platform;

require_once __DIR__ . '/_oauth-smoke.php';

const DEFAULT_REDIRECT_URI = 'http://localhost:5000/oauth2callback';

function replyToOAuthCallback($connection, string $status, string $message): void
{
    $length = strlen($message);
    fwrite(
        $connection,
        "HTTP/1.1 $status\r\nContent-Type: text/plain; charset=utf-8\r\nCache-Control: no-store\r\n"
        . "Connection: close\r\nContent-Length: $length\r\n\r\n$message"
    );
}

function getAuthorizationCode(Platform $platform, string $redirectUri, string $challenge): string
{
    $callback = parse_url($redirectUri);
    $port = $callback['port'] ?? 0;
    if (
        ($callback['scheme'] ?? '') !== 'http'
        || !in_array($callback['host'] ?? '', ['localhost', '127.0.0.1'], true)
        || !$port
        || isset($callback['user']) || isset($callback['pass']) || isset($callback['query']) || isset($callback['fragment'])
    ) {
        failOAuthSmoke('Set RINGCENTRAL_REDIRECT_URI to a registered HTTP loopback URL with an explicit port, such as '
            . DEFAULT_REDIRECT_URI . '.');
    }

    $state = bin2hex(random_bytes(32));
    $loginUrl = $platform->authUrl([
        'redirectUri' => $redirectUri,
        'state' => $state,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256'
    ]);
    $server = @stream_socket_server("tcp://127.0.0.1:$port");
    if ($server === false) {
        failOAuthSmoke("Could not start the authorization callback listener on port $port.");
    }

    $callbackPath = $callback['path'] ?? '/';
    $failure = 'Timed out waiting for the authorization callback.';
    try {
        echo "Open this URL in your browser and authorize the app.\n$loginUrl\n";
        fflush(STDOUT);
        $deadline = microtime(true) + 300;

        while (($remaining = $deadline - microtime(true)) > 0) {
            $connection = @stream_socket_accept($server, $remaining);
            if ($connection === false) {
                break;
            }

            try {
                stream_set_timeout($connection, 5);
                $headers = stream_get_line($connection, 16384, "\r\n\r\n");
                $requestLine = explode("\r\n", (string) $headers, 2)[0];
                $target = preg_match('#^GET (/\S*) HTTP/1\.[01]$#D', $requestLine, $match)
                    ? parse_url($match[1])
                    : [];
                if (($target['path'] ?? '') !== $callbackPath) {
                    replyToOAuthCallback($connection, '404 Not Found', 'Callback path not found.');
                    continue;
                }

                $params = Query::parse($target['query'] ?? '');
                $returnedState = $params['state'] ?? null;
                if (!is_string($returnedState) || !hash_equals($state, $returnedState)) {
                    replyToOAuthCallback($connection, '400 Bad Request', 'OAuth state did not match.');
                    continue;
                }

                $code = $params['code'] ?? null;
                if (array_key_exists('error', $params) || !is_string($code) || $code === '') {
                    $failure = 'The authorization callback did not return a usable authorization code.';
                    replyToOAuthCallback($connection, '400 Bad Request', 'Authorization failed. Return to the terminal.');
                    break;
                }

                replyToOAuthCallback(
                    $connection,
                    '200 OK',
                    'Authorization received. Return to the terminal for the smoke test result.'
                );
                return $code;
            } finally {
                fclose($connection);
            }
        }
    } finally {
        fclose($server);
    }

    failOAuthSmoke($failure);
}

runOAuthSmoke('Authorization code', function (Platform $platform) {
    $redirectUri = getenv('RINGCENTRAL_REDIRECT_URI') ?: DEFAULT_REDIRECT_URI;
    $verifier = bin2hex(random_bytes(32));
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $platform->login([
        'code' => getAuthorizationCode($platform, $redirectUri, $challenge),
        'redirectUri' => $redirectUri,
        'codeVerifier' => $verifier
    ]);
});
