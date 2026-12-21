<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Utils\PathNormalizer;

/**
 * The names the media manager sync gives a connection and a title's library folder in its log
 * lines and its closing line, shared by the reconcile and every adapter.
 */
final class ServarrSyncNames
{
    /** The connection's own name, or its type when it has none. */
    public static function connectionName(ServarrContext $context): string
    {
        return $context->getConnectionName() !== '' ? $context->getConnectionName() : ucfirst($context->getType());
    }

    /** The connection's own name, or its type's label when it has none. */
    public static function connectionLabel(ServarrContext $context): string
    {
        return $context->getConnectionName() !== '' ? $context->getConnectionName() : ConnectionTypeCatalog::label($context->getType());
    }

    /** The plural of what the connection holds, such as movies, series, or artists. */
    public static function pluralEntity(ServarrContext $context): string
    {
        $label = $context->getEntityLabel();

        return $label === 'series' ? $label : $label . 's';
    }

    /**
     * The key of one app's address, its type and base address, which a pass keys a catalog and a
     * history read by, so two connections that reach one app share them.
     */
    public static function addressKey(ServarrContext $context): string
    {
        return $context->getType() . '|' . $context->getBaseUrl();
    }

    /**
     * The library folder that holds the title, or '' where none of them does.
     *
     * @param list<string> $libraryFolders the longest first, as the pass holds them
     */
    public static function libraryFolderOf(string $titlePath, array $libraryFolders): string
    {
        return array_find($libraryFolders, static fn(string $folder): bool => PathNormalizer::isDescendantOrSelf($titlePath, $folder)) ?? '';
    }
}
