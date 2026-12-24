<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Api\Tests;

use Lossik\DeviceCommunication\Command;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\TimeoutException;
use Lossik\Mikrotik\Api\ApiOptions;
use Lossik\Mikrotik\Api\ApiTransport;
use Lossik\Mikrotik\Api\Tests\Support\FakeRouter;
use Lossik\Mikrotik\Api\TlsOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/**
 * ApiTransport over TLS against the fake router in TLS mode (plan §7.1: T23 and the TLS rows of T7/T8), under the
 * time limit of medium tests. Two self-signed certificates A and B (CN 127.0.0.1) are generated for the run into a
 * temp dir; no key is committed.
 */
#[Medium]
final class TlsTest extends TestCase
{
    private const OK_ROWS = [['.id' => '*1', 'name' => 'a'], ['.id' => '*2', 'name' => 'b']];

    /** A CRL of a throwaway CA (public data); PHP cannot create one */
    private const CRL = <<<'PEM'
        -----BEGIN X509 CRL-----
        MIIBZDBOMA0GCSqGSIb3DQEBCwUAMB8xHTAbBgNVBAMMFHRocm93YXdheSBDUkwg
        aXNzdWVyFw0yNjEyMjQxNTQ1NDNaFw0zNjEyMjExNTQ1NDNaMA0GCSqGSIb3DQEB
        CwUAA4IBAQA8AUQamlQ7zZcy0OvELs72pD9FTJAEvTGC9ezIbwTSAtR9JyooNVgt
        lHnUSbx5akOmoh6Q7yD8eQClMQfQurmKQm3BM2gFwe76hA6Uja0ezixeiMvKLthD
        JvkO/iml6F+PVLKkN4bndcXUj4MaTnK3SbrTD12kxV+I5aMj1sTI/e6X35hPtB6P
        /g4BtDvaboj+3folrtAgzP+hTb6L3fq8l7Nb/RMIwbx4IFGLzQehE2pUSOiAR5GS
        QeiHlEbNml/FopKcuaCa2n1BxD1oplpgg7yPW2ono4QLq5MGNVq6lmnmA5lz1nGA
        saubfrR2yvQNgbJM+v64c7majWWu4q0x
        -----END X509 CRL-----

        PEM;

    private static string $dir;

