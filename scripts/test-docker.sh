#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
run_options=(--rm)
if [[ $# == 1 && $1 == --jwt ]]; then
    run_options+=(-it)
elif [[ $# != 0 ]]; then
    echo "Usage: bash scripts/test-docker.sh [--jwt]" >&2
    exit 2
fi

if ! command -v docker >/dev/null || ! docker info >/dev/null 2>&1; then
    echo "Docker Engine is unavailable. Use an approved Docker host or the Test SDK Docker image workflow." >&2
    exit 1
fi

version=$(sed -n 's/^FROM php:\([0-9.]*\)-cli$/\1/p' Dockerfile)
if [[ ! $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Expected a versioned PHP CLI image in Dockerfile." >&2
    exit 1
fi
image="ringcentral-php-sdk:$version"
# The Dockerfile only needs the external Composer image as a COPY source.
docker build --pull --no-cache -t "$image" - < Dockerfile

# Work on a disposable copy so Composer and PHPUnit cannot change the checkout.
docker run "${run_options[@]}" --mount "type=bind,source=$PWD,target=/source,readonly" \
    "$image" bash -euc '
    cp -R /source/{composer.json,composer.lock,phpunit.xml,build-phar.php,create-phar.php,src,api-test} .
    php -v
    composer --version
    if [[ $(php -r "echo PHP_VERSION;") != "$1" || $(php -r "echo PHP_SAPI;") != cli ]]; then
        echo "Expected PHP $1 CLI." >&2
        exit 1
    fi
    php --ri session >/dev/null
    php --ri xdebug >/dev/null
    composer install --prefer-dist --no-interaction --no-progress
    composer check-platform-reqs
    COMPOSER_ALLOW_XDEBUG=1 XDEBUG_MODE=coverage composer test
    test -s dist/coverage/clover.xml
    composer phar
    echo "PASS: SDK tests, coverage and PHAR checks on PHP $1 CLI."

    if [[ $2 == --jwt ]]; then
        export RINGCENTRAL_SERVER_URL=https://platform.ringcentral.com
        for name in RINGCENTRAL_CLIENT_ID RINGCENTRAL_CLIENT_SECRET RINGCENTRAL_JWT; do
            read -rs -p "$name (hidden): " "$name"
            echo
            export "$name"
        done
        # The existing smoke test prints account details on stdout.
        php api-test/jwt-smoke.php --test-renewal >/dev/null
        echo "PASS: JWT login, account lookup and automatic token renewal."
    fi
' sdk-test "$version" "${1:-}"
