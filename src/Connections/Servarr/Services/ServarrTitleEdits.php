<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrCommandWaiter;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTitleEditField;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Models\ServarrValidationError;
use App\Connections\Servarr\Models\SonarrSeriesFields;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\ServarrModule;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerTitleEditor;
use App\MediaManager\Models\MediaManagerTitleEditOutcome;
use App\MediaManager\Models\MediaManagerTitleField;
use App\MediaManager\Models\MediaManagerTitleFieldKind;
use App\MediaManager\Models\MediaManagerTitleFieldOption;
use App\MediaManager\Models\MediaManagerTitleForm;
use App\MediaManager\Models\MediaManagerTitlePatch;
use App\MediaManager\Models\MediaManagerTitleRef;
use App\MediaManager\Models\MediaManagerTitleRefusal;
use App\MediaManager\Models\MediaManagerTitleState;

/**
 * Edit Title for Sonarr series and Radarr movies.
 *
 * The fields come from {@see ServarrTypeMeta::$titleEditFields}, so the two types differ by
 * declaration. A Save writes the changed fields over a fresh read, sends the whole record and
 * reports what the app answered. When the Save made Sonarr queue its own refresh, it waits
 * for that refresh and reports the read after it. See docs/MEDIA_MANAGER_TITLE_EDIT.md "The
 * rows" and "Save".
 *
 * @phpstan-type Catalogs array{profiles: array<int, string>, languages: array<int, string>}
 */
final class ServarrTitleEdits implements MediaManagerTitleEditor
{
    public function __construct(
        private readonly ConnectionRepository            $connections,
        private readonly ConnectionRegistry              $registry,
        private readonly ServarrConnectionContextFactory $contexts,
        private readonly ServarrItemClient               $items,
        private readonly ServarrQualityProfileClient     $profiles,
        private readonly ServarrLanguageClient           $languages,
        private readonly ServarrTagClient                $tags,
        private readonly ServarrCommandClient            $commands,
        private readonly ServarrCommandWaiter            $waiter,
        private readonly ResultHandler                   $resultHandler,
        private readonly ServarrTitleHolder              $holder,
    ) {}

    /** The Servarr types whose type meta declares Edit Title fields, which leaves Lidarr out. */
    public function types(): array
    {
        $types = [];
        foreach (ServarrModule::descriptors() as $descriptor) {
            if ((ServarrTypeMeta::forType($descriptor->type)->titleEditFields ?? []) !== []) {
                $types[] = $descriptor->type;
            }
        }

        return $types;
    }

    /** @return Result<MediaManagerTitleForm> */
    public function form(MediaManagerTitleRef $ref): Result
    {
        $itemId = self::itemId($ref);
        $target = $this->context($ref, $itemId);
        if ($target->isFailure()) {
            return $target;
        }
        $context = $target->getValue();

        $read = $this->items->fetchItem($context, $itemId);
        if ($read->isFailure()) {
            return $read;
        }
        $held = $this->heldHere($context, $read->getValue(), $ref->titlePath);
        if ($held->isFailure()) {
            return $held;
        }
        $item = $held->getValue();

        $catalogs = $this->catalogs($context, $item, $context->getMeta()->titleEditFields);
        if ($catalogs->isFailure()) {
            return $catalogs;
        }

        $fields = [];
        foreach ($context->getMeta()->titleEditFields as $field) {
            if (self::shows($field, $item)) {
                $fields[] = $this->describe($context, $field, $item, $catalogs->getValue());
            }
        }

        return Result::successWithObject(
            new MediaManagerTitleForm($context->getConnectionName(), $fields),
            sprintf(NameMark::fromStars('Read the *Edit Title* form of %s %d from %s.'), LogText::name($context->getEntityLabel()), $itemId, LogText::name($context->getConnectionName())),
            LogLevel::Debug,
        );
    }

