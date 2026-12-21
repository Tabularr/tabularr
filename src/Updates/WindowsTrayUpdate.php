<?php

declare(strict_types=1);

namespace App\Updates;

use App\Config\AppDataRoot;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use Closure;

/**
 * Asks the Tabularr tray icon of the people signed in to Windows to start a checked Setup, for a
 * Windows service whose account is not an administrator.
 *
 * Such a service runs in session 0, where Windows shows no administrator prompt, so it cannot start
 * Setup. The tray icon runs in each signed-in person's session, where the prompt shows. The service
 * downloads and checks the Setup into its update folder as before and writes a request into the
 * `tray` folder beside it. Setup makes that folder readable by every account and lets each one add
 * a file of its own, and the update folder readable, while only the service's account and
 * administrators may change them, so the Setup a tray starts comes from a folder the person cannot
 * write.
 *
 * Each tray that sees the request writes an answer file: `asked` while it checks and asks, `waiting`
 * while another person's tray asks or while nobody can see its session's screen, `prompted` once its
 * person clicked and Windows asks to allow the installer, and then `no`, `failed` with the reason, or
 * `started`. Windows reports a question it closed because nobody answered as a No, so `no` covers
 * both. The trays ask one at a time, the first holding a claim file, so two Setups never start. One
 * whose session leaves its screen or is locked before its person's click goes back from `asked` to
 * `waiting` and lets the claim go, so the next tray on a screen asks. A tray checks the file against
 * the signed update feed itself before it asks, through deploy/windows/check-update-file.php, and
 * trusts nothing this process wrote but the names it looks up.
 *
 * docs/SECURITY.md "Updates from a service that is not an administrator" describes both halves.
 */
