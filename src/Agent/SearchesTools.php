<?php

declare(strict_types=1);

namespace Unified\AiCore\Agent;

/**
 * An AgentDefinition with more tools than a model should be shown at once:
 * it groups some of them, and the model loads the ones it needs with the
 * vendor's hosted tool search. tools() still returns every tool, so a call
 * is run the same way whether its tool was shown up front or searched for.
 *
 * A tool named in a namespace is deferred; every other one is callable from
 * the start. Needs a model with tool search (gpt-5.4 and later), at any
 * reasoning effort, and moves the run's model calls to the Responses API.
 */
interface SearchesTools
{
    /**
     * The groups for the coming model call; none means an ordinary request
     * with every tool in it. Read when tools() is, and right after it. Keep
     * them the same through a run: a changed tool list costs the cached
     * prompt prefix.
     *
     * @return list<ToolNamespace>
     */
    public function toolNamespaces(AgentContext $context): array;
}
