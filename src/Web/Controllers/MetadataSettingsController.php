<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\Model\MetadataSource;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsStoreReader;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataSourcePrecedence;
use App\MetadataProvider\MetadataProviderMatching;
use App\MetadataProvider\RequiredProviderChoices;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\SettingsPage;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\PlexProvider\PlexProviderGate;
use App\Web\PlexProvider\PlexProviderNeeds;
use App\Web\Templating\ViewRenderer;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;

/**
 * The Metadata settings page: which source a title's details come from, what the metadata
 * providers answer in, which wrong matches in a media server Metadata Matches lists, and the Plex
 * metadata provider. Its Save button posts to SettingsSaveController::saveMetadataPage().
 See docs/METADATA_SOURCES.md "The merge
 * rule".
 */
final readonly class MetadataSettingsController
{
    public function __construct(
        private ViewRenderer $viewRenderer,
        private MercureSettings $mercureSettings,
        private MetadataSourcePrecedence $metadataSourcePrecedence,
        private ProviderAvailability $providerAvailability,
        private Config $config,
        private RequiredProviderChoices $requiredProviderChoices,
        private ProviderLocaleCatalog $providerLocales,
        private ResultHandler $resultHandler,
        private PlexProviderNeeds $plexProviderNeeds,
        private SettingsStoreReader $settingsStoreReader,
    ) {}

    /**
     * GET /settings/metadata, the page, or the effective order as JSON.
     *
     * The orderable set is {@see MetadataSource} rather than a list restated here, so a source
     * that joins the merge is offered at once.
     */
    public function index(Request $request): Response
    {
        if ($request->wantsJson()) {
            return $this->order();
        }
        $language = $this->config->settingString('metadata.provider_language');
        $country = $this->config->settingString('metadata.certification_country');
        $content = $this->viewRenderer->render('pages/settings/metadata.php', [
            'values'                 => $this->settingsStoreReader->loadForPage(SettingsPage::Metadata->keys()),
            'metadata_precedence'    => $this->metadataSourcePrecedence->resolve(),
            'metadata_field_precedence' => $this->metadataSourcePrecedence->resolveFields(),
            'metadata_field_unused'     => $this->metadataSourcePrecedence->resolveUnused(),
            'metadata_source_counts' => $this->providerAvailability->counts(),
            'metadata_nfo_paths'     => $this->providerAvailability->nfoPaths(),
            'metadata_use_original_title' => $this->config->settingBool('metadata.use_original_title'),
            'metadata_match_titles'       => $this->config->settingBool(MetadataProviderMatching::SETTING),
            'metadata_language_choice' => $this->providerLocales->languageChoice($language),
            'metadata_country_choice' => $this->providerLocales->countryChoice($country),
            'required_providers'     => [
                'metadata.required_movie_providers'  => $this->config->settingString('metadata.required_movie_providers'),
                'metadata.required_series_providers' => $this->config->settingString('metadata.required_series_providers'),
            ],
            'required_provider_options' => $this->requiredProviderChoices->options(),
            'showAdvancedSettings'   => $this->config->settingBool('ui.show_advanced_settings'),
            'plexProviderOn'         => $this->config->fileSettingBool(PlexProviderGate::SETTING),
            'plexProviderHost'       => $this->config->fileSettingString(PlexProviderGate::HOST_SETTING),
            'plexProviderMissing'    => $this->plexProviderNeeds->missing(),
        ]);

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => 'Metadata Settings',
            'activeNav'   => 'metadata',
            'contentHtml' => $content,
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]));
    }

    private function order(): Response
    {
        $defaults = MetadataSourcePrecedence::defaults($problem);
        Result::success($problem ?? '', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return Response::json(['ok' => true, 'data' => [
            'precedence' => $this->metadataSourcePrecedence->resolveValues(),
            'sources'    => MetadataSource::toValues($defaults),
        ]]);
    }
}
