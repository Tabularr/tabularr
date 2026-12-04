<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * Thrown by {@see \App\MediaProcessing\Pipeline\Models\TaskRunFile} when a path it was asked to
 * resolve is gone. The adapter boundary in
 * {@see \App\MediaProcessing\Metadata\Providers\AbstractMetadataProvider::getMetadataResult()}
 * catches it and turns it into `Result::fileNotFoundFailure()`.
 */
class FileNotFoundException extends AbstractException {}
