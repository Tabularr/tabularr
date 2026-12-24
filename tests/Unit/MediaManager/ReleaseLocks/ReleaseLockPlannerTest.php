<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\ReleaseLocks;

use App\Core\Utils\StringUtils;
use App\MediaManager\Models\MediaManagerReleaseProfile;
use App\MediaManager\ReleaseLocks\ReleaseLockKind;
use App\MediaManager\ReleaseLocks\ReleaseLockPlan;
use App\MediaManager\ReleaseLocks\ReleaseLockPlanner;
use App\MediaManager\ReleaseLocks\ReleaseLockState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Which lock a title gets, from its tags, the release profiles, and what its files are. */
final class ReleaseLockPlannerTest extends TestCase
{
    /**
     * @param list<list<string>> $files
     * @param list<string> $tags
     * @param list<MediaManagerReleaseProfile> $profiles
     * @param list<string> $listed
     */
    private static function plan(array $files, array $tags = [], array $profiles = [], array $listed = ['MARK', 'GROUP'], ReleaseLockKind $kind = ReleaseLockKind::ReleaseGroup): ReleaseLockPlan
    {
        return (new ReleaseLockPlanner(new StringUtils(new SpyLogger())))->plan($kind, $listed, $files, $tags, $profiles);
    }

    /**
     * @param list<string> $required
     * @param list<string> $tags
     */
    private static function profile(array $required, array $tags, bool $enabled = true): MediaManagerReleaseProfile
    {
        return new MediaManagerReleaseProfile(7, 'By hand', $enabled, $required, $tags);
    }

    public function testATitleIsLockedToTheGroupMostOfItsFilesHave(): void
    {
        $plan = self::plan([['GROUP'], ['mark'], ['group'], ['OTHER'], ['OTHER'], ['OTHER']]);

        self::assertSame([ReleaseLockState::ToLock, 'GROUP', 'lock-group', true, true, ['GROUP' => 2, 'MARK' => 1], 6], [$plan->state, $plan->value, $plan->tag, $plan->addsTag, $plan->addsProfile(), $plan->counts, $plan->files]);
    }

    public function testATieGoesToTheGroupListedFirst(): void
    {
        self::assertSame('MARK', self::plan([['GROUP'], ['MARK']])->value);
        self::assertSame('GROUP', self::plan([['MARK'], ['GROUP']], listed: ['GROUP', 'MARK'])->value);
    }

    public function testATitleWithNoListedGroupGetsNothing(): void
    {
        self::assertSame(ReleaseLockState::NoneListed, self::plan([['OTHER'], []])->state);
        self::assertSame(ReleaseLockState::NoneListed, self::plan([])->state);
    }

    /** A run that stopped between the tag and the profile left the tag, which the next run keeps and finishes. */
    public function testATagWithoutAProfileIsFinishedAndNotReplaced(): void
    {
        $plan = self::plan([['GROUP'], ['GROUP']], ['Lock-Mark']);

        self::assertSame([ReleaseLockState::ToLock, 'MARK', false, true], [$plan->state, $plan->value, $plan->addsTag, $plan->addsProfile()]);
    }

    public function testAProfileThatIsThereIsNotAddedAgain(): void
    {
        $plan = self::plan([['MARK']], [], [self::profile(['-MARK'], ['lock-mark'])]);

        self::assertSame([ReleaseLockState::ToLock, true, false], [$plan->state, $plan->addsTag, $plan->addsProfile()]);
    }

    /** @return iterable<string, array{list<string>, list<string>, string}> */
    public static function locksByHand(): iterable
    {
        yield 'the tag of a lock' => [['-MARK'], ['lock-mark'], 'MARK'];
        yield 'a tag of any name' => [['-GROUP', '[GROUP]'], ['my-shows'], 'GROUP'];
        yield 'a pattern' => [['/\bmark\b/i'], ['my-shows'], 'MARK'];
        yield 'a group in no list and in no file' => [['-NTb'], ['my-shows'], 'NTb'];
        yield 'no tag, so every title' => [['-GROUP'], [], 'GROUP'];
    }

