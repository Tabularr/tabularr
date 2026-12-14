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
 * Flags SQL that reads a title's release date as a column, such as `mtd.release_date`, outside
 * {@see \App\MetadataProvider\Support\ShownTitleIdentity}, which owns the date a person sees.
 *
 * A title's own date is empty while its only match is one TMDB or TheTVDB found by searching its
 * name, so a page, a filter, a sort, or a chart that reads the column shows a dash where the title
 * page shows the provider's date. Such a read goes through `ShownTitleIdentity::titleDateSql()` or
 * `dateSql()` instead, or through the media table's catalog, which reads it there.
 *
 * Some reads need the title's own date on purpose, because Bulk Rename, an NFO file, or the API must
 * never take an unconfirmed guess. Each such class is an {@see ALLOWED} entry with the reason, and
 * `TitleReleaseDateMustUseShownAuthorityRuleTest` checks that every entry still reads the column, so
 * the list never keeps a class that no longer needs it.
 *
 * Many tables have a `release_date` column, so the rule knows the title's by the table that holds it,
 * `media_title_details`: a read through the table's name, or through the alias
 * `TitleDetailFields::sideAlias()` gives a `media_titles` alias, such as `mtd` beside `mt` or `_smtd`
 * beside `_smt`, whether the alias is written out or interpolated as `"{$alias}d.release_date"`. A
 * read through another alias, such as the API's `d.release_date`, is not seen, because the same
 * spelling reads a media manager's or a provider's date elsewhere, and `TitleOwnYearReadersTest` pins
 * the work paths that read the title's own date. The schema and its migration steps define the column
 * and are not checked.
 *
 * @implements Rule<Node>
 */
final class TitleReleaseDateMustUseShownAuthorityRule implements Rule
{
    /** A read of the column through the details table's name or through a side alias, quoted or not. */
    private const string PATTERN = '/\b(?:"?media_title_details"?|[A-Za-z_][A-Za-z0-9_]*td)\."?release_date\b/';

    /**
     * The same reads as they stand in a class's source, which
     * `TitleReleaseDateMustUseShownAuthorityRuleTest` looks for in every {@see ALLOWED} class.
     */
    public const string SOURCE_PATTERN = '/(?:\b(?:media_title_details|[A-Za-z_][A-Za-z0-9_]*td)|\}d)\."?release_date\b/';

    /**
     * The classes that read the title's own release date on purpose, each with the reason.
     *
     * @var array<class-string, string>
     */
    public const array ALLOWED = [
        \App\Library\Rename\TemplateContextLoader::class => 'Bulk Rename writes the date into file names, which a guess must never reach.',
        \App\Library\Identity\MediaIdentityRepository::class => 'It reads the title\'s stored row, which the identity XML of a file shows as it is stored.',
    ];

    /**
     * @param array<string, string> $allowed     Class name to reason, {@see ALLOWED} unless a test gives its own.
     * @param string                $namespace   The namespace whose code is checked.
     * @param list<string>          $unchecked   Namespaces under it that define the column.
     * @param string                $authority   The class that owns the date a person sees.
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
                '%s reads the title\'s own release date, which is empty while only a search match knows it. '
                . 'Read the date a person sees through ShownTitleIdentity, or list the class in '
                . 'TitleReleaseDateMustUseShownAuthorityRule::ALLOWED with the reason it needs the title\'s own date.',
                $read,
            ))
                ->identifier('titleReleaseDate.skipsShownAuthority')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /**
     * The read of a title's release date that the string `$node` holds, as the message names it, or
     * null. An interpolated part stands as its variable, such as `{$alias}`.
     */
    private static function readOf(Node $node): ?string
    {
        if ($node instanceof String_) {
            $text = $node->value;
        } elseif ($node instanceof InterpolatedString) {
            $text = implode('', array_map(
                static fn(Node $part): string => match (true) {
                    $part instanceof InterpolatedStringPart => $part->value,
                    $part instanceof Variable && is_string($part->name) => '{$' . $part->name . '}',
                    default => '{…}',
                },
                $node->parts,
            ));
            if (preg_match('/\{[^{}]*\}d\."?release_date\b/u', $text, $match) === 1) {
                return $match[0];
            }
        } else {
            return null;
        }

        return preg_match(self::PATTERN, $text, $match) === 1 ? $match[0] : null;
    }
}
