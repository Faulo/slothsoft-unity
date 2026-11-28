<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

function sleep(int $seconds): int {
    PollingClock::$sleeps[] = $seconds;
    return 0;
}
