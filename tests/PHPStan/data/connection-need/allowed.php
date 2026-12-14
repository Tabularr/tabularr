<?php

declare(strict_types=1);

namespace App\Connections\Registry
{
    final class ConnectionNeed
    {
        public function sentence(): string
        {
            return 'Needs a ' . 'media server';
        }

        public function written(): string
        {
            return 'Needs a media server';
        }
    }
}

namespace App\Fixtures\ConnectionNeed
{
    /** A docblock may quote "Needs a media server", because it is no string a page shows. */
    final class Allowed
    {
        public function otherNeeds(): string
        {
            return 'Needs a key of your own, because this build of Tabularr carries none.';
        }
    }
}

namespace Tests\Fixtures\ConnectionNeed
{
    final class ATestMayQuoteIt
    {
        public function expected(): string
        {
            return 'Needs a media server';
        }
    }
}
