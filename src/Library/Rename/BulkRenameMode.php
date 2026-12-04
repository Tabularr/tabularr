<?php

declare(strict_types=1);

namespace App\Library\Rename;

/** The bulk rename dialog's modes, labels and worker plan modes. */
enum BulkRenameMode: string
{
    case Rules = 'current_name';
    case List = 'name_list';
    case Template = 'template';
    case Edit = 'edit';

    public function label(): string
    {
        return match ($this) {
            self::Rules => 'Rules',
            self::List => 'List',
            self::Template => 'Template',
            self::Edit => 'Edit',
        };
    }

    public function planMode(): string
    {
        return match ($this) {
            self::Rules => 'rules',
            self::List => 'explicit',
            self::Template => 'template',
            self::Edit => 'edit',
        };
    }
}
