<?php

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use RingCentral\SDK\Http\ApiException;
use RingCentral\SDK\Platform\Platform;
use RingCentral\SDK\SDK;

function failOAuthSmoke(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

function runOAuthSmoke(
    string $flow,
    callable $login,
    array $extraRequired = [],
    string $renewalGrant = 'refresh_token'
): void {
    $required = array_merge(
        ['RINGCENTRAL_SERVER_URL', 'RINGCENTRAL_CLIENT_ID', 'RINGCENTRAL_CLIENT_SECRET'],
        $extraRequired
    );
    $config = [];
    $missing = [];
    foreach ($required as $name) {
        $value = getenv($name);
        if ($value === false || $value === '') {
            $missing[] = $name;
        } else {
            $config[$name] = $value;
        }
    }
    if ($missing) {
        failOAuthSmoke('Export ' . implode(', ', $missing) . '.');
    }

    // Keep PHP runtime deprecations out of the smoke test output.
    error_reporting(error_reporting() & ~E_DEPRECATED);
    require_once __DIR__ . '/../vendor/autoload.php';

    $operation = "$flow login";
    try {
        $httpOptions = ['timeout' => 30, 'allow_redirects' => false];
        $testRenewal = in_array('--test-renewal', $_SERVER['argv'] ?? [], true);
        $tokenGrants = [];
        if ($testRenewal) {
            $handler = HandlerStack::create();
            $handler->push(Middleware::tap(static function (RequestInterface $request) use (&$tokenGrants) {
                if ($request->getMethod() === 'POST' && $request->getUri()->getPath() === Platform::TOKEN_ENDPOINT) {
                    $body = $request->getBody();
                    $position = $body->tell();
                    parse_str((string) $body, $form);
                    $body->seek($position);
                    $tokenGrants[] = $form['grant_type'] ?? null;
                }
            }));
            $httpOptions['handler'] = $handler;
        }
        $client = new Client($httpOptions);
        $sdk = new SDK(
            $config['RINGCENTRAL_CLIENT_ID'],
            $config['RINGCENTRAL_CLIENT_SECRET'],
            $config['RINGCENTRAL_SERVER_URL'],
            'OAuthSmokeTest',
            '',
            $client
        );
        $platform = $sdk->platform();
        $login($platform, $config);

        $operation = 'Account lookup';
        $accountPath = '/restapi/v2/accounts/~';
        $response = $platform->get($accountPath);
        $account = $response->json();
        if (!is_object($account) || empty($account->id)) {
            failOAuthSmoke('The account response did not contain an account ID.');
        }

        $status = $response->response()->getStatusCode();
        echo "$flow login succeeded. Account lookup returned HTTP $status with an account ID.\n";
        echo $response->text() . PHP_EOL;

        if ($testRenewal) {
            $operation = "$flow renewal";
            $auth = $platform->auth();
            if ($renewalGrant === 'refresh_token' && (!$auth->refreshToken() || !$auth->refreshTokenValid())) {
                failOAuthSmoke("$flow login must return a valid refresh token to test renewal.");
            }
            $tokenGrants = [];
            $auth->setData(['expire_time' => time() - 1]);
            $renewedResponse = $platform->get($accountPath);
            $renewedAccount = $renewedResponse->json();
            if ($tokenGrants !== [$renewalGrant] || ($renewedAccount->id ?? null) !== $account->id) {
                failOAuthSmoke("Expected one $renewalGrant exchange and the same account after simulating expiry.");
            }
            $status = $renewedResponse->response()->getStatusCode();
            echo "HTTP $status. Automatic $flow renewal succeeded.\n";
        }
    } catch (ApiException $error) {
        $apiResponse = $error->apiResponse();
        $httpResponse = $apiResponse ? $apiResponse->response() : null;
        $status = $httpResponse ? ' (HTTP ' . $httpResponse->getStatusCode() . ')' : '';
        failOAuthSmoke("$operation failed$status.");
    } catch (Throwable $error) {
        failOAuthSmoke("$operation failed (" . get_class($error) . ').');
    }
}
