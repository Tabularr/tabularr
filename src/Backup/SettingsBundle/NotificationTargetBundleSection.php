<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\References\PortableReference;
use App\Library\References\ReferenceDirectory;
use App\Library\References\ReferenceIndex;
use App\Library\References\ReferenceMatch;
use App\Notifications\ChatMessageChoices;
use App\Notifications\NotificationConditions;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetGroup;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\NotificationTargetTypes;
use App\Tasks\Execution\TaskRegistry;

/**
 * The settings bundle's `notifications` group: every notification target without its
 * secrets, with its events and their conditions.
 *
 * A target travels by name. Its address, headers and signing secret stay on this
 * installation, so a new target arrives switched off until an address is entered, as a
 * trigger arrives without its token. An existing target keeps its secrets and its switch. A
 * Script target carries the name of its file and never the fingerprint switching it on
 * approved, so it arrives switched off, and an existing one given another file is switched
 * off until the user approves that file.
 * A condition names its libraries by their config key, because library ids renumber on
 * another installation. A task or library the receiving installation lacks is left out, and
 * an event whose whole list was left out is left out too, so an import never widens what a
 * target receives. A chat or push target's message choices travel in its settings and are
 * read as a save reads them, and choices this installation refuses leave the target on its
 * default messages. A bundle older than message choices carries none, so an existing target
 * keeps its own, and a target outside the chat group never stores any.
 */
