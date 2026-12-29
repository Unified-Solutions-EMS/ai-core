<?php

declare(strict_types=1);

namespace Unified\AiCore\Tests\Fixtures;

use Unified\AiCore\Agent\AgentContext;
use Unified\AiCore\Agent\RefreshesTools;
use Unified\AiCore\Agent\SearchesTools;
use Unified\AiCore\Agent\ToolNamespace;

class SearchingDefinition extends TestDefinition implements RefreshesTools, SearchesTools
{
    /** @var list<ToolNamespace> */
    public array $namespaces = [];

    /** Drop the groups once this many tool calls have run. */
    public ?int $groupsUntilCall = null;

    public function toolNamespaces(AgentContext $context): array
    {
        return $this->groupsUntilCall !== null && count($this->echo->calls) >= $this->groupsUntilCall ? [] : $this->namespaces;
    }
}
