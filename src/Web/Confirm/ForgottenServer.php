<?php

declare(strict_types=1);

namespace App\Web\Confirm;

use App\Core\Utils\NameMark;

/**
 * What Forget Earlier Server deletes from the database for one server a media server connection
 * reached before, as its dialog lists it. The watch history saves and the write log are files, which
 * the dialog counts in its message and `EarlierServersTest` holds.
 */
enum ForgottenServer implements Consequence
{
    case Locks;
    case OrderChanges;
    case Cursor;

    public function text(): string
    {
        return match ($this) {
            self::Locks => NameMark::fromStars('The record of the fields Tabularr locked there, which *Undo Lock* and *Unlock* read'),
            self::OrderChanges => NameMark::fromStars('The record of the episode orders Tabularr set there, which *Undo* reads'),
            self::Cursor => NameMark::fromStars('Where *Get Recent Changes from Managers and Servers* last read that server'),
        };
    }

    public function writes(): array
    {
        return match ($this) {
            self::Locks => ['mediaserver_field_locks'],
            self::OrderChanges => ['mediaserver_order_changes'],
            self::Cursor => ['runtime.connection_change_cursors'],
        };
    }
}
