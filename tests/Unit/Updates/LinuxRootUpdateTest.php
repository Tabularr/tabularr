<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Core\AppVersion;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;
use App\Updates\LinuxRootUpdate;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * How Install Update on a Linux package asks the root updater for an update and reads its answer.
 *
 * The app writes a request that names the channel into the runtime folder its service owns, and
 * reads the outcome the updater writes into a folder only root can write. Each case stands in for
 * the updater by writing that outcome itself.
 */
final class LinuxRootUpdateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('linux-root-update');
        mkdir($this->root . '/run-tabularr');
        mkdir($this->root . '/run-update');
        touch($this->root . '/tabularr-update.path');
    }

    /** A Linux package with the updater's watch installed can update itself, and no other install can. */
    public function testItIsThereWhereThePackageInstalledTheWatch(): void
    {
        self::assertTrue($this->update()->isInstalled());
        self::assertFalse($this->update(linux: false)->isInstalled());
        unlink($this->root . '/tabularr-update.path');
        self::assertFalse($this->update()->isInstalled());
    }

    /** The request names the channel and a random token that the updater's answer carries back, and nothing else. */
    public function testTheRequestNamesTheChannelAndItsToken(): void
    {
        self::assertTrue($this->update()->request('beta')->isSuccess());

        self::assertMatchesRegularExpression('/\Abeta\n[0-9a-f]{32}\n\z/', (string) file_get_contents($this->root . '/run-tabularr/update-request'));
        self::assertSame(['update-request'], array_values(array_diff(scandir($this->root . '/run-tabularr') ?: [], ['.', '..'])));
    }

    public function testAMissingRuntimeFolderIsAFailureThatSaysSo(): void
    {
        rmdir($this->root . '/run-tabularr');

        $result = $this->update()->request('beta');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('so the updater could not be asked', $result->getMessage());
    }

    /** `checked` means the update passed every check and the package manager runs next, which stops Tabularr. */
    public function testCheckedIsASuccessThatNamesTheRelease(): void
    {
        $update = $this->update();
        $token = (string) $update->request('beta')->getValue();
        $this->answer("checked\n0.3.0.200-beta\n" . $this->token() . "\n");

        $result = $update->awaitOutcome($token);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('0.3.0.200-beta', $result->getValue());
    }

    public function testARefusalIsAFailureWithTheUpdatersReason(): void
    {
        $update = $this->update();
        $token = (string) $update->request('beta')->getValue();
        $this->answer("refused\nThe update feed is not signed, so nothing was installed.\n" . $this->token() . "\n");

        $result = $update->awaitOutcome($token);

        self::assertTrue($result->isFailure());
        self::assertSame('The update feed is not signed, so nothing was installed.', $result->getMessage());
        self::assertSame('The updater did not install the update. The update feed is not signed, so nothing was installed.', $update->lastRefusal());
    }

    /** An outcome without this request's token is an earlier update's, so it is not this one's answer. */
    public function testAnEarlierOutcomeIsNotTheAnswer(): void
    {
        $this->answer("refused\nAn earlier refusal.\n" . str_repeat('0', 32) . "\n");
        $update = $this->update();
        $token = (string) $update->request('beta')->getValue();

        $result = $update->awaitOutcome($token);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('did not start within', $result->getMessage());
    }

    /**
     * An updater that said `started` and then nothing more for the quiet time is given up on, while
     * one that says `started` again, as it does while it downloads, is waited for however long it
     * takes, because its download has no time limit as a whole.
     */
    public function testTheWaitGoesOnWhileTheUpdaterSaysItIsAtWork(): void
    {
        // The updater says started at each half second of this clock for three seconds, three times
        // the quiet time, and then checked. The clock moves only when the wait pauses, so the updater
        // is never late, however busy the computer is.
        $clock = new SettableMonotonicClock(0.0);
        $token = '';
        $said = -1;
        $update = $this->update(quietSeconds: 1, startWaitSeconds: 10, clock: $clock, pause: function (int $microseconds) use ($clock, &$token, &$said): void {
            $clock->advance($microseconds / 1e6);
            $half = (int) floor($clock->now() / 0.5);
            if ($half > $said) {
                $said = $half;
                $this->answer($half < 6 ? "started\n{$half}\n{$token}\n" : "checked\n0.3.0.200-beta\n{$token}\n");
            }
        });
        $token = (string) $update->request('beta')->getValue();

        $result = $update->awaitOutcome($token);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(3.0, $clock->now(), 'The wait ended at the answer, three times the quiet time after it began.');
    }

    /** The same wait ends once the updater has said nothing new for the quiet time, and no sooner. */
    public function testTheWaitEndsWhenTheQuietTimeHasPassedSinceTheUpdaterLastSpoke(): void
    {
        $clock = new SettableMonotonicClock(0.0);
        $update = $this->update(quietSeconds: 60, startWaitSeconds: 10, clock: $clock, pause: static function (int $microseconds) use ($clock): void {
            $clock->advance($microseconds / 1e6);
        });
        $token = (string) $update->request('beta')->getValue();
        $this->answer("started\n1\n" . $token . "\n");

        $result = $update->awaitOutcome($token);

        self::assertStringContainsString('has said nothing for 1 minutes', $result->getMessage());
        self::assertSame(60.0, $clock->now());
    }

    public function testAnUpdaterThatFallsSilentIsGivenUpOn(): void
    {
        $update = $this->update(quietSeconds: 0);
        $token = (string) $update->request('beta')->getValue();
        $this->answer("started\n\n" . $this->token() . "\n");

        $result = $update->awaitOutcome($token);

        self::assertTrue($result->isFailure());
        self::assertSame(
            "Tabularr's updater has said nothing for 0 minutes while it downloaded and checked the update, so Tabularr stopped waiting for it."
            . ' What it last did is in its log, which journalctl -u tabularr-update shows.',
            $result->getMessage(),
        );
    }

    public function testAnUpdaterThatNeverStartsIsAFailureThatSaysWhatToTurnOn(): void
    {
        $update = $this->update();
        $token = (string) $update->request('beta')->getValue();

        $result = $update->awaitOutcome($token);

        self::assertTrue($result->isFailure());
        self::assertSame(
            "Tabularr's updater did not start within 0 seconds, so nothing was installed. Its watch may be turned off,"
            . ' which sudo systemctl enable --now tabularr-update.path turns on.',
            $result->getMessage(),
        );
    }

    /** A finished update and a run that is still going have no refusal to show. */
    public function testOnlyARefusalOrAFailureIsShown(): void
    {
        self::assertTrue($this->update()->request('beta')->isSuccess());
        foreach (["started\n\n", "checked\n0.3.0.200-beta\n", "installed\n0.3.0.200-beta\n"] as $outcome) {
            $this->answer(str_replace("\n\n", "\n", $outcome . $this->token() . "\n"));
            self::assertSame('', $this->update()->lastRefusal());
        }
        $this->answer("failed\nThe package manager did not install 0.3.0.200-beta.\n" . $this->token() . "\n");
        self::assertSame('The updater did not install the update. The package manager did not install 0.3.0.200-beta.', $this->update()->lastRefusal());
    }

    /**
     * Last Update shows only the answer to the request this installation's own Install Update wrote,
     * so a run that root or a person started outside the card, which carries another token or none,
     * shows nothing.
     */
    public function testLastUpdateShowsOnlyTheAnswerToThisInstallsOwnRequest(): void
    {
        $this->answer("refused\nA run root started.\n");
        self::assertSame('', $this->update()->lastRefusal(), 'No request was written, so no answer is the card\'s own.');

        self::assertTrue($this->update()->request('beta')->isSuccess());
        $this->answer("refused\nA run root started.\n");
        self::assertSame('', $this->update()->lastRefusal(), 'An answer without a token is not the card\'s.');
        $this->answer("refused\nAnother request's answer.\n" . str_repeat('9', 32) . "\n");
        self::assertSame('', $this->update()->lastRefusal(), 'An answer with another token is not the card\'s.');

        $this->answer("refused\nThe card's own answer.\n" . $this->token() . "\n");
        self::assertSame('The updater did not install the update. The card\'s own answer.', $this->update()->lastRefusal());
    }

    /** A stop names the request's token, so the updater stops only the update it was asked for. */
    public function testAStopNamesTheRequestsToken(): void
    {
        $update = $this->update();
        $token = (string) $update->request('beta')->getValue();

        self::assertTrue($update->cancel($token)->isSuccess());

        self::assertSame($token . "\n", file_get_contents($this->root . '/run-tabularr/update-stop'));
    }

    private function update(bool $linux = true, int $quietSeconds = 600, int $startWaitSeconds = 0, MonotonicClock $clock = new SystemMonotonicClock(), ?\Closure $pause = null): LinuxRootUpdate
    {
        return new LinuxRootUpdate(
            $this->root . '/run-tabularr/update-request',
            $this->root . '/run-update',
            $this->root . '/tabularr-update.path',
            $linux,
            startWaitSeconds: $startWaitSeconds,
            ownRequest: $this->root . '/own-request',
            quietSeconds: $quietSeconds,
            clock: $clock,
            pause: $pause,
        );
    }

    private function token(): string
    {
        return explode("\n", (string) file_get_contents($this->root . '/run-tabularr/update-request') . "\n")[1];
    }

    /** Writes the outcome as the updater does, under a new name and then over the old one. */
    private function answer(string $outcome): void
    {
        $file = $this->root . '/run-update/outcome-' . preg_replace('/[^A-Za-z0-9._-]/', '_', AppVersion::full()) . '.txt';
        file_put_contents($file . '.new', $outcome);
        @unlink($file);
        rename($file . '.new', $file);
    }
}
