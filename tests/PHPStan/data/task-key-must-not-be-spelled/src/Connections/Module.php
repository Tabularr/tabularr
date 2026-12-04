<?php

namespace App\Fixture\Connections;

use App\Connections\Registry\ConnectionTypeDescriptor;

final class Module
{
    public function descriptor(): object
    {
        return new ConnectionTypeDescriptor('plex', updateTaskKey: 'cccc3333', syncTaskKey: 'dddd4444', tableAlias: 'aaaa1111');
    }
}
