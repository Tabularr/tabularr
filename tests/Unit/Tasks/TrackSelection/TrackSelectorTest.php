<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackSelection;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackSelection\TrackSelectionRule;
use App\Tasks\TrackSelection\TrackSelector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Checks role unions and position, language and format intersections on source tracks. */
final class TrackSelectorTest extends TestCase
{
    private function selector(): TrackSelector
    {
        return new TrackSelector(new TrackRoleDetector(), new LanguageMatcher(new LanguageUtils()), new LanguageUtils());
    }

    /** @param array<string, TrackFlagState> $flags */
    private function track(array $flags = [], string $title = '', string $language = 'en', int $position = 1): TrackSnapshot
    {
        return new TrackSnapshot(null, StreamKind::Text, 20 + $position, $position - 1, $language, $language, $title, 'srt', null, '', '', $flags);
    }

    /** @return iterable<string, array{string, array<string, TrackFlagState>, string, string}> */
    public static function roles(): iterable
    {
        yield 'forced flag' => ['forced', ['forced' => TrackFlagState::KnownTrue], '', 'en'];
        yield 'forced title' => ['forced', [], 'Signs', 'en'];
        yield 'SDH Flag' => ['sdh', ['hearing_impaired' => TrackFlagState::KnownTrue], '', 'en'];
        yield 'SDH title' => ['sdh', [], 'English CC', 'en'];
        yield 'commentary flag' => ['commentary', ['commentary' => TrackFlagState::KnownTrue], '', 'en'];
        yield 'commentary title' => ['commentary', [], 'Director commentary', 'en'];
        yield 'default' => ['default', ['default' => TrackFlagState::KnownTrue], '', 'en'];
        yield 'undetermined' => ['undetermined', [], '', 'und'];
        yield 'missing language' => ['undetermined', [], '', ''];
    }

    /** @param array<string, TrackFlagState> $flags */
    #[DataProvider('roles')]
    public function testEachRoleCanBeRequiredOrExcluded(string $role, array $flags, string $title, string $language): void
    {
        $track = $this->track($flags, $title, $language);
        self::assertTrue($this->selector()->match($track, 4, new TrackSelectionRule([$role]))->selected);
        $excluded = $this->selector()->match($track, 4, new TrackSelectionRule(excludedRoles: [$role]));
        self::assertFalse($excluded->selected);
        self::assertStringContainsString('Excluded Track Roles', $excluded->reason);
        self::assertFalse($this->selector()->match($this->track(), 4, new TrackSelectionRule([$role]))->selected);
        self::assertTrue($this->selector()->match($this->track(), 4, new TrackSelectionRule(excludedRoles: [$role]))->selected);
    }

    public function testValuesAddWithinGroupsAndGroupsNarrowEachOther(): void
    {
        $rule = new TrackSelectionRule(['forced', 'sdh'], ['commentary'], ['2', 'last']);
        $forced = ['forced' => TrackFlagState::KnownTrue];
        self::assertTrue($this->selector()->match($this->track($forced, position: 2), 4, $rule, ['en', 'ja'], ['srt', 'ass'])->selected);
        self::assertTrue($this->selector()->match($this->track(title: 'SDH', position: 4), 4, $rule)->selected);
        self::assertFalse($this->selector()->match($this->track($forced), 4, $rule)->selected);
        self::assertFalse($this->selector()->match($this->track($forced, 'Commentary', position: 2), 4, $rule)->selected);
        self::assertFalse($this->selector()->match($this->track($forced, language: 'fr', position: 2), 4, $rule, ['en'])->selected);
        self::assertFalse($this->selector()->match($this->track($forced, position: 2), 4, $rule, formats: ['ass'])->selected);
    }

    /**
     * The English default lists enm beside en, because some release writers tag English tracks
     * with it, so a note names that pair English, while a list a person wrote with Middle English
     * and no English names it.
     */
    public function testTheEnglishDefaultIsNamedEnglishAndMiddleEnglishAloneKeepsItsName(): void
    {
        $picked = $this->selector()->match($this->track(), 4, new TrackSelectionRule(), ['en', 'enm'], ['srt']);
        self::assertTrue($picked->selected);
        self::assertSame('the run works on English tracks in SRT', $picked->because);
        self::assertSame(
            'Tabularr picked subtitle 1 (English, SRT), because the run works on English tracks in SRT.',
            TrackSelector::note('subtitle 1 (English, SRT)', true, $picked->because),
        );
        $left = $this->selector()->match($this->track(language: 'fr'), 4, new TrackSelectionRule(), ['en', 'enm']);
        self::assertSame('the run works only on English tracks', $left->because);
        self::assertSame('the run works on English or Japanese tracks', $this->selector()->match($this->track(), 4, new TrackSelectionRule(), ['en', 'enm', 'ja'])->because);
        self::assertSame('the run works on English or Multiple languages tracks', $this->selector()->match($this->track(), 4, new TrackSelectionRule(), ['en', 'enm', 'mul'])->because);
        self::assertSame('the run works on Middle English tracks', $this->selector()->match($this->track(language: 'enm'), 4, new TrackSelectionRule(), ['enm'])->because);
        self::assertSame('the run works on Middle English or French tracks', $this->selector()->match($this->track(language: 'enm'), 4, new TrackSelectionRule(), ['enm', 'fr'])->because);
    }

    /**
     * A list that holds und names it undetermined, in lower case inside the sentence, rather than
     * writing the code, as a file with a French track reads in a dry run of Clean Embedded Subtitles.
     */
    public function testAListWithUndNamesItUndetermined(): void
    {
        $left = $this->selector()->match($this->track(language: 'fr'), 4, new TrackSelectionRule(), ['en', 'und']);
        self::assertSame('the run works only on English or undetermined tracks', $left->because);
        self::assertSame(
            'Tabularr did not pick subtitle 1 (French, ASS), because the run works only on English or undetermined tracks.',
            TrackSelector::note('subtitle 1 (French, ASS)', false, $left->because),
        );
        self::assertSame('the run works on English or Japanese tracks', $this->selector()->match($this->track(), 4, new TrackSelectionRule(), ['eng', 'jpn'])->because);
    }

    public function testPositionsUseKindOrderAndLastAndMissingPositionsMatchNothing(): void
    {
        self::assertTrue($this->selector()->match($this->track(position: 2), 4, new TrackSelectionRule(positions: ['2']))->selected);
        self::assertTrue($this->selector()->match($this->track(position: 4), 4, new TrackSelectionRule(positions: ['last']))->selected);
        self::assertFalse($this->selector()->match($this->track(position: 2), 4, new TrackSelectionRule(positions: ['5']))->selected);
        foreach (['0', '-1', 'same', 'none', '100', '2.5', 'garbage'] as $invalid) {
            self::assertFalse($this->selector()->match($this->track(position: 2), 4, new TrackSelectionRule(positions: [$invalid]))->selected);
        }
    }
}
