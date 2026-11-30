<?php

use GuzzleHttp\Client;
use RingCentral\SDK\Http\ApiException;
use RingCentral\SDK\SDK;

function failOAuthSmoke(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

function runOAuthSmoke(string $flow, callable $login, array $extraRequired = []): void
{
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
        $client = new Client(['timeout' => 30, 'allow_redirects' => false]);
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
        $response = $platform->get('/restapi/v2/accounts/~');
        $account = $response->json();
    } catch (ApiException $error) {
        $apiResponse = $error->apiResponse();
        $httpResponse = $apiResponse ? $apiResponse->response() : null;
        $status = $httpResponse ? ' (HTTP ' . $httpResponse->getStatusCode() . ')' : '';
        failOAuthSmoke("$operation failed$status.");
    } catch (Throwable $error) {
        failOAuthSmoke("$operation failed (" . get_class($error) . ').');
    }

    if (!is_object($account) || empty($account->id)) {
        failOAuthSmoke('The account response did not contain an account ID.');
    }

    $status = $response->response()->getStatusCode();
    echo "$flow login succeeded. Account lookup returned HTTP $status with an account ID.\n";
    echo $response->text() . PHP_EOL;
}
