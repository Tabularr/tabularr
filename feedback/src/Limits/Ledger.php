<?php

declare(strict_types=1);

namespace FeedbackSite\Limits;

use FeedbackSite\Form\FormToken;
use FeedbackSite\Form\Refusal;

/**
 * Counts the messages in one file, which holds no message and no plain address.
 *
 * A sender is a keyed hash of the address. The key is made new for each UTC day, and it and the
 * hashes of the day before go at the first request of a later day. The file also holds the times of
 * the last minute's messages, the secret that signs the forms, and the ids of the forms already
 * sent. A file that cannot be read starts again. A day has no total.
 *
 * @phpstan-type State array{secret: string, day: string, key: string, senders: array<string, int>, tries: list<int>, forms: array<string, int>, pending: array<string, int>}
 */
final readonly class Ledger
{
    /**
     * In any 60 seconds, from everyone. Several times the busiest minute a release day brings, and a
     * flood at this pace takes 11 hours to fill the store's ceiling.
     */
    public const int MESSAGES_A_MINUTE = 30;

    /** In a UTC day, from one sender, which is room enough for anyone who has something to say. */
    public const int MESSAGES_A_SENDER = 10;

    /**
     * An IPv6 household often holds many of the networks one sender is, so the block they are in has a limit too,
     * which leaves it the room of two senders.
     */
    public const int MESSAGES_A_BLOCK = 20;

    /** How long a message may take to be written before its form can be sent again. */
    public const int PENDING_SECONDS = 120;

    private const int DAY = 86_400;

    /** The file in the state folder that holds the sends, which the upload checks is not served. */
    public const string FILE = 'ledger.json';

    private const string LOCK = 'ledger.lock';

    /**
     * @param string $folder The folder of the file, outside the web root. It is made when missing.
     */
    public function __construct(
        private string $folder,
    ) {}

    /** The secret that signs the forms, or null when the file cannot be kept. */
    public function secret(int $now): ?string
    {
        return $this->change($now, static fn(array $state): array => [$state, $state['secret']]);
    }

    /**
     * Counts a message about to be kept, or says why it may not be.
     *
     * @return Reservation|Refusal The reservation to confirm once the message is kept, or to give back.
     */
    public function reserve(string $address, FormToken $form, int $now): Reservation|Refusal
    {
        return $this->change($now, static function (array $state) use ($address, $form, $now): array {
            $senders = self::senders($address, $state['key']);
            $refused = match (true) {
                isset($state['forms'][$form->id])                 => Refusal::SentBefore,
                ($state['pending'][$form->id] ?? 0) > $now        => Refusal::Sending,
                self::isOver($senders, $state['senders'])         => Refusal::SenderLimit,
                count($state['tries']) >= self::MESSAGES_A_MINUTE => Refusal::Busy,
                default                                           => null,
            };
            if ($refused !== null) {
                return [$state, $refused];
            }

            foreach (array_keys($senders) as $sender) {
                $state['senders'][$sender] = ($state['senders'][$sender] ?? 0) + 1;
            }
            $state['tries'][]            = $now;
            $state['pending'][$form->id] = $now + self::PENDING_SECONDS;

            return [$state, new Reservation($now, $state['day'], array_keys($senders), $form->id, $form->time + FormToken::LONGEST_SECONDS)];
        }) ?? Refusal::Unavailable;
    }

    /** Records that the message is kept, so its form is not sent again. */
    public function confirm(Reservation $reservation, int $now): void
    {
        $this->change($now, static function (array $state) use ($reservation): array {
            unset($state['pending'][$reservation->form]);
            $state['forms'][$reservation->form] = $reservation->formEnds;

            return [$state, true];
        });
    }

    /** Takes back the count of a message that could not be kept. The minute's total keeps it. */
    public function giveBack(Reservation $reservation, int $now): void
    {
        $this->change($now, static function (array $state) use ($reservation): array {
            unset($state['pending'][$reservation->form]);
            foreach ($state['day'] === $reservation->day ? $reservation->senders : [] as $sender) {
                $state['senders'][$sender] = max(0, ($state['senders'][$sender] ?? 0) - 1);
            }

            return [$state, true];
        });
    }

    /**
     * The senders an address counts as, with the most messages of each. An IPv6 address counts with
     * its /64 network, which is one household's at least, and with the /48 that network is in.
     *
     * @return array<string, int>
     */
    private static function senders(string $address, string $key): array
    {
        $bytes = filter_var($address, FILTER_VALIDATE_IP) === false ? '' : (string) inet_pton($address);
        $hash  = static fn(string $part): string => 's' . substr(hash_hmac('sha256', $part, $key), 0, 32);
        if (strlen($bytes) !== 16) {
            return [$hash($bytes) => self::MESSAGES_A_SENDER];
        }
        if (str_starts_with($bytes, str_repeat("\0", 10) . "\xff\xff")) {
            return [$hash(substr($bytes, 12)) => self::MESSAGES_A_SENDER];
        }

        return [$hash(substr($bytes, 0, 8)) => self::MESSAGES_A_SENDER, $hash(substr($bytes, 0, 6)) => self::MESSAGES_A_BLOCK];
    }

    /**
     * @param array<string, int> $limits
     * @param array<string, int> $counts
     */
    private static function isOver(array $limits, array $counts): bool
    {
        return array_any($limits, static fn(int $limit, string $sender): bool => ($counts[$sender] ?? 0) >= $limit);
    }

    /**
     * Changes the file under a lock and returns what the change gives, or null when the file cannot
     * be locked or written. The new text takes the file's place whole, so a cut-off write changes nothing.
     *
     * @template T
     * @param callable(State): array{State, T} $change
     * @return T|null
     */
    private function change(int $now, callable $change): mixed
    {
        if (!is_dir($this->folder) && !@mkdir($this->folder, 0o700, true) && !is_dir($this->folder)) {
            return null;
        }
        $lock = @fopen($this->folder . '/' . self::LOCK, 'c');
        if ($lock === false) {
            return null;
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                return null;
            }
            $path            = $this->folder . '/' . self::FILE;
            $before          = is_file($path) ? (string) file_get_contents($path) : '';
            [$after, $gives] = $change(self::current(self::parse($before), $now));
            $text            = json_encode($after, JSON_THROW_ON_ERROR);
            $written         = $text === $before
                || (@file_put_contents($path . '.new', $text) === strlen($text) && @rename($path . '.new', $path));

            return $written ? $gives : null;
        } finally {
            fclose($lock);
        }
    }

    /**
     * The state without what is too old to count. A request that waited past midnight never takes the
     * file back to the day before.
     *
     * @param State $state
     * @return State
     */
    private static function current(array $state, int $now): array
    {
        $within           = static fn(int $seconds): \Closure => static fn(int $time): bool => $time > $now - $seconds && $time <= $now + self::DAY;
        $state['tries']   = array_values(array_filter($state['tries'], $within(60)));
        $state['forms']   = array_filter($state['forms'], static fn(int $until): bool => $until >= $now);
        $state['pending'] = array_filter($state['pending'], static fn(int $until): bool => $until > $now);

        $day = gmdate('Y-m-d', $now);
        if ($day > $state['day'] || $state['day'] > gmdate('Y-m-d', $now + self::DAY)) {
            $state['day']     = $day;
            $state['key']     = bin2hex(random_bytes(32));
            $state['senders'] = [];
        }

        return $state;
    }

    /**
     * @return State
     */
    private static function parse(string $text): array
    {
        $data = json_decode($text, true);
        $data = is_array($data) ? $data : [];

        return [
            'secret'      => self::text($data, 'secret') ?: bin2hex(random_bytes(32)),
            'day'         => self::text($data, 'day'),
            'key'         => self::text($data, 'key') ?: bin2hex(random_bytes(32)),
            'senders'     => self::counts($data, 'senders'),
            'tries'       => array_values(self::counts($data, 'tries')),
            'forms'       => self::counts($data, 'forms'),
            'pending'     => self::counts($data, 'pending'),
        ];
    }

    /** @param array<mixed> $data */
    private static function text(array $data, string $name): string
    {
        $value = $data[$name] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * The whole numbers of a list in the data.
     *
     * @param array<mixed> $data
     * @return array<string, int>
     */
    private static function counts(array $data, string $name): array
    {
        $values = $data[$name] ?? null;
        $counts = [];
        foreach (is_array($values) ? $values : [] as $key => $value) {
            if (is_int($value)) {
                $counts[(string) $key] = $value;
            }
        }

        return $counts;
    }
}
