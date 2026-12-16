<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags SQL that reads a title's year as a column, such as `mt.release_year`, outside
 * {@see \App\MetadataProvider\Support\ShownTitleIdentity}, which owns the year a person sees.
 *
 * A title's own year is empty while its only match is one TMDB or TheTVDB found by searching its
 * name, so a page, a filter, a sort, a chart, or a search that reads the column shows a dash where
 * the title page shows the provider's year. Such a read goes through
 * `ShownTitleIdentity::titleYearSql()` or `yearSql()` instead.
 *
 * Some reads need the title's own year on purpose, because a rename, a `.plexmatch` file, a match,
 * or the API must never take an unconfirmed guess. Each such class is an {@see ALLOWED} entry with
 * the reason, and `TitleYearMustUseShownAuthorityRuleTest` checks that every entry still reads the
 * column, so the list never keeps a class that no longer needs it.
 *
 * Only `media_titles` has a `release_year` column, so any string that reads `<alias>.release_year`
 * reads a title's year, and so does one whose alias is a variable, interpolated as
 * `"{$alias}.release_year"` or joined on as `$alias . '.release_year'`. The authority builds its
 * own read that way, so it is the one class such a string is never reported in. A read that names
 * the column without an alias, such as `SELECT release_year FROM media_titles`, is not seen, and
 * `TitleOwnYearReadersTest` pins the work paths that read it that way. The schema and its
 * migration steps define the column and are not checked.
 *
 * @implements Rule<Node>
 */
final class TitleYearMustUseShownAuthorityRule implements Rule
{
    /**
     * A column read of the title's year through a table alias, quoted or not. `title.release_year`
     * is the media table's key of the Year column, not SQL, so the alias `title` is not one.
     */
    private const string PATTERN = '/\b(?!title\.)[A-Za-z_][A-Za-z0-9_]*\."?release_year\b/';

    /**
     * A string that starts with the column after a dot, such as `'.release_year'`, which a
     * variable alias joined in front of it turns into a read of the title's year.
     */
    private const string JOINED_PATTERN = '/^\."?release_year\b/';

    /**
     * The same reads as they stand in a class's source, a literal alias or an interpolated one,
     * which `TitleYearMustUseShownAuthorityRuleTest` looks for in every {@see ALLOWED} class.
     */
    public const string SOURCE_PATTERN = '/(?:\b(?!title\.)[A-Za-z_][A-Za-z0-9_]*|\})\."?release_year\b/';

    /**
     * The classes that read the title's own year on purpose, each with the reason.
     *
     * @var array<class-string, string>
     */
    public const array ALLOWED = [
        \App\Library\Rename\TemplateContextLoader::class => 'Bulk Rename writes the year into file names, which a guess must never reach.',
        \App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository::class => 'Shorten the Title Folder finds the year in a folder name by it and sends the cut name to Sonarr or Radarr, which a guess must never decide.',
        \App\MediaServer\Plexmatch\PlexmatchSeriesRepository::class => 'A .plexmatch file tells Plex the year, which a guess must never reach.',
        \App\MediaServer\Repositories\MediaServerItemCopyRepository::class => 'It pairs two titles by their own identity, which a guess must never decide.',
        \App\Web\Api\V1\Queries\TitleRecord::class => 'The API gives a script the title\'s own year, which the script may write elsewhere.',
        \App\Web\Api\V1\Queries\TitleQuery::class => 'The API sorts by the title\'s own year, which TitleRecord gives.',
        \App\MetadataProvider\Repositories\MetadataProviderMatchRepository::class => 'The matcher searches by the title\'s own year, and the provider\'s would answer itself.',
        \App\MetadataProvider\Calibration\CalibrationTitleRepository::class => 'Matcher calibration measures the matcher, which reads the title\'s own year.',
        \App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository::class => 'Title Matching shows the title a person confirms a match for, beside the provider\'s answer.',
        \App\Web\Repositories\CompareProvidersRepository::class => 'Compare Providers sets the title\'s own year beside each provider\'s.',
        \App\Web\Repositories\MetadataChoiceTitleRepository::class => 'A metadata choice names the title a person chose for, by its own year.',
        \App\MediaServer\EpisodeOrders\OrderTargetRepository::class => 'Episode Matching names a series by its own year beside the server\'s.',
        \App\MetadataProvider\EpisodeOrders\EpisodeOrderGrouping::class => 'Episode Matching groups series by their own year.',
        \App\Library\EpisodeGuard\ShownEpisodeRepository::class => 'The episode guard names a series by its own year beside the server\'s.',
        \App\Core\Database\TitleSearch::class => 'The searches of Metadata Matches and Episode Matching find a title by the year those pages show, its own.',
        \App\Library\History\LibraryHistoryRepository::class => 'Its rows feed Add to Media Manager, List Library Files, and the library list export, which keep the title\'s own year.',
    ];

    /**
     * @param array<string, string> $allowed     Class name to reason, {@see ALLOWED} unless a test gives its own.
     * @param string                $namespace   The namespace whose code is checked.
     * @param list<string>          $unchecked   Namespaces under it that define the column.
     * @param string                $authority   The class that owns the year a person sees.
     */
    public function __construct(
        private readonly array $allowed = self::ALLOWED,
        private readonly string $namespace = 'App\\',
        private readonly array $unchecked = ['App\\Core\\Database\\Migration\\', 'App\\Core\\Database\\Schema\\'],
        private readonly string $authority = \App\MetadataProvider\Support\ShownTitleIdentity::class,
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $read = self::readOf($node);
        if ($read === null) {
            return [];
        }
        $namespace = ($scope->getNamespace() ?? '') . '\\';
        if (!str_starts_with($namespace, $this->namespace)) {
            return [];
        }
        foreach ($this->unchecked as $unchecked) {
            if (str_starts_with($namespace, $unchecked)) {
                return [];
            }
        }
        $class = $scope->getClassReflection()?->getName();
        if ($class !== null && ($class === $this->authority || isset($this->allowed[$class]))) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                '%s reads the title\'s own year, which is empty while only a search match knows it. '
                . 'Read the year a person sees through ShownTitleIdentity, or list the class in '
                . 'TitleYearMustUseShownAuthorityRule::ALLOWED with the reason it needs the title\'s own year.',
                $read,
            ))
                ->identifier('titleYear.skipsShownAuthority')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /**
     * The read of a title's year that the string `$node` holds, as the message names it, or null.
     * An interpolated part stands as its variable, such as `{$alias}`, and a string that starts with
     * the column after a dot names its joined alias `<alias>`.
     */
    private static function readOf(Node $node): ?string
    {
        if ($node instanceof String_) {
            if (preg_match(self::PATTERN, $node->value, $match) === 1) {
                return $match[0];
            }

            return preg_match(self::JOINED_PATTERN, $node->value, $match) === 1 ? '<alias>' . $match[0] : null;
        }
        if (!$node instanceof InterpolatedString) {
            return null;
        }
        $text = implode('', array_map(
            static fn(Node $part): string => match (true) {
                $part instanceof InterpolatedStringPart => $part->value,
                $part instanceof Variable && is_string($part->name) => '{$' . $part->name . '}',
                default => '{…}',
            },
            $node->parts,
        ));

        return preg_match(self::PATTERN, $text, $match) === 1 || preg_match('/\{[^{}]*\}\."?release_year\b/u', $text, $match) === 1
            ? $match[0]
            : null;
    }
}