    /** @return Result<MediaManagerTitleEditOutcome> */
    public function save(MediaManagerTitleRef $ref, MediaManagerTitlePatch $patch): Result
    {
        if ($patch->isEmpty()) {
            return Result::invalidArgumentFailure('Change a field before saving.', LogLevel::Notice);
        }
        $itemId = self::itemId($ref);
        $target = $this->context($ref, $itemId);
        if ($target->isFailure()) {
            return $target;
        }
        $context = $target->getValue();

        $fields = self::patchedFields($context, $patch);
        if ($fields->isFailure()) {
            return $fields;
        }
        $patched = $fields->getValue();

        $read = $this->items->fetchItem($context, $itemId);
        if ($read->isFailure()) {
            return $read;
        }
        $held = $this->heldHere($context, $read->getValue(), $ref->titlePath);
        if ($held->isFailure()) {
            return $held;
        }
        $fresh = $held->getValue();
        foreach ($patched as $field) {
            if (!self::shows($field, $fresh)) {
                return Result::invalidArgumentFailure(sprintf(
                    '%s keeps no %s for this %s.',
                    LogText::name($context->getConnectionName()),
                    LogText::name(mb_strtolower($field->label())),
                    LogText::name($context->getEntityLabel()),
                ));
            }
        }

        $catalogs = $this->catalogs($context, $fresh, $patched);
        if ($catalogs->isFailure()) {
            return $catalogs;
        }

        $record = $fresh;
        $errors = [];
        foreach ($patched as $key => $field) {
            $encoded = self::encode($field, $patch->values[$key], $fresh, $catalogs->getValue());
            if ($encoded === null) {
                $errors[$key] = ['Choose one of the ' . mb_strtolower($field->label()) . ' options.'];
                continue;
            }
            $record[$key] = $encoded;
        }
        if ($errors !== []) {
            return $this->rejected($context, $errors, sprintf(NameMark::fromStars('*Edit Title* stopped a *Save* to %s that names an option it does not offer.'), $context->getConnectionName()));
        }

        // Sonarr's v3 route keeps the stored episode order, so a new order goes through v5.
        // The fresh record's seasonTypes, checked above, marks the series that takes it.
        $order = ServarrTitleEditField::EpisodeOrder;
        $apiVersion = isset($patched[$order->value]) && self::changes($order, $patch->values[$order->value], $fresh) ? 'v5' : null;
        $put = $this->items->putItem($context, $itemId, $record, apiVersion: $apiVersion);
        if ($put->isFailure()) {
            return $put;
        }
        $write = $put->getValue();
        if (!$write->isAccepted()) {
            return $this->rejected($context, self::fieldErrors($write->errors, $write->refusal, $patched), sprintf('%s refused the Edit Title Save: %s', $context->getConnectionName(), $write->refusal));
        }

        // The 202 body describes the series before a refresh the Save queued, and that refresh
        // can still change it, so the read after the refresh replaces it.
        $answer = $write->record;
        $refreshes = self::queuedRefresh($patched, $patch, $fresh);
        $settled = !$refreshes || $this->awaitRefresh($context, $itemId);
        if ($refreshes || $answer === []) {
            $reread = $this->items->fetchItem($context, $itemId)->log($this->resultHandler, __METHOD__);
            if ($reread->isFailure() && $answer === []) {
                return Result::dependencyFailure(sprintf(
                    NameMark::fromStars('%s accepted the *Save* and did not answer the read after it.'),
                    LogText::name($context->getConnectionName()),
                ))->withCause($reread);
            }
            if ($reread->isSuccess()) {
                $answer = $reread->getValue();
            } else {
                $settled = false;
            }
        }

        return $this->accepted($context, $itemId, $patch, $patched, $fresh, $answer, $catalogs->getValue(), $settled);
    }

    /**
     * The item once any folder the title owes the media manager is sent, or a refusal when the
     * media manager holds the item at another folder.
     *
     * A copy of a series in a second root folder keeps the series' id, and a Save from it
     * changes the series the media manager keeps at the other folder.
     *
     * @param array<string, mixed> $item
     * @return Result<array<string, mixed>>
     */
    private function heldHere(ServarrContext $context, array $item, string $titlePath): Result
    {
        $settled = $this->holder->settle($context, $item, $titlePath);
        if ($settled->isFailure()) {
            return $settled;
        }
        $item = $settled->getValue();
        $held = $this->holder->holdsAt($context, $item, $titlePath)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return $held;
        }
        if ($held->getValue()) {
            return $settled;
        }

