<?php

declare(strict_types=1);

namespace App\Core\Models;

enum ResultSubtype: string
{
    case CommandFailure = 'command_failure';
    case DatabaseFailure = 'database_failure';
    case DatabaseReadOnlyFailure = 'database_readonly_failure';
    case DependencyFailure = 'dependency_failure';
    case FileNotFoundFailure = 'file_not_found_failure';
    case FileSizeFailure = 'file_size_failure';
    case FileSystemFailure = 'file_system_failure';
    case InvalidArgumentFailure = 'invalid_argument_failure';
    case InvalidFileExtensionFailure = 'invalid_file_extension_failure';
    case InvalidJsonFailure = 'invalid_json_failure';
    case InvalidMetadataFailure = 'invalid_metadata_failure';
    case LogicFailure = 'logic_failure';
    case ParsingFailure = 'parsing_failure';
    case RuntimeFailure = 'runtime_failure';
    case UnexpectedValueFailure = 'unexpected_value_failure';

    case FileInUseNoOp = 'file_in_use_no_op';
    case DryRunNoOp = 'dry_run_no_op';
}
