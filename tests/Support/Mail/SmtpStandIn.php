<?php

declare(strict_types=1);

namespace Tests\Support\Mail;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;
use Tests\Support\Outbound\MadeUpServerCertificate;

/**
 * Starts `smtp-stand-in.php` in a folder the caller made, with a certificate for 127.0.0.1 from a made-up
 * authority, and reads back the sessions it served. The caller deletes the folder after {@see stop()}, which a
 * test leaves to its temporary directory.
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
     * @param string $folder   An empty folder the stand-in keeps its certificates and its record in.
     * @param string $account  The one account the stand-in takes a sign-in from.
     * @param string $password That account's password, which the test made up.
     */
    public function __construct(string $folder, string $account, string $password)
    {
        $this->folder = $folder;
        Assert::assertDirectoryExists($this->folder, 'The stand-in\'s folder is not there.');
        $certificates    = new MadeUpServerCertificate($this->folder);
        $this->authority = $certificates->authority;
        $this->stranger  = $certificates->stranger;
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

    /** Ends the stand-in, which then holds no file of its folder open. */
    public function stop(): void
    {
        $this->process->stop(1);
    }
}
