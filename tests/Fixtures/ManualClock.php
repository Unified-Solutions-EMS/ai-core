<?php

declare(strict_types=1);

namespace Unified\AiCore\Tests\Fixtures;

use Closure;

/**
 * A clock tests move by hand, for TurnDeadline.
 */
class ManualClock
{
    public float $now = 1000.0;

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }

    /**
     * @return Closure(): float
     */
    public function reader(): Closure
    {
        return fn (): float => $this->now;
    }
}
