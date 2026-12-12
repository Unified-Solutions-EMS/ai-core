<?php

declare(strict_types=1);

namespace Unified\AiCore\Agent;

use Closure;

/**
 * The wall-clock time one turn may take, counted from when the turn
 * started. A web request has a hard limit (Octane stops it at
 * max_execution_time with a fatal error that leaves the run "running" and
 * the person with nothing), so the agent loop ends the turn itself, with
 * a reply, before that happens.
 *
 * The loop asks allowsModelCall() / allowsToolCall() before each step and
 * records how long each step took: a model call needs at least as long as
 * the longest model call so far in this turn, a tool at least as long as
 * that same tool took before (with small floors for the first of each).
 *
 * While a turn runs, current() is that turn's deadline, so code the loop
 * calls (the OpenAI client, an app's tool making an HTTP call) can cap its
 * own timeouts with remaining().
 */
final class TurnDeadline
{
    /** The least time a first model call in the turn is given. */
    public const MODEL_FLOOR_SECONDS = 3.0;

    /** The least time a first call of a tool in the turn is given. */
    public const TOOL_FLOOR_SECONDS = 1.0;

    private static ?self $current = null;

    private readonly Closure $clock;

    private readonly float $startedAt;

    private float $longestModelCall = 0.0;

    /** @var array<string, float> */
    private array $longestToolCall = [];

    /**
     * @param  (Closure(): float)|null  $clock  seconds, monotonic; hrtime by default
     */
    public function __construct(public readonly float $budgetSeconds, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        $this->startedAt = ($this->clock)();
    }

    /**
     * A deadline starting now, or null for no limit (null or not positive).
     *
     * @param  (Closure(): float)|null  $clock
     */
    public static function start(?float $budgetSeconds, ?Closure $clock = null): ?self
    {
        return $budgetSeconds !== null && $budgetSeconds > 0 ? new self($budgetSeconds, $clock) : null;
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    /**
     * Run $work with $deadline as current(), restoring the previous one
     * afterwards (Octane workers keep statics between requests).
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function within(?self $deadline, callable $work): mixed
    {
        $previous = self::$current;
        self::$current = $deadline;

        try {
            return $work();
        } finally {
            self::$current = $previous;
        }
    }

    public function now(): float
    {
        return ($this->clock)();
    }

    public function elapsed(): float
    {
        return $this->now() - $this->startedAt;
    }

    public function remaining(): float
    {
        return $this->budgetSeconds - $this->elapsed();
    }

    public function expired(): bool
    {
        return $this->remaining() <= 0;
    }

    /**
     * An HTTP timeout that ends by the deadline: the smaller of $seconds and
     * the time left, rounded up to whole seconds and never below one.
     */
    public function cap(int $seconds): int
    {
        return max(1, min($seconds, (int) ceil($this->remaining())));
    }

    public function allowsModelCall(): bool
    {
        return $this->remaining() >= max(self::MODEL_FLOOR_SECONDS, $this->longestModelCall);
    }

    public function allowsToolCall(string $name): bool
    {
        return $this->remaining() >= max(self::TOOL_FLOOR_SECONDS, $this->longestToolCall[$name] ?? 0.0);
    }

    public function recordModelCall(float $seconds): void
    {
        $this->longestModelCall = max($this->longestModelCall, $seconds);
    }

    public function recordToolCall(string $name, float $seconds): void
    {
        $this->longestToolCall[$name] = max($this->longestToolCall[$name] ?? 0.0, $seconds);
    }
}
