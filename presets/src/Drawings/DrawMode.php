<?php

declare(strict_types=1);

namespace PresetSite\Drawings;

/**
 * What is asked of a drawing: the whole preset or nothing, or what this version takes of it.
 */
enum DrawMode: string
{
    /** A submitted preset, which Import must take whole. */
    case Whole = 'whole';

    /** A preset an earlier version took, with what this one leaves out named beside it. */
    case Part = 'part';
}
