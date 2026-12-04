<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use PHPUnit\Framework\TestCase;

final class TaskResultWordingTest extends TestCase
{
    public function testEmptyDeclarationsResolvePerProfile(): void
    {
        $mutation = TaskResultWording::forProfile(TaskResultProfile::Mutation);
        self::assertSame('processed', $mutation->processed);
        self::assertSame('modified', $mutation->changed);

        $metadata = TaskResultWording::forProfile(TaskResultProfile::Metadata);
        self::assertSame('processed', $metadata->processed);
        self::assertSame('updated', $metadata->changed);

        $finder = TaskResultWording::forProfile(TaskResultProfile::Finder);
        self::assertSame('checked', $finder->processed);
        self::assertSame('found', $finder->changed);
        self::assertSame(['Found', 'Related', 'Not a match'], [$finder->match, $finder->related, $finder->notMatch]);
    }

    public function testAFinderNamesItsRowsAndCountsInItsMatchWord(): void
    {
        $wording = TaskResultWording::forProfile(
            TaskResultProfile::Finder,
            'flagged',
            resultWords: ['match' => 'Untracked', 'related' => ' ', 'not_match' => 'Tracked'],
        );

        self::assertSame('untracked', $wording->changed);
        self::assertSame(['match' => 'Untracked', 'related' => 'Related', 'not_match' => 'Tracked'], $wording->resultWords());
    }

    public function testOtherProfilesIgnoreResultWords(): void
    {
        $wording = TaskResultWording::forProfile(TaskResultProfile::Mutation, resultWords: ['match' => 'Untracked']);

        self::assertSame('modified', $wording->changed);
        self::assertSame('Found', $wording->match);
    }

    public function testAWordReadsInASentenceUnlessItLeadsWithAnAcronym(): void
    {
        self::assertSame(
            ['multiple tracks', 'decode error', 'AAC SBR', 'untracked', 'é', 'élan'],
            array_map(TaskResultWording::inSentence(...), ['Multiple tracks', 'Decode error', 'AAC SBR', 'untracked', 'É', 'Élan']),
        );
    }

    public function testTheDefinitionArrayCarriesTheWords(): void
    {
        $wording = TaskResultWording::fromDefinitionArray([
            'result_profile' => 'finder',
            'change_verb'    => 'untracked',
            'processed_verb' => 'checked',
            'result_words'   => ['match' => 'Untracked', 'not_match' => 'Tracked', 'related' => 7],
        ]);

        self::assertSame(['untracked', 'Untracked', 'Tracked', '7'], [$wording->changed, $wording->match, $wording->notMatch, $wording->related]);
        self::assertSame('copied', TaskResultWording::fromDefinitionArray(['change_verb' => 'copied'])->changed);
        self::assertSame('modified', TaskResultWording::fromDefinitionArray(['result_profile' => 'bogus', 'result_words' => 'bad'])->changed);
    }

    public function testDeclaredVerbsWinOverProfileDefaults(): void
    {
        $wording = TaskResultWording::forProfile(
            TaskResultProfile::Mutation,
            'copied',
            'examined',
        );

        self::assertSame('examined', $wording->processed);
        self::assertSame('copied', $wording->changed);
    }

    public function testWhitespaceDeclarationsAreEmpty(): void
    {
        $wording = TaskResultWording::forProfile(TaskResultProfile::Metadata, '   ', "\t");

        self::assertSame('processed', $wording->processed);
        self::assertSame('updated', $wording->changed);
    }
}
