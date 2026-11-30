<?php

try {
    $archive = __DIR__ . '/dist/ringcentral.phar';
    if (($argv[1] ?? null) === '--with-composer') {
        $autoload = __DIR__ . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            return;
        }

        require $autoload;
        $request = new ReflectionClass(\GuzzleHttp\Psr7\Request::class);
        require $archive;
        $response = new ReflectionClass(\GuzzleHttp\Psr7\Response::class);
        $sdk = new ReflectionClass(\RingCentral\SDK\SDK::class);
        if (
            dirname($request->getFileName()) !== dirname($response->getFileName())
            || strpos($sdk->getFileName(), 'phar://') !== 0
        ) {
            throw new RuntimeException('The PHAR did not preserve the application dependency autoloader.');
        }
        print 'PHAR loaded with the application Composer autoloader' . PHP_EOL;
        return;
    }

    require $archive;

    $sdk = new RingCentral\SDK\SDK('xxx', 'xxx', 'https://platform.ringcentral.com');

    $t = $sdk->platform()->get('/restapi/v1.0', array(), array(), array('skipAuthCheck' => true));

    print 'Connected to API server ' . $t->json()->uri . ', version ' . $t->json()->versionString . PHP_EOL;

} catch (Exception $e) {
    print 'Error while connecting using PHAR: ' . $e->getMessage();
    exit(1);
}