<?php

declare(strict_types=1);

// The test builds the rule over its own layers: App\Base, then App\Mid and App\Other,
// then the isolated App\EdgeA and App\EdgeB, then App\Top and App\Mid\Runner.

namespace App\Base {

    use App\Mid\Thing;
    use App\Top\Unused;

    final class Service
    {
        // Flagged: a type hint that points up.
        public function take(Thing $thing): void
        {
        }

        // Flagged: a static call that points up, which PHPStan never hands a Name rule.
        public function run(): void
        {
            \App\Top\Helper::run();
        }

        // Not flagged: a vocabulary type, from any layer.
        public function vocabulary(): string
        {
            return \App\EdgeA\Vocab::NAME;
        }
    }
}

namespace App\Mid {

    use App\Base\Service;
    use App\EdgeA\Client;

    final class Thing
    {
        // Not flagged: down a layer, and across to a peer in a layer that is not isolated.
        public function build(): object
        {
            return new Service() instanceof \App\Other\Peer ? new \App\Other\Peer() : new Service();
        }
    }

    final class Dispatcher
    {
        // Not flagged: the allowed edge.
        public function __construct(private readonly Client $client)
        {
        }

        // Flagged: the allowed edge names one class, and this is another.
        public function other(): string
        {
            return \App\EdgeA\Other::class;
        }

        // Not flagged: an anonymous class counts as the class that declares it.
        public function inner(): object
        {
            return new class () {
                public function client(): string
                {
                    return Client::class;
                }
            };
        }
    }

    final class UsesRunner
    {
        // Flagged: App\Mid\Runner sits above the rest of App\Mid.
        public function job(): string
        {
            return \App\Mid\Runner\Job::class;
        }
    }
}

namespace App\Mid\Runner {

    final class Job
    {
        // Not flagged: down to App\Mid.
        public function thing(): string
        {
            return \App\Mid\Thing::class;
        }
    }
}

namespace App\EdgeA {

    final class Client
    {
        // Flagged: one isolated namespace names another in its layer.
        public function peer(): void
        {
            try {
                \App\EdgeB\Thing::call();
            } catch (\App\EdgeB\Failure $failure) {
            }
        }

        // Not flagged: an adapter names the layer below it.
        public function role(): string
        {
            return \App\Mid\Thing::class;
        }
    }

    final class Vocab
    {
        public const string NAME = 'vocab';

        // Flagged: a vocabulary type imports nothing from App.
        public function service(): string
        {
            return \App\Base\Service::class;
        }
    }
}

namespace App\Nowhere {

    final class Stray
    {
        // Flagged: this namespace has no layer.
        public function service(): string
        {
            return \App\Base\Service::class;
        }
    }
}

namespace App\Plug\Registry {

    final class Port
    {
        // Flagged: an explicit row beats the wildcard, so this is base naming an edge unit.
        public function adapter(): string
        {
            return \App\Plug\Alpha\Client::class;
        }
    }
}

namespace App\Plug\Alpha {

    final class Client
    {
        // Flagged: two children of a wildcard are separate isolated units.
        public function peer(): string
        {
            return \App\Plug\Beta\Thing::class;
        }

        // Not flagged: a wildcard child names the explicit row below it, and its own unit.
        public function own(): string
        {
            return \App\Plug\Registry\Port::class . \App\Plug\Alpha\Sub\Helper::class;
        }

        // Flagged: the wildcard parent itself is in no layer.
        public function parent(): string
        {
            return \App\Plug\Loose::class;
        }
    }
}

namespace App\Plug\Alpha\Sub {

    final class Helper
    {
        // Not flagged: a deeper namespace belongs to its direct child's unit.
        public function client(): string
        {
            return \App\Plug\Alpha\Client::class;
        }
    }
}
