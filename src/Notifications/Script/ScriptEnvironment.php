<?php

declare(strict_types=1);

namespace App\Notifications\Script;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The variables a script receives for one delivery, read from the envelope it is sent.
 *
 * Every run carries the event's id, type and sentence. The subject's ids and server path
 * follow where the event has them, and a value the envelope holds as null is left out. The
 * rest of the envelope is on standard input, which keeps the block small, because Windows
 * copies it into a fixed buffer.
 *
 * The envelope holds U+FFFD for a byte of a path that is not UTF-8, so a path with one can name
 * another file. A script opens the path it is given, so such a variable is left out and the
 * subject's id says which file it is.
 */
final class ScriptEnvironment
{
    public const string EVENT_ID = 'TABULARR_EVENT_ID';
    public const string EVENT_TYPE = 'TABULARR_EVENT_TYPE';
    public const string EVENT_MESSAGE = 'TABULARR_EVENT_MESSAGE';
    public const string JOB_ID = 'TABULARR_JOB_ID';
    public const string TASK_KEY = 'TABULARR_TASK_KEY';
    public const string CHANGE = 'TABULARR_CHANGE';
    public const string FILE_ID = 'TABULARR_FILE_ID';
    public const string FILE_PATH = 'TABULARR_FILE_PATH';
    public const string PREVIOUS_FILE_ID = 'TABULARR_PREVIOUS_FILE_ID';
    public const string TITLE_ID = 'TABULARR_TITLE_ID';
    public const string TITLE_PATH = 'TABULARR_TITLE_PATH';
    public const string LIBRARY_KEY = 'TABULARR_LIBRARY_KEY';
    public const string LIBRARY_KEYS = 'TABULARR_LIBRARY_KEYS';
    public const string HEALTH_KEY = 'TABULARR_HEALTH_KEY';
    public const string HEALTH_SEVERITY = 'TABULARR_HEALTH_SEVERITY';
    public const string LATEST_VERSION = 'TABULARR_LATEST_VERSION';
    public const string TARGET_ID = 'TABULARR_TARGET_ID';

    private function __construct() {}

    /**
     * The variables for the envelope `$body`. A body that is not a JSON object yields none,
     * which no stored delivery is.
     *
     * @return array<string, string>
     */
    public static function forEnvelope(string $body): array
    {
        $envelope = Json::decodeObjectOrEmpty($body);
        $data = is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
        $job = is_array($data['job'] ?? null) ? $data['job'] : [];
        $files = is_array($data['files'] ?? null) ? $data['files'] : [];
        $file = is_array($files[0] ?? null) ? $files[0] : [];
        $title = is_array($data['title'] ?? null) ? $data['title'] : [];
        $issue = is_array($data['issue'] ?? null) ? $data['issue'] : [];
        $target = is_array($data['target'] ?? null) ? $data['target'] : [];
        $libraryKeys = is_array($data['libraryKeys'] ?? null) ? Cast::toTrimmedNonEmptyStringList($data['libraryKeys']) : null;

        $variables = [
            self::EVENT_ID         => $envelope['id'] ?? null,
            self::EVENT_TYPE       => $envelope['type'] ?? null,
            self::EVENT_MESSAGE    => $envelope['message'] ?? null,
            self::JOB_ID           => $job['id'] ?? $data['jobId'] ?? null,
            self::TASK_KEY         => $job['taskKey'] ?? $data['taskKey'] ?? null,
            self::CHANGE           => $data['change'] ?? null,
            self::FILE_ID          => $file['id'] ?? null,
            self::FILE_PATH        => $file['path'] ?? null,
            self::PREVIOUS_FILE_ID => $data['previousFileId'] ?? null,
            self::TITLE_ID         => $title['id'] ?? null,
            self::TITLE_PATH       => $title['path'] ?? null,
            self::LIBRARY_KEY      => $title['libraryKey'] ?? null,
            self::LIBRARY_KEYS     => $libraryKeys === null ? null : implode(',', $libraryKeys),
            self::HEALTH_KEY       => $issue['key'] ?? null,
            self::HEALTH_SEVERITY  => $issue['severity'] ?? null,
            self::LATEST_VERSION   => $data['latestVersion'] ?? null,
            self::TARGET_ID        => $target['id'] ?? null,
        ];

        $environment = [];
        foreach ($variables as $name => $value) {
            if (in_array($name, [self::FILE_PATH, self::TITLE_PATH], true) && str_contains(Cast::toString($value), "\u{FFFD}")) {
                continue;
            }
            if (is_string($value) || is_int($value)) {
                $environment[$name] = (string) $value;
            }
        }

        return $environment;
    }
}
