<?php

declare(strict_types=1);

namespace Tests\Support\Bazarr;

use App\Web\Http\Request;

/**
 * Calls a trigger the way Bazarr's external webhook calls it, so a test reaches Tabularr with
 * the exact request a real Bazarr sends and no Bazarr runs.
 *
 * Each shape follows Bazarr's source at its tag, `bazarr/utilities/autopulse_webhook.py`,
 * `call_external_webhook()`: a GET to the saved address with `?` and Python's
 * `urlencode(params)` appended, the query values in the order the source's dict lists them,
 * Basic credentials when both a username and a password are saved, and the User-Agent
 * `Bazarr`. 1.5.6 and 1.6.0 send `path` alone, the folder of the video. 1.6.2 adds
 * `action_type`, `language`, `media_type`, `subtitle_path`, and `media_path`.
 *
 * The values the callers pass follow the source too. After a download, `subtitles/processing.py`
 * sends `language_from_alpha3(...)`, a name such as `English`, and `media_type` `series` or
 * `movie`. After an extraction of an embedded track, which 1.6.2 also reports as `add`,
 * `subtitles/embedded.py` sends the subzero language as text, a code such as `en` or
 * `en:forced`, and `media_type` `episode` or `movie`. After a deletion,
 * `subtitles/tools/delete.py` sends the two-letter code with `:hi` or `:forced` and `media_type`
 * `series` or `movie`. Every path is the path as Bazarr sees it.
 */
final class BazarrWebhookStandIn
{
    public const string V1_5_6 = '1.5.6';
    public const string V1_6_0 = '1.6.0';
    public const string V1_6_2 = '1.6.2';

    /** The releases whose call names only the folder. */
    public const array FOLDER_ONLY = [self::V1_5_6, self::V1_6_0];

    public function __construct(
        private readonly string $webhookUrl,
        private readonly string $username = 'token',
        private readonly string $password = '',
    ) {}

    /** The call after Bazarr downloads or upgrades a subtitle from a provider. */
    public function download(string $version, string $subtitlePath, string $mediaPath, string $languageName, bool $movie = false): Request
    {
        return $this->call($version, $subtitlePath, $mediaPath, $languageName, $movie ? 'movie' : 'series', 'add');
    }

    /** The call after Bazarr 1.6.2 extracts an embedded track to a file. Older releases never call for it. */
    public function extraction(string $subtitlePath, string $videoPath, string $languageCode, bool $movie = false): Request
    {
        return $this->call(self::V1_6_2, $subtitlePath, $videoPath, $languageCode, $movie ? 'movie' : 'episode', 'add');
    }

    /** The call after Bazarr deletes a subtitle. */
    public function deletion(string $version, string $subtitlePath, string $mediaPath, string $languageCode, bool $movie = false): Request
    {
        return $this->call($version, $subtitlePath, $mediaPath, $languageCode, $movie ? 'movie' : 'series', 'delete');
    }

    /** The address Bazarr requests, built as `f"{webhook_url}?{urlencode(params)}"` builds it. */
    public function url(string $version, string $subtitlePath, string $mediaPath, string $language, string $mediaType, string $actionType): string
    {
        $params = ['path' => self::dirname($mediaPath)];
        if (!in_array($version, self::FOLDER_ONLY, true)) {
            $params += [
                'action_type' => $actionType,
                'language' => $language,
                'media_type' => $mediaType,
                'subtitle_path' => $subtitlePath,
                'media_path' => $mediaPath,
            ];
        }

        return $this->webhookUrl . '?' . self::urlencode($params);
    }

    /**
     * Python's `urlencode()` with its default `quote_plus`: every byte but letters, digits, and
     * `_.-~` is escaped, a slash too, and a space becomes `+`.
     *
     * @param array<string, string> $params
     */
    public static function urlencode(array $params): string
    {
        $pairs = [];
        foreach ($params as $name => $value) {
            $pairs[] = self::quotePlus($name) . '=' . self::quotePlus($value);
        }

        return implode('&', $pairs);
    }

    private static function quotePlus(string $value): string
    {
        return str_replace('%20', '+', rawurlencode($value));
    }

    /** Python's `os.path.dirname()` on a POSIX path, which is what Bazarr runs on in a container. */
    private static function dirname(string $path): string
    {
        $slash = strrpos($path, '/');
        if ($slash === false) {
            return '';
        }
        $head = substr($path, 0, $slash + 1);

        return trim($head, '/') === '' ? $head : rtrim($head, '/');
    }

    private function call(string $version, string $subtitlePath, string $mediaPath, string $language, string $mediaType, string $actionType): Request
    {
        $url = $this->url($version, $subtitlePath, $mediaPath, $language, $mediaType, $actionType);
        $parts = parse_url($url);
        $uri = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        // PHP fills $_GET with parse_str's rules, which is what the app reads in production.
        parse_str($parts['query'] ?? '', $query);
        $headers = ['User-Agent' => 'Bazarr'];
        if ($this->username !== '' && $this->password !== '') {
            $headers['Authorization'] = 'Basic ' . base64_encode($this->username . ':' . $this->password);
        }

        $named = [];
        foreach ($query as $name => $value) {
            $named[(string) $name] = $value;
        }

        return Request::fromInputs(
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'HTTP_HOST' => $parts['host'] ?? 'localhost'],
            $named,
            [],
            $headers,
            static fn(int $maxBytes): string => '',
        );
    }
}
