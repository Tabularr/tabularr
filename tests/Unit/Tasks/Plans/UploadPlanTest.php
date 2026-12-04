<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Config\SettingsRegistry;
use App\Core\Files\UploadStaging;
use App\Tasks\Plans\UploadConflictPolicy;
use App\Tasks\Plans\UploadEntry;
use App\Tasks\Plans\UploadPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UploadPlanTest extends TestCase
{
    private const string DESTINATION = '/media/Shows/Show/Season 01';
    private const string STAGING_ID = '0123456789abcdef';

    public function testAValidPlanCarriesItsEntriesInOrder(): void
    {
        $plan = $this->plan([
            $this->entry('a.srt', 12, 1790000000),
            $this->entry('b.mkv', 0),
        ]);

        self::assertSame(self::STAGING_ID, $plan->stagingId);
        self::assertSame(self::DESTINATION, $plan->destinationDir);
        self::assertTrue($plan->askConnections);
        self::assertSame([self::DESTINATION . '/a.srt', self::DESTINATION . '/b.mkv'], $plan->targetPaths());

        $entries = $plan->entries();
        self::assertSame(0, $entries[0]->index);
        self::assertSame(1790000000, $entries[0]->mtime);
        self::assertSame(1, $entries[1]->index);
        self::assertNull($entries[1]->mtime);
    }

    /** The staging path comes from the plan's id and the entry's index, never from the plan's text. */
    public function testTheStagingPathIsDerived(): void
    {
        $plan = $this->plan([$this->entry('a.srt', 12), $this->entry('b.srt', 12)]);
        $second = $plan->entryAt(1);

        self::assertInstanceOf(UploadEntry::class, $second);
        self::assertSame(UploadStaging::pathFor(self::DESTINATION, self::STAGING_ID, 1), $plan->stagingPathFor($second));
        self::assertNull($plan->entryAt(2));
    }

    public function testAnEntryThatDoesNotLandDirectlyInTheDestinationIsRefused(): void
    {
        $entry = $this->entry('a.srt', 12);
        $entry['path'] = '/etc/a.srt';

        self::assertTrue(UploadPlan::fromArray($this->raw([$entry]))->isFailure());
    }

    public function testAStagingIdThatIsNotHexIsRefused(): void
    {
        $raw = $this->raw([$this->entry('a.srt', 12)]);
        $raw['staging_id'] = '../../etc';

        self::assertTrue(UploadPlan::fromArray($raw)->isFailure());
    }

    public function testARelativeDestinationIsRefused(): void
    {
        $raw = $this->raw([$this->entry('a.srt', 12)]);
        $raw['destination_dir'] = 'media/Shows';

        self::assertTrue(UploadPlan::fromArray($raw)->isFailure());
    }

    public function testANegativeSizeIsRefused(): void
    {
        self::assertTrue(UploadPlan::fromArray($this->raw([$this->entry('a.srt', -1)]))->isFailure());
    }

    public function testMoreEntriesThanTheCapAreRefused(): void
    {
        $entries = [];
        for ($i = 0; $i <= SettingsRegistry::UPLOAD_MAX_FILES; $i++) {
            $entries[] = $this->entry('f' . $i . '.srt', 1);
        }

        self::assertTrue(UploadPlan::fromArray($this->raw($entries))->isFailure());
    }

    /** @return iterable<string, array{string}> */
    public static function namesThatAreNotFileNames(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'dot' => ['.'];
        yield 'dot dot' => ['..'];
        yield 'forward slash' => ['a/b.mkv'];
        yield 'backslash' => ['a\\b.mkv'];
        yield 'control character' => ["a\x01.mkv"];
        yield 'too long' => [str_repeat('a', 252) . '.mkv'];
    }

    #[DataProvider('namesThatAreNotFileNames')]
    public function testANameThatIsNotAFileNameIsRefused(string $name): void
    {
        self::assertNotSame('', UploadPlan::fileNameProblem($name));
    }

    /** A plan written before the dialog offered a choice never overwrites. */
    public function testAPlanWithoutAConflictPolicyStops(): void
    {
        self::assertSame(UploadConflictPolicy::Stop, $this->plan([$this->entry('a.srt', 12)])->onConflict);
    }

    public function testTheConflictPolicyIsRead(): void
    {
        $raw = $this->raw([$this->entry('a.srt', 12)]);
        $raw['on_conflict'] = 'replace';

        $plan = UploadPlan::fromArray($raw)->getValue();

        self::assertInstanceOf(UploadPlan::class, $plan);
        self::assertSame(UploadConflictPolicy::Replace, $plan->onConflict);
    }

    public function testTheTrashChoiceIsReadUnderReplace(): void
    {
        $raw = $this->raw([$this->entry('a.srt', 12)]);
        $raw['on_conflict'] = 'replace';
        $raw['trash_replaced'] = true;

        $plan = UploadPlan::fromArray($raw)->getValue();

        self::assertInstanceOf(UploadPlan::class, $plan);
        self::assertTrue($plan->trashReplaced);
    }

    /** Only a replaced file can go to the trash, so the choice is ignored under any other policy. */
    public function testTheTrashChoiceMeansNothingWithoutReplace(): void
    {
        $raw = $this->raw([$this->entry('a.srt', 12)]);
        $raw['on_conflict'] = 'keep_both';
        $raw['trash_replaced'] = true;

        $plan = UploadPlan::fromArray($raw)->getValue();

        self::assertInstanceOf(UploadPlan::class, $plan);
        self::assertFalse($plan->trashReplaced);
    }

    public function testAnUnknownConflictPolicyStops(): void
    {
        $raw = $this->raw([$this->entry('a.srt', 12)]);
        $raw['on_conflict'] = 'overwrite-everything';

        $plan = UploadPlan::fromArray($raw)->getValue();

        self::assertInstanceOf(UploadPlan::class, $plan);
        self::assertSame(UploadConflictPolicy::Stop, $plan->onConflict);
    }

    public function testAnOrdinaryNameIsAccepted(): void
    {
        self::assertSame('', UploadPlan::fileNameProblem('Show - S01E01 - Pilot.en.forced.srt'));
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function plan(array $entries): UploadPlan
    {
        $result = UploadPlan::fromArray($this->raw($entries));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $plan = $result->getValue();
        self::assertInstanceOf(UploadPlan::class, $plan);

        return $plan;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return array<string, mixed>
     */
    private function raw(array $entries): array
    {
        return [
            'version'              => 1,
            'staging_id'           => self::STAGING_ID,
            'destination_dir'      => self::DESTINATION,
            'ask_connections_to_rescan' => true,
            'entries'              => $entries,
        ];
    }

    /** @return array<string, mixed> */
    private function entry(string $name, int $size, ?int $mtime = null): array
    {
        return ['name' => $name, 'path' => self::DESTINATION . '/' . $name, 'size' => $size, 'mtime' => $mtime];
    }
}
