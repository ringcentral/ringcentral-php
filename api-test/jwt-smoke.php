<?php

use RingCentral\SDK\Platform\Platform;

require_once __DIR__ . '/_oauth-smoke.php';

runOAuthSmoke('JWT', function (Platform $platform, array $config) {
    $platform->login(['jwt' => $config['RINGCENTRAL_JWT']]);
}, ['RINGCENTRAL_JWT']);
