<?php

declare(strict_types=1);

namespace Unified\AiCore\Agent;

/**
 * Marks a tool whose answer depends on what else happened in the turn (a
 * gate that turns a call back once, then lets the same call through), so
 * a repeated call with the same arguments runs again instead of getting
 * the earlier result.
 */
interface AlwaysRuns extends Tool {}
