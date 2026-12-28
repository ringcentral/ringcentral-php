# Testing

## Test the Docker image

### GitHub Actions

If you cannot run Docker locally, the [Test SDK Docker image workflow](.github/workflows/docker.yml)
builds the image and runs `bash scripts/test-docker.sh` on an Ubuntu runner.
It runs on pushes and pull requests that change the Dockerfile, the test script or
the workflow itself. Open **Actions → Test SDK Docker image** and select your commit
to view the build and test logs. The workflow uses no RingCentral credentials.

Once the workflow is on the default branch, use **Run workflow** to test a selected
branch on demand. GitHub Actions can only test changes that have been pushed.

### Local Docker Engine

On a machine with Docker Engine available, run these commands from the repository root.

```bash
docker info
bash scripts/test-docker.sh
```

The script builds the current Dockerfile from scratch. It checks the PHP CLI version,
session extension and Xdebug, installs the locked Composer dependencies, runs PHPUnit
with coverage and tests the PHAR archive. The SDK and PHAR tests contact the public
RingCentral API version endpoint, so you need internet access. No credentials are required.

Look for `PASS: SDK tests, coverage and PHAR checks` followed by the PHP version.
The container uses a read-only mount of your checkout and runs the tests on a copy.
Docker removes the container and its test output when it exits. The image stays on your machine.

For an authenticated test, use a RingCentral test app configured for JWT, account
read access and refresh tokens on `https://platform.ringcentral.com`.

```bash
bash scripts/test-docker.sh --jwt
```

This runs the same checks, then prompts for the client ID, client secret and JWT.
Input is hidden. It runs `api-test/jwt-smoke.php --test-renewal` to verify login,
account lookup and token renewal. A second `PASS` line confirms success.

## Run tests interactively

For a shell inside the container, run these Make targets. This workflow mounts
your checkout read-write, so changes to dependencies and test output persist.

```bash
make docker-build
make docker-login
```

Inside the container, run the following commands.

```bash
composer install --prefer-dist --no-interaction
composer test
composer phar
exit
```

## Run the OAuth smoke tests

After installing the dependencies, export `RINGCENTRAL_SERVER_URL`,
`RINGCENTRAL_CLIENT_ID`, and `RINGCENTRAL_CLIENT_SECRET` for an app configured for
the grant you are testing and authorized to read account details. Each test
requests an access token and checks that `GET /restapi/v2/accounts/~` returns an
account ID, then prints the account response as JSON. A failed check exits with
status 1.

Add `--test-renewal` to either smoke test command to simulate expiry. The test
requires a valid refresh token from the initial login and verifies that the SDK
makes exactly one refresh-token exchange and that the next lookup returns the
same account ID.

### JWT

Export `RINGCENTRAL_JWT` with the JWT for the user you want to authenticate.

```sh
php api-test/jwt-smoke.php
php api-test/jwt-smoke.php --test-renewal
```

### Authorization code

Register `http://localhost:5000/oauth2callback` as a redirect URI for the app, or
set `RINGCENTRAL_REDIRECT_URI` to another registered HTTP loopback URI with an
explicit port. Run the test, then open the URL printed in your terminal and
authorize the app. The test uses PKCE and waits up to five minutes for the
browser callback.

```sh
php api-test/auth-code-smoke.php
php api-test/auth-code-smoke.php --test-renewal
```

# Links

- https://github.com/zendframework/zend-diactoros
- https://packagist.org/packages/guzzlehttp/psr7
- https://packagist.org/providers/psr/http-message-implementation
