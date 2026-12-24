<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Api;

use Lossik\DeviceCommunication\ConnectionException;

/**
 * How ApiTransport secures the connection with TLS (the api-ssl service of RouterOS, port 8729).
 *
 *     new ApiOptions(tls: TlsOptions::verified(cafile: '/etc/ssl/router-ca.pem'))
 *     new ApiOptions(tls: TlsOptions::fingerprint('5f3c…'))   // a self-signed router certificate, pinned
 *     new ApiOptions(tls: TlsOptions::unverified())           // DANGEROUS: encrypted, router not authenticated
 */
final readonly class TlsOptions
{
    /** The client cipher list of unverified(): ADH needs security level 0 in OpenSSL 1.1+ (2.x lacked it). */
    private const UNVERIFIED_CIPHERS = 'ADH:ALL:@SECLEVEL=0';

    /**
     * @param array<string, mixed> $ssl
     */
    private function __construct(
        private array $ssl,
        private bool $peerNameFromHost,
        private ?string $cafile = null,
        private ?string $capath = null,
    ) {
    }

    /**
     * The certificate chain and the host name are verified (the default way to use TLS). With $cafile or $capath only
     * the certificates in them are trusted, not those of openssl.cafile / openssl.capath of php.ini or of the system.
     *
     * @param string|null $cafile a PEM file of trusted certificates; null (with $capath null) = what PHP uses
     *                            (openssl.cafile / openssl.capath of php.ini, otherwise the system CA store)
     * @param string|null $capath a directory of trusted certificates (hashed names, see `openssl rehash`)
     * @param string|null $peerName the name the certificate must carry; null = the host passed to connect()
     */
    public static function verified(?string $cafile = null, ?string $capath = null, ?string $peerName = null): self
    {
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        if ($peerName !== null) {
            $ssl['peer_name'] = $peerName;
        }

        return new self($ssl, $peerName === null, $cafile, $capath);
    }

    /**
     * Only the certificate with this SHA-256 fingerprint is accepted (pinning; meant for the self-signed certificate
     * of a router). The chain and the host name are not verified - a self-signed router certificate has neither.
     *
     * @param string $sha256 64 hex digits, as openssl_x509_fingerprint($certificate, 'sha256') returns them
     */
    public static function fingerprint(string $sha256): self
    {
        return new self([
            'verify_peer' => false,
            'verify_peer_name' => false,
            'peer_fingerprint' => ['sha256' => $sha256],
        ], false);
    }

    /**
     * DANGEROUS: verifies nothing. The connection is encrypted but the router is NOT authenticated - anyone in the
     * path can impersonate it and read the credentials. Use verified() or fingerprint() unless nothing else works.
     *
     * Offers anonymous Diffie-Hellman (ADH, TLS 1.2 only), which api-ssl uses when no certificate is set on the
     * router. It is not ADH-only: when the router has a certificate, the connection is made as well (ECDHE-RSA) and
     * the certificate is not checked.
     */
    public static function unverified(): self
    {
        return new self([
            'verify_peer' => false,
            'verify_peer_name' => false,
            'ciphers' => self::UNVERIFIED_CIPHERS,
        ], false);
    }

    /**
     * The `ssl` options of the stream context for a connection to the host.
     *
     * @internal used by ApiTransport
     * @return array<string, mixed>
     * @throws ConnectionException only $capath is given and it holds no certificate, or $capath is a directory whose
     *                             name holds PATH_SEPARATOR
     */
    public function contextOptions(string $host): array
    {
        $ssl = $this->peerNameFromHost ? [...$this->ssl, 'peer_name' => $host] : $this->ssl;
        if ($this->cafile === null && $this->capath === null) {
            return $ssl;
        }
        // OpenSSL would trust the directories such a name splits into instead of the directory
        if ($this->capath !== null && str_contains($this->capath, PATH_SEPARATOR) && @is_dir($this->capath)) {
            throw new ConnectionException(sprintf(
                'The name of the CA directory must not hold "%s" (OpenSSL reads it as a list of directories): %s',
                PATH_SEPARATOR,
                $this->capath,
            ));
        }
        // PHP takes the one of the two that the context does not set from php.ini, so both are set, each to
        // something the caller trusts. A file given as the directory adds nothing; OpenSSL would split a name
        // holding PATH_SEPARATOR into directories, such a name gets the empty value, which adds nothing either
        // (PHP then reads the file as a stream, so open_basedir applies to it)
        $cafile = $this->cafile ?? self::firstCertificate((string) $this->capath);
        $capath = $this->capath ?? (str_contains($cafile, PATH_SEPARATOR) ? '' : $cafile);

        return [...$ssl, 'cafile' => $cafile, 'capath' => $capath];
    }

    /**
     * A certificate of the directory (or list of directories), found by the names OpenSSL looks certificates up.
     *
     * @throws ConnectionException
     */
    private static function firstCertificate(string $capath): string
    {
        foreach (explode(PATH_SEPARATOR, $capath) as $directory) {
            foreach (@is_dir($directory) ? (@scandir($directory) ?: []) : [] as $name) {
                $file = $directory . '/' . $name;
                // not an empty, broken or unreadable file, nor a link left behind by a deleted certificate
                if (preg_match('/^[0-9a-f]{8}\.\d+$/D', $name) === 1 && self::isCertificateFile($file)) {
                    return $file;
                }
            }
        }
        throw new ConnectionException(sprintf(
            'No certificate to trust in the CA directory "%s" (PEM files with hashed names expected, see openssl '
            . 'rehash; PHP has to be able to list the directory and to read them, mind open_basedir)',
            $capath,
        ));
    }

    /**
     * Holds a certificate and every certificate block of it is readable: OpenSSL loads the whole file and fails on a
     * broken one, while openssl_x509_read() reads only the first one, and does not know the TRUSTED form. A block
     * starts a line; blocks of other kinds (a CRL, a key, DH parameters) are loaded or passed over, not checked here.
     */
    private static function isCertificateFile(string $file): bool
    {
        $pem = str_replace('TRUSTED CERTIFICATE', 'CERTIFICATE', (string) @file_get_contents($file));
        preg_match_all('/^-----BEGIN (?:X509 )?CERTIFICATE-----/m', $pem, $blocks, PREG_OFFSET_CAPTURE);
        foreach ($blocks[0] as [, $offset]) {
            if (@openssl_x509_read(substr($pem, $offset)) === false) {
                return false;
            }
        }

        return $blocks[0] !== [];
    }
}
