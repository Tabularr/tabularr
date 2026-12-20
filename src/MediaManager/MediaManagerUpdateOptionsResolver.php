<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;
use App\Library\Paths\TitlePathResolver;

/**
 * Resolves what Sonarr, Radarr and Lidarr can be asked about a set of paths, for the boxes of
 * the file dialogs and Edit Tracks: the rescan, the rename, the unmonitor and the removal.
 *
 * An answer is enabled only when every resolved title path maps to a supported connection, and
 * `names` then holds the connections. The rescan is the media manager half of Ask Connections
 * to Rescan, which `App\MediaServer\Notify\AskConnectionsOptionsResolver` joins.
 *
 * An unavailable answer carries a sentence. A disabled checkbox with a label and nothing
 * else is a dead end: the reader sees that the app will not tell the instance and has no way
 * to find out why. The cause is one of a small set, being nothing resolvable in the
 * selection, a path no instance owns, or an owner that is a product this option cannot
 * drive, and this resolver is the only place that knows which. `reason` is empty exactly
 * when `enabled` is true.
 *
 * @phpstan-type Answer = array{enabled: bool, label: string, reason: string, names: list<string>}
 * @phpstan-type Availability = array{products: list<string>, withoutFileNames: list<string>, names: list<string>, reason: string}
 */
final class MediaManagerUpdateOptionsResolver
{
    public function __construct(
        private readonly MediaManagerPathContexts $pathContexts,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly MediaManagerFileRenamers $fileRenamers,
    ) {}

    /**
     * @param list<string> $paths  file and/or folder paths to consider
     * @return Answer
     */
    public function resolve(array $paths): array
    {
        return self::rescanAnswer($this->availability($paths, requireFileChangeOptIn: true));
    }

    /**
     * The update answer and the Delete dialog's unmonitor answer from one pass over the
     * paths. Both need the connection's Scan Requests choice, so they differ only
     * in wording, and the Delete dialog can hold every directory of a library.
     *
     * @param list<string> $paths
     * @return array{update: Answer, unmonitor: Answer}
     */
    public function resolveUpdateAndUnmonitor(array $paths): array
    {
        $availability = $this->availability($paths, requireFileChangeOptIn: true);

        return [
            'update' => self::rescanAnswer($availability),
            'unmonitor' => self::answer($availability['products'], $availability, 'Unmonitor in', 'Unmonitor in Media Manager'),
        ];
    }

    /**
     * The rescan answer and the answer for renaming to the names the media manager suggests,
     * from one pass over the paths. The rename needs the rescan, so it needs the same switch.
     * A selection that only services suggesting no file names own cannot be renamed.
     *
     * @param list<string> $paths
     * @return array{update: Answer, rename: Answer}
     */
    public function resolveUpdateAndRename(array $paths): array
    {
        $availability = $this->availability($paths, requireFileChangeOptIn: true);
        $renamable = array_values(array_diff($availability['products'], $availability['withoutFileNames']));
        $rename = $availability['products'] !== [] && $renamable === []
            ? ['enabled' => false, 'label' => 'Rename in Media Managers', 'reason' => self::suggestNoFileNames($availability['withoutFileNames']), 'names' => []]
            : self::answer($renamable, $availability, 'Rename in', 'Rename in Media Managers');

        return [
            'update' => self::rescanAnswer($availability),
            'rename' => $rename,
        ];
    }

    /**
     * The same availability question, worded for {@see \App\Tasks\User\Manage\DeleteTitle}'s option
     * to also remove the title from Sonarr, Radarr or Lidarr.
     *
     * It is the same resolution rather than a parallel one, so the toggle is offered only
     * where the media manager's title removal acts. Lidarr joins this resolver because that
     * removal performs the measured album-level delete, and an artist root resolves to a loud
     * no-op rather than an artist-wide deletion.
     *
     * @param list<string> $paths
     * @return Answer
     */
    public function resolveRemoval(array $paths): array
    {
        $availability = $this->availability($paths, requireFileChangeOptIn: false);

        return self::answer($availability['products'], $availability, 'Remove from', 'Remove from Media Manager');
    }

    /**
     * The media manager half of Ask Connections to Rescan.
     *
     * @param Availability $availability
     * @return Answer
     */
    private static function rescanAnswer(array $availability): array
    {
        return [
            'enabled' => $availability['products'] !== [],
            'label'   => 'Ask Connections to Rescan',
            'reason'  => $availability['products'] === [] ? $availability['reason'] : '',
            'names'   => $availability['products'] === [] ? [] : $availability['names'],
        ];
    }

