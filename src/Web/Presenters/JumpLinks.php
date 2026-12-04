<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\TitlePage;
use App\Web\Http\Request;

/**
 * Builds the href of a Media Table link whose left click is a jump or a lens, so a new tab
 * opened from it lands where the left click does.
 *
 * A full page load restores the remembered preset and library and nothing else. The href
 * therefore names what the tab holds and the click keeps, as docs/MEDIA_CONTROL_REGISTRY.md
 * "Places, lenses and view settings" rules. The tab sends that state with its request for the
 * list. A request from another page sends none, and the href names only what the click sets.
 */
final readonly class JumpLinks
{
    /** The tab state a list request carries, each under its Media Table URL name. */
    public const array TAB_PARAMS = [
        'path',
        'title_id',
        'library_ids',
        'filter_preset_id',
        'task_result_job_id',
        'q',
        'temp_filters',
        'additional_files',
    ];

    /**
     * The `$keeps*` switches rule a jump to a folder or a library, and the `$titleKeeps*`
     * switches rule opening a title.
     *
     * @param array<string, string> $tab the tab's state by URL name, blank values left out
     */
    public function __construct(
        private array $tab,
        private bool $keepsFilterPreset,
        private bool $keepsSearch,
        private bool $keepsTempFilter,
        private bool $titleKeepsFilterPreset = false,
        private bool $titleKeepsTempFilter = false,
    ) {}

    /**
     * Reads the tab state a list request carries, each under `tab_` and its URL name, which
     * `collectTabState()` in app/control-registry sends. A blank value says nothing, so the
     * tab names every library as `__all__` rather than as an empty value.
     *
     * @return array<string, string>
     */
    public static function tabFromRequest(Request $request): array
    {
        $tab = [];
        foreach (self::TAB_PARAMS as $name) {
            $value = trim($request->getStringInput('tab_' . $name));
            if ($value !== '' && !($name === 'temp_filters' && $value === '[]')) {
                $tab[$name] = $value;
            }
        }

        return $tab;
    }

    /**
     * A jump to a folder, which a Recent or Favorites row and a title make. The tab's library
     * travels too, and the server gives way on it when it does not hold the folder.
     *
     * @param array<string, string|null> $lens what the click sets, a null value dropping it
     */
    public function toPath(string $path, array $lens = []): string
    {
        $library = array_intersect_key($this->tab, ['library_ids' => true]);

        return self::url(['path' => $path] + $library + $this->keptLenses(), $lens);
    }

    /**
     * Opening a title, which names the title rather than its folder, so the link survives a
     * move. The tab's library travels too, and the server gives way on it when it does not
     * hold the title. The search never travels, because the title answers it.
     *
     * @param array<string, string|null> $lens what the click sets, a null value dropping it
     */
    public function toTitle(int $titleId, string $name, array $lens = []): string
    {
        $library = array_intersect_key($this->tab, ['library_ids' => true]);
        $params = $library + $this->lensesKept($this->titleKeepsFilterPreset, false, $this->titleKeepsTempFilter);
        $set = array_filter($lens, static fn(?string $value): bool => $value !== null);

        return TitlePage::path($titleId, $name, $set + array_diff_key($params, $lens));
    }

    /**
     * A jump to every library ahead of a lens, which a tag or a top search makes while its
     * setting looks in all libraries.
     *
     * @param array<string, string|null> $lens what the click sets, a null value dropping it
     */
    public function toAllLibraries(array $lens): string
    {
        return self::url(['library_ids' => '__all__'] + $this->keptLenses(), $lens);
    }

    /**
     * A lens inside the tab's places, which keeps every place and lens the tab holds.
     *
     * @param array<string, string|null> $lens what the click sets, a null value dropping it
     */
    public function withinPlaces(array $lens): string
    {
        return self::url($this->tab, $lens);
    }

    /**
     * The lenses a jump keeps: the preset unless Keep Filter Preset is off, which names No
     * Preset so the remembered one does not return, and the search and the temporary filter
     * while their Keep switches are on. Also Show stays only when the jump drops no lens,
     * because the jump resets it to Matching files when it drops one.
     *
     * @return array<string, string>
     */
    private function keptLenses(): array
    {
        return $this->lensesKept($this->keepsFilterPreset, $this->keepsSearch, $this->keepsTempFilter);
    }

    /**
     * The lenses a jump keeps under the given switches.
     *
     * @return array<string, string>
     */
    private function lensesKept(bool $keepsFilterPreset, bool $keepsSearch, bool $keepsTempFilter): array
    {
        $kept = $keepsFilterPreset
            ? array_intersect_key($this->tab, ['filter_preset_id' => true])
            : ['filter_preset_id' => '__none__'];
        if ($keepsSearch) {
            $kept += array_intersect_key($this->tab, ['q' => true]);
        }
        if ($keepsTempFilter) {
            $kept += array_intersect_key($this->tab, ['temp_filters' => true]);
        }
        $dropsLens = (!$keepsFilterPreset && ($this->tab['filter_preset_id'] ?? '__none__') !== '__none__')
            || (!$keepsSearch && isset($this->tab['q']))
            || (!$keepsTempFilter && isset($this->tab['temp_filters']));
        if (!$dropsLens) {
            $kept += array_intersect_key($this->tab, ['additional_files' => true]);
        }

        return $kept;
    }

    /**
     * The URL with the click's own lens first, then what it keeps from the tab.
     *
     * @param array<string, string> $params
     * @param array<string, string|null> $lens
     */
    private static function url(array $params, array $lens): string
    {
        $set = array_filter($lens, static fn(?string $value): bool => $value !== null);

        return '/media?' . http_build_query($set + array_diff_key($params, $lens), '', '&', PHP_QUERY_RFC3986);
    }
}
