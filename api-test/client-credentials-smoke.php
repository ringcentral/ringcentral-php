<?php

use RingCentral\SDK\Platform\Platform;

require_once __DIR__ . '/_oauth-smoke.php';

runOAuthSmoke('Client credentials', function (Platform $platform) {
    $platform->login([]);
}, [], 'client_credentials');
