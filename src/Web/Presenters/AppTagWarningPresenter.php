<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\RemoteTagRole;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Web\Query\AppTagWarningQuery;
use App\Web\Query\AppTagWarningSource;

/** Builds plain warning lines for a staged app tag change from stored catalog data. */
final readonly class AppTagWarningPresenter
{
    public function __construct(private AppTagWarningQuery $query) {}

    /**
     * Every tag's warning sources on one connection, keyed by the tag's remote id, for lines().
     * The title tag editor reads its whole catalog at once this way.
     *
     * @return Result<array<array-key, list<AppTagWarningSource>>>
     */
    public function forConnection(TagSyncConnection $connection): Result
    {
        return $this->query->forConnection($connection->connectionId);
    }

    /**
     * The warning lines for adding or removing one tag, from its sources in forConnection().
     *
     * @param list<AppTagWarningSource> $tagSources
     * @return list<string>
     */
    public function lines(TagSyncConnection $connection, array $tagSources, RemoteTagOperation $operation): array
    {
        $byRole = [];
        foreach ($tagSources as $source) {
            $byRole[$source->role->value][] = $source;
        }
        $lines = [];
        foreach (RemoteTagRole::cases() as $role) {
            $sources = $byRole[$role->value] ?? [];
            if ($sources === []) {
                continue;
            }
            if ($role === RemoteTagRole::AutoTagRule) {
                $lines = [...$lines, ...$this->rules($connection, $sources, $operation)];
                continue;
            }
            $lines[] = $connection->name . ' uses this tag for ' . self::settings($role, $sources) . '.';
        }

        return $lines;
    }

    /**
     * @param list<AppTagWarningSource> $sources
     * @return list<string>
     */
    private function rules(TagSyncConnection $connection, array $sources, RemoteTagOperation $operation): array
    {
        $descriptor = ConnectionTypes::find($connection->type);
        $kind = $descriptor?->libraryKind;
        $subject = self::subject($connection->type);
        $refresh = $descriptor?->autoTagRulesOnWrite === false ? ' at ' . $connection->name . "'s next refresh" : '';
        $lines = [];
        $unnamed = 0;
        foreach ($sources as $rule) {
            if ($rule->name === '') {
                $unnamed++;
                continue;
            }
            if ($operation === RemoteTagOperation::Add) {
                if ($rule->removeAutomatically) {
                    $lines[] = sprintf('Rule %s removes this tag%s if it does not match this %s.', $rule->name, $refresh, $subject);
                }
                continue;
            }
            $lines[] = $rule->removeAutomatically
                ? sprintf('Rule %s adds this tag back%s while it matches this %s.', $rule->name, $refresh, $subject)
                : sprintf('Rule %s adds this tag to %s it matches%s.', $rule->name, $kind === MediaKind::Series ? $subject : $subject . 's', $refresh);
        }
        if ($unnamed > 0) {
            $lines[] = $connection->name . ' uses this tag for ' . CountFormatter::withNoun($unnamed, 'auto tagging rule', 'auto tagging rules') . '.';
        }

        return $lines;
    }

    /** What one title is called in an app of this type, such as series or artist. */
    public static function subject(string $type): string
    {
        return match (ConnectionTypes::find($type)?->libraryKind) {
            MediaKind::Movie => 'movie',
            MediaKind::Series => 'series',
            MediaKind::Music => 'artist',
            default => 'title',
        };
    }

    /** @param list<AppTagWarningSource> $sources */
    private static function settings(RemoteTagRole $role, array $sources): string
    {
        [$singular, $plural] = match ($role) {
            RemoteTagRole::ReleaseProfile => ['release profile', 'release profiles'],
            RemoteTagRole::DelayProfile => ['delay profile', 'delay profiles'],
            RemoteTagRole::Indexer => ['indexer', 'indexers'],
            RemoteTagRole::DownloadClient => ['download client', 'download clients'],
            RemoteTagRole::Notification => ['connection', 'connections'],
            RemoteTagRole::ImportList => ['import list', 'import lists'],
            RemoteTagRole::AutoTagRule => ['auto tagging rule', 'auto tagging rules'],
        };
        $names = [];
        $unnamed = 0;
        foreach ($sources as $source) {
            if ($source->name === '' || $role === RemoteTagRole::DelayProfile) {
                $unnamed++;
                continue;
            }
            $names[] = $source->name;
        }
        if ($names === []) {
            return CountFormatter::withNoun($unnamed, $singular, $plural);
        }
        if ($unnamed > 0) {
            $names[] = CountFormatter::withNoun($unnamed, 'other', 'others');
        }
        $noun = CountFormatter::noun(count($sources), $singular, $plural);

        return $noun . ' ' . ListWords::joined($names);
    }
}
