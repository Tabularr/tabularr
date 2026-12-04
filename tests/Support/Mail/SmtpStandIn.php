<?php

declare(strict_types=1);

namespace Tests\Support\Mail;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

/**
 * Starts `smtp-stand-in.php` in a folder of its own under the system temp, with a certificate for 127.0.0.1
 * from a made-up authority, and reads back the sessions it served. The folder goes when {@see stop()} runs.
 */
final class SmtpStandIn
{
    public readonly string $folder;

    public readonly int $port;

    /** The made-up authority that signed the stand-in's certificate, which a client trusts by this file. */
    public readonly string $authority;

    /** An authority of the same kind that signed nothing here, which a client must not accept the stand-in by. */
    public readonly string $stranger;

    private Process $process;

    /**
     * @param string $account  The one account the stand-in takes a sign-in from.
     * @param string $password That account's password, which the test made up.
     */
    public function __construct(string $account, string $password)
    {
        $this->folder = sys_get_temp_dir() . '/tabularr-smtp-stand-in-' . bin2hex(random_bytes(6));
        Assert::assertTrue(mkdir($this->folder), 'The stand-in\'s folder could not be made.');
        $config = $this->folder . '/openssl.cnf';
        file_put_contents($config, implode("\n", [
            '[req]', 'distinguished_name = name', '[name]',
            '[authority]', 'basicConstraints = critical,CA:TRUE', 'keyUsage = critical,keyCertSign',
            '[server]', 'basicConstraints = critical,CA:FALSE', 'subjectAltName = IP:127.0.0.1', 'extendedKeyUsage = serverAuth', '',
        ]));
        $options = ['config' => $config, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'digest_alg' => 'sha256'];
        [$authority, $authorityKey] = self::certificate('Made-up mail authority', null, $options + ['x509_extensions' => 'authority']);
        [$server, $serverKey]       = self::certificate('127.0.0.1', [$authority, $authorityKey], $options + ['x509_extensions' => 'server']);
        [$stranger]                 = self::certificate('Made-up mail authority', null, $options + ['x509_extensions' => 'authority']);
        $this->authority            = $this->folder . '/authority.pem';
        $this->stranger             = $this->folder . '/stranger.pem';
        file_put_contents($this->authority, self::pem($authority));
        file_put_contents($this->stranger, self::pem($stranger));
        $key = '';
        Assert::assertTrue(openssl_pkey_export($serverKey, $key, null, $options), (string) openssl_error_string());
        Assert::assertIsString($key);
        file_put_contents($this->folder . '/server.pem', self::pem($server) . $key);
        file_put_contents($this->folder . '/password', $password);

        $this->process = new Process([PHP_BINARY, __DIR__ . '/smtp-stand-in.php', $this->folder, $account]);
        $this->process->setTimeout(60);
        $this->process->start();
        while (preg_match('/^port (\d+)$/m', $this->process->getOutput(), $match) !== 1) {
            $this->process->checkTimeout();
            Assert::assertTrue($this->process->isRunning(), 'The stand-in ended before it listened: ' . $this->process->getErrorOutput());
            usleep(1000);
        }
        $this->port = (int) $match[1];
    }

    /**
     * Each session the stand-in served, in order, once it has written it.
     *
     * @return list<array{tls: bool, signed_in: string, refused_sign_in: bool, mail_from: string, rcpt_to: list<string>, data: string, said: list<string>}>
     */
    public function sessions(int $expected): array
    {
        $file  = $this->folder . '/sessions.jsonl';
        $until = microtime(true) + 10;
        do {
            $lines = is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
            if (count($lines) >= $expected) {
                break;
            }
            usleep(10_000);
        } while (microtime(true) < $until);

        /** @var list<array{tls: bool, signed_in: string, refused_sign_in: bool, mail_from: string, rcpt_to: list<string>, data: string, said: list<string>}> */
        return array_map(static fn(string $line): array => (array) json_decode($line, true), $lines);
    }

    /** Ends the stand-in and deletes its folder. */
    public function stop(): void
    {
        $this->process->stop(1);
        foreach ((array) glob($this->folder . '/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->folder);
    }

    /**
     * @param array{OpenSSLCertificate, OpenSSLAsymmetricKey}|null $issuer
     * @param array<string, mixed> $options
     * @return array{OpenSSLCertificate, OpenSSLAsymmetricKey}
     */
    private static function certificate(string $name, ?array $issuer, array $options): array
    {
        $key = openssl_pkey_new($options);
        Assert::assertInstanceOf(OpenSSLAsymmetricKey::class, $key, (string) openssl_error_string());
        // openssl_csr_new() takes the key by reference, so it gets a copy of its own.
        $requestKey = $key;
        $request    = openssl_csr_new(['commonName' => $name], $requestKey, $options);
        Assert::assertNotFalse($request, (string) openssl_error_string());
        Assert::assertNotTrue($request);
        $certificate = openssl_csr_sign($request, $issuer[0] ?? null, $issuer[1] ?? $key, 2, $options, random_int(1, PHP_INT_MAX));
        Assert::assertInstanceOf(OpenSSLCertificate::class, $certificate, (string) openssl_error_string());

        return [$certificate, $key];
    }

    private static function pem(OpenSSLCertificate $certificate): string
    {
        $pem = '';
        Assert::assertTrue(openssl_x509_export($certificate, $pem), (string) openssl_error_string());
        Assert::assertIsString($pem);

        return $pem;
    }
}
