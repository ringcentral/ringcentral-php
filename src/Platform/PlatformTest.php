<?php

use GuzzleHttp\Psr7\Request;
use RingCentral\SDK\Http\ApiException;
use RingCentral\SDK\Mocks\Mock;
use RingCentral\SDK\Platform\Platform;
use RingCentral\SDK\SDK;
use RingCentral\SDK\Test\TestCase;

class PlatformTest extends TestCase
{

    public function testLoginSignatureRemainsCompatibleWithSubclasses()
    {
        $login = new \ReflectionMethod(Platform::class, 'login');
        $this->assertSame(1, $login->getNumberOfRequiredParameters());
    }

    public function testLogin()
    {
        $platform = $this->getSDK([$this->authenticationMock()], false)->platform();
        $request = $platform->login(['jwt' => 'jwt'])->request();
        parse_str((string) $request->getBody(), $form);

        $this->assertSame([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => 'jwt',
            'access_token_ttl' => '3600',
            'refresh_token_ttl' => '604800'
        ], $form);
        $this->assertSame('ACCESS_TOKEN', $platform->auth()->accessToken());
    }

    public function testLoginWithPassword()
    {
        $sdk = $this->getSDK(
            [
                $this->authenticationMock(),
            ],
            false
        );
        $platform = $sdk->platform();
        $request = $platform->login('username', 'extension', 'password')->request();
        parse_str((string) $request->getBody(), $form);

        $this->assertSame([
            'grant_type' => 'password',
            'username' => 'username',
            'extension' => 'extension',
            'password' => 'password',
            'access_token_ttl' => '3600',
            'refresh_token_ttl' => '604800'
        ], $form);
        $this->assertSame('ACCESS_TOKEN', $platform->auth()->accessToken());
    }

    public function testLoginWithAuthorizationCode()
    {
        $platform = $this->getSDK([$this->authenticationMock(), $this->authenticationMock()], false)->platform();
        $options = ['code' => 'auth+code', 'redirectUri' => 'https://example.com/callback'];
        $expected = [
            'grant_type' => 'authorization_code',
            'code' => $options['code'],
            'redirect_uri' => $options['redirectUri'],
            'access_token_ttl' => '3600',
            'refresh_token_ttl' => '604800'
        ];

        $request = $platform->login($options)->request();
        parse_str((string) $request->getBody(), $form);
        $this->assertSame($expected, $form);

        $request = $platform->login($options + ['codeVerifier' => 'verifier', 'jwt' => 'jwt'])->request();
        parse_str((string) $request->getBody(), $form);
        $this->assertSame($expected + ['code_verifier' => 'verifier'], $form);
        $this->assertSame('ACCESS_TOKEN', $platform->auth()->accessToken());
    }

    public function testLoginWithClientCredentials()
    {
        $platform = $this->getSDK([
            $this->appTokenResponse('APP_TOKEN'),
            $this->createResponse('GET', '/restapi/v2/accounts/~', ['id' => '123'])
        ])->platform();
        $auth = $platform->auth();
        $this->assertTrue($auth->refreshTokenValid());

        $request = $platform->login([])->request();

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://whatever/restapi/oauth/token', (string) $request->getUri());
        $this->assertSame('Basic ' . base64_encode('whatever:whatever'), $request->getHeaderLine('Authorization'));
        $this->assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        $this->assertSame('grant_type=client_credentials', (string) $request->getBody());
        $this->assertTrue($platform->loggedIn());
        $this->assertSame('APP_TOKEN', $auth->accessToken());
        $this->assertSame('', $auth->refreshToken());
        $this->assertFalse($auth->refreshTokenValid());
        $this->assertSame('', $auth->data()['owner_id']);
        $this->assertSame('client_credentials', $auth->data()['grant_type']);

        $account = $platform->get('/restapi/v2/accounts/~');
        $this->assertSame('Bearer APP_TOKEN', $account->request()->getHeaderLine('Authorization'));
        $this->assertSame('123', $account->jsonArray()['id']);
    }

    public function testClientCredentialsLoginRequiresClientSecret()
    {
        $sdk = new SDK('clientId', '', 'https://whatever', '', '', $this->createGuzzle());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Client credentials login requires a client ID and client secret');
        $sdk->platform()->login([]);
    }

    public function testMalformedClientCredentialsResponsePreservesExistingTokens()
    {
        $platform = $this->getSDK([
            $this->createResponse('POST', '/restapi/oauth/token', ['expires_in' => 3600])
        ])->platform();
        $original = $platform->auth()->data();

        try {
            $platform->login([]);
            $this->fail('Expected the token response to be rejected');
        } catch (\UnexpectedValueException $error) {
            $this->assertSame('Malformed OAuth response: missing access token', $error->getMessage());
        }

        $this->assertSame($original, $platform->auth()->data());
    }

