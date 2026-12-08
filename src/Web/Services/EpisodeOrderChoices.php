<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MetadataSource;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoicePatch;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\Models\MetadataProviderEpisodeState;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Presenters\EpisodeOrderPanel;

/**
 * A person's episode order choice for a series, TMDB's or TheTVDB's, from Set in Tabularr on
 * Metadata Matches and in Compare Episodes, and its Undo. Each saves the Episode Order of the
 * series' Metadata Choices through {@see MetadataChoiceEditor::save()}, the same save the dialog
 * makes for one series, so an order chosen here takes back any other provider's order, puts its
 * provider first for the series, and asks that provider for the series' episodes again in the
 * background, exactly as choosing it in the dialog does.
 */
class EpisodeOrderChoices
{
    /** The words an Undo's sentence takes from Set in Tabularr's where the save left something undone. */
    private const string SAVED_BUT = 'Saved, but ';

    /** What follows a provider's name where choosing its order put it first for the series. */
    private const string FIRST_NOW = " is now the series' first source.";

    public function __construct(
        private readonly MetadataProviderEpisodeRepository $episodes,
        private readonly MetadataProviderTitleChoiceRepository $choices,
        private readonly EpisodeOrderChain $chain,
        private readonly MetadataProviderEpisodesRegistry $episodeServices,
        private readonly ProviderAvailability $availability,
        private readonly MetadataChoiceEditor $editor,
        private readonly MercurePublisher $mercure,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The Episode Order the series' Metadata Choices show, as the dialog posts it: one provider's
     * order as its type and the order's value joined by `|`, or '' for the default. Set in Tabularr
     * reads it before it saves, so its Undo can save it again.
     *
     * @return Result<string>
     */
    public function chosenValue(int $titleId): Result
    {
        $fields = $this->fields($titleId);

        return $fields->isFailure() ? $fields : Result::successWithString($fields->getValue()[MetadataChoicePart::EpisodeOrder->value], 'Chosen order read.', LogLevel::Debug);
    }

    /**
     * Takes back a Set in Tabularr: saves again the Episode Order the series' Metadata Choices
     * showed before it, and the first source it moved, so the series is as it was.
     *
     * @param string $service The provider whose order Set in Tabularr chose, which the sentence names.
     * @param string $before The Episode Order before, as {@see chosenValue()} gives it, where '' and
     *     {@see EpisodeOrderPanel::AUTOMATIC} are the default.
     * @param string|null $firstSource The first source before, '' for the default, or null where Set in Tabularr moved none.
     * @return Result<string> What the Undo did, in a sentence.
     */
    public function undoUse(int $titleId, string $service, string $before, ?string $firstSource): Result
    {
        $parts = $firstSource === null ? [MetadataChoicePart::EpisodeOrder] : [MetadataChoicePart::EpisodeOrder, MetadataChoicePart::FirstSource];
        $order = in_array($before, ['', EpisodeOrderPanel::AUTOMATIC], true) ? null : $before;
        $chosen = $this->save($titleId, $service, new MetadataChoicePatch($parts, MetadataSource::tryFrom($firstSource ?? ''), null, null, $order));

        return $chosen->isFailure() ? $chosen : self::undone($chosen->getValue());
    }

    /**
     * What an Undo of Set in Tabularr says it did, from the panel of the provider it chose for.
     * The refetch of the series' episodes is promised only where it was queued, and otherwise the
     * sentence says why it could not be, as Set in Tabularr's own sentence does.
     *
     * @return Result<string>
     */
    public static function undone(EpisodeOrderPanel $chosen): Result
    {
        if (!$chosen->noticeIsError) {
            return Result::successWithString('Undone. Tabularr numbers this series as it did before, and ' . $chosen->providerLabel . ' fetches its episodes again in the background.', 'Use undone.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        // The first source the Undo saves again is the one the series had, so the sentence that names a new one is left out.
        $notice = str_replace(' ' . $chosen->providerLabel . self::FIRST_NOW, '', $chosen->notice);
        $at = strpos($notice, self::SAVED_BUT);

        return Result::successWithString(
            'Undone, and the order chosen before is saved again' . ($at === false ? '. ' . $notice : ', but ' . substr($notice, $at + strlen(self::SAVED_BUT))),
            'Use undone without a refetch.',
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Saves one provider's order, or the default, as the series' Episode Order in its Metadata
     * Choices, which puts that provider first for the series and asks it for the episodes again.
     * The panel's `undo` holds the first source the series had before where the save moved it.
     *
     * @param string $value The order's value, as {@see EpisodeOrderPanel::valueOf()} writes it, or {@see EpisodeOrderPanel::AUTOMATIC}.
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

        return $this->save($titleId, $service, new MetadataChoicePatch([MetadataChoicePart::EpisodeOrder], episodeOrder: $order === null ? null : $service . '|' . EpisodeOrderPanel::valueOf($order)));
    }

    /**
     * Saves the patch through the Metadata Choices dialog's own save and says what it did.
     *
     * @return Result<EpisodeOrderPanel>
     */
    private function save(int $titleId, string $service, MetadataChoicePatch $patch): Result
    {
        $before = $this->fields($titleId);
        if ($before->isFailure()) {
            return $before;
        }
        $saved = $this->editor->save([$titleId], $patch);
        if ($saved->isFailure()) {
            return $saved;
        }
        $after = $this->fields($titleId);
        if ($after->isFailure()) {
            return $after;
        }
        $wanted = $patch->episodeOrder ?? '';
        if ($after->getValue()[MetadataChoicePart::EpisodeOrder->value] !== $wanted) {
            return Result::databaseFailure('The episode order of this series could not be saved.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $firstBefore = $before->getValue()[MetadataChoicePart::FirstSource->value];
        $moved = $firstBefore !== $after->getValue()[MetadataChoicePart::FirstSource->value] ? $firstBefore : null;
        if ($moved !== null) {
            $this->mercure->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forTitles([$titleId]))->log($this->resultHandler, __METHOD__);
        }
        $panel = $this->panel($titleId, $service);
        if ($panel->isFailure()) {
            return $panel;
        }
        $built = $panel->getValue();
        if (!$built instanceof EpisodeOrderPanel) {
            return self::invalid('The title is not a series.');
        }
        $done = $saved->getValue();
        // Only a save that put the chosen order's provider first says so, and an Undo leaves the sentence out.
        $says = $moved !== null && $after->getValue()[MetadataChoicePart::FirstSource->value] === $service ? ' ' . $built->providerLabel . self::FIRST_NOW : '';
        $notice = match (true) {
            $done->titleIds === [] => $built->withNotice('Nothing changed, because the series has this episode order already.'),
            $done->warns           => $built->withNotice(self::SAVED_BUT . (string) preg_replace('/^The /', 'the ', implode(' ', $done->problems)) . $says, true, $moved),
            default                => $built->withNotice('Saved. ' . $built->providerLabel . ' fetches this series\' episodes again in the background.' . $says, undo: $moved),
        };

        return Result::successWithObject($notice, 'Episode order chosen.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The values of the Episode Order and First Source fields of the series' Metadata Choices, as
     * the dialog shows them for one title, '' for the default of each.
     *
     * @return Result<array<string, string>> Keyed by {@see MetadataChoicePart} value.
     */
    private function fields(int $titleId): Result
    {
        $dialog = $this->editor->dialog([$titleId]);
        if ($dialog->isFailure()) {
            return $dialog;
        }
        $values = [MetadataChoicePart::EpisodeOrder->value => '', MetadataChoicePart::FirstSource->value => ''];
        foreach ($dialog->getValue()->fields as $field) {
            if (array_key_exists($field['part'], $values)) {
                $values[$field['part']] = $field['value'];
            }
        }

        return Result::successWithArray($values, 'Choices read.', LogLevel::Debug);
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
