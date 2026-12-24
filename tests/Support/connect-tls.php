<?php

/**
 * TlsTest: ApiTransport::connect() in a process with its own php.ini values.
 * php connect-tls.php <port> <[cafile, capath] of TlsOptions::verified() as JSON>
 * Prints `connected`, or the class of the exception.
 */

declare(strict_types=1);

use Lossik\Mikrotik\Api\ApiOptions;
use Lossik\Mikrotik\Api\ApiTransport;
use Lossik\Mikrotik\Api\Tests\Support\FakeRouter;
use Lossik\Mikrotik\Api\TlsOptions;

require __DIR__ . '/../../vendor/autoload.php';

/** @var array{string, string, string} $argv */
/** @var array{string|null, string|null} $authorities */
$authorities = json_decode($argv[2], true, 2, JSON_THROW_ON_ERROR);
try {
    ApiTransport::connect('127.0.0.1', FakeRouter::USER, FakeRouter::PASSWORD, new ApiOptions(
        port: (int) $argv[1],
        connectTimeout: 5.0,
        tls: TlsOptions::verified(...$authorities),
    ));
    echo 'connected';
} catch (\Exception $e) {
    echo $e::class;
}
