<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Utils\PathNormalizer;
use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Keeps the address of a title's image in the one class that chooses where it comes from. See
 * CODING_STANDARDS.md "Title artwork addresses".
 *
 * `TitleArtworkUrls` reads every source of a title and decides whether its poster, banner, or
 * fanart, its season's poster, or its episode's still comes from Plex, Sonarr, Radarr, Jellyfin, or
 * Emby, from a metadata provider, or from nowhere. A page that wrote the address itself asked the
 * media sources alone and showed a broken poster for every title only TMDB held one for. So in the
 * source folder, a name of `ArtworkProxyUrlBuilder`, which writes the addresses, a string that
 * holds the artwork route's path, and a concatenation whose written parts together write a title's
 * artwork address, such as `'/media/' . $id . '/' . 'artwork'`, are refused outside the authority,
 * the builder itself, and the route's controller and registration.
 *
 * @implements Rule<Node>
 */
final class TitleArtworkAddressMustUseAuthorityRule implements Rule
{
    /** The artwork route's path segment, which a TheTVDB host name such as `artworks.thetvdb.com` does not match. */
    private const string ROUTE_PATTERN = '#/artwork\b#';

    /**
     * A title's artwork address read from a concatenation's written parts, with each part that is
     * not written out standing for the title's id. It names `/media/` too, so a path that ends in a
     * folder called `artwork`, such as the image cache's, is not taken for the route.
     */
    private const string PIECED_ROUTE_PATTERN = '#/media/.*/artwork\b#s';

    /**
     * @param list<string> $directories The folders, relative to the repository root, the rule applies in.
     * @param string $builder The class that writes the addresses.
     * @param list<string> $allowedFiles The files, relative to the repository root, that may build an address.
     */
    public function __construct(
        private readonly array $directories = [SourceTree::DIRECTORY],
        private readonly string $builder = 'App\Web\Services\ArtworkProxyUrlBuilder',
        private readonly array $allowedFiles = [
            'src/Web/Services/TitleArtworkUrls.php',
            'src/Web/Services/ArtworkProxyUrlBuilder.php',
            'src/Web/Controllers/MediaArtworkController.php',
            'src/Web/Routing/ArtworkAndHealthRoutes.php',
            // It words the Events row of a slow artwork request, and builds no address.
            'src/Web/Runtime/SlowRequestNames.php',
        ],
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $what = match (true) {
            $node instanceof Name => ltrim($node->toString(), '\\') === $this->builder ? 'uses ' . $this->shortName() : null,
            $node instanceof String_ => preg_match(self::ROUTE_PATTERN, $node->value) === 1 ? 'writes the artwork route' : null,
            $node instanceof InterpolatedString => self::writesTheRoute($node) ? 'writes the artwork route' : null,
            $node instanceof Concat => self::writesTheRouteInPieces($node) ? 'writes the artwork route' : null,
            default => null,
        };
        if ($what === null || !$this->inScope($scope->getFile())) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'This %s, so it builds the address of a title\'s image outside TitleArtworkUrls. Ask TitleArtworkUrls for the address, '
                . 'because it chooses whether the image comes from a media server, a media manager, or a metadata provider. '
                . 'See CODING_STANDARDS.md "Title artwork addresses".',
                $what,
            ))
                ->identifier('artwork.addressOutsideAuthority')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    private static function writesTheRoute(InterpolatedString $string): bool
    {
        foreach ($string->parts as $part) {
            if ($part instanceof InterpolatedStringPart && preg_match(self::ROUTE_PATTERN, $part->value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a concatenation writes the route across its parts. Only the first concatenation of a
     * chain that writes it is reported, so a chain gets one error, and a chain whose route is
     * written whole in one of its strings is left to that string's own error.
     */
    private static function writesTheRouteInPieces(Concat $concat): bool
    {
        $parts = self::parts($concat);
        foreach ($parts as $part) {
            if ($part !== null && preg_match(self::ROUTE_PATTERN, $part) === 1) {
                return false;
            }
        }
        if (preg_match(self::PIECED_ROUTE_PATTERN, self::joined($parts)) !== 1) {
            return false;
        }

        return !$concat->left instanceof Concat || preg_match(self::PIECED_ROUTE_PATTERN, self::joined(self::parts($concat->left))) !== 1;
    }

    /**
     * The parts of a concatenation from left to right: each written string, and null for each part
     * that is not written out.
     *
     * @return list<string|null>
     */
    private static function parts(Node $node): array
    {
        return match (true) {
            $node instanceof Concat => [...self::parts($node->left), ...self::parts($node->right)],
            $node instanceof String_ => [$node->value],
            $node instanceof InterpolatedString => array_values(array_map(static fn(Node $part): ?string => $part instanceof InterpolatedStringPart ? $part->value : null, $node->parts)),
            default => [null],
        };
    }

    /** @param list<string|null> $parts */
    private static function joined(array $parts): string
    {
        return implode('', array_map(static fn(?string $part): string => $part ?? "\0", $parts));
    }

    private function shortName(): string
    {
        $parts = explode('\\', $this->builder);

        return end($parts);
    }

    private function inScope(string $file): bool
    {
        $root = SourceTree::repositoryRoot();
        $relative = substr(PathNormalizer::normalize($file), strlen($root) + 1);
        if (in_array($relative, $this->allowedFiles, true)) {
            return false;
        }
        foreach ($this->directories as $directory) {
            if (SourceTree::pathBelow($file, $directory) !== null) {
                return true;
            }
        }

        return false;
    }
}
