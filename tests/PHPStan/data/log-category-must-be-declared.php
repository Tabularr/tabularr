<?php

declare(strict_types=1);

namespace App\LogCategoryFixture;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Database\SqliteStatementRunner;

final class Categories
{
    private const string CATEGORY = 'Categories';
    private const string CHANNEL_ALIAS = LogChannel::HLS;
    private const string IDENTITY = self::class;

    public function rejected(LoggerInterface $logger, Logger $concrete, ?LoggerInterface $nullable, SqliteStatementRunner $sql): void
    {
        $logger->debug('message', 'Categories');
        $logger->verbose('message', category: 'Categories');
        $logger->info(category: 'Categories', message: 'message');
        $logger->notice('message', self::CATEGORY);
        $logger->warning('message', self::CHANNEL_ALIAS);
        $logger->error('message', 'Cat' . 'egories');
        $literal = 'Categories';
        $logger->log(LogLevel::Info, 'message', $literal);
        $logger->detail('message', 'Categories');
        $concrete->info('message', 'Categories');
        $nullable?->warning('message', 'Categories');
        Result::runtimeFailure('message')->withCategory('Categories');
        $logger->info('message', self::class);
        $logger->info('message', self::IDENTITY);
        $logger->info('message', '');
        $sql->fetchOne('SELECT 1', [], 'fixture', 'Categories');
        new LogRecord(LogLevel::Info, 'message', 'timestamp', category: 'Categories');
    }

    public function accepted(LoggerInterface $logger, ?LoggerInterface $nullable, SqliteStatementRunner $sql, ?string $category): void
    {
        $logger->debug('message', LogCategory::forClass(self::class));
        $logger->verbose('message', LogCategory::forClass(self::IDENTITY));
        $logger->info('message', LogChannel::HLS);
        $logger->notice('message', category: LogChannel::MERCURE_DIAGNOSTICS);
        $logger->warning('message', null);
        $logger->error('message');
        $logger->log(LogLevel::Error, 'message', $category);
        $nullable?->warning('message', LogChannel::COMMAND);
        Result::runtimeFailure('message')->withCategory(LogCategory::forClass(self::class));
        $sql->fetchOne('SELECT 1', [], 'fixture', LogCategory::forClass(self::class));
        new LogRecord(LogLevel::Info, 'message', 'timestamp', category: LogChannel::TASK_STALL);
        $derived = LogCategory::forClass(self::class);
        $logger->detail('message', $derived);
        $callback = $logger->info(...);
        (new Unrelated())->info('message', 'ordinary argument');
    }
}

final class Unrelated
{
    public function info(string $message, string $other): void {}
}

final class CategoryDefault
{
    public function forward(LoggerInterface $logger, string $category = 'Categories'): void
    {
        $logger->info('message', $category);
    }
}

/** Exercises console labels at category arguments and parameter defaults. */
final class ConsoleLabels
{
    /** Supplies every console label through supported logging boundaries. */
    public function accepted(
        LoggerInterface $logger,
        Logger $concrete,
        ?LoggerInterface $nullable,
        SqliteStatementRunner $sql,
        string $category = \App\Core\Logging\ConsoleLabel::ORIGINAL_COPY,
    ): void {
        $logger->debug('message', \App\Core\Logging\ConsoleLabel::ORIGINAL_COPY);
        $logger->verbose('message', category: \App\Core\Logging\ConsoleLabel::TO_RESTORE);
        $logger->info(category: \App\Core\Logging\ConsoleLabel::CLEANED_COPY, message: 'message');
        $logger->notice('message', \App\Core\Logging\ConsoleLabel::CONVERTED_COPY);
        $logger->warning('message', \App\Core\Logging\ConsoleLabel::ORIGINAL_LEFT_IN_PLACE);
        $logger->error('message', \App\Core\Logging\ConsoleLabel::SUCCESS);
        $logger->log(LogLevel::Info, 'message', \App\Core\Logging\ConsoleLabel::SUCCESS);
        $logger->detail('message', \App\Core\Logging\ConsoleLabel::SUCCESS);
        $concrete->info('message', \App\Core\Logging\ConsoleLabel::SUCCESS);
        $nullable?->warning('message', \App\Core\Logging\ConsoleLabel::SUCCESS);
        Result::runtimeFailure('message')->withCategory(\App\Core\Logging\ConsoleLabel::SUCCESS);
        $sql->fetchOne('SELECT 1', [], 'fixture', \App\Core\Logging\ConsoleLabel::SUCCESS);
        new LogRecord(LogLevel::Info, 'message', 'timestamp', category: \App\Core\Logging\ConsoleLabel::SUCCESS);
        $logger->info('message', $category);
    }
}
