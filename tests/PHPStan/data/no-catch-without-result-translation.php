<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Models\Result;
use RuntimeException;

final class NoCatchWithoutResultTranslationFixture
{
    private object $logger;

    /** Flagged: catch swallows with bare return. */
    public function swallowedBareReturn(): void
    {
        try {
            $this->doWork();
        } catch (RuntimeException $e) {
            return;
        }
    }

    /** Flagged: catch swallows with return null. */
    public function swallowedReturnNull(): ?string
    {
        try {
            $this->doWork();
            return 'ok';
        } catch (RuntimeException $e) {
            return null;
        }
    }

    /** Flagged: catch swallows by setting a flag with no surface action. */
    public function swallowedFlagSet(): void
    {
        try {
            $this->doWork();
        } catch (RuntimeException $e) {
            $this->someFlag = true;
        }
    }

    /** OK: re-throw. Exception is surfaced. */
    public function rethrow(): void
    {
        try {
            $this->doWork();
        } catch (RuntimeException $e) {
            throw $e;
        }
    }

    /** OK: throw a new exception. */
    public function throwNew(): void
    {
        try {
            $this->doWork();
        } catch (RuntimeException $e) {
            throw new RuntimeException('wrapped', 0, $e);
        }
    }

    /** OK: logged via logger->error(). */
    public function loggedError(): ?string
    {
        try {
            $this->doWork();
            return 'ok';
        } catch (RuntimeException $e) {
            $this->logger->error($e->getMessage());
            return null;
        }
    }

    /** OK: logged via logger->warning(). */
    public function loggedWarning(): void
    {
        try {
            $this->doWork();
        } catch (RuntimeException $e) {
            $this->logger->warning('caught: ' . $e->getMessage());
        }
    }

    /** OK: converted to Result::failure(). */
    public function returnsResultFailure(): Result
    {
        try {
            $this->doWork();
            return Result::success();
        } catch (RuntimeException $e) {
            return Result::failure($e->getMessage());
        }
    }

    /** OK: converted to Result::databaseFailure(). */
    public function returnsResultDatabaseFailure(): Result
    {
        try {
            $this->doWork();
            return Result::success();
        } catch (RuntimeException $e) {
            return Result::databaseFailure($e->getMessage());
        }
    }

    /**
     * OK: BootError::capture() is the dependency-free logging floor. Its name contains no
     * "log", so the rule has to know the class by name. Before it did, and the one correct
     * thing to do in a pre-container catch was flagged as swallowing.
     *
     * Fully qualified on purpose: an import would shift every line number this fixture's
     * test pins.
     */
    public function capturesThroughBootError(): void
    {
        try {
            $this->doWork();
        } catch (RuntimeException $e) {
            \App\Core\Logging\BootError::capture($e, 'fixture');
        }
    }

    /** OK: the other BootError entry point, for a plain message. */
    public function logsThroughBootError(): void
    {
        try {
            $this->doWork();
        } catch (RuntimeException $e) {
            \App\Core\Logging\BootError::log($e->getMessage(), 'fixture', 'WARNING');
        }
    }

    /**
     * FLAGGED: error_log() is banned repo-wide because PHP routes it to the SAPI error log,
     * which this deployment sends to /dev/null. It used to satisfy this rule, which meant a
     * catch could look handled while surfacing the error nowhere at all.
     */
    public function swallowedViaErrorLog(): void
    {
        try {
            $this->doWork();
        } catch (RuntimeException $e) {
            error_log($e->getMessage());
        }
    }

    private function doWork(): void
    {
        // placeholder
    }

    private bool $someFlag = false;
}

/**
 * ENTRY POINT: file-scope code, no enclosing class. Not flagged. A bin/*.php
 * script reports a fatal to STDERR and exits because neither an injected logger
 * nor a Result exists before the container is built. A bare fwrite(STDERR) is NOT
 * blessed generally: under systemd StandardError=null it goes to /dev/null.
 */
try {
    throw new RuntimeException('cannot read config.json');
} catch (RuntimeException $entryPointFailure) {
    fwrite(STDERR, $entryPointFailure->getMessage() . "\n");
    exit(1);
}
