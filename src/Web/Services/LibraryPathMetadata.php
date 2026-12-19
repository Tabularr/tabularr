<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\MetadataProvider\Models\EpisodeOrder;
use App\Web\Presenters\LibraryPathMetadataPanel;
use App\Web\Presenters\MetadataChoicesChanges;
use App\Web\Presenters\MetadataSourceName;
use App\Web\Presenters\ViewEscape;
use App\Web\Repositories\MetadataChoiceTitleRepository;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;

/**
 * The Metadata fields of the path dialog: what they show, what a save would change, and what a save
 * does once it is stored.
 *
 * A save merges every title in the background, as a change of Metadata Priority does, and owes each
 * provider the titles its answer is no longer right for, which the provider's owed pass then fetches.
 * See docs/METADATA_SOURCES.md "Choices for a library path".
 */
readonly class LibraryPathMetadata
{
    public function __construct(
        private LibraryRegistry $libraries,
        private LibraryPathMetadataFields $fields,
        private LibraryPathMetadataPlans $plans,
        private MetadataChoiceTitleRepository $rows,
        private ProviderLocaleCatalog $locales,
        private OwedProviderFetches $owed,
        private CachedTitleArtwork $artwork,
        private RebuildTitleMetadataTaskLauncher $merge,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The fields a request posts, by stored key. A key it does not post is absent.
     *
     * @param array<array-key, mixed> $body
     * @return Result<array<string, string|bool|null>>
     */
    public function posted(array $body): Result
    {
        $posted = [];
        foreach (LibraryPathMetadataFields::KEYS as $key) {
            if (array_key_exists($key, $body)) {
                $posted[$key] = trim(Cast::toString($body[$key]));
            }
        }
        $source = $posted['metadata_source'] ?? '';
        $order = $posted['episode_order'] ?? '';
        $language = $posted['provider_language'] ?? '';
        $country = $posted['certification_country'] ?? '';
        $original = $posted['use_original_title'] ?? '';
        if (($source !== '' && MetadataSource::tryFrom($source) === null)
            || ($order !== '' && !in_array($order, SettingsRegistry::LIBRARY_EPISODE_ORDERS, true))
            || ($language !== '' && !$this->locales->isLanguage($language))
            || ($country !== '' && !$this->locales->isCountry($country))
            || !in_array($original, ['', MetadataChoiceFields::YES, MetadataChoiceFields::NO], true)) {
            return Result::invalidArgumentFailure('Choose a value from the list.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        if (isset($posted['use_original_title'])) {
            $posted['use_original_title'] = $original === '' ? null : $original === MetadataChoiceFields::YES;
        }

        return Result::successWithArray($posted, 'Fields read.', LogLevel::Debug);
    }

    /**
     * The path a dialog's fields describe, for what the panel says before a save.
     *
     * @param array<array-key, mixed> $body
     * @return Result<LibraryPath>
     */
    public function described(array $body): Result
    {
        $posted = $this->posted($body);
        if ($posted->isFailure()) {
            return $posted;
        }
        $fields = $posted->getValue();
        $path = new LibraryPath(
            PathNormalizer::normalize(Cast::toString($body['path'] ?? '')),
            Cast::toString($body['media_type'] ?? MediaKind::UNKNOWN_PATH_TYPE),
            1,
            null,
            false,
            episodeOrder: Cast::toString($fields['episode_order'] ?? ''),
            readNfo: (bool) ($body['read_nfo'] ?? false),
            metadataSource: Cast::toString($fields['metadata_source'] ?? ''),
            providerLanguage: Cast::toString($fields['provider_language'] ?? ''),
            certificationCountry: Cast::toString($fields['certification_country'] ?? ''),
            useOriginalTitle: isset($fields['use_original_title']) ? (bool) $fields['use_original_title'] : null,
        );

        return Result::successWithObject($path, 'Path read.', LogLevel::Debug);
    }

    /** The library path stored under a folder, or null for one that is new. */
    public function stored(string $folder): ?LibraryPath
    {
        $folder = PathNormalizer::normalize($folder);
        $path = $folder === '' ? null : $this->libraries->findLibraryPathForPath($folder);

        return $path !== null && PathNormalizer::equalsOnDisk($path->path, $folder) ? $path : null;
    }

    /** @return Result<LibraryPathMetadataPanel> */
    public function panel(?LibraryPath $before, LibraryPath $after): Result
    {
        $changes = $this->changes($before, $after);
        if ($changes->isFailure()) {
            return $changes;
        }

        return Result::successWithObject(new LibraryPathMetadataPanel(
            $this->fields->of($after),
            LibraryPathMetadataFields::KEYS,
            $after->kind() !== null ? $after->readNfo : null,
            $changes->getValue(),
        ), 'Path fields read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The Metadata fields of several selected paths, with the values the person chose in place of what the
     * paths hold. A field the paths do not share shows Differs by path, and NFO Files shows only when
     * every path has a media type.
     *
     * @param non-empty-list<LibraryPath> $paths
     * @param array<string, string> $chosen The fields the person changed, as the form posts them.
     * @return Result<LibraryPathMetadataPanel>
     */
    public function severalPanel(array $paths, array $chosen): Result
    {
        $after = $this->chosenOn($paths, $chosen);
        if ($after->isFailure()) {
            return $after;
        }
        $before = $paths;
        /** @var non-empty-list<LibraryPath> $paths */
        $paths = $after->getValue();
        $readsNfo = null;
        $nfoDiffers = null;
        if (!array_any($paths, static fn(LibraryPath $path): bool => $path->kind() === null)) {
            $reading = count(array_filter($paths, static fn(LibraryPath $path): bool => $path->readNfo));
            $readsNfo = $reading === count($paths);
            if ($reading > 0 && $reading < count($paths)) {
                $nfoDiffers = 'Differs by path: ' . $reading . ' of the ' . count($paths) . ' selected paths '
                    . ($reading === 1 ? 'reads its' : 'read their') . ' NFO files. Checking or clearing the box sets every selected path the same.';
            }
        }

        return Result::successWithObject(new LibraryPathMetadataPanel(
            $this->fields->several($paths),
            LibraryPathMetadataFields::KEYS,
            $readsNfo,
            $this->severalChanges($before, $paths),
            true,
            $nfoDiffers,
        ), 'Fields of several paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the dialog's Metadata row says of several selected paths: what they all have, or Differs by path.
     *
     * @param non-empty-list<LibraryPath> $paths
     * @param array<string, string> $chosen
     */
    public function severalSummary(array $paths, array $chosen): string
    {
        $after = $this->chosenOn($paths, $chosen);
        $said = array_values(array_unique(array_map($this->summary(...), $after->isSuccess() ? $after->getValue() : $paths)));

        return count($said) === 1 ? $said[0] : 'Differs by path';
    }

    /**
     * What the Metadata fields of several paths say under each field once a field is changed. The lines of
     * what a save changes are those of one path, so several paths have none.
     *
     * @param non-empty-list<LibraryPath> $paths
     * @param array<string, string> $chosen
     * @return Result<MetadataChoicesChanges>
     */
    public function severalLines(array $paths, array $chosen): Result
    {
        $after = $this->chosenOn($paths, $chosen);

        return $after->isFailure() ? $after : Result::successWithObject($this->severalChanges($paths, $after->getValue()), 'Lines read.', LogLevel::Debug);
    }

    /**
     * The lines under each field of several paths, and the warning that titles change in the background
     * once a chosen value changes the metadata of at least one selected path, as the dialog of one path
     * warns only once a field changes. NFO Files, Access, and Monitoring change no title's fields.
     *
     * @param non-empty-list<LibraryPath> $before The paths as they are stored.
     * @param non-empty-list<LibraryPath> $after The same paths with the values the person chose.
     */
    private function severalChanges(array $before, array $after): MetadataChoicesChanges
    {
        $changed = array_any(
            array_keys($after),
            static fn(int $index): bool => self::metadataDiffers($before[$index] ?? $after[$index], $after[$index]),
        );

        return new MetadataChoicesChanges(
            [],
            $changed ? ['Titles under each changed path change in the background after the save, as they do when one path is saved.'] : [],
            array_column($this->fields->several($after), 'line', 'part'),
        );
    }

    /** Whether a chosen value changes what a path's titles take: a source, a language, a country, an original title, or an episode order. */
    private static function metadataDiffers(LibraryPath $before, LibraryPath $after): bool
    {
        return LibraryPathChoices::of($before)->key() !== LibraryPathChoices::of($after)->key() || $before->episodeOrder !== $after->episodeOrder;
    }

    /**
     * The paths with the values the person chose. A value the posted fields refuse fails the whole.
     *
     * @param non-empty-list<LibraryPath> $paths
     * @param array<string, string> $chosen
     * @return Result<non-empty-list<LibraryPath>>
     */
    private function chosenOn(array $paths, array $chosen): Result
    {
        $posted = $this->posted($chosen);
        if ($posted->isFailure()) {
            return $posted;
        }
        $fields = $posted->getValue();
        $after = array_map(static fn(LibraryPath $path): LibraryPath => new LibraryPath(
            $path->path,
            $path->mediaType,
            $path->titleDepth,
            $path->connectionId,
            $path->inotifyEnabled,
            $path->mediaServers,
            $path->episodeNotations,
            $path->readOnly,
            $path->titleFolderExceptions,
            episodeOrder: Cast::toString($fields['episode_order'] ?? $path->episodeOrder),
            readNfo: array_key_exists('read_nfo', $chosen) ? $chosen['read_nfo'] !== '' : $path->readNfo,
            metadataSource: Cast::toString($fields['metadata_source'] ?? $path->metadataSource),
            providerLanguage: Cast::toString($fields['provider_language'] ?? $path->providerLanguage),
            certificationCountry: Cast::toString($fields['certification_country'] ?? $path->certificationCountry),
            useOriginalTitle: array_key_exists('use_original_title', $fields) ? (is_bool($fields['use_original_title']) ? $fields['use_original_title'] : null) : $path->useOriginalTitle,
        ), $paths);

        return Result::successWithArray($after, 'Chosen values applied.', LogLevel::Debug);
    }

    /** What the dialog's row says the path has. */
    public function summary(LibraryPath $path): string
    {
        return $this->fields->summary($path);
    }

    /**
     * What saving the fields would change. It says nothing where no title would.
     *
     * @return Result<MetadataChoicesChanges>
     */
    public function changes(?LibraryPath $before, LibraryPath $after): Result
    {
        $planned = $this->plans->of($before, $after);
        if ($planned->isFailure()) {
            return $planned;
        }
        $plan = $planned->getValue();
        $lines = [];
        $warnings = [];
        if ($plan->due !== []) {
            $count = $plan->dueTitles();
            $requests = array_sum(array_column($plan->due, 'requests'));
            $lines[] = self::bold(CountFormatter::withNoun($count, 'title', 'titles')) . ($count === 1 ? ' asks ' : ' ask ') . self::names(array_keys($plan->due))
                . ' again, about ' . self::bold(CountFormatter::withNoun($requests, 'request', 'requests')) . ' and ' . MetadataChoiceRequests::duration($requests) . '.';
        }
        $source = LibraryPathChoices::of($after)->firstSource;
        if ($plan->firstMoved !== [] && $source !== null) {
            $held = $this->rows->countHeldBy($source, $plan->firstMoved);
            if ($held->isFailure()) {
                return $held;
            }
            $count = count($plan->firstMoved);
            $name = MetadataSourceName::of($source->value, $after->kind());
            $lines[] = self::bold(CountFormatter::withNoun($count, 'title', 'titles')) . ($count === 1 ? ' gets ' : ' get ') . ViewEscape::escape($name)
                . ' as ' . ($count === 1 ? 'its' : 'their') . ' first source.';
            $without = $count - $held->getValue();
            if ($without > 0) {
                $warnings[] = MetadataChoicePreview::lacking($source, $without, $after->kind());
            }
        } elseif ($plan->firstMoved !== []) {
            $lines[] = self::bold(CountFormatter::withNoun(count($plan->firstMoved), 'title', 'titles')) . (count($plan->firstMoved) === 1 ? ' follows' : ' follow') . NameMark::fromStars(' *Metadata Priority* again.');
        }
        if ($plan->originalTitle !== []) {
            $without = $this->rows->countWithoutOriginalTitle($plan->originalTitle);
            if ($without->isFailure()) {
                return $without;
            }
            array_push($lines, ...MetadataChoicePreview::originalTitleLines(count($plan->originalTitle), $without->getValue()));
        }
        if ($plan->ordered > 0) {
            $lines[] = self::bold(CountFormatter::withNoun($plan->ordered, 'series', 'series')) . ($plan->ordered === 1 ? ' is' : ' are') . ' numbered in '
                . ViewEscape::escape((EpisodeOrder::tryFrom($after->episodeOrder) ?? EpisodeOrder::Aired)->label()) . '.';
        }
        foreach ($plan->parts as $part) {
            $kept = $plan->kept[$part->value] ?? 0;
            if ($kept > 0) {
                $lines[] = self::keptLine($part, $kept);
            }
        }
        if ($plan->changed !== [] || $plan->due !== []) {
            $warnings[] = ($plan->due === [] ? 'Titles change in the background after the save. ' : 'Titles change as the answers arrive. ')
                . NameMark::fromStars('*Rename Files*, *Rename Title Folders to Match Media Manager*, and templates use them from their next run.');
        }
        if ($after->readsNfo() && $before?->readsNfo() !== true && $before !== null) {
            $lines[] = 'The next scan reads the NFO files under this path for the first time.';
        }

        return Result::successWithObject(new MetadataChoicesChanges($lines, $warnings, $this->fields->lines($after)), 'Changes described.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Works out what a save changes, for {@see saved()}. It answers null where the titles cannot be read.
     */
    public function plan(?LibraryPath $before, LibraryPath $after): ?LibraryPathMetadataPlan
    {
        $plan = $this->plans->of($before, $after)->log($this->resultHandler, __METHOD__);

        return $plan->isSuccess() ? $plan->getValue() : null;
    }

    /**
     * Merges the titles and asks the providers again, after the choices are stored. With no plan,
     * the next scan pays the merge the save owes, and the daily refresh asks the providers.
     */
    public function saved(?LibraryPathMetadataPlan $plan): LibraryPathMetadataSaved
    {
        if ($plan === null) {
            return new LibraryPathMetadataSaved(['The titles under the path could not be read, so they change after the next scan.'], true);
        }
        $problems = [];
        $this->artwork->forget($plan->firstMoved);
        if ($plan->changed !== []) {
            $merged = $this->merge->launch()->log($this->resultHandler, __METHOD__);
            if ($merged->isFailure()) {
                $problems[] = 'The titles could not be merged now, so their values follow after the next scan.';
            }
        }
        $queued = [];
        foreach ($plan->due as $service => $due) {
            $asked = $this->owed->ask($service, $due['titles'])->log($this->resultHandler, __METHOD__);
            if ($asked->isSuccess()) {
                $queued[] = $service;
            } else {
                $problems[] = MetadataSourceName::of($service, null) . ' could not be asked again. ' . ReaderMessage::of($asked) . NameMark::fromStars(' The next *Get Recent Changes from Metadata Providers* asks it.');
            }
        }
        $names = ListWords::joined(array_map(static fn(string $service): string => MetadataSourceName::of($service, null), $queued));
        $asked = $queued === [] ? [] : [$names . (count($queued) === 1 ? ' is' : ' are') . ' asked again in the background.'];

        return new LibraryPathMetadataSaved([...$asked, ...$problems], $problems !== []);
    }

    /**
     * What a save of several paths does once it is stored: the plans of every path as one, so the
     * titles merge once and each provider is asked once. A path whose titles could not be read says so.
     *
     * @param list<LibraryPathMetadataPlan|null> $plans
     */
    public function savedAll(array $plans): LibraryPathMetadataSaved
    {
        $read = array_values(array_filter($plans, static fn(?LibraryPathMetadataPlan $plan): bool => $plan !== null));
        if ($read === []) {
            return $this->saved(null);
        }
        $due = [];
        $parts = [];
        foreach ($read as $plan) {
            foreach ($plan->parts as $part) {
                $parts[$part->value] = $part;
            }
            foreach ($plan->due as $service => $owed) {
                $due[$service] = [
                    'titles'   => array_values(array_unique([...($due[$service]['titles'] ?? []), ...$owed['titles']])),
                    'requests' => ($due[$service]['requests'] ?? 0) + $owed['requests'],
                ];
            }
        }
        $saved = $this->saved(new LibraryPathMetadataPlan(
            array_values($parts),
            array_sum(array_map(static fn(LibraryPathMetadataPlan $plan): int => $plan->titles, $read)),
            array_values(array_unique(array_merge(...array_map(static fn(LibraryPathMetadataPlan $plan): array => $plan->changed, $read)))),
            array_values(array_unique(array_merge(...array_map(static fn(LibraryPathMetadataPlan $plan): array => $plan->firstMoved, $read)))),
            array_values(array_unique(array_merge(...array_map(static fn(LibraryPathMetadataPlan $plan): array => $plan->originalTitle, $read)))),
            array_sum(array_map(static fn(LibraryPathMetadataPlan $plan): int => $plan->ordered, $read)),
            $due,
        ));
        if (count($read) === count($plans)) {
            return $saved;
        }

        return new LibraryPathMetadataSaved([...$saved->said, 'The titles under some of the paths could not be read, so they change after the next scan.'], true);
    }

    private static function keptLine(MetadataChoicePart $part, int $kept): string
    {
        if ($part === MetadataChoicePart::EpisodeOrder) {
            return self::bold(CountFormatter::withNoun($kept, 'series', 'series')) . ($kept === 1 ? ' has' : ' have') . ' an order from a person, Sonarr, a media server, or an NFO file and ' . ($kept === 1 ? 'keeps' : 'keep') . ' it.';
        }
        $own = match ($part) {
            MetadataChoicePart::FirstSource          => 'a first source',
            MetadataChoicePart::CertificationCountry => 'a certification country',
            MetadataChoicePart::OriginalTitle        => 'a choice of the original title',
            default                                  => 'a language',
        };

        return self::bold(CountFormatter::withNoun($kept, 'title', 'titles')) . ($kept === 1 ? ' has ' : ' have ') . $own . ' of ' . ($kept === 1 ? 'its' : 'their') . ' own and ' . ($kept === 1 ? 'keeps' : 'keep') . ' it.';
    }

    /** @param list<string> $services */
    private static function names(array $services): string
    {
        return ListWords::joined(array_map(static fn(string $service): string => ViewEscape::escape(MetadataSourceName::of($service, null)), $services));
    }

    private static function bold(string $text): string
    {
        return '<b>' . ViewEscape::escape($text) . '</b>';
    }
}
