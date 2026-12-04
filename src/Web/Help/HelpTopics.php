<?php

declare(strict_types=1);

namespace App\Web\Help;

/**
 * The topics some shipped help page claims, which are the ones that draw a help button.
 *
 * `WebRuntimeBootstrapper` sets one per request as the `helpTopics` template global, and the
 * layout hands the same list to `app/help-panel` for the dialogs a script builds.
 */
final readonly class HelpTopics
{
    /** @var array<string, true> */
    private array $claimed;

    /**
     * @param list<string> $topics Topics without an anchor, such as `dialog:library-path`.
     */
    public function __construct(array $topics)
    {
        $this->claimed = array_fill_keys($topics, true);
    }

    public static function none(): self
    {
        return new self([]);
    }

    public function has(string $topic): bool
    {
        return isset($this->claimed[$topic]);
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return array_keys($this->claimed);
    }
}
