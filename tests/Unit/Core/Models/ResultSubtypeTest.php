<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Models;

use App\Core\Models\ResultSubtype;
use PHPUnit\Framework\TestCase;

final class ResultSubtypeTest extends TestCase
{
    public function testFailureSubtypeValues(): void
    {
        self::assertSame('command_failure', ResultSubtype::CommandFailure->value);
        self::assertSame('database_failure', ResultSubtype::DatabaseFailure->value);
        self::assertSame('database_readonly_failure', ResultSubtype::DatabaseReadOnlyFailure->value);
        self::assertSame('dependency_failure', ResultSubtype::DependencyFailure->value);
        self::assertSame('file_not_found_failure', ResultSubtype::FileNotFoundFailure->value);
        self::assertSame('file_size_failure', ResultSubtype::FileSizeFailure->value);
        self::assertSame('file_system_failure', ResultSubtype::FileSystemFailure->value);
        self::assertSame('invalid_argument_failure', ResultSubtype::InvalidArgumentFailure->value);
        self::assertSame('invalid_file_extension_failure', ResultSubtype::InvalidFileExtensionFailure->value);
        self::assertSame('invalid_json_failure', ResultSubtype::InvalidJsonFailure->value);
        self::assertSame('invalid_metadata_failure', ResultSubtype::InvalidMetadataFailure->value);
        self::assertSame('logic_failure', ResultSubtype::LogicFailure->value);
        self::assertSame('parsing_failure', ResultSubtype::ParsingFailure->value);
        self::assertSame('runtime_failure', ResultSubtype::RuntimeFailure->value);
        self::assertSame('unexpected_value_failure', ResultSubtype::UnexpectedValueFailure->value);
    }

    public function testNoOpSubtypeValues(): void
    {
        self::assertSame('file_in_use_no_op', ResultSubtype::FileInUseNoOp->value);
        self::assertSame('dry_run_no_op', ResultSubtype::DryRunNoOp->value);
    }

    public function testEnumCount(): void
    {
        self::assertCount(17, ResultSubtype::cases());
    }

    public function testFromAndTryFrom(): void
    {
        self::assertSame(ResultSubtype::CommandFailure, ResultSubtype::from('command_failure'));
        self::assertSame(ResultSubtype::DryRunNoOp, ResultSubtype::from('dry_run_no_op'));
        self::assertNull(ResultSubtype::tryFrom('nonexistent'));
    }
}
