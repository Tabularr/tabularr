<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Library\Scanner\Parallel\LaneInbox;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** What a scan tells a running provider lane, read where the lane stopped. */
final class LaneInboxTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testEachEventIsReadOnceInTheOrderItWasPosted(): void
    {
        $file = $this->createTemporaryDirectory('inbox') . '/inbox.ndjson';
        $parent = new LaneInbox($file);
        $child = new LaneInbox($file);

        self::assertSame([], $child->read(), 'A file not written yet reads as nothing.');
        self::assertTrue($parent->post(LaneInbox::TITLES, ["/media/Series/O'Brien \"Show\" é"])->isSuccess());
        self::assertTrue($parent->post(LaneInbox::SOURCES)->isSuccess());
        self::assertSame([
            ['type' => 'titles', 'paths' => ["/media/Series/O'Brien \"Show\" é"]],
            ['type' => 'sources', 'paths' => []],
        ], $child->read());
        self::assertSame([], $child->read());

        self::assertTrue($parent->post(LaneInbox::DONE)->isSuccess());
        self::assertSame([['type' => 'done', 'paths' => []]], $child->read());
    }

    /** A title path that is not UTF-8 reaches the lane byte for byte, because the lane looks it up. */
    public function testAPathThatIsNotUtf8ReachesTheLaneUnchanged(): void
    {
        $file = $this->createTemporaryDirectory('inbox') . '/inbox.ndjson';
        $path = "/media/Series/Caf\xE9 \xFF\xFE Show\nNext";

        self::assertTrue((new LaneInbox($file))->post(LaneInbox::TITLES, [$path, '/media/Series/Plain'])->isSuccess());

        self::assertSame([['type' => 'titles', 'paths' => [$path, '/media/Series/Plain']]], (new LaneInbox($file))->read());
    }

    /**
     * A lane that ends saves where its first unread line starts, which leaves out a line it holds
     * only part of, so the lane that starts again from there reads every line once and whole.
     */
    public function testALaneThatStartsAgainFromThePositionReadsEachLineOnceAndWhole(): void
    {
        $file = $this->createTemporaryDirectory('inbox') . '/inbox.ndjson';
        $parent = new LaneInbox($file);
        $parent->post(LaneInbox::SOURCES)->getValue();
        $first = new LaneInbox($file);
        self::assertCount(1, $first->read());
        file_put_contents($file, '{"type":"tit', FILE_APPEND);
        self::assertSame([], $first->read());
        self::assertFalse(LaneInbox::holdsPast($file, (int) filesize($file)));
        self::assertTrue(LaneInbox::holdsPast($file, $first->position()), 'The part of a line lies past what the lane read.');

        $again = new LaneInbox($file, $first->position());
        file_put_contents($file, "les\",\"paths\":[\"/tv/A\"]}\n", FILE_APPEND);
        $parent->post(LaneInbox::DONE)->getValue();

        self::assertSame([['type' => 'titles', 'paths' => ['/tv/A']], ['type' => 'done', 'paths' => []]], $again->read());
        self::assertSame((int) filesize($file), $again->position());
    }

    public function testALineStillBeingWrittenWaitsForTheNextRead(): void
    {
        $file = $this->createTemporaryDirectory('inbox') . '/inbox.ndjson';
        $child = new LaneInbox($file);
        file_put_contents($file, '{"type":"sour');

        self::assertSame([], $child->read());
        file_put_contents($file, "ces\"}\nnot json\n{\"type\":\"done\"}\n", FILE_APPEND);
        self::assertSame([['type' => 'sources', 'paths' => []], ['type' => 'done', 'paths' => []]], $child->read());
    }
}
