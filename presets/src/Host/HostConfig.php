<?php

declare(strict_types=1);

namespace PresetSite\Host;

use SensitiveParameter;

/**
 * What the operator writes into `private/config.json`, which lies above the web root.
 *
 * Without the file, the site shows the app's own templates and has no account, form, or database.
 */
final readonly class HostConfig
{
    /** The folder the operator makes and an upload leaves alone, relative to the tree. */
    public const string FOLDER = 'private';

    public const string FILE = self::FOLDER . '/config.json';

    /** The settings that are text, with the section each is in. */
    private const array TEXTS = [
        'url', 'database.host', 'database.name', 'database.user', 'database.password', 'github.client_id', 'github.client_secret', 'github.webhook_secret',
    ];

    /** Shorter than any secret GitHub or the operator makes. */
    private const int SHORTEST_SECRET = 16;

    /**
     * @param string $url   The site's own address, without a path.
     * @param bool   $open  Whether everyone can sign in, or the operator alone.
     * @param int    $operator The operator's numeric GitHub id, which alone opens what is the operator's.
     */
    private function __construct(
        public string $url,
        public bool $open,
        public int $operator,
        public string $databaseHost,
        public string $databaseName,
        public string $databaseUser,
        #[SensitiveParameter]
        public string $databasePassword,
        public string $clientId,
        #[SensitiveParameter]
        public string $clientSecret,
        #[SensitiveParameter]
        public string $webhookSecret,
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
        $text = file_get_contents($file);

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
        $operator = $data['operator_github_id'] ?? null;
        $open  = $data['open'] ?? null;
        $mailPassword = self::mailPasswordOf($data);

        return match (true) {
            !is_int($operator) || $operator < 1                                        => 'operator_github_id must be a number without quotation marks.',
            !is_bool($open)                                                      => 'open must be true or false, without quotation marks.',
            preg_match('~^https://[a-z0-9.-]+(?::\d+)?$~D', $texts['url']) !== 1 => 'url must be an https address without a path and without a slash at its end.',
            strlen($texts['github.client_secret']) < self::SHORTEST_SECRET       => 'github.client_secret is too short.',
            strlen($texts['github.webhook_secret']) < self::SHORTEST_SECRET      => 'github.webhook_secret is too short.',
            $mailPassword === null                                               => 'mail.password must be text in quotation marks.',
            default                                                              => new self(
                $texts['url'],
                $open,
                $operator,
                $texts['database.host'],
                $texts['database.name'],
                $texts['database.user'],
                $texts['database.password'],
                $texts['github.client_id'],
                $texts['github.client_secret'],
                $texts['github.webhook_secret'],
                $mailPassword,
            ),
        };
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
}
