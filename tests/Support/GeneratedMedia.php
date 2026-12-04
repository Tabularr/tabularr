<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;
use Tests\Support\Logging\SpyLogger;

/** Makes small media files with the real tools, and reads them back, for the tests that need both. */
final readonly class GeneratedMedia
{
    public function __construct(
        public string $root,
        public SpyLogger $logger,
        public ResultHandler $handler,
        public CommandRunner $runner,
    ) {}

    /** @param list<string> $arguments */
    public function run(array $arguments): string
    {
        $process = new Process($arguments);
        $process->setTimeout(60);
        $code = $process->run();
        Assert::assertContains($code, $arguments[0] === 'mkvmerge' ? [0, 1] : [0], implode(' ', $arguments) . "\n" . $process->getErrorOutput() . $process->getOutput());

        return $process->getOutput();
    }

    /** @param list<string> $arguments */
    public function ffmpeg(array $arguments): void
    {
        $this->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', ...$arguments]);
    }

    /** The inputs of a four second picture and as many tones, for an ffmpeg command. */
    public const array PICTURE_AND_TONES = [
        '-f', 'lavfi', '-i', 'color=c=blue:s=64x64:r=25:d=4',
        '-f', 'lavfi', '-i', 'sine=frequency=440:duration=4',
        '-f', 'lavfi', '-i', 'sine=frequency=880:duration=4',
    ];

    public function subtitle(string $name = 'sub.srt'): string
    {
        file_put_contents($this->root . '/' . $name, "1\n00:00:00,100 --> 00:00:01,000\nOne\n\n2\n00:00:03,000 --> 00:00:03,800\nTwo\n");

        return $this->root . '/' . $name;
    }

    public function chapters(): string
    {
        file_put_contents($this->root . '/chapters.txt', ";FFMETADATA1\ntitle=Two Episodes\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=0\nEND=1500\ntitle=Opening\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=1500\nEND=4000\ntitle=Ending\n");

        return $this->root . '/chapters.txt';
    }

    public function cover(): string
    {
        $this->ffmpeg(['-f', 'lavfi', '-i', 'color=c=red:s=32x32:d=1', '-frames:v', '1', '-update', '1', $this->root . '/front.jpg']);

        return $this->root . '/front.jpg';
    }

    /**
     * The tracks as mkvmerge reads them, as `audio jpn Japanese D--`, where the letters are the
     * default, the forced, and the commentary flag.
     *
     * @return list<string>
     */
    public function matroskaTracks(string $path): array
    {
        $tracks = [];
        foreach ($this->rows($this->document($this->run(['mkvmerge', '-J', $path])), 'tracks') as $track) {
            $properties = is_array($track['properties'] ?? null) ? $track['properties'] : [];
            $flag = static fn(string $name, string $letter): string => ($properties[$name] ?? false) === true ? $letter : '-';
            $tracks[] = implode(' ', [
                self::text($track['type'] ?? null),
                self::text($properties['language'] ?? null),
                self::text($properties['track_name'] ?? null),
                $flag('default_track', 'D') . $flag('forced_track', 'F') . $flag('flag_commentary', 'C'),
            ]);
        }

        return $tracks;
    }

    /** @return list<string> */
    public function attachments(string $path): array
    {
        return array_map(
            static fn(array $attachment): string => self::text($attachment['file_name'] ?? null) . ' ' . self::text($attachment['content_type'] ?? null),
            $this->rows($this->document($this->run(['mkvmerge', '-J', $path])), 'attachments'),
        );
    }

    /**
     * The chapters as `Opening 0.0-1.5`.
     *
     * @return list<string>
     */
    public function chapterNames(string $path): array
    {
        $names = [];
        foreach ($this->rows($this->document($this->run(['ffprobe', '-v', 'error', '-show_chapters', '-of', 'json', $path])), 'chapters') as $chapter) {
            $tags = is_array($chapter['tags'] ?? null) ? $chapter['tags'] : [];
            $names[] = sprintf('%s %.1f-%.1f', self::text($tags['title'] ?? null), (float) self::text($chapter['start_time'] ?? null), (float) self::text($chapter['end_time'] ?? null));
        }

        return $names;
    }

    /**
     * The streams as ffprobe reads them.
     *
     * @return list<array<array-key, mixed>>
     */
    public function streams(string $path): array
    {
        return $this->rows($this->document($this->run(['ffprobe', '-v', 'error', '-show_streams', '-of', 'json', $path])), 'streams');
    }

    /** @return array<array-key, mixed> */
    private function document(string $json): array
    {
        $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($document) ? $document : [];
    }

    /**
     * @param array<array-key, mixed> $document
     * @return list<array<array-key, mixed>>
     */
    private function rows(array $document, string $key): array
    {
        return array_values(array_filter(is_array($document[$key] ?? null) ? $document[$key] : [], is_array(...)));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
