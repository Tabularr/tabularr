<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;

/** What a media server does with the episodes a rename to an episode order gives other numbers. */
final readonly class RenumberedNote
{
    private function __construct(private string $server, private int $episodes, private bool $dryRun, private bool $asked) {}

    /**
     * The note of a run's group, or null where no server that keeps edits by number holds its series.
     *
     * @param array<string, mixed> $values
     */
    public static function fromGroup(string $server, array $values): ?self
    {
        $episodes = Cast::toInt($values['episodes'] ?? 0);

        return $episodes < 1 ? null : new self($server, $episodes, Cast::toBool($values['dry_run'] ?? false), Cast::toBool($values['asked'] ?? false));
    }

    public function heading(): string
    {
        return 'In ' . $this->server;
    }

    /** The note as plain words. */
    public function text(): string
    {
        return OptionName::plain($this->renumberedNoteHtml());
    }

    /** The note, with the setting it names marked and the server's name escaped. */
    public function renumberedNoteHtml(): string
    {
        $one = $this->episodes === 1;
        $server = ViewEscape::escape($this->server);

        return sprintf(
            '%s %s a new place. Posters and locks set by hand on %s are lost. %s',
            ViewEscape::escape(CountFormatter::withNoun($this->episodes, 'episode', 'episodes')),
            $this->dryRun ? ($one ? 'gets' : 'get') : 'got',
            $one ? 'it' : 'them',
            $this->asked
                ? sprintf('%s %s asked to scan and refresh each series.', $server, $this->dryRun ? 'is' : 'was')
                : sprintf('%s %s not asked to scan, because %s is off.', $server, $this->dryRun ? 'is' : 'was', OptionName::html('Ask Connections to Rescan')),
        );
    }
}
