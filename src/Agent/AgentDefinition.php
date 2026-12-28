<?php

declare(strict_types=1);

namespace Unified\AiCore\Agent;

use Unified\AiCore\Usage\TokenBudget;

/**
 * Everything app-specific about an agent: its domain, system prompt,
 * tools and limits. The loop itself (Agent) is shared.
 *
 * Hooks with defaults read config('ai.*'); override the ones the app
 * already configures elsewhere.
 */
abstract class AgentDefinition
{
    /**
     * Stable id for the kind of work, e.g. "cad.dispatch",
     * "analytics.chat". Keys the token cap, the ledger and the SOP.
     */
    abstract public function domain(): string;

    /**
     * Feature key for the `ai.request` usage metric ([a-z0-9_-], at most
     * 40 characters). Defaults to the domain with dots as dashes
     * ("cad.dispatch" becomes "cad-dispatch"); override to give the
     * product feature its stable name ("trip-assignment").
     */
    public function usageFeature(): string
    {
        return str_replace('.', '-', $this->domain());
    }

    abstract public function systemPrompt(AgentContext $context): string;

    /**
     * @return list<Tool>
     */
    abstract public function tools(AgentContext $context): array;

    public function model(): string
    {
        return (string) config('ai.openai.models.chat');
    }

    /**
     * How much the model may think before each step: none, low, medium,
     * high (what the model accepts). Override it, with model(), to set one
     * agent apart from the app's default; both may differ per instance.
     * Anything but none or empty moves the run's model calls to the
     * Responses API (see Agent), takes longer and costs more output tokens.
     */
    public function reasoningEffort(): ?string
    {
        $effort = config('ai.openai.reasoning_effort');

        return is_string($effort) ? $effort : null;
    }

    public function maxIterations(): int
    {
        return max(1, (int) config('ai.agent.max_iterations', 10));
    }

    /**
     * Wall-clock seconds one turn may take before the loop stops itself
     * (see Agent). Null or 0 is no limit. An agent answering inside a web
     * request should stay a few seconds under the server's own limit.
     */
    public function timeBudgetSeconds(): ?float
    {
        $seconds = (float) config('ai.agent.time_budget_seconds', 0);

        return $seconds > 0 ? $seconds : null;
    }

    public function historyWindow(): int
    {
        return max(1, (int) config('ai.agent.history_window', 40));
    }

    /**
     * 0 disables the cap. A positive cap needs a spend source: the run
     * ledger (recordsRuns() and ai.ledger.enabled), or the definition
     * implementing TracksTokenSpend. With neither, the agent refuses to
     * run rather than run uncapped.
     */
    public function dailyTokenCap(AgentContext $context): int
    {
        return app(TokenBudget::class)->cap($this->domain());
    }

    /**
     * Whether runs go to ai_runs / ai_run_steps (the migrations must be
     * published). Conversational agents that already persist every turn
     * may opt out; they then implement TracksTokenSpend to keep a cap.
     */
    public function recordsRuns(): bool
    {
        return true;
    }

    /**
     * The SOP domain to frame the prompt with, or null for an agent that
     * is not SOP-driven.
     */
    public function sopDomain(): ?string
    {
        return null;
    }

    /**
     * Refuse to run when no active SOP exists.
     */
    public function requiresSop(): bool
    {
        return false;
    }

    /**
     * Constraints the app enforces in code whatever the SOP says, listed
     * in the frame so the model does not propose what will be refused.
     *
     * @return list<string>
     */
    public function hardRules(AgentContext $context): array
    {
        return [];
    }

    /**
     * Extra input recorded with the run (the candidates, settings and
     * state the agent saw) so "why" and replay are grounded in the same
     * facts. Stays in the app's own ledger.
     *
     * @return array<string, mixed>
     */
    public function inputSnapshot(AgentContext $context, string $input): array
    {
        return [];
    }

    /**
     * Let WriteTools run directly instead of being recorded as planned
     * changes. Off by default: a forgotten flag fails closed. Refused when
     * the run is attached to a Proposal.
     */
    public function allowDirectWrites(): bool
    {
        return false;
    }

    /**
     * Customer-facing name of the work in SSO's run index, e.g.
     * "CAD dispatch". Letters, digits, spaces and light punctuation only.
     */
    public function domainLabel(): string
    {
        return $this->domain();
    }

    /**
     * Format string for the run index line: literal words plus
     * {integer_placeholders} filled from summaryCounts(). Never build it
     * from input; RunSummary refuses anything but safe characters.
     */
    public function summaryTemplate(): string
    {
        return '{changes} proposed changes';
    }

    /**
     * The integers for summaryTemplate()'s placeholders.
     *
     * @return array<string, int>
     */
    public function summaryCounts(AgentOutcome $outcome): array
    {
        return ['changes' => count($outcome->plannedChanges)];
    }

    /**
     * Short human label for the activity line while a tool runs.
     *
     * @param  array<string, mixed>  $args
     */
    public function toolLabel(string $toolName, array $args): string
    {
        return $toolName;
    }

    public function capReachedMessage(int $cap, AgentContext $context): string
    {
        return "The daily AI usage limit ({$cap} tokens) has been reached. Try again tomorrow.";
    }

    public function iterationLimitMessage(): string
    {
        return 'The assistant hit its per-message tool limit before finishing. Try a more specific question.';
    }

    /**
     * Shown as the reply when the turn stops at its time limit. The next
     * message carries on from what the turn got done.
     */
    public function timeLimitMessage(): string
    {
        return "This is taking longer than expected, so I stopped here. Ask me again and I'll pick up where I left off.";
    }

    public function unavailableMessage(): string
    {
        return 'The assistant is not available right now.';
    }

    public function missingSopMessage(): string
    {
        return 'There is no active SOP for this yet, so the assistant cannot make a recommendation.';
    }

    public function toolErrorMessage(string $toolName, \Throwable $error): string
    {
        return "The {$toolName} tool failed: {$error->getMessage()}";
    }
}
