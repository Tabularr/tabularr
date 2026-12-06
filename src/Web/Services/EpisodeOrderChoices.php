<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\ValueObjects\ScanGates;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\Models\MetadataProviderEpisodeState;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\Web\Presenters\EpisodeOrderPanel;

/**
 * The detail panel's episode order choice for a series: one {@see EpisodeOrderPanel} per usable
 * metadata provider that serves episodes, and the save that records a person's choice and
 * fetches the series again in it.
 *
 * The fetch runs as a Get Latest from that provider scoped to the title's folder, so it inherits
 * the scan's merge rules and its queue, and the panel never waits on the provider. The title is owed
 * first, so a refused task leaves it to the provider's next pass.
 */
class EpisodeOrderChoices
{
    /** The words that say a choice's refetch was not queued, which the reason follows. */
    private const string NOT_QUEUED = 'the refetch could not be queued: ';

    /** What follows a provider's name where choosing its order put it first for the series. */
    private const string FIRST_NOW = " is now the series' first source.";

    public function __construct(
        private readonly MetadataProviderEpisodeRepository $episodes,
        private readonly MetadataProviderTitleChoiceRepository $choices,
        private readonly EpisodeOrderChain $chain,
        private readonly MetadataProviderEpisodesRegistry $episodeServices,
        private readonly ProviderAvailability $availability,
        private readonly LibraryScanService $scans,
        private readonly EpisodeOrderFirstSource $firstSource,
        private readonly OwedProviderFetches $owed,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The panels of a title, none when it is no series or no provider serves its episodes.
     *
     * @return Result<list<EpisodeOrderPanel>>
     */
    public function panels(int $titleId): Result
    {
        $panels = [];
        foreach ($this->services() as $service) {
            $panel = $this->panel($titleId, $service);
            if ($panel->isFailure()) {
                return $panel;
            }
            if ($panel->getValue() instanceof EpisodeOrderPanel) {
                $panels[] = $panel->getValue();
            }
        }

        return Result::successWithArray($panels, 'Episode order panels read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The order a person chose for a series on a provider, as {@see choose()} takes it, or
     * Automatic where none is chosen. Use reads it before it chooses, so its Undo can choose it
     * again.
     *
     * @return Result<string>
     */
    public function chosenValue(int $titleId, string $service): Result
    {
        $chosen = $this->choices->chosenOrders($service, [$titleId]);
        if ($chosen->isFailure()) {
            return $chosen;
        }
        $order = $chosen->getValue()[$titleId] ?? null;

        return Result::successWithString($order === null ? EpisodeOrderPanel::AUTOMATIC : $order->order->value . ':' . $order->providerOrderId, 'Chosen order read.', LogLevel::Debug);
    }

    /**
     * Takes back a Use: chooses again the order chosen before it and saves again the first source
     * it moved, so the series is as it was.
     *
     * @param string $before The order chosen before, as {@see chosenValue()} gives it.
     * @param string|null $firstSource The first source before, '' for the default, or null where Use moved none.
     * @return Result<string> What the Undo did, in a sentence.
     */
    public function undoUse(int $titleId, string $service, string $before, ?string $firstSource): Result
    {
        $chosen = $this->choose($titleId, $service, $before);
        if ($chosen->isFailure()) {
            return $chosen;
        }
        if ($firstSource !== null) {
            $put = $this->firstSource->putBack($titleId, $firstSource);
            if ($put->isFailure()) {
                return $put;
            }
        }

        return self::undone($chosen->getValue());
    }

    /**
     * What an Undo of Use says it did, from the panel of the order it chose again. The refetch of
     * the series' episodes is promised only where it was queued, and otherwise the sentence says
     * why it could not be, as Use's own sentence does.
     *
     * @return Result<string>
     */
    public static function undone(EpisodeOrderPanel $chosen): Result
    {
        if (!$chosen->noticeIsError) {
            return Result::successWithString('Undone. Tabularr numbers this series as it did before, and ' . $chosen->providerLabel . ' fetches its episodes again in the background.', 'Use undone.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        // The first source that choosing the order moved is put back after it, so its sentence is left out.
        $notice = str_replace(' ' . $chosen->providerLabel . self::FIRST_NOW, '', $chosen->notice);
        $at = strpos($notice, self::NOT_QUEUED);

        return Result::successWithString(
            'Undone, and the order chosen before is saved again' . ($at === false ? '. ' . $notice : ', but ' . substr($notice, $at)),
            'Use undone without a refetch.',
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records a person's choice of order, or Automatic, and queues the title's refetch. An order also
     * puts its provider first for the series, as the Metadata Choices dialog does.
     *
     * @return Result<EpisodeOrderPanel>
     */
    public function choose(int $titleId, string $service, string $value): Result
    {
        if (!in_array($service, $this->services(), true)) {
            return self::invalid('No metadata provider of that type serves episodes here.');
        }
        $state = $this->episodes->panelState($titleId, $service);
        if ($state->isFailure()) {
            return $state;
        }
        $held = $state->getValue();
        if (!$held instanceof MetadataProviderEpisodeState) {
            return self::invalid('The title is not a series.');
        }
        $order = EpisodeOrderPanel::orderFor($value, $held->offered);
        if ($order === false) {
            return self::invalid('The provider offers no such order for this series.');
        }
        $saved = $this->choices->chooseOrder($titleId, $service, $order);
        if ($saved->isFailure()) {
            return $saved;
        }

        $first = $order === null
            ? Result::successWithArray(['before' => null], 'The first source stays.', LogLevel::Debug)
            : $this->firstSource->follow($titleId, $service);
        if ($first->isFailure()) {
            return $first;
        }

        $this->owed->owe($service, [$titleId])->log($this->resultHandler, __METHOD__);
        $launched = $this->scans->launchForFolders([$held->titlePath], ScanGates::forcePopulateMetadataProvider($service), 'manual');
        $panel = $this->panel($titleId, $service);
        if ($panel->isFailure()) {
            return $panel;
        }
        $built = $panel->getValue();
        if (!$built instanceof EpisodeOrderPanel) {
            return self::invalid('The title is not a series.');
        }
        $moved = $first->getValue()['before'];
        $says = $moved === null ? '' : ' ' . $built->providerLabel . self::FIRST_NOW;
        $notice = $launched->isSuccess()
            ? $built->withNotice('Saved. ' . $built->providerLabel . ' fetches this series\' episodes again in the background.' . $says, undo: $moved)
            : $built->withNotice('Saved, but ' . self::NOT_QUEUED . rtrim(ReaderMessage::of($launched), '.') . '.' . $says, true, $moved);

        return Result::successWithObject($notice, 'Episode order chosen.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<EpisodeOrderPanel|null> */
    private function panel(int $titleId, string $service): Result
    {
        $state = $this->episodes->panelState($titleId, $service);
        if ($state->isFailure()) {
            return $state;
        }
        $held = $state->getValue();
        if (!$held instanceof MetadataProviderEpisodeState) {
            return Result::successWithNullableObject(null, EpisodeOrderPanel::class, 'No panel.', LogLevel::Debug);
        }
        $automatic = $this->chain->resolve($service, [$titleId], withChoices: false);
        $chosen = $this->choices->chosenOrders($service, [$titleId]);
        if ($automatic->isFailure()) {
            return $automatic;
        }
        if ($chosen->isFailure()) {
            return $chosen;
        }
        $resolved = $automatic->getValue()[$titleId] ?? null;
        if ($resolved === null) {
            return Result::successWithNullableObject(null, EpisodeOrderPanel::class, 'No panel.', LogLevel::Debug);
        }

        return Result::successWithNullableObject(
            EpisodeOrderPanel::build($titleId, $service, ConnectionTypes::find($service)->label ?? $service, $held, $resolved, $chosen->getValue()[$titleId] ?? null),
            EpisodeOrderPanel::class,
            'Episode order panel built.',
            LogLevel::Debug,
        );
    }

    /**
     * The metadata provider types that serve episodes and have a usable connection.
     *
     * @return list<string>
     */
    private function services(): array
    {
        return array_values(array_filter(
            ConnectionRole::MetadataProvider->types(),
            fn(string $type): bool => $this->episodeServices->forType($type) !== null && $this->availability->usableConnections($type) !== [],
        ));
    }

    /** @return Result<never> */
    private static function invalid(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
