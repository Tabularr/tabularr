<?php

declare(strict_types=1);

namespace App\Web\Services\KeyboardShortcuts;

use App\Config\AppSettingsRepository;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Web\Config\CommandKey;
use App\Web\Config\KeyboardChord;
use App\Web\Config\KeyboardKeyClaims;
use App\Web\Config\KeyboardShortcut;

/**
 * The one authority for `ui.keyboard_shortcuts`, the keys a person rebound.
 *
 * The stored map holds only the commands whose keys differ from
 * {@see KeyboardShortcut::defaultChords()}, and an empty list there unbinds a command. A stored
 * id the catalog no longer has, and a chord {@see KeyboardChord::normalize()} refuses, are
 * dropped when the map is read.
 *
 * A change never leaves one key on two commands whose scopes overlap. Binding a key that
 * another such command holds moves it, and Reset moves a command's own keys back.
 */
final class KeyboardShortcutBindings
{
    public const string SETTING_KEY = 'ui.keyboard_shortcuts';

    public function __construct(
        private readonly AppSettingsRepository $settingsRepository,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The chords every command is bound to, keyed by command id, in catalog order.
     *
     * @return array<string, list<string>>
     */
    public function effective(): array
    {
        return array_merge(self::defaults(), array_intersect_key($this->stored(), self::defaults()));
    }

    /**
     * The catalog's own chords, keyed by command id, for a page rendered with no settings.
     *
     * @return array<string, list<string>>
     */
    public static function defaults(): array
    {
        $bindings = [];
        foreach (KeyboardShortcut::cases() as $shortcut) {
            $bindings[$shortcut->value] = $shortcut->defaultChords();
        }

        return $bindings;
    }

    /**
     * The commands other than `$command` that hold `$chord` where `$command` would also hear it.
     *
     * @return list<KeyboardShortcut>
     */
    public function holders(KeyboardShortcut $command, string $chord): array
    {
        $holders = [];
        foreach ($this->effective() as $id => $chords) {
            $other = KeyboardShortcut::from($id);
            if ($other !== $command && $other->scope()->overlaps($command->scope()) && in_array($chord, $chords, true)) {
                $holders[] = $other;
            }
        }

        return $holders;
    }

    /**
     * Binds `$command` to one chord in place of its keys, moving the chord off any holder.
     *
     * @return Result<array<string, list<string>>> The bindings after the change.
     */
    public function assign(KeyboardShortcut $command, string $text): Result
    {
        $chord = KeyboardChord::normalize($text);
        if ($chord === null) {
            return Result::invalidArgumentFailure('That key cannot be bound.', LogLevel::Notice);
        }
        $refusal = KeyboardKeyClaims::refusal($chord, $command->surface(), CommandKey::current());
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal, LogLevel::Notice);
        }

        return $this->write($this->claim($command, [$chord]));
    }

    /**
     * Leaves `$command` with no key.
     *
     * @return Result<array<string, list<string>>> The bindings after the change.
     */
    public function unbind(KeyboardShortcut $command): Result
    {
        return $this->write(array_merge($this->effective(), [$command->value => []]));
    }

    /**
     * Gives `$command` its default keys back, moving them off any command that took one.
     *
     * @return Result<array<string, list<string>>> The bindings after the change.
     */
    public function reset(KeyboardShortcut $command): Result
    {
        return $this->write($this->claim($command, $command->defaultChords()));
    }

    /**
     * Gives every command its default keys back.
     *
     * @return Result<array<string, list<string>>> The bindings after the change.
     */
    public function resetAll(): Result
    {
        return $this->write(self::defaults());
    }

    /**
     * The bindings with `$chords` on `$command` and off every command that overlaps it.
     *
     * @param list<string> $chords
     * @return array<string, list<string>>
     */
    private function claim(KeyboardShortcut $command, array $chords): array
    {
        $bindings = $this->effective();
        foreach ($bindings as $id => $held) {
            if (KeyboardShortcut::from($id)->scope()->overlaps($command->scope())) {
                $bindings[$id] = array_values(array_diff($held, $chords));
            }
        }
        $bindings[$command->value] = $chords;

        return $bindings;
    }

    /**
     * Stores the commands whose keys differ from the defaults.
     *
     * @param array<string, list<string>> $bindings
     * @return Result<array<string, list<string>>>
     */
    private function write(array $bindings): Result
    {
        $changed = array_filter(
            $bindings,
            static fn(array $chords, string $id): bool => $chords !== KeyboardShortcut::from($id)->defaultChords(),
            ARRAY_FILTER_USE_BOTH,
        );
        // An empty map is written as an object, the shape of the registry default.
        $saved = $changed === []
            ? $this->settingsRepository->upsertRaw(self::SETTING_KEY, '{}')
            : $this->settingsRepository->upsertJson(self::SETTING_KEY, $changed);
        if ($saved->log($this->resultHandler, __METHOD__)->isFailure()) {
            return Result::databaseFailure('The keyboard shortcuts could not be saved.')->withFailureReason(MessageAudience::Reader);
        }

        return Result::successWithArray($bindings, 'Keyboard shortcuts saved.');
    }

    /**
     * The stored changes, with unknown ids and invalid chords dropped.
     *
     * @return array<string, list<string>>
     */
    private function stored(): array
    {
        $read = $this->settingsRepository->getByKey(self::SETTING_KEY)->log($this->resultHandler, __METHOD__);
        $value = $read->isSuccess() ? ($read->getValue()['value'] ?? null) : null;
        if (!is_array($value)) {
            return [];
        }

        $stored = [];
        foreach ($value as $id => $chords) {
            if (KeyboardShortcut::tryFrom((string) $id) === null || !is_array($chords)) {
                continue;
            }
            $normalized = [];
            foreach ($chords as $chord) {
                $chord = KeyboardChord::normalize(Cast::toString($chord));
                if ($chord !== null && !in_array($chord, $normalized, true)) {
                    $normalized[] = $chord;
                }
            }
            $stored[(string) $id] = $normalized;
        }

        return $stored;
    }
}