    /**
     * Words one availability answer for one option. An option that reaches one service names
     * it, and one that reaches several, or none, names the role.
     *
     * @param list<string> $products
     * @param Availability $availability
     * @return Answer
     */
    private static function answer(array $products, array $availability, string $verb, string $roleLabel): array
    {
        if ($products === []) {
            return ['enabled' => false, 'label' => $roleLabel, 'reason' => $availability['reason'], 'names' => []];
        }

        return [
            'enabled' => true,
            'label'   => count($products) === 1 ? $verb . ' ' . $products[0] : $roleLabel,
            'reason'  => '',
            'names'   => $availability['names'],
        ];
    }

    /**
     * Why a product's titles are not renamed: Lidarr suggests names too, but Tabularr renames
     * files only through Sonarr and Radarr.
     *
     * @param list<string> $products
     */
    private static function suggestNoFileNames(array $products): string
    {
        return 'Tabularr renames files through Sonarr and Radarr, not ' . implode(' or ', $products) . '.';
    }

    /**
     * The products the paths reach, or none and the reason why.
     *
     * @param list<string> $paths
     * @return Availability
     */
    private function availability(array $paths, bool $requireFileChangeOptIn): array
    {
        $unavailable = static fn(string $reason): array => ['products' => [], 'withoutFileNames' => [], 'names' => [], 'reason' => $reason];

        /** @var array<string, string> $uniquePaths */
        $uniquePaths = [];
        foreach ($paths as $path) {
            if ($path === '') {
                continue;
            }
            $titlePath = PathNormalizer::normalize($this->titlePathResolver->getTitlePath($path));
            $candidate = $titlePath !== '' ? $titlePath : $path;
            $uniquePaths[PathNormalizer::onDiskKey($candidate)] = $candidate;
        }

        /** @var array<string, true> $types */
        $types = [];
        /** @var array<string, true> $typesWithoutFileNames */
        $typesWithoutFileNames = [];
        /** @var array<string, true> $names */
        $names = [];
        $optedOut = '';
        foreach ($uniquePaths as $path) {
            $context = $this->pathContexts->contextFor($path);
            if ($context === null) {
                return $unavailable(
                    'No media manager connection has a root folder covering this selection.',
                );
            }
            if (ConnectionRole::forType($context->type) !== ConnectionRole::MediaManager) {
                return $unavailable(sprintf(
                    'The connection that owns this path is %s, which this option cannot drive.',
                    ConnectionTypeCatalog::label($context->type),
                ));
            }
            // Skipped rather than fatal. The adapter's rescan decides this per path, so
            // a selection spanning one opted-in instance and one opted-out still has work to
            // do, and the label below names only the products that will hear about it.
            if ($requireFileChangeOptIn && !$context->notifiesOnChanges) {
                if ($optedOut === '') {
                    $optedOut = self::describeConnection($context);
                }
                continue;
            }
            $types[$context->type] = true;
            $names[$context->displayName()] = true;
            if ($this->fileRenamers->forType($context->type) === null) {
                $typesWithoutFileNames[$context->type] = true;
            }
        }

        if ($types === [] && $optedOut !== '') {
            return $unavailable($optedOut . NameMark::fromStars(' has *Scan Requests* set to *Off* (') . NameMark::of(SettingsPath::Connections->value) . ').');
        }
        if ($types === []) {
            return $unavailable('This selection has no path to match against a media manager root folder.');
        }

        $products = [];
        $withoutFileNames = [];
        foreach (ConnectionRole::MediaManager->types() as $type) {
            if (isset($types[$type])) {
                $products[] = ConnectionTypeCatalog::label($type);
            }
            if (isset($typesWithoutFileNames[$type])) {
                $withoutFileNames[] = ConnectionTypeCatalog::label($type);
            }
        }

        return ['products' => $products, 'withoutFileNames' => $withoutFileNames, 'names' => array_map(strval(...), array_keys($names)), 'reason' => ''];
    }

    /**
     * Name one connection the way its card does, as `Sonarr (Main)`.
     *
     * An install with two Sonarr connections otherwise gets two identical sentences and the
     * reader has no way to tell which one to check. A connection saved without a name falls
     * back to the product alone.
     */
    private static function describeConnection(MediaManagerPathContext $context): string
    {
        $product = ConnectionTypeCatalog::label($context->type);
        $name = trim($context->connectionName);

        return $name !== '' ? $product . ' (' . $name . ')' : $product;
    }
}
