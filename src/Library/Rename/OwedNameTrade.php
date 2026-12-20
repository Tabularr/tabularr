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
 * when, as a Unix time, and what {@see OwedRenameNote} says of the run that began it.
 *
 * It also names the member whose file is on its way to another folder, because such a move can be a
 * copy that a stop leaves at both ends, and where every file ended, from the moment each has a name of
 * its own until the library lists it there, and before that the path each gets, once every file but
 * those that wait is renamed.
 */
final readonly class OwedNameTrade
{
    /**
     * @param list<NameTradeMember> $members
     * @param list<NameTradeAside> $asides
     * @param array<int, string> $back The path each member's video was given back, or was about to be, by member.
     * @param int $moving The member whose file was last about to go to another folder, or -1.
     * @param NameTradeEnd|null $ended Where the files ended, or null while the trade goes on.
     * @param array<int, string> $planned The path each member gets, empty until that is decided.
     * @param bool $restores Whether the trade gives the files back the names they had, as an undo does.
     */
    public function __construct(
        public int $id,
        public array $members,
        public array $asides,
        public array $back,
        public ProcessIdentity $writer,
        public int $writtenAt,
        public OwedRenameNote $note = new OwedRenameNote(),
        public int $moving = -1,
        public ?NameTradeEnd $ended = null,
        public array $planned = [],
        public bool $restores = false,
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
        return new self($this->id, $this->members, $asides, $back, $this->writer, $this->writtenAt, $this->note, $moving ?? $this->moving, $this->ended, $this->planned, $this->restores);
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
                is_array($member) && is_array($member['expected'] ?? null) ? self::movesFrom($member['expected']) : [],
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
        return new self(
            RowCast::int($row['id'] ?? 0),
            $members,
            $asides,
            self::pathsFrom($detail['back'] ?? null, $members),
            new ProcessIdentity(Cast::toInt($detail['worker_pid'] ?? 0), Cast::toString($detail['worker_start_mark'] ?? '')),
            Cast::toInt($detail['written_at'] ?? 0),
            OwedRenameNote::from($detail),
            Cast::toInt($detail['moving'] ?? -1, -1),
            is_array($detail['ended'] ?? null) ? self::endFrom($detail['ended'], $members) : null,
            self::pathsFrom($detail['planned'] ?? null, $members),
            Cast::toBool($detail['restores'] ?? false),
        );
    }

    /**
     * @param list<NameTradeMember> $members
     * @return array<int, string>
     */
    private static function pathsFrom(mixed $stored, array $members): array
    {
        $paths = [];
        foreach (is_array($stored) ? $stored : [] as $member => $path) {
            if (isset($members[(int) $member])) {
                $paths[(int) $member] = Cast::toString($path);
            }
        }

        return $paths;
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
     * @return array{members: list<array{old_path: string, new_path: string, by_app: bool, media_file_id: int, beside: list<array{old_path: string, new_path: string, folder: bool}>|null, expected: list<array{old_path: string, new_path: string, folder: bool}>}>, asides: list<array{member: int, home: string, aside: string, video_home: string, folder: bool}>, back: \stdClass}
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
                'expected' => self::storedMoves($member->expected),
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
     * Every path the trade reads, moves, or gives, which no other run and no library scan works on
     * meanwhile.
     *
     * @return list<string>
     */
    public function paths(): array
    {
        $paths = [...array_values($this->planned), ...array_values($this->back), ...array_values($this->ended->at ?? [])];
        $moves = array_merge([], ...array_values($this->ended->sidecars ?? []));
        foreach ($this->members as $member) {
            array_push($paths, $member->oldPath, $member->newPath);
            array_push($moves, ...$member->beside ?? [], ...$member->expected);
        }
        foreach ($moves as $move) {
            array_push($paths, $move->oldPath, $move->newPath);
        }
        foreach ($this->asides as $aside) {
            $paths[] = $aside->home;
            $paths[] = $aside->aside;
        }

        return array_values(array_unique(array_filter($paths, static fn(string $path): bool => $path !== '')));
    }
}
