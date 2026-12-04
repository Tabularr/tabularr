<?php

declare(strict_types=1);

/**
 * Answers what a web request needs to know about one trash root, so the request never opens a
 * path that may hang.
 *
 *     php bin/trash-survey.php < question.json
 *
 * The question is one JSON object on stdin, as {@see \App\Library\Cleanup\TrashSurvey} writes
 * it. The child prints a `ready` line before it touches the root, then one JSON line with the
 * root's state, then one line per path it checks or deletes, then a `done` line.
 * A root on a share that went silent holds the child in the kernel, and the parent stops
 * listening once its patience runs out.
 *
 * It loads only the autoloader. A full boot reads every library path, and one silent share
 * would then hold the answer about every other root.
 *
 * Exit codes: 0 = answered, 2 = the question could not be read.
 */

use App\Library\Cleanup\TrashSurvey;

require_once __DIR__ . '/../vendor/autoload.php';

exit(TrashSurvey::answer(STDIN, STDOUT));
