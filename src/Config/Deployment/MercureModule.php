<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * The Mercure module a FrankenPHP binary carries, read from its `frankenphp build-info`.
 *
 * The app speaks the Mercure 1 protocol: `match=` subscribes, tokens carrying
 * `authorization_details`, the issuer block and the `/subscriptions/exact/{topic}` presence
 * path. Mercure 0.x refuses that Caddyfile while it parses it, so the render refuses such a
 * binary first, with a message saying what to install. Each FrankenPHP build picks its own
 * Mercure version, so it cannot be inferred from the FrankenPHP version.
 * docs/MERCURE_HTMX.md "Mercure versions" has the measured builds.
 */
final readonly class MercureModule
{
    /** The Go module that parses the Caddyfile's `mercure` block. */
    private const string CADDY_MODULE = 'github.com/dunglas/mercure/caddy';

    /**
     * @param string $binary The FrankenPHP binary the module was read from.
     * @param ?string $version The module version without its `v`, or null when the binary has no Mercure module.
     */
    private function __construct(
        public string $binary,
        public ?string $version,
    ) {}

    /**
     * Reads the module from `build-info` output. A replaced module reports the replacement's version.
     */
    public static function fromBuildInfo(string $binary, string $buildInfo): self
    {
        $version = null;
        $pattern = '/^dep\s+' . preg_quote(self::CADDY_MODULE, '/') . '\s+v(\S+)[^\n]*(?:\n=>\s+\S+\s+v(\S+))?/m';
        if (preg_match($pattern, str_replace("\r\n", "\n", $buildInfo), $matches) === 1) {
            $version = ($matches[2] ?? '') !== '' ? $matches[2] : $matches[1];
        }

        return new self($binary, $version);
    }

    /**
     * Success when the hub speaks the app's protocol, or a failure naming the version and
     * what to install.
     *
     * @return Result<null>
     */
    public function check(): Result
    {
        if ($this->version === null) {
            return $this->refusal(sprintf(
                'The FrankenPHP at %s has no Mercure module, and Tabularr\'s live updates are served by it. '
                . 'Use a FrankenPHP build that includes Mercure.',
                $this->binary,
            ));
        }

        $major = (int) explode('.', $this->version)[0];
        if ($major !== 1) {
            return $this->refusal(sprintf(
                'The FrankenPHP at %s carries Mercure %s. This version of Tabularr speaks the Mercure 1 protocol. '
                . 'Use a FrankenPHP whose Mercure is 1.x, such as the 1.14.1 the packages bundle%s. '
                . 'Run "%s build-info" to see a build\'s Mercure version.',
                $this->binary,
                $this->version,
                $major === 0 ? '' : ', or update Tabularr',
                $this->binary,
            ));
        }

        return Result::success('Mercure ' . $this->version . ' speaks Tabularr\'s protocol.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
    }
}
