<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Config\Config;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\PresetSelectionSettings;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Api\CallerPathTranslator;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Page;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Resources\FilterPresetResource;
use App\Web\Api\V1\Search\LibraryKeys;
use App\Web\Api\V1\Search\SearchConditions;
use App\Web\Api\V1\V1Auth;
use App\Web\Api\V1\V1Caller;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\MediaFilterRuleResolver;

/**
 * `/api/v1/filter-presets`: the media page's saved filters, which a search runs by id through
 * `filterPreset`. They are read only, because the filter builder is where a preset is edited.
 */
final class FilterPresetController
{
    public function __construct(
        private readonly V1Auth $auth,
        private readonly UiPresetRepository $presets,
        private readonly MediaFilterRuleResolver $resolver,
        private readonly LibraryRepository $libraries,
        private readonly CallerPathTranslator $paths,
        private readonly ResultHandler $resultHandler,
        private readonly Config $config,
    ) {}

    /** `GET /api/v1/filter-presets`, with `library:read`, ordered by id. */
    public function index(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, [], null, offersTotal: true);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $after = null;
        if ($collection->page->after !== null) {
            $after = $collection->page->after['id'] ?? null;
            if (!is_int($after)) {
                return V1Responder::problem($request, Problem::invalidField('cursor', 'invalid', 'cursor is not one this API issued.'));
            }
        }
        $presets = $this->load();
        if ($presets === null) {
            return V1Read::failed($request, 'filter presets');
        }
        usort($presets, static fn(UiPreset $a, UiPreset $b): int => $a->id <=> $b->id);
        $following = array_values(array_filter($presets, static fn(UiPreset $preset): bool => $after === null || $preset->id > $after));
        [$rows, $block] = Page::fromFetched(
            $collection->page,
            array_slice($following, 0, $collection->page->fetchLimit()),
            static fn(UiPreset $preset): array => ['id' => $preset->id],
            $collection->page->includeTotal ? count($presets) : null,
        );
        $shape = $this->shaper($caller);
        if ($shape === null) {
            return V1Read::failed($request, 'libraries');
        }

        return V1Responder::collection($request, array_map($shape, $rows), $block);
    }

    /** `GET /api/v1/filter-presets/{uid}`, with `library:read`. */
    public function show(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $presets = $this->load();
        if ($presets === null) {
            return V1Read::failed($request, 'filter presets');
        }
        $uid = $request->getStringRoute('uid');
        $found = array_values(array_filter($presets, static fn(UiPreset $preset): bool => $uid !== '' && $preset->uid === $uid));
        if ($found === []) {
            return V1Responder::problem($request, new Problem(ErrorCode::NotFound, sprintf('No filter preset has the uid %s.', $uid)));
        }
        $shape = $this->shaper($caller);
        if ($shape === null) {
            return V1Read::failed($request, 'libraries');
        }

        return V1Responder::data($request, $shape($found[0]));
    }

    /**
     * Every filter preset, the hidden ones included, or null when they could not be read.
     *
     * @return list<UiPreset>|null
     */
    private function load(): ?array
    {
        $state = $this->presets->getFilterPresets()->log($this->resultHandler, __METHOD__);
        if ($state->isFailure()) {
            return null;
        }
        $listed = $state->getValue()['presets'] ?? [];

        return array_values(array_filter(is_array($listed) ? $listed : [], static fn(mixed $preset): bool => $preset instanceof UiPreset));
    }

    /**
     * The function that shapes a preset for this caller, or null when the libraries or the library
     * folders a preset may name could not be read.
     *
     * @return (\Closure(UiPreset): array<string, mixed>)|null
     */
    private function shaper(V1Caller $caller): ?\Closure
    {
        $libraries = $this->libraries->listLibraries()->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            return null;
        }
        $withFolders = $this->libraries->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($withFolders->isFailure()) {
            return null;
        }
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $libraries->getValue();
        /** @var array<int, array<string, mixed>> $librariesWithPaths */
        $librariesWithPaths = $withFolders->getValue();
        $libraryKeys = LibraryKeys::of($rows, $librariesWithPaths);
        $path = $this->paths->toCaller($caller->token);
        $defaultId = PresetSelectionSettings::chosenPresetId($this->config->settingString('ui.default_filter_preset'));

        return fn(UiPreset $preset): array => FilterPresetResource::toArray(
            $preset,
            SearchConditions::present($this->resolver->authoredGroups($preset->filterRules()), $path, $libraryKeys),
            $preset->id === $defaultId,
        );
    }
}
