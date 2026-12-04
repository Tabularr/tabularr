<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReleasedSchemas;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/released-schemas-core.php';

/**
 * Holds the code and `CHANGELOG.md` to the record of released schemas, and each rule of the record
 * to a case that breaks it.
 *
 * @phpstan-import-type Release from ReleasedSchemas
 * @phpstan-import-type Code from ReleasedSchemas
 */
final class ReleasedSchemasTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array HEADINGS = ['0.2.0-beta' => '2026-12-20', '0.1.1-beta' => '2026-12-05', '0.1.0-beta' => '2026-12-01'];

    /** One case for each release, so a landing sees a new problem while an older one stands. */
    #[DataProvider('recordedVersions')]
    public function testTheCodeKeepsToTheRecord(?string $version): void
    {
        $recorded = array_column(ReleasedSchemas::read(), 'version');
        $problems = ReleasedSchemas::problems(ReleasedSchemas::read(), self::changelogHeadings(), ReleasedSchemas::code());
        $named = static fn(string $problem): array => array_values(array_filter(
            $recorded,
            static fn(string $release): bool => preg_match('/(?<![\w.])' . preg_quote($release, '/') . '(?![\w-])/', $problem) === 1,
        ));

        self::assertSame([], array_values(array_filter(
            $problems,
            static fn(string $problem): bool => $version === null ? $named($problem) === [] : in_array($version, $named($problem), true),
        )));
    }

    /** @return iterable<string, array{string|null}> */
    public static function recordedVersions(): iterable
    {
        yield 'no release' => [null];
        foreach (ReleasedSchemas::read() as $release) {
            yield $release['version'] => [$release['version']];
        }
    }

    /** An empty record is right only while every dated heading is older than the record. */
    public function testTheRecordIsEmptyOnlyBeforeTheFirstPublicRelease(): void
    {
        $unrecorded = array_diff_key(self::changelogHeadings(), ReleasedSchemas::BEFORE_THE_RECORD);

        self::assertSame($unrecorded === [], ReleasedSchemas::read() === []);
    }

    public function testTheStepsAreAllRead(): void
    {
        $steps = array_keys(ReleasedSchemas::code()['steps']);

        self::assertContains('Steps/V82CleanSubtitlesTaskId', $steps);
        self::assertContains('RuntimeSteps/R10JobFileMatch', $steps);
        self::assertGreaterThan(160, count($steps));
    }

    public function testARecordWithEveryRuleKeptHasNoProblem(): void
    {
        self::assertSame([], self::problems());
    }

    #[DataProvider('brokenSchemas')]
    public function testAReleaseWithAWrongSchemaIsNamed(int $row, int $main, int $runtime, int $config, string $expected): void
    {
        $releases = [];
        foreach (self::releases() as $i => $release) {
            $releases[] = $i === $row ? ['main' => $main, 'runtime' => $runtime, 'config' => $config] + $release : $release;
        }

        self::assertStringContainsString($expected, implode("\n", self::problems($releases)));
    }

    /**
     * @return array<string, array{int, int, int, int, string}>
     */
    public static function brokenSchemas(): array
    {
        return [
            'a PATCH moves the main schema'    => [1, 200, 55, 4, '0.1.1-beta is a PATCH after 0.1.0-beta and moves the main schema from 199 to 200'],
            'a PATCH moves the runtime schema' => [1, 199, 56, 4, 'moves the runtime schema from 55 to 56'],
            'a PATCH moves the config schema'  => [1, 199, 55, 5, 'moves the config schema from 4 to 5'],
            'a release goes back'              => [2, 198, 55, 4, '0.2.0-beta has a lower main schema than 0.1.1-beta'],
        ];
    }

    public function testAHeadingAndARecordNameEachOther(): void
    {
        $releases = self::releases();
        $unknown = ['version' => '0.3.0-beta', 'main' => 205, 'runtime' => 57, 'config' => 4, 'steps' => []];

        self::assertSame(
            ['CHANGELOG.md has a release 0.2.0-beta of 2026-12-20 with no record. Run php tools/released-schemas.php --write.'],
            self::problems(array_slice($releases, 0, 2)),
        );
        self::assertContains('The record has a release 0.3.0-beta that CHANGELOG.md has no dated heading for.', self::problems([...$releases, $unknown]));
        self::assertSame(['The record holds a version twice.'], self::problems([...$releases, $releases[2]]));
    }

    public function testAFloorAboveTheFirstReleaseIsNamed(): void
    {
        $code = self::code();
        $code['mainFloor'] = 200;
        $code['runtimeFloor'] = 56;

        self::assertSame(
            ['The main floor 200 is above 0.1.0-beta\'s schema 199, so that release can no longer update.',
                'The runtime floor 56 is above 0.1.0-beta\'s schema 55, so that release can no longer update.'],
            self::problems(code: $code),
        );
    }

    public function testCodeBelowTheLastReleaseIsNamed(): void
    {
        $code = self::code();
        $code['main'] = 202;

        self::assertSame(['The code has main schema 202, below 0.2.0-beta\'s 203.'], self::problems(code: $code));
    }

    public function testAnEditedAndADeletedStepAreNamed(): void
    {
        $code = self::code();
        $code['steps']['Steps/V199A'] = 'changed';
        unset($code['steps']['Steps/V203B']);

        self::assertSame(
            ['Steps/V199A shipped in 0.1.0-beta and has changed. Repair it with a new step.',
                'Steps/V203B shipped in 0.2.0-beta and is gone. A step a public version needs is never deleted.'],
            self::problems(code: $code),
        );
    }

    public function testTheFloorMayStandAtTheFirstRelease(): void
    {
        self::assertSame([], self::problems(code: ['mainFloor' => 199, 'runtimeFloor' => 55] + self::code()));
    }

    /** A preset file can be of any age, so a change of its shape stays, and stays as it shipped. */
    public function testAReleasedShapeChangeNeverGoesOrChanges(): void
    {
        $folder = $this->createTemporaryDirectory('migration');
        mkdir($folder . '/PresetShapes');
        file_put_contents($folder . '/PresetShapes/V199Shape.php', '<?php final class V199Shape {}');
        $steps = ReleasedSchemas::stepHashes($folder);
        self::assertSame(['PresetShapes/V199Shape'], array_keys($steps));

        $code = ['mainFloor' => 199] + self::code();
        $releases = [['version' => '0.1.0-beta', 'main' => 199, 'runtime' => 55, 'config' => 4, 'steps' => $steps]];
        $headings = ['0.1.0-beta' => '2026-12-01'];
        self::assertSame(
            ['PresetShapes/V199Shape shipped in 0.1.0-beta and is gone. A step a public version needs is never deleted.'],
            ReleasedSchemas::problems($releases, $headings, $code, []),
        );
        self::assertSame(
            ['PresetShapes/V199Shape shipped in 0.1.0-beta and has changed. Repair it with a new step.'],
            ReleasedSchemas::problems($releases, $headings, ['steps' => ['PresetShapes/V199Shape' => 'other']] + $code, []),
        );
    }

    /** No database the app accepts is below the floor, so nothing needs a step that ends there. */
    public function testAStepAtOrBelowTheFloorMayGo(): void
    {
        $code = ['mainFloor' => 199] + self::code();
        unset($code['steps']['Steps/V199A'], $code['steps']['RuntimeSteps/R55A']);

        self::assertSame(
            ['RuntimeSteps/R55A shipped in 0.1.0-beta and is gone. A step a public version needs is never deleted.'],
            self::problems(code: $code),
        );
    }

    public function testAHeadingFromBeforeTheRecordNeedsNoneAndAStaleExemptionIsNamed(): void
    {
        $before = ['0.1.0-beta' => '2026-07-26'];

        self::assertSame([], ReleasedSchemas::problems([], $before, self::code(), $before));
        self::assertSame(
            ['CHANGELOG.md has a release 0.1.0-beta of 2026-12-01 with no record. Run php tools/released-schemas.php --write.',
                'CHANGELOG.md no longer has 0.1.0-beta of 2026-07-26, so BEFORE_THE_RECORD loses it.'],
            ReleasedSchemas::problems([], ['0.1.0-beta' => '2026-12-01'], self::code(), $before),
        );
    }

    public function testRecordingAReleaseHoldsOnlyTheStepsNoEarlierReleaseHolds(): void
    {
        $releases = ReleasedSchemas::record(array_slice(self::releases(), 0, 2), '0.2.0-beta', self::code());

        self::assertSame(self::releases(), $releases);
        self::assertSame($releases, ReleasedSchemas::record($releases, '0.2.0-beta', self::code()), 'Recording a version again replaces its row.');
        self::assertSame([], ReleasedSchemas::releaseProblems($releases, '0.2.0-beta', self::code()));
    }

    public function testTheCheckBeforeATagNamesEachDifference(): void
    {
        $code = ['main' => 204, 'steps' => self::code()['steps'] + ['Steps/V204C' => 'c']] + self::code();

        self::assertSame(
            ['The record of 0.2.0-beta has main schema 203 and the code has 204.', 'These steps are not recorded: Steps/V204C.'],
            ReleasedSchemas::releaseProblems(self::releases(), '0.2.0-beta', $code),
        );
        self::assertSame(['The record\'s last release is 0.2.0-beta and the code is 0.3.0-beta.'], ReleasedSchemas::releaseProblems(self::releases(), '0.3.0-beta', self::code()));
        self::assertSame(['The record\'s last release is none and the code is 0.1.0-beta.'], ReleasedSchemas::releaseProblems([], '0.1.0-beta', self::code()));
    }

    public function testTheHashFollowsWhatAStepDoesAndNotHowItIsWritten(): void
    {
        $step = "<?php\n\nnamespace A;\n\nuse B\\C;\nuse function D\\{e, f};\n\n/** Doc. */\nfinal class S\n{\n    use T;\n\n    public function up(): string\n    {\n        return \"a{\$this->b}\";\n    }\n}\n";
        $hash = ReleasedSchemas::hash($step);

        self::assertSame($hash, ReleasedSchemas::hash(str_replace(['/** Doc. */', "use B\\C;\n", '    '], ["// Other.\n", "use B\\X;\nuse B\\Y;\n", '  '], $step)));
        self::assertNotSame($hash, ReleasedSchemas::hash(str_replace('"a{', '"b{', $step)));
        self::assertNotSame($hash, ReleasedSchemas::hash(str_replace('use T;', 'use U;', $step)), 'A trait is code.');
    }

    public function testTheRecordReadsBackAsWritten(): void
    {
        $path = $this->createTemporaryFile('released-schemas', 'released-schemas.json');
        ReleasedSchemas::write(self::releases(), $path);

        self::assertSame(self::releases(), ReleasedSchemas::read($path));
    }

    /**
     * @param list<Release>|null $releases
     * @param Code|null $code
     * @return list<string>
     */
    private static function problems(?array $releases = null, ?array $code = null): array
    {
        return ReleasedSchemas::problems($releases ?? self::releases(), self::HEADINGS, $code ?? self::code(), []);
    }

    /** @return list<Release> */
    private static function releases(): array
    {
        return [
            ['version' => '0.1.0-beta', 'main' => 199, 'runtime' => 55, 'config' => 4, 'steps' => ['RuntimeSteps/R55A' => 'r', 'Steps/V199A' => 'a']],
            ['version' => '0.1.1-beta', 'main' => 199, 'runtime' => 55, 'config' => 4, 'steps' => []],
            ['version' => '0.2.0-beta', 'main' => 203, 'runtime' => 55, 'config' => 4, 'steps' => ['Steps/V203B' => 'b']],
        ];
    }

    /** @return Code */
    private static function code(): array
    {
        return [
            'main' => 203, 'runtime' => 55, 'config' => 4, 'mainFloor' => 81, 'runtimeFloor' => 9,
            'steps' => ['RuntimeSteps/R55A' => 'r', 'Steps/V199A' => 'a', 'Steps/V203B' => 'b'],
        ];
    }

    /** @return array<string, string> The dated versions of `CHANGELOG.md` with their dates. */
    private static function changelogHeadings(): array
    {
        $changelog = (string) file_get_contents(__DIR__ . '/../../../CHANGELOG.md');
        self::assertGreaterThan(0, preg_match_all('/^## \[([^\]]+)\] - (\d{4}-\d{2}-\d{2})$/m', $changelog, $m));

        return array_combine($m[1], $m[2]);
    }
}
