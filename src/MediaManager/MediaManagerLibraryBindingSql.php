<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Config\Model\LibraryKind;
use App\Core\Database\SqlFragment;

/** Resolves the enabled media manager binding with the longest matching library path. */
final class MediaManagerLibraryBindingSql
{
    /** The caller supplies a static title path expression, and the library kind stays bound. */
    public static function forTitlePath(string $titlePathExpression): SqlFragment
    {
        return new SqlFragment(
            '(SELECT binding_path.media_manager_connection_id
                FROM library_paths binding_path
                JOIN libraries binding_library ON binding_library.id = binding_path.library_id
                JOIN connections binding_connection ON binding_connection.id = binding_path.media_manager_connection_id
               WHERE binding_path.deleted_at IS NULL
                 AND binding_library.kind = :binding_library_kind
                 AND binding_connection.deleted_at IS NULL AND binding_connection.enabled = 1
                 AND binding_connection.api_key <> \'\'
                 AND (' . $titlePathExpression . ' = binding_path.path
                      OR (' . $titlePathExpression . ' >= binding_path.path || \'/\'
                          AND ' . $titlePathExpression . ' < binding_path.path || \'0\'))
               ORDER BY length(binding_path.path) DESC LIMIT 1)',
            [':binding_library_kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
        );
    }
}
