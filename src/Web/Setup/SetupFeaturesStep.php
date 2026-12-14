<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Registry\ProviderAvailability;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\Web\Config\Feature;
use App\Web\Config\FeatureControl;
use App\Web\Config\FeatureSetting;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\LanguageCatalog;

/**
 * What the setup's Features step shows and saves: the settings of every {@see Feature} that
 * Setup shows, as {@see Feature::setupSettings()} names them, read from the settings, which are
 * the same ones its Settings page shows. A setting Setup leaves out keeps the value it has.
 *
 * The step posts its own save, because a switch that is off posts nothing, which the step reads
 * as off, while the Settings pages post a switch's value. Each value goes to the store its
 * registry entry names, which is the settings table for every feature setting, the store the
 * Settings pages write, so a change in one place shows in the other.
 *
 * @phpstan-type FeatureRow array{setting: FeatureSetting, value: string, on: bool}
 * A feature whose connection need is not met, as {@see ProviderAvailability::meets()} answers it, carries what
 * it needs in `needs`, and the step shows that in place of its settings and posts them as they
 * are, so they stay.
 *
 * @phpstan-type FeatureView array{feature: Feature, on: bool, rows: list<FeatureRow>, needs: string}
 */
final readonly class SetupFeaturesStep
{
    public function __construct(
        private Config                $config,
        private AppSettingsRepository $settings,
        private LanguageCatalog       $languageCatalog,
        private ResultHandler         $resultHandler,
        private OnlinePresets         $onlinePresets,
        private ProviderAvailability  $providerAvailability,
    ) {}

    /**
     * Each feature with its settings as they are saved now.
     *
     * @return array{features: list<FeatureView>, languages: list<CatalogEntry>}
     */
    public function view(): array
    {
        $features = [];
        foreach (Feature::cases() as $feature) {
            $rows = [];
            foreach ($feature->setupSettings() as $setting) {
                $rows[] = [
                    'setting' => $setting,
                    'value'   => $this->config->settingString($setting->key),
                    'on'      => $setting->control === FeatureControl::Switch && $this->config->settingBool($setting->key),
                ];
            }
            $need = $feature->connectionNeed();
            $features[] = [
                'feature' => $feature,
                'on'      => $rows[0]['on'],
                'rows'    => $rows,
                'needs'   => $need === null ? '' : $this->providerAvailability->unmetSentence($need),
            ];
        }

        return ['features' => $features, 'languages' => $this->languageCatalog->baseLanguages()];
    }

    /**
     * Stores every feature setting the step posts. A switch that posted nothing is off, and a
     * field that posted nothing keeps its value. Online Presets saved as off deletes the saved
     * list of presets, as the save of its Settings page does and as its description promises.
     *
     * @param array<string, mixed> $posted The request's fields by name.
     * @return Result<list<string>> The names of the settings whose value changed.
     */
    public function save(array $posted): Result
    {
        $changed = [];
        foreach (Feature::cases() as $feature) {
            foreach ($feature->setupSettings() as $setting) {
                $value = self::postedValue($setting, $posted);
                if ($value === null) {
                    continue;
                }
                $written = $this->settings->upsertRaw($setting->key, $value)->log($this->resultHandler, __METHOD__);
                if ($written->isFailure()) {
                    return Result::databaseFailure(LogText::name($setting->label) . ' could not be saved.', LogLevel::Warning)
                        ->withCause($written)->withCategory(LogCategory::forClass(self::class));
                }
                if ($written->getValue() === true) {
                    $changed[] = $setting->label;
                }
                if ($setting->key === OnlinePresets::SETTING && $value === '0') {
                    $this->onlinePresets->forget();
                }
            }
        }

        return Result::successWithArray($changed, 'Features saved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The value to store for one setting, or null when it keeps the value it has.
     *
     * The languages are stored as the Settings page's token field posts them: lowercase
     * two-letter codes joined by commas, each one of the base languages the field offers.
     *
     * @param array<string, mixed> $posted
     */
    private static function postedValue(FeatureSetting $setting, array $posted): ?string
    {
        $raw = $posted[$setting->key] ?? null;
        if ($setting->control === FeatureControl::Switch) {
            return is_string($raw) && $raw === '1' ? '1' : '0';
        }
        if (!is_string($raw)) {
            return null;
        }
        if ($setting->control === FeatureControl::Choice) {
            return $setting->choiceOf($raw);
        }
        $codes = array_values(array_unique(array_filter(
            array_map(static fn(string $code): string => strtolower(trim($code)), explode(',', $raw)),
            static fn(string $code): bool => preg_match('/^[a-z]{2}$/', $code) === 1,
        )));

        return implode(',', $codes);
    }
}
