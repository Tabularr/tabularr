<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\MediaTable\Presets\PresetOrigin;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\PresetSourceNote;
use App\Web\Security\PresetSourceSeal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds the note of where a preset came from: who says so, what is taken of a file, and when it says that the
 * preset was changed.
 */
final class PresetSourceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array DATA = ['id' => 'a1b2c3d4', 'author' => 'marlowe-example', 'license' => 'CC BY 4.0', 'number' => 3, 'changed' => false];

    private const string LINK = 'https://presets.tabularr.com/p/a1b2c3d4';

    private const array WORDS = ['description' => 'It finds the old codecs.', 'category' => 'Video', 'words' => 'codec, 4k'];

    public function testAFileHoldsNothingOfWhoSaidIt(): void
    {
        $source = $this->source();

        self::assertSame(self::DATA + ['link' => self::LINK], $source->forFile());
        self::assertSame(self::DATA + ['description' => '', 'category' => '', 'words' => '', 'origin' => 'file'], $source->toArray());
        self::assertSame(self::DATA + ['link' => self::LINK], $source->saidBy(PresetOrigin::Online)->forFile());
        self::assertSame(['id' => ''] + self::DATA, PresetSource::claimed(['id' => ''] + self::DATA)?->forFile(), 'A source without an id has a link.');
    }

    public function testThePresetsWordsAreKeptAndAFileHoldsThemBesideItsSource(): void
    {
        $source = PresetSource::claimed(self::DATA + self::WORDS) ?? self::fail('The source was not read.');

        self::assertSame(self::WORDS, $source->wordsForFile());
        self::assertSame(self::DATA + ['link' => self::LINK], $source->forFile(), 'The words are in the source of a file.');
        self::assertSame(self::DATA + self::WORDS, $source->said());
        self::assertEquals($source->saidBy(PresetOrigin::Online), PresetSource::stored($source->saidBy(PresetOrigin::Online)->json()));
        self::assertSame(['category' => 'Video'], PresetSource::claimed(self::DATA + ['category' => 'Video'])?->wordsForFile(), 'An empty word is written.');
        self::assertSame(self::WORDS, PresetSource::claimed(self::DATA)?->withWords(self::WORDS)->wordsForFile());
        self::assertSame(self::WORDS, PresetSource::claimed(self::DATA + self::WORDS)?->withWords([])->wordsForFile(), 'A file without words took the website’s away.');
    }

    public function testTheWordsAreCutAndLoseWhatDoesNotShow(): void
    {
        $source = PresetSource::claimed(['description' => "a\u{202E}b" . str_repeat('x', 9_000), 'category' => ['Video'], 'words' => "\xff" . str_repeat('w', 900)] + self::DATA);

        self::assertNotNull($source);
        self::assertStringStartsWith('abx', $source->description);
        self::assertSame([true, '', 200], [mb_strlen($source->description) <= 400, $source->categoryName, mb_strlen($source->words)]);
        self::assertTrue(mb_check_encoding($source->words, 'UTF-8'));
        self::assertNotNull(PresetSource::claimedJson((string) json_encode(self::DATA + ['description' => str_repeat('é', 400), 'words' => str_repeat('é', 200)])), 'The longest words do not fit in a stored source.');
    }

    public function testNothingAFileHoldsMakesItLookChecked(): void
    {
        foreach (['online', 'included', 'file', 'Online', true, 1, ['online'], null] as $origin) {
            $source = PresetSource::claimed(self::DATA + ['origin' => $origin, 'checked' => true, 'seal' => 'x']);
            self::assertSame(PresetOrigin::File, $source?->origin);
            self::assertSame(PresetOrigin::File, PresetSource::claimedJson((string) json_encode(self::DATA + ['origin' => $origin]))?->origin);
        }
    }

    public function testWhatIsStoredReadsBackWithWhoSaidIt(): void
    {
        foreach (PresetOrigin::cases() as $origin) {
            $source = $this->source()->saidBy($origin)->changed();
            self::assertEquals($source, PresetSource::stored($source->json()));
        }
        self::assertSame(PresetOrigin::File, PresetSource::stored((string) json_encode(self::DATA))?->origin);
        self::assertSame(PresetOrigin::File, PresetSource::stored((string) json_encode(self::DATA + ['origin' => 'from a later version']))?->origin);
        self::assertNull(PresetSource::stored(''));
        self::assertNull(PresetSource::stored('not json'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function nothing(): iterable
    {
        yield 'a text' => ['marlowe'];
        yield 'a number' => [7];
        yield 'nothing' => [null];
        yield 'an empty list' => [[]];
        yield 'a list of one' => [[self::DATA]];
        yield 'no author' => [['author' => ''] + self::DATA];
        yield 'an author that does not show' => [['author' => "\u{200B}\u{202E} "] + self::DATA];
        yield 'an author that is a list' => [['author' => ['x']] + self::DATA];
        yield 'an author that is a number' => [['author' => 12] + self::DATA];
    }

    #[DataProvider('nothing')]
    public function testDataThatNamesNoAuthorIsNoSource(mixed $data): void
    {
        self::assertNull(PresetSource::claimed($data));
        self::assertNull(PresetSource::claimedJson((string) json_encode($data)));
    }

    public function testAnIdThatIsNoneLeavesTheAuthorAndNoLink(): void
    {
        foreach (['A1B2C3D4', 'a1b2c3d4e', '../../x', "a1b2c3d4\n", 12345678, ['a1b2c3d4'], 'javascript:alert(1)'] as $id) {
            $source = PresetSource::claimed(['id' => $id] + self::DATA);
            self::assertSame(['', 'marlowe-example'], [$source?->id, $source?->author]);
            self::assertSame(PresetOrigin::File, $source?->saidBy(PresetOrigin::Online)->origin, 'A source without an id looks checked.');
        }
    }

    public function testATextIsCutAndLosesWhatDoesNotShow(): void
    {
        $source = PresetSource::claimed(['author' => "a\u{202E}b" . str_repeat('x', 100_000), 'license' => "\xff\xfeCC" . str_repeat('é', 9_000), 'number' => 10 ** 9, 'changed' => 'yes'] + self::DATA);

        self::assertNotNull($source);
        self::assertStringStartsWith('abx', $source->author);
        self::assertLessThanOrEqual(60, mb_strlen($source->author));
        self::assertLessThanOrEqual(40, mb_strlen($source->license));
        self::assertTrue(mb_check_encoding($source->author . $source->license, 'UTF-8'));
        self::assertSame([1, false], [$source->number, $source->isChanged]);
        self::assertSame("z\u{0301}\u{0301}\u{0301}z", PresetSource::claimed(['author' => "z\u{0301}\u{0301}\u{0301}\u{0301}\u{0301}z"] + self::DATA)?->author);
        self::assertNull(PresetSource::claimedJson((string) json_encode(['author' => str_repeat('x', 9_000)])));
        self::assertNull(PresetSource::claimedJson(str_repeat('[', 2_000) . str_repeat(']', 2_000)));
    }

    public function testOnlyAnotherConfigChangesIt(): void
    {
        $source = $this->source();
        $rules = static fn(mixed $value, string $id = 'a'): array => ['rules' => [['id' => $id, 'field' => 'x', 'values' => [$value]]], 'additional_files' => ''];

        $isChanged = static fn(array $before, array $after): bool => $source->after(PresetSource::fingerprint($before), $after)->isChanged;

        self::assertFalse($isChanged($rules('1'), $rules('1', 'b')), 'The id a save makes counts as an edit.');
        self::assertFalse($isChanged($rules('1'), array_reverse($rules('1'), true)), 'The order of the keys counts as an edit.');
        self::assertFalse($isChanged($rules(1.0), $rules(1)), 'How a browser writes a whole number counts as an edit.');
        self::assertTrue($isChanged($rules(1.5), $rules(1)));
        self::assertTrue($isChanged($rules('1'), $rules('1.0')));
        self::assertTrue($isChanged([['key' => 'a'], ['key' => 'b']], [['key' => 'b'], ['key' => 'a']]), 'The order of the columns is no edit.');
        self::assertTrue($source->changed()->after(PresetSource::fingerprint($rules('1')), $rules('1'))->isChanged);
        self::assertTrue(PresetSourceNote::ofConfig($source, $rules('1'))->of($rules('2'))->isChanged);
        self::assertFalse(PresetSourceNote::ofConfig($source, $rules('1'))->of($rules('1'))->isChanged);
        self::assertFalse((new PresetSourceNote($source))->of($rules('2'))->isChanged);
    }

    public function testASealIsOfThisInstallAndOfThisSourceOfThisConfig(): void
    {
        $root = $this->createTemporaryDirectory('seal');
        $seal = new PresetSourceSeal($root . '/runtime/key');
        $print = PresetSource::fingerprint(['rules' => ['one']]);
        $mark = $seal->seal($this->source(), $print);

        self::assertTrue($seal->holds($this->source(), $print, $mark));
        self::assertFalse($seal->holds($this->source()->changed(), $print, $mark), 'A seal holds for a preset that lost a part.');
        self::assertFalse($seal->holds($this->source(), $print, $seal->seal($this->source()->changed(), $print)), 'One that lost a part can say that it did not.');
        foreach ([PresetSource::fingerprint(['rules' => ['two']]), '', strtoupper($print)] as $another) {
            self::assertFalse($seal->holds($this->source(), $another, $mark), 'A seal holds for another config.');
        }
        foreach (['id' => 'ffffffff', 'author' => 'another', 'license' => 'CC0 1.0', 'number' => 4, 'description' => 'Another.', 'category' => 'Audio', 'words' => 'another'] as $key => $value) {
            self::assertFalse($seal->holds(PresetSource::claimed([$key => $value] + self::DATA) ?? $this->source(), $print, $mark), $key);
        }
        foreach (['', 'x', str_repeat('0', 64), strtoupper($mark)] as $forged) {
            self::assertFalse($seal->holds($this->source(), $print, $forged));
        }
        self::assertFalse((new PresetSourceSeal($root . '/runtime/another'))->holds($this->source(), $print, $mark), 'Another install’s seal holds.');

        file_put_contents($root . '/a-file', '');
        $none = new PresetSourceSeal($root . '/a-file/key');
        self::assertSame('', $none->seal($this->source(), $print));
        self::assertFalse($none->holds($this->source(), $print, ''));
    }

    private function source(): PresetSource
    {
        return PresetSource::claimed(self::DATA) ?? self::fail('The source was not read.');
    }
}
