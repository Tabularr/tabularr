<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * The paths a target reads: the server's own, or the caller's view a webhook reads.
 *
 * A caller's view is the install's Path Translation table and then the target's own ordered
 * `{remote, local}` rules, in the order and shape a token's rules take. A flush renders each
 * event once per dialect, so targets that read the same paths share one rendering.
 */
final readonly class NotificationPathDialect
{
    /**
     * @param list<array{remote: string, local: string}> $pathMappings The target's own rules.
     */
    private function __construct(
        public bool $serverPaths,
        public array $pathMappings,
    ) {}

    /** The paths as the server sees them, which a Script target reads because it runs there. */
    public static function server(): self
    {
        return new self(true, []);
    }

    /**
     * The caller's view through the install's table and these rules.
     *
     * @param list<array{remote: string, local: string}> $pathMappings
     */
    public static function caller(array $pathMappings): self
    {
        return new self(false, $pathMappings);
    }

    /** Equal for two dialects that render the same paths. */
    public function key(): string
    {
        if ($this->serverPaths) {
            return 'server';
        }

        return 'caller:' . md5(serialize($this->pathMappings));
    }
}
