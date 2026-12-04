<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications\Script;

use App\Notifications\Script\ScriptEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The variables a script receives for each event type, read from the `webhooks` examples of
 * `api/openapi.yaml`, so every documented payload is covered and a null value is left out.
 */
final class ScriptEnvironmentTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, string>}> */
    public static function examples(): iterable
    {
        $expected = [
            'task.finished'    => [ScriptEnvironment::JOB_ID => '799', ScriptEnvironment::TASK_KEY => '3bb18fdb'],
            'task.failed'      => [ScriptEnvironment::JOB_ID => '43880', ScriptEnvironment::TASK_KEY => '4f522198'],
            'file.changed'     => [ScriptEnvironment::JOB_ID => '799', ScriptEnvironment::TASK_KEY => '3bb18fdb', ScriptEnvironment::CHANGE => 'renamed', ScriptEnvironment::PREVIOUS_FILE_ID => '90387'],
            'title.added'      => [ScriptEnvironment::TITLE_ID => '5310', ScriptEnvironment::TITLE_PATH => '/media/series/Pioneer One', ScriptEnvironment::LIBRARY_KEY => 'series'],
            'scan.finished'    => [ScriptEnvironment::JOB_ID => '812', ScriptEnvironment::TASK_KEY => 'bb3ab062', ScriptEnvironment::LIBRARY_KEYS => 'series'],
            'health.alert'     => [ScriptEnvironment::HEALTH_KEY => 'tool.ffmpeg', ScriptEnvironment::HEALTH_SEVERITY => 'error'],
            'update.available' => [ScriptEnvironment::LATEST_VERSION => '0.1.0.9205-beta'],
            'test'             => [ScriptEnvironment::TARGET_ID => '3'],
        ];
        $document = Yaml::parseFile(dirname(__DIR__, 4) . '/api/openapi.yaml');
        $webhooks = is_array($document) && is_array($document['webhooks'] ?? null) ? $document['webhooks'] : [];
        self::assertNotSame([], $webhooks);
        foreach ($webhooks as $type => $webhook) {
            foreach (self::examplesOf($webhook) as $name => $value) {
                yield $type . ' ' . $name => [(string) json_encode($value), $expected[$type] ?? []];
            }
        }
    }

    /** @param array<string, string> $subject */
    #[DataProvider('examples')]
    public function testEachEventCarriesItsIdsTypeSentenceAndSubject(string $body, array $subject): void
    {
        $envelope = json_decode($body, true);
        self::assertIsArray($envelope);

        $variables = ScriptEnvironment::forEnvelope($body);

        self::assertSame($envelope['id'], $variables[ScriptEnvironment::EVENT_ID]);
        self::assertSame($envelope['type'], $variables[ScriptEnvironment::EVENT_TYPE]);
        self::assertSame($envelope['message'], $variables[ScriptEnvironment::EVENT_MESSAGE]);
        foreach ($subject as $name => $value) {
            self::assertSame($value, $variables[$name] ?? null, $name);
        }
        foreach ($variables as $name => $value) {
            self::assertStringStartsWith('TABULARR_', $name);
        }
    }

    public function testAChangedFileCarriesItsFirstVersionsIdAndPath(): void
    {
        $variables = ScriptEnvironment::forEnvelope((string) json_encode([
            'id' => 'e', 'type' => 'file.changed', 'message' => 'm',
            'data' => ['change' => 'split', 'jobId' => 7, 'taskKey' => 'k', 'previousFileId' => null, 'files' => [['id' => 11, 'path' => '/media/a.mkv'], ['id' => 12, 'path' => '/media/b.mkv']]],
        ]));

        self::assertSame('11', $variables[ScriptEnvironment::FILE_ID]);
        self::assertSame('/media/a.mkv', $variables[ScriptEnvironment::FILE_PATH]);
        self::assertArrayNotHasKey(ScriptEnvironment::PREVIOUS_FILE_ID, $variables);
    }

    /**
     * The example values of one `webhooks` entry, by example name.
     *
     * @return array<array-key, mixed>
     */
    private static function examplesOf(mixed $webhook): array
    {
        $path = ['post', 'requestBody', 'content', 'application/json', 'examples'];
        $node = $webhook;
        foreach ($path as $key) {
            $node = is_array($node) ? $node[$key] ?? null : null;
        }
        $values = [];
        foreach (is_array($node) ? $node : [] as $name => $example) {
            $values[$name] = is_array($example) ? $example['value'] ?? null : null;
        }

        return $values;
    }

    public function testABodyThatIsNotAnObjectCarriesNothing(): void
    {
        self::assertSame([], ScriptEnvironment::forEnvelope('not json'));
    }

    /** The envelope holds U+FFFD for such a byte, and a script would open the file that names. */
    public function testAPathTheEnvelopeCouldNotHoldIsLeftOut(): void
    {
        $variables = ScriptEnvironment::forEnvelope((string) json_encode(['id' => 'x', 'type' => 'file.changed', 'message' => "Renamed Film \u{FFFD}.mkv.", 'data' => [
            'files' => [['id' => 8, 'path' => "/media/Film \u{FFFD}.mkv"]],
            'title' => ['id' => 2, 'path' => '/media/Twins'],
        ]]));

        self::assertArrayNotHasKey(ScriptEnvironment::FILE_PATH, $variables);
        self::assertSame('8', $variables[ScriptEnvironment::FILE_ID]);
        self::assertSame('/media/Twins', $variables[ScriptEnvironment::TITLE_PATH]);
        self::assertSame("Renamed Film \u{FFFD}.mkv.", $variables[ScriptEnvironment::EVENT_MESSAGE]);
    }
}
