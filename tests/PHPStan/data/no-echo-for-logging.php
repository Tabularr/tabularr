<?php

declare(strict_types=1);

namespace App\Some\Service;

/**
 * Flagged: an ordinary App\ class using echo/print for output instead of the Logger.
 */
final class EchoesForLogging
{
    public function run(string $message): void
    {
        echo $message;
        print $message;
    }
}

namespace App\Core\Logging;

/**
 * Allowlisted category. The sole stdout owner.
 */
final class ConsoleSink
{
    public function write(string $message): void
    {
        echo $message;
    }
}

namespace App\Web\Http;

/**
 * Allowlisted category. HTTP response-body emission. Class-exact allowlist entry.
 */
final class Response
{
    public function send(string $body): void
    {
        echo $body;
    }
}

namespace App\Web\Http;

/**
 * NOT allowlisted: a different class in the same namespace is still flagged,
 * proving the Response allowlist entry is class-exact, not namespace-wide.
 */
final class OtherHttpEmitter
{
    public function leak(string $body): void
    {
        echo $body;
    }
}

namespace App\Web\Controllers;

/**
 * Allowlisted category. File byte-streaming controller.
 */
final class FileStreamController
{
    public function stream(string $chunk): void
    {
        echo $chunk;
    }
}

namespace App\Config\Cli;

/**
 * Allowlisted category. CLI usage text printed before a Logger exists.
 */
final class CliArgsParser
{
    public function usage(): void
    {
        echo "usage: run [options]\n";
    }
}

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Allowlisted category. The SubFixer tool's single console boundary (class-exact).
 */
final class ConsoleReportPrinter
{
    public function write(string $text): void
    {
        echo $text;
    }
}

namespace App\MediaProcessing\Subtitles\FixingPlugins;

/**
 * NOT allowlisted, and the reason this fixture bothers with the SubFixer namespace at
 * all: only ConsoleReportPrinter may echo there. Everything
 * else in the tool builds a string and hands it to write(). This echo
 * must be flagged.
 */
final class SamplePlugin
{
    public function dump(string $line): void
    {
        echo $line;
    }
}

namespace App\Web\Templating;

/**
 * Allowlisted category. Server-rendered templating subtree (namespace prefix).
 */
final class SampleTemplating
{
    public function render(string $html): void
    {
        echo $html;
    }
}

namespace Some\Vendor\Package;

/**
 * NOT flagged: code outside the App\ tree is out of scope.
 */
final class NotAppCode
{
    public function run(string $message): void
    {
        echo $message;
    }
}
