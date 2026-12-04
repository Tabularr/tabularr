<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * What one chat or push target chose for each event's message: the facts it leaves out and
 * the template its sentence is written from.
 *
 * The choices live in the target's settings under {@see SETTING}, one entry per event kind,
 * and an event with no entry sends every fact and the event's own sentence. A template writes
 * a value as its name in braces, such as `{task}`, from the names {@see names()} lists, and
 * the default `{message}` is the event's own sentence. A save refuses a name the event does
 * not carry. Every value and the template's own words reach the message as plain text, which
 * each sender escapes, so a template formats nothing.
 */
final readonly class ChatMessageChoices
{
    /** The target setting that holds the choices, by event kind. */
    public const string SETTING = 'messages';

    /** An entry's template. */
    public const string TEMPLATE = 'template';

    /** An entry's list of the fact names the target leaves out. */
    public const string HIDDEN_FACTS = 'hiddenFacts';

    /** The template every event sends until a target writes another: its own sentence. */
    public const string DEFAULT_TEMPLATE = '{message}';

    /** The longest template a save takes, in characters. */
    public const int TEMPLATE_MAX_LENGTH = 500;

    /** A name in braces, as a template writes one. */
    private const string NAME_PATTERN = '/\{([a-z_]+)\}/';

    /** @param array<string, array{template: string, hiddenFacts: list<string>}> $byKind */
    private function __construct(private array $byKind) {}

    /** No choices, so every event sends its facts and its own sentence. */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * The target's stored choices. An entry for an unknown event, or a fact or name the event
     * does not carry, is read as the default, so a stored value never stops a send.
     */
    public static function of(NotificationTarget $target): self
    {
        $stored = [];
        foreach (is_array($target->settings[self::SETTING] ?? null) ? $target->settings[self::SETTING] : [] as $kind => $entry) {
            $read = self::normalize([$kind => $entry]);
            if ($read->isSuccess()) {
                $stored = [...$stored, ...$read->getValue()];
            }
        }

        return new self(self::entries($stored));
    }

    /**
     * The names a template for the event can write: `message`, `subject`, each fact and the
     * event's {@see ChatNotificationFacts::TEMPLATE_NAMES}.
     *
     * @return list<string>
     */
    public static function names(NotificationEventType $type): array
    {
        return [
            'message',
            'subject',
            ...array_keys(ChatNotificationFacts::FACTS[$type->value] ?? []),
            ...ChatNotificationFacts::TEMPLATE_NAMES[$type->value] ?? [],
        ];
    }

    /**
     * The choices as a save stores them, leaving out every entry that holds only the defaults,
     * or a refusal a person can act on.
     *
     * @param array<mixed> $raw event kind => {template, hiddenFacts}
     * @return Result<array<string, array<string, mixed>>>
     */
    public static function normalize(array $raw): Result
    {
        $stored = [];
        foreach ($raw as $kind => $entry) {
            $type = NotificationEventType::tryFrom(Cast::toString($kind));
            $option = $type?->optionName();
            if ($type === null || $option === null) {
                return self::refused('A message cannot be chosen for "' . Cast::toString($kind) . '".');
            }
            $entry = is_array($entry) ? $entry : [];
            $template = trim(str_replace(["\r\n", "\r"], "\n", Cast::toString($entry[self::TEMPLATE] ?? '')));
            if (mb_strlen($template) > self::TEMPLATE_MAX_LENGTH) {
                return self::refused($option . "'s message is at most " . self::TEMPLATE_MAX_LENGTH . ' characters.');
            }
            preg_match_all(self::NAME_PATTERN, $template, $matches);
            foreach ($matches[1] as $name) {
                if (!in_array($name, self::names($type), true)) {
                    return self::refused($option . "'s message names {" . $name . '}, which this event does not carry.');
                }
            }
            $facts = array_keys(ChatNotificationFacts::FACTS[$type->value] ?? []);
            $hidden = [];
            foreach (Cast::toStringList($entry[self::HIDDEN_FACTS] ?? null) as $name) {
                if (!in_array($name, $facts, true)) {
                    return self::refused($option . ' shows no fact named "' . $name . '".');
                }
                $hidden[] = $name;
            }
            $hidden = array_values(array_intersect($facts, $hidden));

            $kept = [];
            if ($template !== '' && $template !== self::DEFAULT_TEMPLATE) {
                $kept[self::TEMPLATE] = $template;
            }
            if ($hidden !== []) {
                $kept[self::HIDDEN_FACTS] = $hidden;
            }
            if ($kept !== []) {
                $stored[$type->value] = $kept;
            }
        }

        /** @var Result<array<string, array<string, mixed>>> $result */
        $result = Result::successWithArray($stored, 'Message choices read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /** The template the event's sentence is written from. */
    public function template(?NotificationEventType $type): string
    {
        return $type !== null ? $this->byKind[$type->value][self::TEMPLATE] ?? self::DEFAULT_TEMPLATE : self::DEFAULT_TEMPLATE;
    }

    /**
     * The fact names the target leaves out of the event's message.
     *
     * @return list<string>
     */
    public function hiddenFacts(?NotificationEventType $type): array
    {
        return $type !== null ? $this->byKind[$type->value][self::HIDDEN_FACTS] ?? [] : [];
    }

    /**
     * The event's sentence written from the target's template, or `$values['message']` when
     * the template writes nothing but blanks.
     *
     * @param array<string, string> $values name => value, as {@see ChatNotificationFacts::values()} reads them
     */
    public function sentence(?NotificationEventType $type, array $values): string
    {
        $sentence = self::fill($this->template($type), $values);

        return $sentence !== '' ? $sentence : ($values['message'] ?? '');
    }

    /**
     * A template with each name replaced by its value. A name with no value reads as blank,
     * and the lines are trimmed.
     *
     * @param array<string, string> $values
     */
    public static function fill(string $template, array $values): string
    {
        $filled = (string) preg_replace_callback(self::NAME_PATTERN, static fn(array $match): string => $values[$match[1]] ?? '', $template);

        return trim(implode("\n", array_map(trim(...), explode("\n", $filled))));
    }

    /**
     * The stored entries with both keys filled in.
     *
     * @param array<string, array<string, mixed>> $stored
     * @return array<string, array{template: string, hiddenFacts: list<string>}>
     */
    private static function entries(array $stored): array
    {
        $entries = [];
        foreach ($stored as $kind => $entry) {
            $entries[$kind] = [
                self::TEMPLATE     => Cast::toString($entry[self::TEMPLATE] ?? self::DEFAULT_TEMPLATE),
                self::HIDDEN_FACTS => Cast::toStringList($entry[self::HIDDEN_FACTS] ?? null),
            ];
        }

        return $entries;
    }

    /** @return Result<never> */
    private static function refused(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
