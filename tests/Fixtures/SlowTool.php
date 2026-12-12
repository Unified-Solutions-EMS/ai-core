<?php

declare(strict_types=1);

namespace Unified\AiCore\Tests\Fixtures;

use Unified\AiCore\Agent\AgentContext;
use Unified\AiCore\Agent\Tool;
use Unified\AiCore\Agent\ToolResult;

/**
 * A tool that takes as many seconds of the ManualClock as it is asked to.
 */
class SlowTool implements Tool
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    public function __construct(private readonly ManualClock $clock) {}

    public function name(): string
    {
        return 'slow';
    }

    public function definition(): array
    {
        return [
            'description' => 'Take a while.',
            'parameters' => ['type' => 'object', 'properties' => ['seconds' => ['type' => 'number'], 'step' => ['type' => 'integer']]],
        ];
    }

    public function execute(array $args, AgentContext $context): ToolResult
    {
        $this->calls[] = $args;
        $this->clock->advance((float) ($args['seconds'] ?? 0));

        return new ToolResult(['done' => $args['step'] ?? null]);
    }
}