        return Result::invalidArgumentFailure(
            ServarrTitleHolder::elsewhere($context, $item, $titlePath) . NameMark::fromStars(' Open *Edit Title* from the title in that folder.'),
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** The item id the reference carries, or 0 when it carries none. */
    private static function itemId(MediaManagerTitleRef $ref): int
    {
        $remoteId = trim($ref->remoteId);

        return ctype_digit($remoteId) ? (int) $remoteId : 0;
    }

    /**
     * The context of the reference's connection, which must exist, be usable and be of the
     * reference's type.
     *
     * @return Result<ServarrContext>
     */
    private function context(MediaManagerTitleRef $ref, int $itemId): Result
    {
        $type = strtolower(trim($ref->type));
        if ((ServarrTypeMeta::forType($type)->titleEditFields ?? []) === []) {
            return Result::invalidArgumentFailure(sprintf(NameMark::fromStars('A %s title has no *Edit Title*.'), $ref->type));
        }
        if ($itemId < 1) {
            return Result::invalidArgumentFailure(sprintf('This title has no %s item ID.', $ref->type));
        }

        $resolved = $this->connections->resolveById($ref->connectionId)->log($this->resultHandler, __METHOD__);
        if ($resolved->isFailure()) {
            return $resolved;
        }
        $identity = $resolved->getValue();
        if ($identity === null || $identity['type'] !== $type) {
            return Result::invalidArgumentFailure(sprintf('The connection that held this title is not a %s connection now.', $ref->type));
        }

        $connection = $this->registry->getConnection($identity['config_key']);
        if ($connection === null || !$connection->isUsable()) {
            return Result::commandFailure(sprintf('%s is disabled or has no address or API key.', LogText::name($connection->name ?? 'The connection that holds this title')), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $context = $this->contexts->fromConnection($connection, $ref->connectionId);
        if ($context === null) {
            return Result::commandFailure(sprintf('%s has no address.', LogText::name($connection->name)), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($context, 'Resolved ' . LogText::name($connection->name) . '.', LogLevel::Debug);
    }

    /**
     * The patched keys' fields, refusing a key the type does not let a Save change and a value
     * of the wrong type for its control.
     *
     * @return Result<array<string, ServarrTitleEditField>>
     */
    private static function patchedFields(ServarrContext $context, MediaManagerTitlePatch $patch): Result
    {
        $writable = [];
        foreach ($context->getMeta()->titleEditFields as $field) {
            if ($field->kind()->isWritable()) {
                $writable[$field->value] = $field;
            }
        }

        $patched = [];
        foreach ($patch->values as $key => $value) {
            $field = $writable[$key] ?? null;
            if ($field === null) {
                return Result::invalidArgumentFailure(sprintf(NameMark::fromStars('*Edit Title* does not change %s in %s.'), $key, LogText::name($context->getConnectionName())));
            }
            if (is_bool($value) !== ($field->kind() === MediaManagerTitleFieldKind::Toggle)) {
                return Result::invalidArgumentFailure(sprintf('%s takes a %s.', LogText::name($field->label()), is_bool($value) ? 'choice' : 'checkbox value'));
            }
            $patched[$key] = $field;
        }

        return Result::successWithArray($patched, 'Patched ' . implode(', ', array_keys($patched)) . '.', LogLevel::Debug);
    }

    /** @param array<string, mixed> $item */
    private static function shows(ServarrTitleEditField $field, array $item): bool
    {
        $presenceKey = $field->presenceKey();

        return $presenceKey === null || array_key_exists($presenceKey, $item);
    }

    /**
     * The quality profiles when the type edits them, and the languages when one of the fields is
     * a metadata language the item carries.
     *
     * @param array<string, mixed> $item
     * @param array<array-key, ServarrTitleEditField> $fields
     * @return Result<Catalogs>
     */
    private function catalogs(ServarrContext $context, array $item, array $fields): Result
    {
        $catalogs = ['profiles' => [], 'languages' => []];
        if (in_array(ServarrTitleEditField::QualityProfile, $context->getMeta()->titleEditFields, true)) {
            $profiles = $this->profiles->listProfileNames($context);
            if ($profiles->isFailure()) {
                return $profiles;
            }
            $catalogs['profiles'] = $profiles->getValue();
        }
        if (in_array(ServarrTitleEditField::MetadataLanguage, $fields, true) && self::shows(ServarrTitleEditField::MetadataLanguage, $item)) {
            $languages = $this->languages->listLanguageNames($context);
            if ($languages->isFailure()) {
                return $languages;
            }
            $catalogs['languages'] = $languages->getValue();
        }

        return Result::successWithArray($catalogs, NameMark::fromStars('Read the *Edit Title* option lists.'), LogLevel::Debug);
    }

    /**
     * @param array<string, mixed> $item
     * @param Catalogs $catalogs
     */
    private function describe(ServarrContext $context, ServarrTitleEditField $field, array $item, array $catalogs): MediaManagerTitleField
    {
        $label = $field->label();
        $description = $field->description(self::productLabel($context), $context->getEntityLabel());

        return match ($field->kind()) {
            MediaManagerTitleFieldKind::Toggle => new MediaManagerTitleField(
                $field->value,
                $label,
                $description,
                MediaManagerTitleFieldKind::Toggle,
                Cast::toBool($item[$field->value] ?? false),
            ),
            MediaManagerTitleFieldKind::Choice => new MediaManagerTitleField(
                $field->value,
                $label,
                $description,
                MediaManagerTitleFieldKind::Choice,
                self::choiceValue($field, $item),
                self::options($field, $item, $catalogs, true),
                $field === ServarrTitleEditField::EpisodeOrder ? self::episodeOrderLock($item) : null,
            ),
            MediaManagerTitleFieldKind::Path => new MediaManagerTitleField(
                $field->value,
                $label,
                $description,
                MediaManagerTitleFieldKind::Path,
                Cast::toString($item['path'] ?? ''),
                detail: $this->localPath($context, Cast::toString($item['path'] ?? '')),
            ),
            MediaManagerTitleFieldKind::Tags => new MediaManagerTitleField(
                $field->value,
                $label,
                $description,
                MediaManagerTitleFieldKind::Tags,
                self::tagIds($item),
                $this->tagTokens($context, self::tagIds($item)),
            ),
        };
    }

    /**
     * The reason Sonarr locks the episode order, or null when the series can change order.
     *
     * @param array<string, mixed> $item
     */
    private static function episodeOrderLock(array $item): ?string
    {
        if (!is_array($item['seasonTypes'] ?? null) || $item['seasonTypes'] === []) {
            return 'Sonarr lists no episode orders for this series.';
        }
        $statistics = is_array($item['statistics'] ?? null) ? $item['statistics'] : [];
        if (Cast::toInt($statistics['episodeFileCount'] ?? 0) > 0) {
            return 'Sonarr keeps the episode order of a series that has episode files.';
        }

        return null;
    }

    /** The folder here when the connection's path mapping names a different one, or null. */
    private function localPath(ServarrContext $context, string $remotePath): ?string
    {
        if ($remotePath === '') {
            return null;
        }
        $local = (new PathMapper($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__)->toLocal($remotePath);
        if ($local === null) {
            return null;
        }

        return PathNormalizer::normalize($local) === PathNormalizer::normalize($remotePath) ? null : $local;
    }

    /**
     * A choice field's value as an option value: an id for a quality profile or a language,
     * and the record's own string otherwise.
     *
     * @param array<string, mixed> $item
     */
    private static function choiceValue(ServarrTitleEditField $field, array $item): string
    {
        return match ($field) {
            ServarrTitleEditField::QualityProfile => (string) Cast::toInt($item['qualityProfileId'] ?? 0),
            ServarrTitleEditField::MetadataLanguage => is_array($item['language'] ?? null)
                ? (string) Cast::toInt($item['language']['id'] ?? 0)
                : '',
            default => Cast::toString($item[$field->value] ?? ''),
        };
    }

    /**
     * A choice field's options. The form leaves out the languages Sonarr's own dialog hides,
     * and adds the item's current value when no option names it, so the select shows it.
     *
     * @param array<string, mixed> $item
     * @param Catalogs $catalogs
     * @return list<MediaManagerTitleFieldOption>
     */
    private static function options(ServarrTitleEditField $field, array $item, array $catalogs, bool $forForm): array
    {
        $labels = match ($field) {
            ServarrTitleEditField::QualityProfile => $catalogs['profiles'],
            ServarrTitleEditField::MetadataLanguage => array_filter(
                $catalogs['languages'],
                static fn(string $name): bool => !$forForm || !in_array($name, ServarrTitleEditField::HIDDEN_LANGUAGE_NAMES, true),
            ),
            ServarrTitleEditField::EpisodeOrder => self::episodeOrders($item),
            default => $field->fixedOptions(),
        };

        $options = [];
        foreach ($labels as $value => $optionLabel) {
            $options[] = new MediaManagerTitleFieldOption((string) $value, $optionLabel);
        }

        // A missing quality profile reads as 0, while Unknown is language 0 and shows as itself.
        $current = self::choiceValue($field, $item);
        $missing = $current === '' || ($current === '0' && $field === ServarrTitleEditField::QualityProfile);
        if (!$missing && !array_key_exists($current, $labels)) {
            $options[] = new MediaManagerTitleFieldOption($current, self::currentLabel($field, $item, $current));
        }

        return $options;
    }

    /**
     * The orders TVDB offers the series, code => name.
     *
     * @param array<string, mixed> $item
     * @return array<string, string>
     */
    private static function episodeOrders(array $item): array
    {
        $orders = [];
        foreach (is_array($item['seasonTypes'] ?? null) ? $item['seasonTypes'] : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $type = trim(Cast::toString($entry['type'] ?? ''));
            if ($type !== '') {
                $orders[$type] = trim(Cast::toString($entry['name'] ?? '')) ?: $type;
            }
        }

        return $orders;
    }

    /**
     * The label of a value no option names: the language's own name, or the value itself.
     *
     * @param array<string, mixed> $item
     */
    private static function currentLabel(ServarrTitleEditField $field, array $item, string $value): string
    {
        if ($field === ServarrTitleEditField::MetadataLanguage && is_array($item['language'] ?? null)) {
            return trim(Cast::toString($item['language']['name'] ?? '')) ?: $value;
        }

        return $value;
    }

    /**
     * The record value a patched field sends, or null when a choice names nothing the app
     * offers. A language the form hides and an episode order the series does not list
     * pass only as the value the record holds. A fixed choice goes as sent, and the app
     * refuses an unknown one with a `400`.
     *
     * @param array<string, mixed> $fresh
     * @param Catalogs $catalogs
     */
    private static function encode(ServarrTitleEditField $field, bool|string $value, array $fresh, array $catalogs): mixed
    {
        if (is_bool($value)) {
            return $value;
        }

        return match ($field) {
            ServarrTitleEditField::QualityProfile => ctype_digit($value) ? (int) $value : null,
            ServarrTitleEditField::MetadataLanguage => ctype_digit($value) && isset($catalogs['languages'][(int) $value])
                && (!in_array($catalogs['languages'][(int) $value], ServarrTitleEditField::HIDDEN_LANGUAGE_NAMES, true) || !self::changes($field, $value, $fresh))
                ? ['id' => (int) $value, 'name' => $catalogs['languages'][(int) $value]]
                : null,
            ServarrTitleEditField::EpisodeOrder => array_key_exists($value, self::episodeOrders($fresh)) || !self::changes($field, $value, $fresh)
                ? $value
                : null,
            default => $value,
        };
    }

    /**
     * Whether a choice value differs from the one the fresh record holds.
     *
     * @param array<string, mixed> $fresh
     */
    private static function changes(ServarrTitleEditField $field, bool|string $value, array $fresh): bool
    {
        return self::choiceValue($field, $fresh) !== $value;
    }

    /**
     * Whether a field the Save changed makes Sonarr queue its own refresh of the series.
     *
     * @param array<string, ServarrTitleEditField> $patched
     * @param array<string, mixed> $fresh
     */
    private static function queuedRefresh(array $patched, MediaManagerTitlePatch $patch, array $fresh): bool
    {
        foreach ($patched as $key => $field) {
            if ($field->queuesRefresh() && self::changes($field, $patch->values[$key], $fresh)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Waits for the refresh of this item the Save queued, and answers whether it finished
     * within {@see SettingsRegistry::SERVARR_TITLE_EDIT_REFRESH_WAIT_SECONDS}. A refresh that
     * already finished, or that the queue does not list, needs no wait.
     */
    private function awaitRefresh(ServarrContext $context, int $itemId): bool
    {
        $queued = $this->commands->unfinishedFor($context, $context->getMeta()->refreshCommand, $itemId)
            ->log($this->resultHandler, __METHOD__);
        if ($queued->isFailure()) {
            return false;
        }

        $settled = true;
        foreach ($queued->getValue() as $command) {
            $waited = $this->waiter->wait($context, $command, SettingsRegistry::SERVARR_TITLE_EDIT_REFRESH_WAIT_SECONDS)
                ->log($this->resultHandler, __METHOD__);
            if ($waited->isRuntimeFailure()) {
                $settled = false;
            }
        }

        return $settled;
    }

    /**
     * Each refused field's messages under its key, matched without case, and the rest under ''.
     *
     * @param list<ServarrValidationError> $errors
     * @param array<string, ServarrTitleEditField> $patched
     * @return array<string, list<string>>
     */
    private static function fieldErrors(array $errors, string $refusal, array $patched): array
    {
        $keys = [];
        foreach (array_keys($patched) as $key) {
            $keys[strtolower($key)] = $key;
        }

        $byField = [];
        foreach ($errors as $error) {
            $root = strtolower((string) preg_replace('/[.\[].*$/', '', $error->field));
            $byField[$keys[$root] ?? ''][] = $error->message;
        }

        return $byField === [] ? ['' => [$refusal]] : $byField;
    }

    /**
     * @param array<string, list<string>> $fieldErrors
     * @return Result<MediaManagerTitleEditOutcome>
     */
    private function rejected(ServarrContext $context, array $fieldErrors, string $message): Result
    {
        return Result::successWithObject(
            MediaManagerTitleEditOutcome::rejected($context->getConnectionName(), $fieldErrors),
            $message,
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Compares each sent field with the answer and the tags with the fresh read.
     *
     * @param array<string, ServarrTitleEditField> $patched
     * @param array<string, mixed> $fresh
     * @param array<string, mixed> $answer
     * @param Catalogs $catalogs
     * @return Result<MediaManagerTitleEditOutcome>
     */
    private function accepted(
        ServarrContext         $context,
        int                    $itemId,
        MediaManagerTitlePatch $patch,
        array                  $patched,
        array                  $fresh,
        array                  $answer,
        array                  $catalogs,
        bool                   $settled,
    ): Result {
        $kept = [];
        $refused = [];
        foreach ($patched as $key => $field) {
            $held = self::heldValue($field, $answer);
            if ($held === $patch->values[$key]) {
                $kept[] = $key;
                continue;
            }
            $refused[] = new MediaManagerTitleRefusal($key, $field->label(), self::valueText($held), self::heldLabel($field, $answer, $held, $catalogs));
        }

        $before = self::tagIds($fresh);
        $after = self::tagIds($answer);
        $added = $this->tagTokens($context, array_values(array_diff($after, $before)));
        $removed = $this->tagTokens($context, array_values(array_diff($before, $after)));

        $values = [];
        foreach ($context->getMeta()->titleEditFields as $field) {
            if ($field->kind()->isWritable() && self::shows($field, $answer)) {
                $values[$field->value] = self::heldValue($field, $answer);
            }
        }

        $profileId = Cast::toInt($answer['qualityProfileId'] ?? 0);
        $state = new MediaManagerTitleState(
            isset($answer['monitored']) ? Cast::toBool($answer['monitored']) : null,
            ($catalogs['profiles'][$profileId] ?? '') !== '' ? $catalogs['profiles'][$profileId] : null,
            SonarrSeriesFields::metadataLanguage($answer),
            SonarrSeriesFields::episodeOrder($answer),
            SonarrSeriesFields::episodeOrderName($answer),
            SonarrSeriesFields::seriesType($answer)?->value,
            $after,
        );

        return Result::successWithObject(
            MediaManagerTitleEditOutcome::accepted($context->getConnectionName(), $kept, $refused, $added, $removed, $state, $settled, $values),
            sprintf(
                'Saved %s %d in %s: %s kept, %s refused, %s added and %s removed%s.',
                LogText::name($context->getEntityLabel()),
                $itemId,
                LogText::name($context->getConnectionName()),
                CountFormatter::format(count($kept)),
                CountFormatter::format(count($refused)),
                CountFormatter::withNoun(count($added), 'tag', 'tags'),
                CountFormatter::format(count($removed)),
                $settled ? '' : ', with its refresh still running',
            ),
            $refused === [] && $settled ? LogLevel::Info : LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A writable field's value in a record, as the form encodes it.
     *
     * @param array<string, mixed> $record
     */
    private static function heldValue(ServarrTitleEditField $field, array $record): bool|string
    {
        return $field->kind() === MediaManagerTitleFieldKind::Toggle
            ? Cast::toBool($record[$field->value] ?? false)
            : self::choiceValue($field, $record);
    }

    private static function valueText(bool|string $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : $value;
    }

    /**
     * The label of the value the app kept, as the form would show it.
     *
     * @param array<string, mixed> $answer
     * @param Catalogs $catalogs
     */
    private static function heldLabel(ServarrTitleEditField $field, array $answer, bool|string $held, array $catalogs): string
    {
        if (is_bool($held)) {
            return $held ? 'on' : 'off';
        }
        foreach (self::options($field, $answer, $catalogs, false) as $option) {
            if ($option->value === $held) {
                return $option->label;
            }
        }

        return $held;
    }

    /**
     * The item's tag ids as strings, ascending, as `tags_json` stores them.
     *
     * @param array<string, mixed> $item
     * @return list<string>
     */
    private static function tagIds(array $item): array
    {
        $ids = Cast::toUniquePositiveIntList($item['tags'] ?? null);
        sort($ids);

        return array_map(strval(...), $ids);
    }

    /**
     * Each tag id as a token with its label. The tag list is cached for a minute, so a
     * cached list that misses an id is read again once, and an id still unknown is its own label.
     *
     * @param list<string> $ids
     * @return list<MediaManagerTitleFieldOption>
     */
    private function tagTokens(ServarrContext $context, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $known = $this->tags->getAllTagsMap($context)['id'];
        foreach ($ids as $id) {
            if (!isset($known[(int) $id])) {
                $this->tags->invalidate($context);
                $known = $this->tags->getAllTagsMap($context)['id'];
                break;
            }
        }

        $tokens = [];
        foreach ($ids as $id) {
            $tokens[] = new MediaManagerTitleFieldOption($id, ($known[(int) $id] ?? '') !== '' ? $known[(int) $id] : $id);
        }

        return $tokens;
    }

    /** The product name the field descriptions use, such as Sonarr. */
    private static function productLabel(ServarrContext $context): string
    {
        foreach (ServarrModule::descriptors() as $descriptor) {
            if ($descriptor->type === $context->getType()) {
                return $descriptor->label;
            }
        }

        return $context->getType();
    }
}