final readonly class WindowsTrayUpdate
{
    public const string FOLDER = AppDataRoot::TRAY_UPDATE_FOLDER;

    public const string REQUEST = AppDataRoot::TRAY_UPDATE_REQUEST;

    /** How long a tray has to say it saw the request. Every tray looks every 5 seconds. */
    private const int ASK_SECONDS = 30;

    /** How long the people asked have to answer, which is longer than anyone leaves the prompt open. */
    private const int ANSWER_SECONDS = 600;

    /**
     * How long Windows' own question may stay open after that time is up. Windows closes it after two
     * minutes, unless the computer is set to show it without the dimmed screen.
     */
    private const int PROMPT_SECONDS = 180;

    /** How long after the last answer another tray still has to say it asks. */
    private const int SETTLE_SECONDS = 15;

    /** The longest answer a tray writes, which is a state, an account, and a sentence. */
    private const int ANSWER_BYTES = 2048;

    /**
     * @param string|null $folder The tray folder, or null for the one in the data root's update folder.
     * @param Closure(): float|null $clock Seconds, for tests.
     * @param Closure(): void|null $pause Waits between two looks, for tests.
     */
    public function __construct(
        private ?string $folder = null,
        private ?Closure $clock = null,
        private ?Closure $pause = null,
        private int $askSeconds = self::ASK_SECONDS,
        private int $answerSeconds = self::ANSWER_SECONDS,
        private int $settleSeconds = self::SETTLE_SECONDS,
    ) {}

    /**
     * Writes the request, under another name first so a tray never reads half of it.
     *
     * @return Result<string|null> The request's token, which {@see await()} takes.
     */
    public function request(string $version, string $channel, string $feedUrl, string $setup, string $outcome): Result
    {
        $folder = $this->folder();
        $token = bin2hex(random_bytes(16));
        $request = $folder . DIRECTORY_SEPARATOR . self::REQUEST;
        $text = implode("\n", [$token, $version, $channel, $feedUrl, basename($setup), basename($outcome)]) . "\n";
        $written = (is_dir($folder) || @mkdir($folder, 0o770, true) || is_dir($folder))
            && @file_put_contents($request . '.new', $text) !== false
            && @rename($request . '.new', $request);
        if (!$written) {
            @unlink($request . '.new');

            return Result::fileSystemFailure(
                'Tabularr could not write its request for the tray icon to ' . LogText::path($folder) . NameMark::fromStars('. Run *Setup* again to make that folder.'),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($token, 'Asked the tray icons for ' . $version . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Waits until a tray started Setup, every tray that asked has its answer, or the time is up.
     *
     * When the time is up the request goes first and the answers are read after it, and a tray writes
     * `prompted` before it looks whether the request is still there. So a click either starts nothing
     * or is seen here, and then this waits for Windows' question, because the Setup it starts would
     * otherwise run after the task said that nobody answered.
     *
     * @return array{started: string, lines: list<string>} The account that started Setup, or '',
     *     and one sentence for each account that answered otherwise, or one that says why nobody did.
     */
    public function await(#[\SensitiveParameter] string $token): array
    {
        $start = $this->now();
        $changed = $start;
        $seen = [];
        $over = false;
        while (true) {
            $answers = $this->answers($token);
            foreach ($answers as $answer) {
                if ($answer['state'] === 'started') {
                    return ['started' => $answer['account'], 'lines' => []];
                }
            }
            if ($answers !== $seen) {
                $seen = $answers;
                $changed = $this->now();
            }
            $now = $this->now();
            if ($answers === [] && $now - $start >= $this->askSeconds) {
                return ['started' => '', 'lines' => ['No one is signed in to Windows with the Tabularr tray icon running, so nobody could be asked to allow the installer.']];
            }
            $asking = is_file($this->claimFile($token));
            foreach ($answers as $answer) {
                $asking = $asking || in_array($answer['state'], ['asked', 'waiting', 'prompted'], true);
            }
            if ($answers !== [] && !$asking && $now - $changed >= $this->settleSeconds) {
                return ['started' => '', 'lines' => array_map($this->sentence(...), $answers)];
            }
            if ($now - $start >= $this->answerSeconds && !$over) {
                $over = true;
                $this->takeTheRequestBack($token);
                $this->pause();
                continue;
            }
            $prompted = array_any($answers, static fn(array $answer): bool => $answer['state'] === 'prompted');
            if ($over && (!$prompted || $now - $start >= $this->answerSeconds + self::PROMPT_SECONDS)) {
                $lines = array_map($this->sentence(...), $answers);

                return ['started' => '', 'lines' => $lines !== [] ? $lines : [sprintf('No one allowed the installer within %d minutes.', intdiv($this->answerSeconds, 60))]];
            }
            $this->pause();
        }
    }

    /** Takes the request and every answer to it away, so no tray asks again. */
    public function withdraw(#[\SensitiveParameter] string $token): void
    {
        $folder = $this->folder();
        $this->takeTheRequestBack($token);
        foreach (glob($folder . DIRECTORY_SEPARATOR . 'answer-' . $token . '-*') ?: [] as $answer) {
            @unlink($answer);
        }
        @unlink($this->claimFile($token));
    }

    /** Takes the request away and leaves the answers to it. */
    private function takeTheRequestBack(#[\SensitiveParameter] string $token): void
    {
        $request = $this->folder() . DIRECTORY_SEPARATOR . self::REQUEST;
        $text = is_file($request) ? @file_get_contents($request, length: 64) : false;
        if (is_string($text) && hash_equals($token, strtok($text, "\n") ?: '')) {
            @unlink($request);
        }
    }

    public function folder(): string
    {
        return $this->folder ?? AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . AppDataRoot::UPDATES_FOLDER . DIRECTORY_SEPARATOR . self::FOLDER;
    }

    /** @return list<array{state: string, account: string, detail: string}> By file name, so two looks compare. */
    private function answers(#[\SensitiveParameter] string $token): array
    {
        $answers = [];
        $files = glob($this->folder() . DIRECTORY_SEPARATOR . 'answer-' . $token . '-*.txt') ?: [];
        sort($files);
        foreach ($files as $file) {
            clearstatcache(true, $file);
            $text = is_file($file) && !is_link($file) ? @file_get_contents($file, length: self::ANSWER_BYTES) : false;
            if (!is_string($text)) {
                continue;
            }
            [$state, $account, $detail] = array_pad(explode("\n", str_replace("\r", '', $text), 3), 3, '');
            if (in_array($state, ['asked', 'waiting', 'prompted', 'no', 'failed', 'started'], true)) {
                $answers[] = ['state' => $state, 'account' => self::plain($account, 256), 'detail' => self::plain($detail, 1024)];
            }
        }

        return $answers;
    }

    /** @param array{state: string, account: string, detail: string} $answer */
    private function sentence(array $answer): string
    {
        $account = $answer['account'] !== '' ? $answer['account'] : 'An account';

        return match ($answer['state']) {
            'no'     => $account . ' did not allow the installer when Windows asked.',
            'failed' => 'The tray icon of ' . $account . ' did not start the installer. ' . $answer['detail'],
            'prompted' => $account . ' did not answer when Windows asked to allow the installer. Allowing it there still installs the update.',
            default  => sprintf('%s did not answer within %d minutes.', $account, intdiv($this->answerSeconds, 60)),
        };
    }

    /** One line of text, without control characters, cut to a length. */
    private static function plain(string $text, int $length): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($text, 'UTF-8'))), 0, $length);
    }

    private function claimFile(#[\SensitiveParameter] string $token): string
    {
        return $this->folder() . DIRECTORY_SEPARATOR . 'claim-' . $token . '.txt';
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : hrtime(true) / 1e9;
    }

    private function pause(): void
    {
        if ($this->pause !== null) {
            ($this->pause)();

            return;
        }
        usleep(500_000);
    }
}