    /** @var array<'A'|'B', array{pem: string, certificate: string, sha256: string}> */
    private static array $certificates = [];

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/mikrotik-api-tls-' . bin2hex(random_bytes(6));
        if (!mkdir(self::$dir, 0700)) {
            throw new \RuntimeException('Cannot create ' . self::$dir);
        }
        foreach (['A', 'B'] as $name) {
            self::$certificates[$name] = self::createCertificate($name);
        }
        self::createCaDirectory('dirA', 'A');
        // all sort before the certificate and are not one: as a link that points nowhere, a file left empty and a
        // broken one
        mkdir(self::$dir . '/dirA/00000000.0');
        touch(self::$dir . '/dirA/00000000.1');
        file_put_contents(
            self::$dir . '/dirA/00000000.2',
            "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n",
        );
        // a certificate followed by a broken one: OpenSSL fails on the whole file
        file_put_contents(
            self::$dir . '/dirA/00000000.3',
            file_get_contents(self::$dir . '/B.crt') . "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n",
        );
        // two certificates in one file, which OpenSSL loads
        self::createCaDirectory('dirBundle', 'B');
        $bundle = (string) (glob(self::$dir . '/dirBundle/*.0') ?: [])[0];
        file_put_contents($bundle, file_get_contents(self::$dir . '/A.crt'), FILE_APPEND);
        // one directory, although OpenSSL would take its name for dirB and dirA
        self::createCaDirectory('dirB' . PATH_SEPARATOR . 'dirA', 'B');
        // what OpenSSL loads although not every PEM block of the file is a certificate
        self::createCaDirectory('dirCrl', 'A');
        file_put_contents((string) (glob(self::$dir . '/dirCrl/*.0') ?: [])[0], self::CRL, FILE_APPEND);
        self::createCaDirectory('dirKey', 'A');
        copy(self::$dir . '/A.pem', (string) (glob(self::$dir . '/dirKey/*.0') ?: [])[0]);
        self::createCaDirectory('dirText', 'A');
        file_put_contents(
            (string) (glob(self::$dir . '/dirText/*.0') ?: [])[0],
            "See -----BEGIN CERTIFICATE----- in the manual.\n",
            FILE_APPEND,
        );
        // the form of "openssl x509 -trustout", which OpenSSL loads too
        self::createCaDirectory('dirTrusted', 'A');
        $trusted = (string) (glob(self::$dir . '/dirTrusted/*.0') ?: [])[0];
        $pem = (string) file_get_contents($trusted);
        file_put_contents($trusted, str_replace(' CERTIFICATE-----', ' TRUSTED CERTIFICATE-----', $pem));
        self::createCaDirectory('dirB', 'B');
        self::createCaDirectory('dirAB', 'A', 'B');
        // a certificate under a name OpenSSL does not look up
        self::createCaDirectory('dirNone');
        copy(self::$dir . '/A.crt', self::$dir . '/dirNone/A.crt');
        // names that OpenSSL would take for two directories
        copy(self::$dir . '/A.crt', self::$dir . '/A' . PATH_SEPARATOR . 'copy');
        copy(self::$dir . '/B.crt', self::$dir . '/B' . PATH_SEPARATOR . 'dirA');
    }

    public static function tearDownAfterClass(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::$dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir(self::$dir);
    }

    /**
     * T23: client TLS options => router (certificate A or B, or anonymous DH only).
     *
     * @return iterable<string, array{string, string}>
     */
    public static function acceptedHandshakes(): iterable
    {
        yield 'verified against the CA file holding the certificate' => ['verified with CA A', 'A'];
        yield 'pinned fingerprint of the certificate' => ['pin A', 'A'];
        yield 'anonymous DH with unverified()' => ['anonymous', 'anonymous'];
    }

    #[DataProvider('acceptedHandshakes')]
    public function testAcceptedHandshakeLogsInAndRunsCommands(string $client, string $router): void
    {
        $fakeRouter = self::startRouter('ok', $router);
        $transport = self::connect($fakeRouter, self::tls($client));

        self::assertSame(self::OK_ROWS, $transport->execute(new Command('/ip/address', 'print'))->rows);
    }

    /**
     * T23: client TLS options => router.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function refusedHandshakes(): iterable
    {
        yield 'verified against the system CA store, self-signed certificate' => ['verified', 'A'];
        yield 'fingerprint of another certificate' => ['pin A', 'B'];
        yield 'anonymous DH without unverified()' => ['verified', 'anonymous'];
    }

    #[DataProvider('refusedHandshakes')]
    public function testRefusedHandshakeIsAConnectionErrorAndNothingIsSent(string $client, string $router): void
    {
        $fakeRouter = self::startRouter('ok', $router);

        try {
            self::connect($fakeRouter, self::tls($client));
            self::fail('ConnectionException expected');
        } catch (ConnectionException $e) {
            self::assertNotInstanceOf(TimeoutException::class, $e);
        }
        self::assertSame([], $fakeRouter->received(), 'the router must not receive the login');
    }

    /**
     * CA options of verified() as [cafile, capath], relative to the temp dir. The router has certificate A, which
     * openssl.cafile and openssl.capath of php.ini hold.
     *
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function otherAuthoritiesGiven(): iterable
    {
        yield 'CA file' => ['B.crt', null];
        yield 'CA directory' => [null, 'dirB'];
        yield 'CA file and directory' => ['B.crt', 'dirB'];
        yield 'CA directory without a hashed certificate' => [null, 'dirNone'];
        yield 'empty CA directory name' => [null, ''];
        yield 'CA file named like a list of directories' => ['B' . PATH_SEPARATOR . 'dirA', null];
        yield 'CA directory named like a list of directories' => [null, 'dirB' . PATH_SEPARATOR . 'dirA'];
        yield 'CA file and a directory named like a list' => ['B.crt', 'dirB' . PATH_SEPARATOR . 'dirA'];
    }

    #[DataProvider('otherAuthoritiesGiven')]
    public function testAuthoritiesOfPhpIniAreNotTrustedWhenACaIsGiven(?string $cafile, ?string $capath): void
    {
        $router = self::startRouter('ok', 'A');

        $outcome = self::connectInOwnProcess($router, [$cafile, $capath], [
            'openssl.cafile' => 'A.crt',
            'openssl.capath' => 'dirA',
        ]);

        self::assertSame(ConnectionException::class, $outcome);
    }

    /**
     * CA options as in otherAuthoritiesGiven() => certificate of the router, further php.ini values. Without
     * authorities in php.ini.
     *
     * @return iterable<string, array{string|null, string|null, 2?: 'A'|'B', 3?: array<string, string>}>
     */
    public static function givenAuthorities(): iterable
    {
        yield 'CA directory' => [null, 'dirA'];
        yield 'CA directory with a certificate in the trusted form' => [null, 'dirTrusted'];
        yield 'CA directory with two certificates in one file' => [null, 'dirBundle'];
        yield 'CA directory, a CRL after the certificate' => [null, 'dirCrl'];
        yield 'CA directory, the key after the certificate' => [null, 'dirKey'];
        yield 'CA directory, text naming a PEM block after the certificate' => [null, 'dirText'];
        yield 'CA directory with two certificates, one of them' => [null, 'dirAB', 'A'];
        yield 'CA directory with two certificates, the other one' => [null, 'dirAB', 'B'];
        yield 'list of CA directories' => [null, 'dirNone' . PATH_SEPARATOR . 'dirA'];
        yield 'CA file and directory, certificate in the file' => ['A.crt', 'dirB'];
        yield 'CA file and directory, certificate in the directory' => ['B.crt', 'dirA'];
        yield 'CA file named like a list of directories' => ['A' . PATH_SEPARATOR . 'copy', null];
        // OpenSSL reads the file itself; a PHP stream would be refused
        yield 'CA file outside open_basedir' => ['A.crt', null, 'A', ['open_basedir' => dirname(__DIR__)]];
    }

    /**
     * @param array<string, string> $ini
     */
    #[DataProvider('givenAuthorities')]
    public function testGivenAuthorityIsTrusted(
        ?string $cafile,
        ?string $capath,
        string $certificate = 'A',
        array $ini = [],
    ): void {
        $router = self::startRouter('ok', $certificate);

        $outcome = self::connectInOwnProcess($router, [$cafile, $capath], $ini + [
            'openssl.cafile' => '',
            'openssl.capath' => '',
        ]);

        self::assertSame('connected', $outcome);
    }

    /**
     * @return iterable<string, array{string, string}> openssl.cafile, openssl.capath
     */
    public static function authoritiesOfPhpIni(): iterable
    {
        yield 'openssl.cafile' => ['A.crt', ''];
        yield 'openssl.capath' => ['', 'dirA'];
    }

    #[DataProvider('authoritiesOfPhpIni')]
    public function testAuthoritiesOfPhpIniAreTrustedWithoutACaGiven(string $cafile, string $capath): void
    {
        $router = self::startRouter('ok', 'A');

        $outcome = self::connectInOwnProcess($router, [null, null], [
            'openssl.cafile' => $cafile,
            'openssl.capath' => $capath,
        ]);

        self::assertSame('connected', $outcome);
    }

    /**
     * T7 over TLS
     *
     * @return iterable<string, array{key-of<FakeRouter::SCENARIOS>}>
     */
    public static function silences(): iterable
    {
        yield 'silence before the reply' => ['silence'];
        yield 'silence after the first byte of a two-byte length' => ['silence-in-length'];
    }

    /**
     * @param key-of<FakeRouter::SCENARIOS> $scenario
     */
    #[DataProvider('silences')]
    public function testSilenceOverTlsEndsWithIdleTimeoutAndClosesTheTransport(string $scenario): void
    {
        $router = self::startRouter($scenario, 'A');
        $transport = self::connect($router, self::tls('verified with CA A'), idleTimeout: 1.0);

        $started = hrtime(true);
        try {
            $transport->execute(new Command('/ip/address', 'print'));
            self::fail('TimeoutException expected');
        } catch (TimeoutException $e) {
            self::assertSame('idleTimeout', $e->limit);
        }
        $elapsed = self::secondsSince($started);
        self::assertGreaterThanOrEqual(1.0, $elapsed);
        self::assertLessThan(3.0, $elapsed);
        self::assertFalse($transport->isOpen());

        $started = hrtime(true);
        try {
            $transport->execute(new Command('/ip/address', 'print'));
            self::fail('ConnectionException expected');
        } catch (ConnectionException) {
        }
        self::assertLessThan(0.1, self::secondsSince($started));
        self::assertCount(2, $router->received(), 'the second call must not send anything');
    }

    /**
     * T8 over TLS
     *
     * @return iterable<string, array{key-of<FakeRouter::SCENARIOS>}>
     */
    public static function closedConnections(): iterable
    {
        yield 'closed before the first byte' => ['eof'];
        yield 'closed inside the content of a word' => ['eof-mid'];
        yield 'closed after the first byte of a two-byte length' => ['eof-in-length'];
    }

    /**
     * @param key-of<FakeRouter::SCENARIOS> $scenario
     */
    #[DataProvider('closedConnections')]
    public function testClosedConnectionOverTlsIsAConnectionErrorAtOnce(string $scenario): void
    {
        $router = self::startRouter($scenario, 'A');
        $transport = self::connect($router, self::tls('verified with CA A'));

        $started = hrtime(true);
        try {
            $transport->execute(new Command('/ip/address', 'print'));
            self::fail('ConnectionException expected');
        } catch (ConnectionException $e) {
            self::assertNotInstanceOf(TimeoutException::class, $e);
        }
        self::assertLessThan(1.0, self::secondsSince($started));
        self::assertFalse($transport->isOpen());
    }

    private static function tls(string $client): TlsOptions
    {
        return match ($client) {
            'verified' => TlsOptions::verified(),
            'verified with CA A' => TlsOptions::verified(cafile: self::$certificates['A']['certificate']),
            'pin A' => TlsOptions::fingerprint(self::$certificates['A']['sha256']),
            'anonymous' => TlsOptions::unverified(),
            default => throw new \InvalidArgumentException('Unknown client: ' . $client),
        };
    }

    /**
     * Keep the router in a variable for the whole test: a destroyed FakeRouter stops its process.
     *
     * @param key-of<FakeRouter::SCENARIOS> $scenario
     * @param string $tls 'A' or 'B' (that certificate) or 'anonymous' (anonymous DH only)
     */
    private static function startRouter(string $scenario, string $tls): FakeRouter
    {
        return $tls === 'anonymous'
            ? FakeRouter::start($scenario, tlsAnonymous: true)
            : FakeRouter::start($scenario, tlsCertificate: self::$certificates[$tls === 'B' ? 'B' : 'A']['pem']);
    }

    private static function connect(FakeRouter $router, TlsOptions $tls, float $idleTimeout = 60.0): ApiTransport
    {
        return ApiTransport::connect('127.0.0.1', FakeRouter::USER, FakeRouter::PASSWORD, new ApiOptions(
            port: $router->port(),
            connectTimeout: 5.0,
            idleTimeout: $idleTimeout,
            tls: $tls,
        ));
    }

    /**
     * ApiTransport::connect() in a PHP process with its own php.ini values (openssl.* cannot be changed at runtime),
     * started in the temp dir.
     *
     * @param array{string|null, string|null} $authorities cafile and capath of verified()
     * @param array<string, string> $ini
     * @return string 'connected' or the class of the exception
     */
    private static function connectInOwnProcess(FakeRouter $router, array $authorities, array $ini): string
    {
        $command = [PHP_BINARY];
        foreach ($ini as $name => $value) {
            array_push($command, '-d', "$name=$value");
        }
        array_push(
            $command,
            __DIR__ . '/Support/connect-tls.php',
            (string) $router->port(),
            json_encode($authorities, JSON_THROW_ON_ERROR),
        );
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::$dir);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        self::assertSame('', $errors);

        return $output;
    }

    private static function createCaDirectory(string $directory, string ...$names): void
    {
        mkdir(self::$dir . "/$directory");
        $hashes = [];
        foreach ($names as $name) {
            $pem = (string) file_get_contents(self::$certificates[$name]['certificate']);
            $hash = openssl_x509_parse($pem)['hash'] ?? null;
            self::assertIsString($hash);
            self::assertNotContains($hash, $hashes, 'the certificates must have different subjects');
            $hashes[] = $hash;
            file_put_contents(self::$dir . "/$directory/$hash.0", $pem);
        }
    }

    /**
     * A self-signed certificate for 127.0.0.1 (EC P-256), written as a PEM with the key (for the router) and as a PEM
     * of the certificate alone (a CA file for the client).
     *
     * @return array{pem: string, certificate: string, sha256: string}
     */
    private static function createCertificate(string $name): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new \RuntimeException('openssl_pkey_new failed: ' . openssl_error_string());
        }
        $csrKey = $key; // passed by reference
        // the organization tells the certificates apart where they are looked up by their subject
        $subject = ['commonName' => '127.0.0.1', 'organizationName' => "fake router $name"];
        $csr = openssl_csr_new($subject, $csrKey, ['digest_alg' => 'sha256']);
        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('openssl_csr_new failed: ' . openssl_error_string());
        }
        $certificate = openssl_csr_sign($csr, null, $key, 2, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
        if (
            $certificate === false
            || !openssl_x509_export($certificate, $certificatePem)
            || !openssl_pkey_export($key, $keyPem)
            || !is_string($certificatePem)
            || !is_string($keyPem)
        ) {
            throw new \RuntimeException('Cannot create the certificate: ' . openssl_error_string());
        }
        $sha256 = openssl_x509_fingerprint($certificate, 'sha256');
        if ($sha256 === false) {
            throw new \RuntimeException('openssl_x509_fingerprint failed');
        }
        $files = ['pem' => self::$dir . "/$name.pem", 'certificate' => self::$dir . "/$name.crt"];
        file_put_contents($files['pem'], $certificatePem . $keyPem);
        file_put_contents($files['certificate'], $certificatePem);

        return [...$files, 'sha256' => $sha256];
    }

    private static function secondsSince(int $hrtime): float
    {
        return (hrtime(true) - $hrtime) / 1e9;
    }
}
