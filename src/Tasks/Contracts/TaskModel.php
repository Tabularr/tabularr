<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

/**
 * A model a task reads with, which a person installs on Settings → Media Tools, as Tabularr does
 * not find a model on the system's PATH the way it finds a program. A task declares the models its
 * work rests on in `models` on `#[Task]`, and Run Task names one that is not installed on the
 * task's row, as it names a connection with no API key.
 *
 * The value is the name the task's manual page and the API give it, so it stays stable.
 */
enum TaskModel: string
{
    /** Tesseract's English model, which the Tesseract line's Install button downloads. */
    case TesseractEnglish = 'tesseract-english';

    /** The speech language model, which the Speech Language Model line's Install button downloads. */
    case SpeechLanguage = 'speech-language';
}
