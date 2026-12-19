<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataCount;
use App\Connections\Registry\ConnectionDataKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * Says what deleting a connection or clearing its data deletes, with counts, and what stays, for
 * the two confirm dialogs.
 */
final readonly class ConnectionDataText
{
    private const array CREDITS = [[ConnectionDataKind::Credits, 'cast and crew credit', 'cast and crew credits']];
    private const array ALTERNATE_TITLES = [[ConnectionDataKind::AlternateTitles, 'alternate title', 'alternate titles']];
    private const array NAMES = [
        [ConnectionDataKind::Tags, 'tag', 'tags'],
        [ConnectionDataKind::CustomFormats, 'custom format', 'custom formats'],
        [ConnectionDataKind::AutoTaggingRules, 'auto tagging rule', 'auto tagging rules'],
        [ConnectionDataKind::Labels, 'label', 'labels'],
        [ConnectionDataKind::Collections, 'collection', 'collections'],
    ];

    /** @var array<string, int> */
    private array $counts;

    private string $service;
    private ?ConnectionRole $role;
    private ?MediaKind $kind;

    /** @param list<ConnectionDataCount> $counts */
    public function __construct(private Connection $connection, array $counts)
    {
        $totals = [];
        foreach ($counts as $count) {
            $totals[$count->kind->name] = ($totals[$count->kind->name] ?? 0) + $count->count;
        }
        $this->counts = $totals;
        $this->service = ConnectionTypeCatalog::label($connection->type);
        $this->role = ConnectionRole::forType($connection->type);
        $this->kind = ConnectionTypes::find($connection->type)?->libraryKind;
    }

    /**
     * What a deletion deletes, one phrase per line of the dialog's list.
     *
     * @return list<string>
     */
    public function deleted(): array
    {
        $lines = [
            ConnectionTypeCatalog::fixedBaseUrl($this->connection->type) === null
                ? 'Its address, port, API key, and web URL'
                : 'Its API key',
            ...$this->cleared(),
        ];
        if ($this->role === ConnectionRole::MediaManager || $this->role === ConnectionRole::MediaServer) {
            $lines[] = 'The links that open a title in ' . $this->service;
        }

        return $lines;
    }

    /**
     * What Clear Data deletes, one phrase per line of the dialog's list.
     *
     * @return list<string>
     */
    public function cleared(): array
    {
        $lines = [];
        $details = $this->details();
        if ($details !== '') {
            $lines = [
                'The details ' . $this->service . ' supplied for ' . $details,
                'Names, dates, ratings, and IDs that only ' . $this->service . ' supplied',
            ];
        }
        $credits = $this->counted(self::CREDITS);
        if ($credits !== '') {
            $lines[] = $credits;
        }
        $names = $this->counted(self::NAMES);
        if ($names !== '') {
            $lines[] = 'The list of its ' . $names;
        }
        $alternate = $this->counted(self::ALTERNATE_TITLES);
        if ($alternate !== '') {
            $lines[] = $alternate;
        }

        return $lines;
    }

    /** What a deletion leaves, in sentences. */
    public function staysAfterDeletion(): string
    {
        return $this->service . ' itself is not changed. ' . $this->stays() . $this->space();
    }

    /** What Clear Data leaves, in sentences. */
    public function staysAfterClear(): string
    {
        $kept = match ($this->role) {
            ConnectionRole::MediaManager, ConnectionRole::MediaServer => 'The connection stays, with its settings and library paths. ',
            default => 'The connection stays, with its settings. ',
        };
        $next = $this->connection->enabled
            ? 'The next scan reads ' . $this->service . ' again. '
            : 'Nothing is read again while the connection is disabled. ';

        return $kept . $next . $this->stays() . $this->space();
    }

    /** What the connection supplied details for, as in "2 series, 30 episodes, and 28 files", or empty when it holds nothing. */
    public function details(): string
    {
        return $this->counted($this->detailNouns());
    }

    /** Everything counted, as in "2 series, 28 files, 4 tags, and 310 cast and crew credits", or empty when it holds nothing. */
    public function holds(): string
    {
        return $this->counted([...$this->detailNouns(), ...self::ALTERNATE_TITLES, ...self::NAMES, ...self::CREDITS]);
    }

    /** @return list<array{ConnectionDataKind, string, string}> */
    private function detailNouns(): array
    {
        $titles = $this->kind === null
            ? ['title', 'titles']
            : [strtolower($this->kind->titleLabel()), strtolower($this->kind->titlePluralLabel())];
        $member = $this->kind?->memberTerm() ?? ($this->role === ConnectionRole::MetadataProvider ? 'episode' : null);
        $episodes = $member === null ? ['episode or track', 'episodes and tracks'] : [strtolower($member), strtolower($member) . 's'];

        return [
            [ConnectionDataKind::Titles, ...$titles],
            [ConnectionDataKind::Episodes, ...$episodes],
            [ConnectionDataKind::Files, 'file', 'files'],
        ];
    }

    private function stays(): string
    {
        $kept = 'Your files and titles stay, with everything another source supplied.';

        return match ($this->role) {
            ConnectionRole::MediaManager => $kept . NameMark::fromStars(' Tags, tag sync settings, and what a restore from *Trash* monitors again stay too.'),
            ConnectionRole::MediaServer => (ConnectionTypes::find($this->connection->type)->writesCast ?? false) ? $kept . ' Tags and tag sync settings stay too.' : $kept,
            ConnectionRole::MetadataProvider => $kept . ' The matches you confirmed stay too.',
            ConnectionRole::SubtitleManager => NameMark::fromStars('Your files stay, the subtitles it downloaded included, and the *New Subtitles* page keeps its rows without the provider and the score of each subtitle.'),
            default => 'Your files stay, the ones it encoded included.',
        };
    }

    private function space(): string
    {
        return $this->cleared() === []
            ? ''
            : NameMark::fromStars(' A task deletes it in the background. The freed space returns to the disk after *Optimize*, in ') . NameMark::of(SettingsPath::Database->value) . '.';
    }

    /** @param list<array{ConnectionDataKind, string, string}> $nouns */
    private function counted(array $nouns): string
    {
        $parts = [];
        foreach ($nouns as [$kind, $singular, $plural]) {
            $count = $this->counts[$kind->name] ?? 0;
            if ($count > 0) {
                $parts[] = CountFormatter::withNoun($count, $singular, $plural);
            }
        }

        return ListWords::joined($parts);
    }
}