class NotificationTargetBundleSection
{
    public function __construct(
        private readonly NotificationTargetRepository $targets,
        private readonly NotificationTargetTypes $types,
        private readonly ReferenceDirectory $references,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<list<array<string, mixed>>> */
    public function export(): Result
    {
        $targets = $this->targets->all()->log($this->resultHandler, __METHOD__);
        $subscriptions = $this->targets->subscriptionsByTarget()->log($this->resultHandler, __METHOD__);
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        if ($targets->isFailure() || $subscriptions->isFailure() || $index->isFailure()) {
            return Result::databaseFailure('Notification targets could not be read.')->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
        }
        $references = $index->getValue();

        $rows = [];
        foreach ($targets->getValue() as $target) {
            $events = [];
            foreach ($subscriptions->getValue()[$target->id] ?? [] as $kind => $conditions) {
                if (isset($conditions[NotificationConditions::LIBRARIES])) {
                    // A library that is gone travels as '', which no installation resolves.
                    $conditions[NotificationConditions::LIBRARIES] = array_map(
                        static fn(int $id): string => $references->describe(RowReference::Library, $id)->key,
                        Cast::toPositiveIntList($conditions[NotificationConditions::LIBRARIES]),
                    );
                }
                $events[$kind] = (object) $conditions;
            }
            $rows[] = [
                'name'          => $target->name,
                'kind'          => $target->kind,
                'settings'      => (object) $target->settings,
                'path_mappings' => $target->pathMappings,
                'events'        => (object) $events,
                'script'        => $target->scriptName,
            ];
        }

        /** @var Result<list<array<string, mixed>>> $result */
        $result = Result::successWithArray($rows, 'Exported ' . CountFormatter::withNoun(count($rows), 'notification target', 'notification targets') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Upserts targets on their name, and names in `$skipped` each target or event it left out.
     * A library or task the condition names and this installation lacks is dropped from it.
     * A bundle older than message choices carries none, so `$carriesMessages` false reads none
     * from it and an existing target keeps its stored choices.
     *
     * @param array<int|string, mixed> $rows
     * @param list<string> $skipped
     * @return Result<int>
     */
    public function import(array $rows, array &$skipped, bool $carriesMessages = true): Result
    {
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        if ($index->isFailure()) {
            return $index;
        }

        $imported = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim(Cast::toString($row['name'] ?? ''));
            $kind = trim(Cast::toString($row['kind'] ?? ''));
            if ($name === '') {
                continue;
            }
            if ($this->types->find($kind) === null) {
                $skipped[] = 'Notification target "' . $name . '" was skipped. Its type "' . $kind . '" is not installed here.';
                continue;
            }
            $events = $this->events($name, is_array($row['events'] ?? null) ? $row['events'] : [], $index->getValue(), $skipped);
            if ($events === null) {
                continue;
            }
            /** @var array<string, mixed> $settings */
            $settings = is_array($row['settings'] ?? null) ? $row['settings'] : [];
            $settings = $this->messages($name, $kind, $settings, $events, $carriesMessages, $skipped);
            $script = trim(Cast::toString($row['script'] ?? ''));
            $saved = $this->save($name, $kind, $settings, self::pathMappings($row['path_mappings'] ?? null), $events, $script === '' ? null : $script, $carriesMessages, $skipped);
            if ($saved->isFailure()) {
                return $saved;
            }
            $imported += $saved->getValue() ? 1 : 0;
        }

        return Result::successWithInt($imported, 'Imported ' . CountFormatter::withNoun($imported, 'notification target', 'notification targets') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes one target and its events, and reports whether it did. An existing target
     * imported from a bundle that carries no message choices keeps its own.
     *
     * @param array<string, mixed> $settings
     * @param list<array{remote: string, local: string}> $pathMappings
     * @param array<string, array<string, mixed>> $events
     * @param list<string> $skipped
     * @return Result<bool>
     */
    private function save(string $name, string $kind, array $settings, array $pathMappings, array $events, ?string $script, bool $carriesMessages, array &$skipped): Result
    {
        $existingId = $this->targets->findIdByName($name)->log($this->resultHandler, __METHOD__);
        if ($existingId->isFailure()) {
            return $existingId;
        }
        $id = $existingId->getValue();
        if ($id > 0) {
            $existing = $this->targets->find($id)->log($this->resultHandler, __METHOD__);
            if ($existing->isFailure()) {
                return $existing;
            }
            $target = $existing->getValue();
            if (!$target instanceof NotificationTarget) {
                return Result::successWithBool(false);
            }
            if ($target->kind !== $kind) {
                $skipped[] = 'Notification target "' . $name . '" was skipped. A target of another type has that name here.';
                return Result::successWithBool(false);
            }
            if (!$carriesMessages) {
                $settings = $this->keptMessages($target, $settings, $events, $skipped);
            }
            $written = $this->targets->update($id, $name, $settings, $target->secrets, $pathMappings)->log($this->resultHandler, __METHOD__);
            if ($written->isSuccess() && $kind === NotificationTarget::SCRIPT_KIND && $script !== $target->scriptName) {
                $written = $this->replaceScript($target, $script, $skipped);
            }
        } else {
            $isScript = $kind === NotificationTarget::SCRIPT_KIND;
            $written = $this->targets->create($name, $kind, false, $settings, [], $pathMappings, $isScript ? $script : null)->log($this->resultHandler, __METHOD__);
            $id = $written->isSuccess() ? Cast::toInt($written->getValue()) : 0;
        }
        if ($written->isFailure()) {
            return Result::databaseFailure('Could not save notification target ' . LogText::name($name) . ': ' . ReaderMessage::of($written))->withFailureReason(MessageAudience::Reader)->withCause($written)->withCategory(LogCategory::forClass(self::class));
        }
        $subscribed = $this->targets->replaceSubscriptions($id, $events)->log($this->resultHandler, __METHOD__);
        if ($subscribed->isFailure()) {
            return $subscribed;
        }

        return Result::successWithBool(true);
    }

    /**
     * Gives an existing Script target the bundle's file, switched off with no approval, and
     * says so in `$skipped`.
     *
     * @param list<string> $skipped
     * @return Result<null>
     */
    private function replaceScript(NotificationTarget $target, ?string $script, array &$skipped): Result
    {
        $replaced = $this->targets->replaceScript($target->id, $script, null)->log($this->resultHandler, __METHOD__);
        if ($replaced->isFailure()) {
            return $replaced;
        }
        if ($target->isEnabled) {
            $skipped[] = 'Notification target "' . $target->name . '" was switched off, because the file gives it another script. Switch it on to run that script.';
        }

        return $this->targets->setScriptEnabled($target->id, false, null)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The events with their conditions read for this installation, or null when the target is
     * refused. An event left out is named in `$skipped`.
     *
     * @param array<int|string, mixed> $raw
     * @param list<string> $skipped
     * @return array<string, array<string, mixed>>|null
     */
    private function events(string $name, array $raw, ReferenceIndex $index, array &$skipped): ?array
    {
        $events = [];
        foreach ($raw as $kind => $conditions) {
            $type = NotificationEventType::tryFrom(Cast::toString($kind));
            if ($type === null || $type->optionName() === null) {
                continue;
            }
            /** @var array<string, mixed> $conditions */
            $conditions = is_array($conditions) ? $conditions : [];
            $narrowed = true;
            $missing = [];
            if (isset($conditions[NotificationConditions::LIBRARIES])) {
                $wanted = Cast::toStringList($conditions[NotificationConditions::LIBRARIES], wrapNonArray: true);
                $found = [];
                foreach ($wanted as $key) {
                    $match = $index->find(new PortableReference(RowReference::Library, $key, ''));
                    if ($match->isFound()) {
                        $found[] = $match->id;
                    } else {
                        $missing[] = $match->problem;
                    }
                }
                $narrowed = $wanted === [] || $found !== [];
                $conditions[NotificationConditions::LIBRARIES] = $found;
            }
            if (isset($conditions[NotificationConditions::TASKS])) {
                $wanted = Cast::toStringList($conditions[NotificationConditions::TASKS]);
                $found = array_values(array_filter($wanted, fn(string $key): bool => $this->taskRegistry->get($key) !== null));
                $narrowed = $narrowed && ($wanted === [] || $found !== []);
                $conditions[NotificationConditions::TASKS] = $found;
            }
            if (!$narrowed) {
                $skipped[] = 'Notification target "' . $name . '" left out ' . $type->optionName() . ', because none of its tasks or libraries exist here.';
                continue;
            }
            if ($missing !== []) {
                $skipped[] = 'Notification target "' . $name . '" receives ' . $type->optionName() . ' without ' . ReferenceMatch::joined($missing) . '.';
            }
            $read = NotificationConditions::normalize($type, $conditions);
            if ($read->isFailure()) {
                $skipped[] = 'Notification target "' . $name . '" was skipped. ' . ReaderMessage::of($read);
                return null;
            }
            $events[$type->value] = $read->getValue();
        }

        return $events;
    }

    /**
     * The settings with their message choices read as a save reads them, kept for the events
     * the target receives here. Refused choices are dropped and named in `$skipped`, and a
     * kind outside the chat group keeps none.
     *
     * @param array<string, mixed> $settings
     * @param array<string, array<string, mixed>> $events
     * @param list<string> $skipped
     * @return array<string, mixed>
     */
    private function messages(string $name, string $kind, array $settings, array $events, bool $carriesMessages, array &$skipped): array
    {
        $raw = $settings[ChatMessageChoices::SETTING] ?? null;
        unset($settings[ChatMessageChoices::SETTING]);
        if (!$carriesMessages || !$this->isChat($kind) || !is_array($raw) || $raw === []) {
            return $settings;
        }
        $read = ChatMessageChoices::normalize($raw);
        if ($read->isFailure()) {
            $skipped[] = 'Notification target "' . $name . '" sends its default messages. ' . ReaderMessage::of($read);
            return $settings;
        }
        $kept = array_intersect_key($read->getValue(), $events);
        if ($kept !== []) {
            $settings[ChatMessageChoices::SETTING] = $kept;
        }

        return $settings;
    }

    /**
     * The settings with the existing target's stored message choices, kept for the events it
     * receives here, and a line in `$skipped` saying so.
     *
     * @param array<string, mixed> $settings
     * @param array<string, array<string, mixed>> $events
     * @param list<string> $skipped
     * @return array<string, mixed>
     */
    private function keptMessages(NotificationTarget $target, array $settings, array $events, array &$skipped): array
    {
        $stored = $target->settings[ChatMessageChoices::SETTING] ?? null;
        if (!$this->isChat($target->kind) || !is_array($stored)) {
            return $settings;
        }
        $read = ChatMessageChoices::normalize($stored);
        $kept = $read->isSuccess() ? array_intersect_key($read->getValue(), $events) : [];
        if ($kept === []) {
            return $settings;
        }
        $settings[ChatMessageChoices::SETTING] = $kept;
        $skipped[] = 'Notification target "' . $target->name . '" keeps its message choices here, because the file comes from a version that does not carry them.';

        return $settings;
    }

    /** Whether the kind is a chat or push type, the only group that stores message choices. */
    private function isChat(string $kind): bool
    {
        return $this->types->find($kind)?->group === NotificationTargetGroup::Chat;
    }

    /** @return list<array{remote: string, local: string}> */
    private static function pathMappings(mixed $raw): array
    {
        $rules = [];
        foreach (is_array($raw) ? $raw : [] as $entry) {
            $remote = is_array($entry) ? trim(Cast::toString($entry['remote'] ?? '')) : '';
            $local = is_array($entry) ? trim(Cast::toString($entry['local'] ?? '')) : '';
            if ($remote !== '' && $local !== '') {
                $rules[] = ['remote' => $remote, 'local' => $local];
            }
        }

        return $rules;
    }

}
