<?php

declare(strict_types=1);

namespace FeedbackSite\Host;

use SensitiveParameter;

/**
 * What the operator writes into `private/config.json`, beside the web root, which no upload carries.
 *
 * Without the file the form keeps nothing and says that it is not working. Without the operator's
 * GitHub id and the GitHub App, the Inbox is off and every address under it is not found.
 */
final readonly class FeedbackConfig
{
    /** The folder the operator makes and an upload leaves alone, relative to the tree. */
    public const string FOLDER = 'private';

    public const string FILE = self::FOLDER . '/config.json';

    /** Where the operator reads the messages, below the website's address. */
    public const string INBOX = '/inbox';

    /** The settings that are text, with the section each is in. */
    private const array TEXTS = ['url', 'database.host', 'database.name', 'database.user', 'database.password'];

    /** The settings of the GitHub App the operator signs in to the Inbox with. */
    private const array GITHUB = ['github.client_id', 'github.client_secret'];

    /**
     * @param string   $url      The website's own address, without a path.
     * @param int|null $operator The operator's numeric GitHub id, or null when the Inbox is off.
     */
    private function __construct(
        public string $url,
        public string $databaseHost,
        public int $databasePort,
        public string $databaseName,
        public string $databaseUser,
        #[SensitiveParameter]
        public string $databasePassword,
        public ?int $operator = null,
        public string $clientId = '',
        #[SensitiveParameter]
        public string $clientSecret = '',
        #[SensitiveParameter]
        public string $mailPassword = '',
    ) {}

    /**
     * The config of a tree, null when the operator has not written one, or what is wrong with it. The
     * sentence names the setting and no value.
     */
    public static function load(string $root): self|string|null
    {
        $file = $root . '/' . self::FILE;
        if (!is_file($file)) {
            return null;
        }
        $text = @file_get_contents($file);

        return $text === false ? 'The config file cannot be read.' : self::fromJson($text);
    }

    public static function fromJson(#[SensitiveParameter] string $json): self|string
    {
        $data = json_decode($json, true, 8);
        if (!is_array($data)) {
            return 'The config file is not JSON. Look for a missing comma or quotation mark.';
        }
        $texts = [];
        foreach (self::TEXTS as $name) {
            [$section, $key] = [...explode('.', $name), ''];
            $value           = $key === '' ? $data[$section] ?? null : (is_array($data[$section] ?? null) ? $data[$section][$key] ?? null : null);
            if (!is_string($value) || trim($value) === '') {
                return "{$name} is missing.";
            }
            $texts[$name] = $value;
        }
        $port  = is_array($data['database']) ? $data['database']['port'] ?? 3306 : 3306;
        $inbox = self::inboxOf($data);
        if (is_string($inbox)) {
            return $inbox;
        }
        $mailPassword = self::mailPasswordOf($data);

        return match (true) {
            preg_match('~^https://[a-z0-9.-]+(?::\d+)?$~D', $texts['url']) !== 1 => 'url must be an https address without a path and without a slash at its end.',
            !is_int($port) || $port < 1 || $port > 65_535                        => 'database.port must be a number without quotation marks, or left out for 3306.',
            $mailPassword === null                                               => 'mail.password must be text in quotation marks.',
            default                                                              => new self(
                $texts['url'],
                $texts['database.host'],
                $port,
                $texts['database.name'],
                $texts['database.user'],
                $texts['database.password'],
                ...$inbox,
                mailPassword: $mailPassword,
            ),
        };
    }

    /**
     * The operator and the GitHub App, empty when neither is named, or what is wrong with them.
     *
     * @param array<mixed> $data
     * @return array{operator?: int, clientId?: string, clientSecret?: string}|string
     */
    private static function inboxOf(#[SensitiveParameter] array $data): array|string
    {
        $operator = $data['operator_github_id'] ?? null;
        $github   = $data['github'] ?? null;
        if ($operator === null && $github === null) {
            return [];
        }
        if (!is_int($operator) || $operator < 1) {
            return $operator === null
                ? 'operator_github_id is missing. The Inbox needs it beside github.'
                : 'operator_github_id must be the number of your GitHub account, without quotation marks.';
        }
        $texts = [];
        foreach (self::GITHUB as $name) {
            $value = is_array($github) ? $github[explode('.', $name)[1]] ?? null : null;
            if (!is_string($value) || trim($value) === '') {
                return "{$name} is missing. The Inbox needs it beside operator_github_id.";
            }
            $texts[] = $value;
        }

        return ['operator' => $operator, 'clientId' => $texts[0], 'clientSecret' => $texts[1]];
    }

    /**
     * The password of the mailbox noreply@tabularr.com, under `mail.password`, which is empty until the
     * operator fills it. An empty one keeps the site running and sends no mail, and the host check says so.
     *
     * @param array<mixed> $data
     */
    private static function mailPasswordOf(#[SensitiveParameter] array $data): ?string
    {
        $password = is_array($data['mail'] ?? null) ? $data['mail']['password'] ?? '' : '';

        return is_string($password) ? $password : null;
    }

    /** Whether the operator can sign in to the Inbox. */
    public function hasInbox(): bool
    {
        return $this->operator !== null;
    }

    /** The address of the Inbox, which a notice links to. */
    public function inbox(): string
    {
        return $this->url . self::INBOX;
    }
}
