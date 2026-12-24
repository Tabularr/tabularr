<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Cli\FinishedOutput;
use App\Config\Deployment\ListenScope;
use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaInfo\DetailedMediaInfoMode;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\MediaControlRegistry;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\MetadataProvider\RequiredProviderChoices;
use App\Updates\UpdateSettings;
use App\Web\Config\PresetMenuDescriptions;
use App\Web\Presenters\DefaultSortFields;
use App\Web\Presenters\LogThresholdOptions;
use App\Web\Presenters\MediaComparisonTable;
use App\Web\Presenters\MediaFolderFilesTable;
use App\Web\Presenters\SafetyChoices;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthRequirement;
use App\Web\Security\NetworkAccess;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;

/**
 * The label each value of a setting shows on its settings page, for the settings whose page
 * builds its choices in code, so the settings search names a stored value as the page does.
 *
 * A choice the view writes out as a literal option is read by {@see SettingsSearchIndex}, and
 * `SettingsSearchWalkTest` holds every label here to the label its page draws.
 */
final readonly class SettingsValueLabels
{
    /** The Band Height choices of Settings, Media Table, which the page draws from here. */
    public const array MEDIA_PANEL_BAND = ['full' => 'Full', 'slim' => 'Slim'];

    /** The Location choices of Settings, Media Table, which the page draws from here. */
    public const array MEDIA_PANEL_LOCATION = ['short' => 'Library and Title Folder', 'full' => 'Full Folder Path', 'off' => 'Off'];

    /** The Certificate Validation choices of Settings, Security, which the page draws from here. */
    public const array CERTIFICATE_VALIDATION = [
        'enabled'                      => 'Enabled',
        'disabled_for_local_addresses' => 'Disabled for Local Addresses',
        'disabled'                     => 'Disabled',
    ];

    /** The themes the Theme choice offers when no theme file is found. */
    public const array FALLBACK_THEMES = ['auto' => 'Automatic', 'dark' => 'Dark', 'light' => 'Light'];

    public function __construct(
        private ThemeDiscovery $themeDiscovery,
        private ProviderLocaleCatalog $providerLocales,
        private UiPresetRepository $presets,
        private LibraryRepository $libraries,
        private ResultHandler $resultHandler,
        private RequiredProviderChoices $requiredProviders,
        private UpdateSettings $updateSettings,
    ) {}

    /**
     * The label of each value the setting's page offers, keyed by the value, or an empty list
     * for a setting whose labels the search index reads from the view.
     *
     * @return array<string, string>
     */
    public function of(string $key): array
    {
        return match ($key) {
            'ui.folder_row_style' => self::capitalized(SettingsRegistry::FOLDER_ROW_STYLES),
            'ui.posters_card_size' => self::capitalized(SettingsRegistry::POSTERS_CARD_SIZES),
            'ui.tree_expand_all_rows' => self::stringKeyed(self::treeExpandAllRows()),
            'ui.default_view_mode' => ['last_used' => 'Last Used'] + MediaControlRegistry::VIEWS,
            'ui.default_sort_field' => self::choiceLabels(DefaultSortFields::options()),
            'ui.preset_menu_descriptions' => self::choiceLabels(PresetMenuDescriptions::options()),
            'ui.media_panel_band' => self::MEDIA_PANEL_BAND,
            'ui.media_panel_location' => self::MEDIA_PANEL_LOCATION,
            'ui.media_panel_episode_columns', 'ui.media_panel_selection_columns' => self::columnLabels(MediaComparisonTable::COLUMNS),
            'ui.media_panel_folder_files_columns' => self::columnLabels(MediaFolderFilesTable::COLUMNS),
            'library_read_only' => self::choiceLabels(SafetyChoices::libraryAccess()),
            'tasks_outside_libraries' => self::choiceLabels(SafetyChoices::tasksOutsideLibraries()),
            'minimum_log_level', 'task_log_level' => self::choiceLabels(LogThresholdOptions::forSelect()),
            'security_authentication_method' => self::caseLabels(AuthMethod::cases()),
            'security_authentication_required' => self::caseLabels(AuthRequirement::cases()),
            'security_network_access' => self::caseLabels(NetworkAccess::cases()),
            'server.listen' => self::caseLabels(ListenScope::cases()),
            DetailedMediaInfoMode::SETTING => self::caseLabels(DetailedMediaInfoMode::cases()),
            SpeechCheckSetting::KEY => self::caseLabels(SpeechCheckSetting::cases()),
            FinishedOutput::SETTING => self::choiceLabels(SafetyChoices::finishedOutput()),
            'security_certificate_validation' => self::CERTIFICATE_VALIDATION,
            'general.theme' => $this->themeDiscovery->discover() ?: self::FALLBACK_THEMES,
            'metadata.provider_language' => self::choiceLabels($this->providerLocales->languageChoice('')['options']),
            'metadata.certification_country' => self::choiceLabels($this->providerLocales->countryChoice('')['options']),
            'metadata.required_movie_providers', 'metadata.required_series_providers' => $this->requiredProviders->options(),
            'updates.channel' => self::choiceLabels($this->updateSettings->channelChoices()),
            'ui.default_column_preset' => ['last_used' => 'Last Used', ...self::stringKeyed(MediaTableMetadata::BUILT_IN_COLUMN_PRESETS)] + $this->presetNames($this->presets->getColumnPresets()),
            'ui.default_filter_preset' => ['last_used' => 'Last Used', '__none__' => 'No Preset'] + $this->presetNames($this->presets->getFilterPresets()),
            'ui.default_style_presets' => ['last_used' => 'Last Used', '__all__' => 'All Styles', '__none__' => 'None'] + $this->presetNames($this->presets->getStylePresets()),
            'ui.default_library' => ['last_used' => 'Last Used', '__all__' => 'All Libraries', '__none__' => 'All Libraries'] + $this->libraryNames(),
            default => [],
        };
    }

    /**
     * The row limits Expand All offers, each by the label the settings page and the search show,
     * such as 5000 as 5,000 rows.
     *
     * @return array<int, string>
     */
    public static function treeExpandAllRows(): array
    {
        $labels = [];
        foreach (SettingsRegistry::TREE_EXPAND_ALL_ROW_LIMITS as $limit) {
            $labels[$limit] = number_format($limit) . ' rows';
        }

        return $labels;
    }

    /**
     * @param list<string> $values
     * @return array<string, string>
     */
    private static function capitalized(array $values): array
    {
        return array_combine($values, array_map(ucfirst(...), $values));
    }

    /**
     * @param array<string, array{label: string}> $columns
     * @return array<string, string>
     */
    private static function columnLabels(array $columns): array
    {
        return array_map(static fn(array $column): string => $column['label'], $columns);
    }

    /**
     * @param list<array{value: string, label: string}> $choices
     * @return array<string, string>
     */
    private static function choiceLabels(array $choices): array
    {
        return array_column($choices, 'label', 'value');
    }

    /**
     * @param list<AuthMethod>|list<AuthRequirement>|list<NetworkAccess>|list<ListenScope>|list<DetailedMediaInfoMode>|list<SpeechCheckSetting> $cases
     * @return array<string, string>
     */
    private static function caseLabels(array $cases): array
    {
        $labels = [];
        foreach ($cases as $case) {
            $labels[$case->value] = $case->label();
        }

        return $labels;
    }

    /**
     * @param array<array-key, string> $labels
     * @return array<string, string>
     */
    private static function stringKeyed(array $labels): array
    {
        $keyed = [];
        foreach ($labels as $value => $label) {
            $keyed[(string) $value] = $label;
        }

        return $keyed;
    }

    /**
     * Each preset's name by its id. A failed read names none, so the search shows the id.
     *
     * @param Result<array<mixed>> $read
     * @return array<string, string>
     */
    private function presetNames(Result $read): array
    {
        $read->log($this->resultHandler, __METHOD__);
        $presets = $read->isSuccess() ? ($read->getValue()['presets'] ?? []) : [];
        $names = [];
        foreach (is_array($presets) ? $presets : [] as $preset) {
            if ($preset instanceof UiPreset && Cast::toString($preset->id) !== '') {
                $names[Cast::toString($preset->id)] = Cast::toString($preset->name);
            }
        }

        return $names;
    }

    /**
     * Each library's name by its id. A failed read names none, so the search shows the id.
     *
     * @return array<string, string>
     */
    private function libraryNames(): array
    {
        $read = $this->libraries->listLibraries()->log($this->resultHandler, __METHOD__);
        $names = [];
        foreach ($read->isSuccess() ? $read->getValue() : [] as $library) {
            if (is_array($library) && Cast::toString($library['id'] ?? '') !== '') {
                $names[Cast::toString($library['id'])] = Cast::toString($library['name'] ?? '');
            }
        }

        return $names;
    }
}
