<?php

declare(strict_types=1);

namespace App\MediaTable\OnlinePresets;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use Closure;

/**
 * The presets of presets.tabularr.com for the builders, while the setting is on.
 *
 * While it is off nothing is asked and no list is kept, except the one preset a person names by its link or
 * sends from the website, {@see named()}, which is their own act. The setting is read from its row at each use, so a
 * worker that still holds the older value asks nothing. One request at a time asks, {@see OnlinePresetTurn}. After a
 * read of the list fails in a way that can pass, nothing asks for the list again for a minute, {@see retryIn()}, which
 * begins when the read failed, because a read of a website that answers slowly can itself take longer than a minute.
 *
 * @phpstan-type Listed array{presets: list<OnlinePresetEntry>, read_at: int, kept: bool, stale: bool, problem: string, passing: bool, retry_in: int, cut: bool, held: int}
 */
final readonly class OnlinePresets
{
    public const string SETTING = 'ui.online_presets';

    public function __construct(
        private OnlinePresetClient $client,
        private OnlinePresetListStore $store,
        private OnlinePresetTurn $turn,
        private AppSettingsRepository $settings,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Whether the setting is on. A setting that cannot be read counts as off.
     *
     * @phpstan-impure
     */
    public function isOn(): bool
    {
        $row = $this->settings->getByKey(self::SETTING)->log($this->resultHandler, __METHOD__);
        if ($row->isFailure()) {
            return false;
        }

        return Cast::toBool($row->getValue()['value'] ?? SettingsRegistry::defaultBool(self::SETTING));
    }

    /**
     * The presets of a kind, from the kept list or from the website.
     *
     * `kept` is whether the list could be kept, which an install that cannot write does not. While the website
     * cannot be asked, a list up to a month old is `stale`, with the `problem`, whether trying again can help, and
     * `retry_in`, the seconds until Tabularr asks again. `cut` is whether the website named more of the list than
     * Tabularr reads, and `held` how many presets of every kind the list holds.
     *
     * @return Result<Listed>
     */
    public function list(string $kind, int $now): Result
    {
        if (!$this->isOn()) {
            return $this->off();
        }
        $kept = $this->store->read($now);
        if ($kept !== null) {
            return self::listed($kept, $kind, true);
        }

        return $this->inTurn(fn(): Result => $this->askForList($kind, $now));
    }

    /**
     * The presets of a kind from the kept list of up to a month, which a page that shows them was given, with no
     * request. With no list kept it is {@see list()}.
     *
     * @return Result<Listed>
     */
    public function kept(string $kind, int $now): Result
    {
        if (!$this->isOn()) {
            return $this->off();
        }
        $kept = $this->store->read($now, SettingsRegistry::ONLINE_PRESETS_LIST_KEPT_SECONDS);

        return $kept === null ? $this->list($kind, $now) : self::listed($kept, $kind, true);
    }

    /**
     * How many seconds are left of the wait after a read of the list that failed, or 0 when the next request asks.
     *
     * @phpstan-impure
     */
    public function retryIn(int $now): int
    {
        $paused = $this->store->paused($now);

        return $paused === null ? 0 : $paused['until'] - $now;
    }

    /**
     * The list from the website, unless the request before this one kept it, a read failed less than a minute
     * ago, or the setting was turned off.
     *
     * @return Result<Listed>
     */
    private function askForList(string $kind, int $now): Result
    {
        $kept = $this->store->read($now);
        if ($kept !== null) {
            return self::listed($kept, $kind, true);
        }
        $paused = $this->store->paused($now);
        if ($paused !== null) {
            return $this->older(self::failure($paused['problem'], LogLevel::Debug), $kind, $now, $paused['until'] - $now);
        }
        $began = hrtime(true);
        $asked = $this->client->presets();
        if ($asked->isFailure()) {
            $problem = $asked->getFailureReason();
            if (!$problem instanceof OnlinePresetProblem || !$problem->isPassing()) {
                return $asked;
            }
            // The time given is when the request began, and the read took the seconds counted here.
            $failedAt = $now + intdiv(hrtime(true) - $began, 1_000_000_000);
            $this->store->pause($problem, $failedAt + SettingsRegistry::ONLINE_PRESETS_RETRY_SECONDS);

            return $this->older($asked, $kind, $now, SettingsRegistry::ONLINE_PRESETS_RETRY_SECONDS);
        }
        if (!$this->isOn()) {
            return $this->off();
        }
        $list = $asked->getValue();
        $isKept = $this->store->write($list->presets, $now, $list->isCut);
        if (!$this->isOn()) {
            // It was turned off while the list was written.
            return $this->off();
        }

        return self::listed(['presets' => $list->presets, 'read_at' => $now, 'cut' => $list->isCut], $kind, $isKept);
    }

    /**
     * One preset. The kept list remembers whether the website still has it.
     *
     * @return Result<OnlinePreset>
     */
    public function preset(string $id, int $now): Result
    {
        if (!$this->isOn()) {
            return $this->off();
        }

        return $this->inTurn(fn(): Result => $this->askForPreset($id, $now));
    }

    /**
     * One preset a person named by its link, or sent from the website. It is asked for whether the setting is
     * on or off, because the person asked for it, and nothing is kept of it while it is off.
     *
     * @return Result<OnlinePreset>
     */
    public function named(string $id, int $now): Result
    {
        return $this->turn->hold(fn(): Result => $this->askForPreset($id, $now)) ?? self::busy();
    }

    /**
     * One collection a person named by its link, or sent with Send All, whether the setting is on or off.
     *
     * @return Result<OnlinePresetCollection>
     */
    public function namedCollection(string $id): Result
    {
        return $this->turn->hold(fn(): Result => $this->client->collection($id)) ?? self::busy();
    }

    /** @return Result<OnlinePreset> */
    private function askForPreset(string $id, int $now): Result
    {
        $asked = $this->client->preset($id);
        $isGone = $asked->getFailureReason() === OnlinePresetProblem::Gone;
        if ($isGone || $asked->isSuccess()) {
            $this->remember($id, $isGone, $now);
        }

        return $asked;
    }

    /**
     * Tells the website that a preset was saved. The preset is saved whatever comes of it.
     *
     * @param bool $isNamed Whether the person named it by its link or sent it, which counts with the setting off.
     * @return Result<null>
     */
    public function saved(string $id, bool $isNamed = false): Result
    {
        if ($isNamed) {
            return $this->turn->hold(fn(): Result => $this->client->saved($id)) ?? self::busy();
        }

        return $this->isOn() ? $this->inTurn(fn(): Result => $this->client->saved($id)) : $this->off();
    }

    /**
     * What a page draws of each preset of a kind, kept beside the list read at the time given, or what `$make`
     * makes once for it. {@see OnlinePresetListStore::beside()}.
     *
     * @param \Closure(): array<string, mixed> $make
     * @return array<string, mixed>
     */
    public function cards(string $kind, int $readAt, string $build, Closure $make): array
    {
        return $this->store->beside($kind, $readAt, $build, $make);
    }

    /** Deletes the kept list, once the setting is off or a list's time is over. */
    public function forget(): bool
    {
        return $this->store->forget();
    }

    /** Deletes a list that nothing may read any more, and answers how many went. */
    public function sweep(int $now): int
    {
        return $this->store->isKept() && (!$this->isOn() || $this->store->read($now, SettingsRegistry::ONLINE_PRESETS_LIST_KEPT_SECONDS) === null) && $this->store->forget() ? 1 : 0;
    }

    private function remember(string $id, bool $isGone, int $now): void
    {
        $kept = $this->store->read($now);
        $listed = $kept === null ? null : array_find($kept['presets'], static fn(OnlinePresetEntry $entry): bool => $entry->id === $id);
        if ($kept === null || $listed === null || $listed->isGone === $isGone || !$this->isOn()) {
            return;
        }
        $this->store->write(array_map(static fn(OnlinePresetEntry $entry): OnlinePresetEntry => $entry->id === $id ? $entry->gone($isGone) : $entry, $kept['presets']), $kept['read_at'], $kept['cut']);
        if (!$this->isOn()) {
            $this->store->forget();
        }
    }

    /**
     * The kept list of up to a month, in place of the website's answer that did not come, or that answer. Either
     * way the website is asked again after the seconds given.
     *
     * @param Result<never> $failed A failure whose reason can pass.
     * @return Result<Listed>
     */
    private function older(Result $failed, string $kind, int $now, int $retryIn): Result
    {
        $problem = $failed->getFailureReason();
        $kept = $problem instanceof OnlinePresetProblem ? $this->store->read($now, SettingsRegistry::ONLINE_PRESETS_LIST_KEPT_SECONDS) : null;
        if ($kept === null || !$problem instanceof OnlinePresetProblem) {
            return $failed;
        }

        return self::listed($kept, $kind, true, $problem, $retryIn);
    }

    /**
     * @param array{presets: list<OnlinePresetEntry>, read_at: int, cut: bool} $list
     * @return Result<Listed>
     */
    private static function listed(array $list, string $kind, bool $kept, ?OnlinePresetProblem $problem = null, int $retryIn = 0): Result
    {
        $ofKind = array_values(array_filter($list['presets'], static fn(OnlinePresetEntry $entry): bool => $entry->kind === $kind));
        $said = [
            'presets'  => $ofKind,
            'read_at'  => $list['read_at'],
            'kept'     => $kept,
            'stale'    => $problem !== null,
            'problem'  => $problem?->sentence() ?? '',
            'passing'  => $problem?->isPassing() ?? true,
            'retry_in' => $retryIn,
            'cut'      => $list['cut'],
            'held'     => count($list['presets']),
        ];

        return Result::successWithArray($said, 'Listed ' . count($ofKind) . ' online presets' . ($problem === null ? '.' : ' from a kept list, because ' . $problem->value . '.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What a request answers once it has the turn, unless the setting was turned off while it waited.
     *
     * @template T
     * @param Closure(): Result<T> $ask
     * @return Result<T>
     */
    private function inTurn(Closure $ask): Result
    {
        return $this->turn->hold(fn(): Result => $this->isOn() ? $ask() : $this->off()) ?? self::busy();
    }

    /** @return Result<never> */
    private static function busy(): Result
    {
        return self::failure(OnlinePresetProblem::Busy, LogLevel::Notice);
    }

    /** @return Result<never> */
    private static function failure(OnlinePresetProblem $problem, LogLevel $level): Result
    {
        return Result::commandFailure($problem->sentence(), $level)->withFailureReason($problem)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private function off(): Result
    {
        $this->store->forget();

        return Result::invalidArgumentFailure(OnlinePresetProblem::Off->sentence(), LogLevel::Debug)->withFailureReason(OnlinePresetProblem::Off)->withCategory(LogCategory::forClass(self::class));
    }
}
