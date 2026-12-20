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
 */
final readonly class OwedNameTrade
{
    /**
     * @param list<NameTradeMember> $members
     * @param list<NameTradeAside> $asides
     * @param array<int, string> $back The path each member's video was given back, or was about to be, by member.
     */
    public function __construct(
        public int $id,
        public array $members,
        public array $asides,
        public array $back,
        public ProcessIdentity $writer,
        public int $writtenAt,
        public int $unfinishedSince = 0,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $detail = Json::decodeStoredArrayOrEmpty(RowCast::string($row['detail'] ?? ''));
        $members = [];
        foreach (is_array($detail['members'] ?? null) ? $detail['members'] : [] as $member) {
            $oldPath = is_array($member) ? Cast::toString($member['old_path'] ?? '') : '';
            $newPath = is_array($member) ? Cast::toString($member['new_path'] ?? '') : '';
            $members[] = new NameTradeMember($oldPath, $newPath, is_array($member) && Cast::toBool($member['by_app'] ?? false));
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
        );
    }

    /**
     * What the row's `detail` holds of the trade itself.
     *
     * @param list<NameTradeMember> $members
     * @param list<NameTradeAside> $asides
     * @param array<int, string> $back
     * @return array{members: list<array{old_path: string, new_path: string, by_app: bool}>, asides: list<array{member: int, home: string, aside: string, video_home: string, folder: bool}>, back: \stdClass}
     */
    public static function stored(array $members, array $asides, array $back): array
    {
        return [
            'members' => array_map(static fn(NameTradeMember $member): array => ['old_path' => $member->oldPath, 'new_path' => $member->newPath, 'by_app' => $member->byApp], $members),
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
        }
        foreach ($this->asides as $aside) {
            $paths[] = $aside->home;
            $paths[] = $aside->aside;
        }

        return array_values(array_unique($paths));
    }
}
