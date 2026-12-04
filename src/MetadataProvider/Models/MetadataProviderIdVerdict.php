<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * What a provider record's own links say of a title, against the ids the title's media manager
 * holds in the other schemes. See {@see \App\MetadataProvider\MetadataProviderWitnesses}.
 *
 * | Verdict | The record's links |
 * |---|---|
 * | Confirmed | Name one of the manager's ids |
 * | Contradicted | Name another id in a scheme the manager answers, and none of its ids |
 * | Silent | Name nothing in a scheme the manager answers |
 * | Unwitnessed | Nothing is checked, because no manager answers an id to check by |
 */
enum MetadataProviderIdVerdict: string
{
    case Confirmed = 'confirmed';
    case Contradicted = 'contradicted';
    case Silent = 'silent';
    case Unwitnessed = 'unwitnessed';
}
