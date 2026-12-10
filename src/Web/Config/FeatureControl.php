<?php

declare(strict_types=1);

namespace App\Web\Config;

/** The control a feature's setting is drawn with, the same one in Setup and on its Settings page. */
enum FeatureControl
{
    /** A switch that stores "1" while it is on and "0" while it is off. */
    case Switch;

    /** The token field of {@see \App\Web\Presenters\LanguageListField}, which stores two-letter codes joined by commas. */
    case Languages;

    /** A menu of the setting's {@see FeatureSetting::$choices}, which stores the value of the one chosen. */
    case Choice;
}
