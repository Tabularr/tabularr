<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * A trade of names as one `name-trade` row of the owed work ledger holds it: the members in the order
 * in which each takes the name of the next, what the trade put aside, the process that wrote the row,
 * when, as a Unix time, and since when a run could not finish it, as a Unix time, or 0 while no run
 * found that.
 *
 * It also names the run that began the trade, so what a later run finishes is written down with that
 * run's renames, the member whose file is on its way to another folder, because such a move can be a
 * copy that a stop leaves at both ends, and where every file ended, from the moment each has a name of
 * its own until the library lists it there.
 */
final readonly class OwedNameTrade
{
    /**
     * @param list<NameTradeMember> $members
     * @param list<NameTradeAside> $asides
     * @param array<int, string> $back The path each member's video was given back, or was about to be, by member.
     * @param int $jobId The run that began the trade, or 0 for one without a job.
     * @param int $moving The member whose file was last about to go to another folder, or -1.
     * @param NameTradeEnd|null $ended Where the files ended, or null while the trade goes on.
     */
    public function __construct(
        public int $id,
        public array $members,
        public array $asides,
        public array $back,
        public ProcessIdentity $writer,
        public int $writtenAt,
        public int $unfinishedSince = 0,
        public int $jobId = 0,
        public int $moving = -1,
        public ?NameTradeEnd $ended = null,
    ) {}

    /**
     * The trade after it put files aside, gave one back, or is about to take the member `$moving` to
     * another folder.
     *
     * @param list<NameTradeAside> $asides
     * @param array<int, string> $back
     */
    public function with(array $asides, array $back, ?int $moving = null): self
    {
        return new self($this->id, $this->members, $asides, $back, $this->writer, $this->writtenAt, $this->unfinishedSince, $this->jobId, $moving ?? $this->moving, $this->ended);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $detail = Json::decodeStoredArrayOrEmpty(RowCast::string($row['detail'] ?? ''));
        $members = [];
        foreach (is_array($detail['members'] ?? null) ? $detail['members'] : [] as $member) {
            $oldPath = is_array($member) ? Cast::toString($member['old_path'] ?? '') : '';
            $newPath = is_array($member) ? Cast::toString($member['new_path'] ?? '') : '';
            $members[] = new NameTradeMember(
                $oldPath,
                $newPath,
                is_array($member) && Cast::toBool($member['by_app'] ?? false),
                is_array($member) && is_array($member['beside'] ?? null) ? self::movesFrom($member['beside']) : null,
                is_array($member) ? Cast::toInt($member['media_file_id'] ?? 0) : 0,
            );
        }
        $asides = [];
        foreach (is_array($detail['asides'] ?? null) ? $detail['asides'] : [] as $aside) {
            if (!is_array($aside)) {
                continue;
            }
            $member = Cast::toInt($aside['member'] ?? -1, -1);
            $home = Cast::toString($aside['home'] ?? '');
            $at = Cast::toString($aside['aside'] ?? '');
            if (isset($members[$member]) && $home !== '' && $at !== '') {
                $asides[] = new NameTradeAside($member, $home, $at, Cast::toString($aside['video_home'] ?? ''), Cast::toBool($aside['folder'] ?? false));
            }
        }
        $back = [];
        foreach (is_array($detail['back'] ?? null) ? $detail['back'] : [] as $member => $path) {
            if (isset($members[(int) $member])) {
                $back[(int) $member] = Cast::toString($path);
            }
        }

        return new self(
            RowCast::int($row['id'] ?? 0),
            $members,
            $asides,
            $back,
            new ProcessIdentity(Cast::toInt($detail['worker_pid'] ?? 0), Cast::toString($detail['worker_start_mark'] ?? '')),
            Cast::toInt($detail['written_at'] ?? 0),
            Cast::toInt($detail['unfinished_since'] ?? 0),
            Cast::toInt($detail['job_id'] ?? 0),
            Cast::toInt($detail['moving'] ?? -1, -1),
            is_array($detail['ended'] ?? null) ? self::endFrom($detail['ended'], $members) : null,
        );
    }

    /**
     * What the row's `detail` holds of where the files ended.
     *
     * @return array{at: \stdClass, sidecars: \stdClass}
     */
    public static function storedEnd(NameTradeEnd $end): array
    {
        return ['at' => (object) $end->at, 'sidecars' => (object) array_map(self::storedMoves(...), $end->sidecars)];
    }

    /**
     * @param array<mixed> $stored
     * @param list<NameTradeMember> $members
     */
    private static function endFrom(array $stored, array $members): NameTradeEnd
    {
        $at = [];
        $sidecars = [];
        foreach ($members as $place => $member) {
            $at[$place] = Cast::toString((is_array($stored['at'] ?? null) ? $stored['at'][$place] ?? null : null) ?? $member->oldPath);
            $moves = is_array($stored['sidecars'] ?? null) ? $stored['sidecars'][$place] ?? null : null;
            $sidecars[$place] = is_array($moves) ? self::movesFrom($moves) : [];
        }

        return new NameTradeEnd($at, $sidecars);
    }

    /**
     * @param array<SidecarMove> $moves
     * @return list<array{old_path: string, new_path: string, folder: bool}>
     */
    private static function storedMoves(array $moves): array
    {
        return array_map(static fn(SidecarMove $move): array => ['old_path' => $move->oldPath, 'new_path' => $move->newPath, 'folder' => $move->isFolder], array_values($moves));
    }

    /**
     * @param array<mixed> $stored
     * @return list<SidecarMove>
     */
    private static function movesFrom(array $stored): array
    {
        $moves = [];
        foreach ($stored as $move) {
            if (is_array($move)) {
                $moves[] = new SidecarMove(Cast::toString($move['old_path'] ?? ''), Cast::toString($move['new_path'] ?? ''), Cast::toBool($move['folder'] ?? false));
            }
        }

        return $moves;
    }

    /**
     * What the row's `detail` holds of the trade itself.
     *
     * @param list<NameTradeMember> $members
     * @param list<NameTradeAside> $asides
     * @param array<int, string> $back
     * @return array{members: list<array{old_path: string, new_path: string, by_app: bool, media_file_id: int, beside: list<array{old_path: string, new_path: string, folder: bool}>|null}>, asides: list<array{member: int, home: string, aside: string, video_home: string, folder: bool}>, back: \stdClass}
     */
    public static function stored(array $members, array $asides, array $back): array
    {
        return [
            'members' => array_map(static fn(NameTradeMember $member): array => [
                'old_path' => $member->oldPath,
                'new_path' => $member->newPath,
                'by_app' => $member->byApp,
                'media_file_id' => $member->mediaFileId,
                'beside' => $member->beside === null ? null : self::storedMoves($member->beside),
            ], $members),
            'asides' => array_map(static fn(NameTradeAside $aside): array => [
                'member' => $aside->member,
                'home' => $aside->home,
                'aside' => $aside->aside,
                'video_home' => $aside->videoHome,
                'folder' => $aside->isFolder,
            ], $asides),
            'back' => (object) $back,
        ];
    }

    /** Whether the row holds only files beside videos that keep their names, see {@see NameTrades::hold()}, and has none trade names. */
    public function isHoldAlone(): bool
    {
        return array_all($this->members, static fn(NameTradeMember $member): bool => $member->oldPath === $member->newPath);
    }

    /**
     * Every path the trade reads or moves, which no other run works on meanwhile.
     *
     * @return list<string>
     */
    public function paths(): array
    {
        $paths = [];
        foreach ($this->members as $member) {
            $paths[] = $member->oldPath;
            $paths[] = $member->newPath;
            foreach ($member->beside ?? [] as $move) {
                $paths[] = $move->oldPath;
                $paths[] = $move->newPath;
            }
        }
        foreach ($this->asides as $aside) {
            $paths[] = $aside->home;
            $paths[] = $aside->aside;
        }

        return array_values(array_unique($paths));
    }
}
