<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Core\Utils\NameMark;
use App\Updates\WindowsTrayUpdate;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A Windows service whose account is not an administrator asks the tray icon of each signed-in
 * person to start the checked Setup, and keeps the download, saying why, when nobody does.
 */
final class WindowsTrayUpdateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder;

    private float $time = 0.0;

    /** @var list<callable(float): void> What the trays write at a time, in seconds. */
    private array $trays = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->createTemporaryDirectory('tray-update');
    }

    public function testTheRequestNamesTheReleaseAndTheFilesByNameAlone(): void
    {
        $token = $this->ask();

        self::assertSame(
            $token . "\n0.2.0.200-beta\nbeta\nhttps://tabularr.com/updates.json\nTabularr.0.2.0.200-beta.windows-x64-setup.exe\nupdate-outcome-0.2.0.100-beta.txt\n",
            file_get_contents($this->folder . '/request.txt'),
        );
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $token);
    }

    public function testNobodyToAskKeepsTheDownloadAndSaysWhy(): void
    {
        $answer = $this->update()->await($this->ask());

        self::assertSame(['started' => '', 'lines' => ['No one is signed in to Windows with the Tabularr tray icon running, so nobody could be asked to allow the installer.']], $answer);
        self::assertSame(30.0, $this->time, 'A tray looks every 5 seconds, so 30 seconds without an answer means there is none.');
    }

    public function testATrayThatStartedSetupEndsTheWait(): void
    {
        $token = $this->ask();
        $this->at(6, fn() => $this->answer($token, 'alex', 'asked'));
        $this->at(40, fn() => $this->answer($token, 'alex', 'started'));

        self::assertSame(['started' => 'alex', 'lines' => []], $this->update()->await($token));
    }

    /** Two people are asked one at a time, and each answer is told. */
    public function testEveryAnswerIsToldWhenNobodyStartedSetup(): void
    {
        $token = $this->ask();
        $this->at(5, function () use ($token): void {
            $this->answer($token, 'alex', 'asked');
            $this->answer($token, 'sam', 'waiting');
            touch($this->folder . '/claim-' . $token . '.txt');
        });
        $this->at(60, function () use ($token): void {
            $this->answer($token, 'alex', 'no');
            unlink($this->folder . '/claim-' . $token . '.txt');
            $this->answer($token, 'sam', 'asked');
        });
        $this->at(70, fn() => $this->answer($token, 'sam', 'failed', 'The installer is not the one the update feed lists for 0.2.0.200-beta, so it was not started.'));

        self::assertSame(['started' => '', 'lines' => [
            'alex' . NameMark::fromStars(' answered *No* when Windows asked to allow the installer.'),
            'The tray icon of sam did not start the installer. The installer is not the one the update feed lists for 0.2.0.200-beta, so it was not started.',
        ]], $this->update()->await($token));
        self::assertGreaterThanOrEqual(85.0, $this->time, 'Another tray has time to say it asks after the last answer.');
    }

    public function testAPersonWhoNeverAnswersIsToldAfterTenMinutes(): void
    {
        $token = $this->ask();
        $this->at(5, fn() => $this->answer($token, 'alex', 'asked'));

        self::assertSame(['started' => '', 'lines' => ['alex did not answer within 10 minutes.']], $this->update()->await($token));
    }

    /**
     * A person who clicked just before the time was up has Windows' question open, which Windows closes
     * after two minutes, so the wait goes on until it is answered and says what became of it.
     */
    public function testAQuestionOfWindowsThatIsOpenWhenTheTimeIsUpIsWaitedFor(): void
    {
        $token = $this->ask();
        $this->at(5, fn() => $this->answer($token, 'alex', 'asked'));
        $this->at(590, fn() => $this->answer($token, 'alex', 'prompted'));
        $this->at(620, fn() => self::assertFileDoesNotExist($this->folder . '/request.txt', 'No icon may offer the installer any more.'));
        $this->at(660, fn() => $this->answer($token, 'alex', 'started'));

        self::assertSame(['started' => 'alex', 'lines' => []], $this->update()->await($token));
    }

    /** A click that lands as the wait ends is seen, because the answers are read again once the request is gone. */
    public function testAClickAsTheTimeRunsOutIsSeen(): void
    {
        $token = $this->ask();
        $this->at(5, fn() => $this->answer($token, 'alex', 'asked'));
        $this->at(601, fn() => $this->answer($token, 'alex', 'prompted'));
        $this->at(640, fn() => $this->answer($token, 'alex', 'no'));

        self::assertSame(
            ['started' => '', 'lines' => ['alex' . NameMark::fromStars(' answered *No* when Windows asked to allow the installer.')]],
            $this->update()->await($token),
        );
    }

    /** Where Windows leaves its question open with no end, the task ends and says what the question still does. */
    public function testAQuestionOfWindowsNobodyAnswersEndsTheWait(): void
    {
        $token = $this->ask();
        $this->at(5, fn() => $this->answer($token, 'alex', 'asked'));
        $this->at(300, fn() => $this->answer($token, 'alex', 'prompted'));

        self::assertSame(
            ['started' => '', 'lines' => ['alex did not answer when Windows asked to allow the installer. Allowing it there still installs the update.']],
            $this->update()->await($token),
        );
        self::assertLessThanOrEqual(785.0, $this->time);
    }

    public function testAnAnswerIsOneLineOfPlainTextHoweverItWasWritten(): void
    {
        $token = $this->ask();
        file_put_contents($this->folder . '/answer-' . $token . '-1.txt', "no\nalex\u{0007}<b>\r\n");
        file_put_contents($this->folder . '/answer-' . $token . '-2.txt', "installed everything\nsam\n");

        self::assertSame(['alex <b>' . NameMark::fromStars(' answered *No* when Windows asked to allow the installer.')], $this->update()->await($token)['lines']);
    }

    public function testWithdrawingTakesTheRequestAndItsAnswersAway(): void
    {
        $token = $this->ask();
        $this->answer($token, 'alex', 'no');
        touch($this->folder . '/claim-' . $token . '.txt');
        file_put_contents($this->folder . '/answer-0123-sam.txt', "no\nsam\n");

        $this->update()->withdraw($token);

        self::assertSame([$this->folder . '/answer-0123-sam.txt'], glob($this->folder . '/*'), 'Only another request\'s answer stays.');
    }

    private function ask(): string
    {
        $result = $this->update()->request(
            '0.2.0.200-beta',
            'beta',
            'https://tabularr.com/updates.json',
            'C:\\ProgramData\\Tabularr\\runtime\\updates\\Tabularr.0.2.0.200-beta.windows-x64-setup.exe',
            'C:\\ProgramData\\Tabularr\\runtime\\updates\\update-outcome-0.2.0.100-beta.txt',
        );
        self::assertTrue($result->isSuccess());

        return (string) $result->getValue();
    }

    private function answer(string $token, string $account, string $state, string $detail = ''): void
    {
        file_put_contents($this->folder . '/answer-' . $token . '-' . $account . '.txt', $state . "\n" . $account . "\n" . $detail . "\n");
    }

    /** @param callable(): void $write */
    private function at(float $second, callable $write): void
    {
        $this->trays[] = function (float $now) use ($second, $write): void {
            static $done = false;
            if (!$done && $now >= $second) {
                $done = true;
                $write();
            }
        };
    }

    private function update(): WindowsTrayUpdate
    {
        return new WindowsTrayUpdate(
            $this->folder,
            fn(): float => $this->time,
            function (): void {
                $this->time += 1.0;
                foreach ($this->trays as $tray) {
                    $tray($this->time);
                }
            },
        );
    }
}