    public function testRenewsExpiredClientCredentialsFromSavedAuth()
    {
        $original = $this->getSDK([$this->appTokenResponse('APP_TOKEN')], false)->platform();
        $original->login([]);
        $original->auth()->setData(['expire_time' => time() - 1]);
        $savedAuth = json_decode(json_encode($original->auth()->data()), true);

        $platform = $this->getSDK([
            function (Request $request) {
                $this->assertSame('/restapi/oauth/token', $request->getUri()->getPath());
                $this->assertSame('Basic ' . base64_encode('whatever:whatever'), $request->getHeaderLine('Authorization'));
                $this->assertSame('grant_type=client_credentials', (string) $request->getBody());
                return $this->appTokenResponse('RENEWED_APP_TOKEN');
            },
            $this->createResponse('GET', '/account', ['id' => '123']),
            $this->createResponse('GET', '/account', ['id' => '123'])
        ], false)->platform();
        $platform->auth()->setData($savedAuth);

        $this->assertSame('Bearer RENEWED_APP_TOKEN', $platform->get('/account')->request()->getHeaderLine('Authorization'));
        $this->assertSame('Bearer RENEWED_APP_TOKEN', $platform->get('/account')->request()->getHeaderLine('Authorization'));
        $this->assertSame('client_credentials', $platform->auth()->data()['grant_type']);
        $this->assertFalse($platform->auth()->refreshTokenValid());
    }

    public function testRetriesClientCredentialsRequestAfterUnauthorized()
    {
        $platform = $this->getSDK([
            $this->appTokenResponse('APP_TOKEN'),
            function (Request $request) {
                $this->assertSame('Bearer APP_TOKEN', $request->getHeaderLine('Authorization'));
                return $this->createResponse('GET', '/account', ['message' => 'Unauthorized'], 401);
            },
            $this->appTokenResponse('RENEWED_APP_TOKEN'),
            $this->createResponse('GET', '/account', ['id' => '123'])
        ], false)->platform();
        $platform->login([]);

        $response = $platform->get('/account');
        $this->assertSame('123', $response->json()->id);
        $this->assertSame('Bearer RENEWED_APP_TOKEN', $response->request()->getHeaderLine('Authorization'));
    }

    public function testRenewalFailurePreservesGrantForNextRequest()
    {
        $platform = $this->getSDK([
            $this->appTokenResponse('APP_TOKEN'),
            $this->createResponse('POST', '/restapi/oauth/token', ['message' => 'Invalid client'], 401),
            $this->appTokenResponse('RENEWED_APP_TOKEN'),
            $this->createResponse('GET', '/account', ['id' => '123'])
        ], false)->platform();
        $platform->login([]);
        $platform->auth()->setData(['expire_time' => time() - 1]);

        try {
            $platform->get('/account');
            $this->fail('Expected the token exchange to fail');
        } catch (ApiException $error) {
            $this->assertSame(401, $error->getCode());
        }

        $this->assertSame('client_credentials', $platform->auth()->data()['grant_type']);
        $this->assertSame('', $platform->auth()->accessToken());
        $this->assertSame('Bearer RENEWED_APP_TOKEN', $platform->get('/account')->request()->getHeaderLine('Authorization'));
    }

    public function testRefreshUsesNewGrantAfterSwitchingLogin()
    {
        $platform = $this->getSDK([
            $this->appTokenResponse('APP_TOKEN'),
            $this->appTokenResponse('RENEWED_APP_TOKEN'),
            $this->authenticationMock(),
            $this->refreshMock()
        ], false)->platform();
        $platform->login([]);

        $response = $platform->refresh();
        $this->assertSame('grant_type=client_credentials', (string) $response->request()->getBody());
        $this->assertSame('RENEWED_APP_TOKEN', $platform->auth()->accessToken());

        $platform->login(['jwt' => 'jwt']);
        $this->assertArrayNotHasKey('grant_type', $platform->auth()->data());
        $response = $platform->refresh();
        parse_str((string) $response->request()->getBody(), $body);
        $this->assertSame('refresh_token', $body['grant_type']);
        $this->assertSame('REFRESH_TOKEN', $body['refresh_token']);
    }

    private function appTokenResponse($token)
    {
        return $this->createResponse('POST', '/restapi/oauth/token', [
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => 3600
        ]);
    }

    public function testRefreshWithOutdatedToken()
    {

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Refresh token has expired');

        $sdk = $this->getSDK();

        $sdk->platform()->auth()->setData([
            'refresh_token_expires_in' => 1,
            'refresh_token_expire_time' => 1
        ]);

        $sdk->platform()->refresh();

    }

    public function testAutomaticRefresh()
    {

        $sdk = $this->getSDK([
            $this->refreshMock(),
            $this->createResponse('GET', '/foo', ['foo' => 'bar'])
        ]);

        $sdk->platform()->auth()->setData([
            'expires_in' => 1,
            'expire_time' => 1
        ]);

        $this->assertEquals('bar', $sdk->platform()->get('/foo')->json()->foo);

        $this->assertEquals('ACCESS_TOKEN_FROM_REFRESH', $sdk->platform()->auth()->accessToken());
        $this->assertTrue($sdk->platform()->loggedIn());

    }

    public function testLogout()
    {

        $sdk = $this->getSDK([
            $this->logoutMock()
        ]);

        $sdk->platform()->logout();

        $authData = $sdk->platform()->auth()->data();

        $this->assertEquals('', $authData['access_token']);
        $this->assertEquals('', $authData['refresh_token']);

    }