    /**
     * @param list<string> $required
     * @param list<string> $tags
     */
    #[DataProvider('locksByHand')]
    public function testATitleAPersonLockedKeepsThatLock(array $required, array $tags, string $value): void
    {
        $plan = self::plan([['MARK'], ['MARK']], ['lock-mark', 'my-shows'], [self::profile($required, $tags)]);

        self::assertSame([ReleaseLockState::Locked, $value, 'By hand'], [$plan->state, $plan->value, $plan->profile?->name]);
    }

    /** One term is enough for a release to pass, so this profile lets every dual release through. */
    public function testAProfileThatAlsoLetsOtherReleasesThroughIsNoLock(): void
    {
        $plan = self::plan([['MARK']], ['my-shows'], [self::profile(['dual', '-MARK'], ['my-shows'])]);

        self::assertSame([ReleaseLockState::ToLock, 'MARK', true, true], [$plan->state, $plan->value, $plan->addsTag, $plan->addsProfile()]);
    }

    public function testAProfileOfOtherTitlesOrOneThatIsOffLocksNothing(): void
    {
        $plan = self::plan([['MARK']], ['mine'], [self::profile(['-GROUP'], ['theirs']), self::profile(['-GROUP'], ['mine'], false)]);

        self::assertSame([ReleaseLockState::ToLock, 'MARK'], [$plan->state, $plan->value]);
    }

    public function testAProfileThatIsOffIsLeftOff(): void
    {
        $off = self::profile(['-MARK'], ['lock-mark'], false);

        $plan = self::plan([['MARK']], ['lock-mark'], [$off]);
        self::assertSame([ReleaseLockState::Off, false], [$plan->state, $plan->addsProfile()]);
        $plan = self::plan([['MARK']], [], [$off]);
        self::assertSame([ReleaseLockState::ToLock, true, false], [$plan->state, $plan->addsTag, $plan->addsProfile()]);
    }

    public function testTwoLocksOfOneListAreAProblem(): void
    {
        $profiles = [self::profile(['-MARK'], ['a']), self::profile(['-GROUP'], ['b'])];

        $plan = self::plan([['MARK']], ['a', 'b'], $profiles);
        self::assertSame([ReleaseLockState::LockedTwice, 'MARK', ['GROUP']], [$plan->state, $plan->value, $plan->others]);
    }

    /** E.N.D and E-N-D give one tag, and a second profile of that tag would turn every release away. */
    public function testATagThatLocksToAnotherGroupIsNotUsed(): void
    {
        $theirs = self::profile([ReleaseLockKind::ReleaseGroup->term('E.N.D')], ['lock-e-n-d']);
        $plan = self::plan([['E-N-D']], [], [$theirs], ['E-N-D', 'E.N.D']);

        self::assertSame([ReleaseLockState::TagTaken, 'lock-e-n-d', ['E.N.D']], [$plan->state, $plan->tag, $plan->others]);
    }

    public function testAGroupNoTagCanHoldIsNotLocked(): void
    {
        self::assertSame(ReleaseLockState::NoTag, self::plan([['字幕组']], listed: ['字幕组'])->state);
    }

    /** A lock on a group and one on a word add up, so neither list looks at the other's lock. */
    public function testTheListsLockApartFromEachOther(): void
    {
        $group = new MediaManagerReleaseProfile(1, 'G', true, [ReleaseLockKind::ReleaseGroup->term('MARK')], ['lock-mark']);
        $plan = self::plan([['1080p']], ['lock-mark'], [$group], ['1080p', '2160p'], ReleaseLockKind::Word);

        self::assertSame([ReleaseLockState::ToLock, 'lock-1080p', true, true], [$plan->state, $plan->tag, $plan->addsTag, $plan->addsProfile()]);
    }

    public function testAnExcludedTagKeepsAProfileOffATitle(): void
    {
        $profile = new MediaManagerReleaseProfile(1, 'G', true, ['-GROUP'], [], ['mine']);

        self::assertFalse($profile->holdsFor(['Mine']));
        self::assertTrue($profile->holdsFor(['theirs']));
    }
}