    public function testAuthUrl()
    {
        $sdk = $this->getSDK();
        $url = $sdk->platform()->authUrl(
            array(
                'redirectUri' => 'foo',
                'state' => 'bar',
                'client_id' => 'baz'
            )
        );
        $this->assertEquals($url, "https://whatever/restapi/oauth/authorize?response_type=code&redirect_uri=foo&client_id=whatever&state=bar");
    }

    public function testApiUrl()
    {
        $sdk = $this->getSDK();

        $this->assertEquals(
            'https://whatever/restapi/v1.0/account/~/extension/~?_method=POST&access_token=ACCESS_TOKEN',
            $sdk->platform()->createUrl('/account/~/extension/~', [
                'addServer' => true,
                'addMethod' => 'POST',
                'addToken' => true
            ])
        );

        $this->assertEquals(
            'https://whatever/restapi/v1.0/account/~/extension/~',
            $sdk->platform()->createUrl('/account/~/extension/~', [
                'addServer' => true
            ])
        );

        $this->assertEquals(
            'https://whatever/rcvideo/v2/account/~/extension/~/bridges',
            $sdk->platform()->createUrl('/rcvideo/v2/account/~/extension/~/bridges', [
                'addServer' => true
            ])
        );

        $this->assertEquals(
            'https://whatever/scim/v2/ServiceProviderConfig',
            $sdk->platform()->createUrl('/scim/v2/ServiceProviderConfig', [
                'addServer' => true
            ])
        );

        $this->assertEquals(
            'https://whatever/cx/some-api',
            $sdk->platform()->createUrl('/cx/some-api', [
                'addServer' => true
            ])
        );

        $this->assertEquals(
            'https://whatever/analytics/phone/performance/v1/accounts/accountId/calls/aggregate',
            $sdk->platform()->createUrl('/analytics/phone/performance/v1/accounts/accountId/calls/aggregate', [
                'addServer' => true
            ])
        );

        $this->assertEquals(
            'https://foo/account/~/extension/~?_method=POST&access_token=ACCESS_TOKEN',
            $sdk->platform()->createUrl('https://foo/account/~/extension/~', [
                'addServer' => true,
                'addMethod' => 'POST',
                'addToken' => true
            ])
        );

    }

    public function testProcessRequest()
    {

        $sdk = $this->getSDK([
            $this->createResponse('GET', '/foo', ['foo' => 'bar'])
        ]);

        $request = $sdk->platform()->inflateRequest(new Request('GET', '/foo'));

        $this->assertEquals('https://whatever/restapi/v1.0/foo', (string) $request->getUri());

        $this->assertEquals($request->getHeaderLine('User-Agent'), $request->getHeaderLine('RC-User-Agent'));

        $this->assertTrue(!!$request->getHeaderLine('User-Agent'));
        $this->assertStringContainsString('RCPHPSDK/' . SDK::VERSION, $request->getHeaderLine('User-Agent'));
        $this->assertStringContainsString('SDKTests/' . SDK::VERSION, $request->getHeaderLine('User-Agent'));

    }

    public function testDeleteWithBody()
    {
        $body = ["keepAssetsInInventory" => true, "records" => [["id" => "123"]]];
        $sdk = $this->getSDK([
            $this->createResponse('DELETE', '/restapi/v2/accounts/~/extensions', ["keepAssetsInInventory" => true, "records" => [["id" => "123"]]])
        ]);
        $response = $sdk->platform()->delete("/restapi/v2/accounts/~/extensions", $body);
        $this->assertEquals($response->body(), json_encode($body));
    }
    public function testDeleteWithoutBody()
    {
        $sdk = $this->getSDK([
            $this->createResponse('DELETE', '/restapi/v2/accounts/~/extensions', ["Success"])
        ]);
        $response = $sdk->platform()->delete("/restapi/v2/accounts/~/extensions");
        $this->assertEquals($response->body(), json_encode(["Success"]));
    }

    public function testDeleteWithParamsBody()
    {
        $body = [
            'param1' => 'value1',
            'param2' => 'value2'
        ];
        $sdk = $this->getSDK([
            $this->createResponse('DELETE', '/restapi/v2/accounts/~/extensions', [
                'param1' => 'value1',
                'param2' => 'value2'
            ])
        ]);
        $response = $sdk->platform()->delete("/restapi/v2/accounts/~/extensions", [
            'param1' => 'value1',
            'param2' => 'value2'
        ]);
        $this->assertEquals($response->body(), json_encode($body));
    }
    public function testDeleteWithBodyWithParams()
    {
        $body = ["keepAssetsInInventory" => true, "records" => [["id" => "123"]]];
        $sdk = $this->getSDK([
            $this->createResponse('DELETE', '/restapi/v2/accounts/~/extensions', ["Success"])
        ]);
        $response = $sdk->platform()->delete("/restapi/v2/accounts/~/extensions", $body, [
            'param1' => 'value1',
            'param2' => 'value2'
        ]);
        $this->assertEquals($response->body(), json_encode(["Success"]));
    }


}
