<?php

declare(strict_types=1);

namespace Unified\AiCore\Agent;

use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;
use Unified\AiCore\Client\AiException;
use Unified\AiCore\Client\ChatCompletion;
use Unified\AiCore\Client\OpenAiClient;
use Unified\AiCore\Client\ResponsesTranslation;
use Unified\AiCore\Client\ToolCall;
use Unified\AiCore\Ledger\Run;
use Unified\AiCore\Ledger\RunRecorder;
use Unified\AiCore\Ledger\RunStatus;
use Unified\AiCore\Ledger\RunSummary;
use Unified\AiCore\Proposal\PlannedChange;
use Unified\AiCore\Proposal\Proposal;
use Unified\AiCore\Sop\SopClient;
use Unified\AiCore\Sop\SopFrame;
use Unified\AiCore\Sop\SopVersion;
use Unified\AiCore\Support\SsoEndpoint;
use Unified\AiCore\Usage\TokenBudget;
use Unified\AiCore\Usage\UsageScope;

/**
 * The agentic loop: send the conversation and tool definitions to the
 * model, run whatever tools it calls, feed the results back, repeat until
 * it answers in text or runs out of iterations.
 *
 * Every step is written to the conversation store (so a conversation
 * replays across requests) and to the run ledger (when the definition
 * records runs), and is emitted to the caller for live UI updates:
 *   {type: tool_call, name, label}
 *   {type: tool_result, name, ok, ...ui}
 *   {type: message, content}
 *   {type: error, message}
 *
 * Time limit: a definition with a timeBudgetSeconds() (or a caller passing
 * a TurnDeadline, so several runs in one request share one clock) stops
 * the turn before a model call or tool call that would not finish in
 * time. The turn then ends like an answer: timeLimitMessage() is recorded
 * as the assistant's reply and emitted as a message, tool calls the model
 * asked for but that were not started get a "not run" result (so the
 * stored history stays valid and the next message carries on from it),
 * and the run is finished as incomplete. While the turn runs the deadline
 * is TurnDeadline::current(), which caps the OpenAI client's timeouts.
 *
 * Repeated calls: a tool called again in the same turn with the same
 * arguments is not run again; the model gets the earlier result with a
 * note saying so. Failed results are not reused, a write tool that runs
 * clears what is remembered (it may change what a read returns), and a
 * tool marked AlwaysRuns (its answer depends on the turn so far) always
 * runs.
 *
 * Reasoning: when the run's effort (AgentDefinition::reasoningEffort(), or
 * the configured default when that is null) is anything but none or empty,
 * the model calls go over the Responses API, because /chat/completions
 * refuses a reasoning effort together with function tools on newer models.
 * The model's reasoning goes back to it with each tool result, for the
 * length of this run; it is never stored, so the next turn replays the
 * conversation without it. With the effort at none the calls are plain
 * /chat/completions.
 *
 * Tool search: a definition that SearchesTools and names at least one group
 * of tools has its calls sent over the Responses API too, whatever the
 * effort, with those tools deferred and the vendor's hosted tool search
 * beside them. The model's searches happen inside a call; what it loaded
 * goes back to it like its reasoning, for the length of the run. Once a run
 * is on the Responses API it stays there.
 *
 * WriteTools are never executed by default: the call becomes a
 * PlannedChange on the outcome. Only a definition that returns true from
 * allowDirectWrites() runs them, and never in plan mode, in a replay
 * (DryRunContext) or while refining a Proposal.
 *
 * Usage metrics: every model call in a run is recorded under a
 * UsageScope built from the definition and the context: feature =
 * AgentDefinition::usageFeature() (the domain with dots as dashes),
 * local_company_id / local_user_id / sso_company_id from the context.
 * Precedence: a scope the caller already set wins for `feature` and
 * `surface` (so an app can name the feature or mark a queued run), while
 * the context wins for company and user ids whenever it has them (it is
 * the authoritative tenant for the run). The previous scope is restored
 * when the run ends.
 */
class Agent
{
    public const NOT_RUN = 'Not run: this reply ran out of time before it started. Call the tool again if the result is still needed.';

    public const REPEATED_CALL = 'This is the same call, with the same details, as one made earlier in this reply, so it was not run again. This is the result of that earlier call.';

    public function __construct(
        private readonly OpenAiClient $client,
        private readonly RunRecorder $recorder,
        private readonly TokenBudget $budget,
        private readonly SopClient $sops,
    ) {}

    /**
     * @param  (callable(array<string, mixed>): void)|null  $emit
     */
    public function run(
        AgentDefinition $definition,
        AgentContext $context,
        string $input,
        ?ConversationStore $conversation = null,
        ?callable $emit = null,
        bool $planMode = false,
        ?Proposal $proposal = null,
        ?TurnDeadline $deadline = null,
    ): AgentOutcome {
        $deadline ??= TurnDeadline::start($definition->timeBudgetSeconds());

        return UsageScope::within(
            $this->usageScope($definition, $context),
            fn (): AgentOutcome => TurnDeadline::within(
                $deadline,
                fn (): AgentOutcome => $this->runScoped($definition, $context, $input, $conversation, $emit, $planMode, $proposal, $deadline),
            ),
        );
    }

    /**
     * @return array<string, int|string|null>
     */
    private function usageScope(AgentDefinition $definition, AgentContext $context): array
    {
        $outer = UsageScope::current();

        $scope = [
            'feature' => $outer['feature'] ?? $definition->usageFeature(),
            'local_company_id' => $context->companyId(),
            'local_user_id' => $context->userId(),
            'sso_company_id' => $context->companySsoId(),
        ];

        // within() layers onto the outer scope, so an outer surface (and
        // any outer id the context lacks) carries through untouched.
        return array_filter($scope, fn (int|string|null $value): bool => $value !== null);
    }

    /**
     * @param  (callable(array<string, mixed>): void)|null  $emit
     */
    private function runScoped(
        AgentDefinition $definition,
        AgentContext $context,
        string $input,
        ?ConversationStore $conversation,
        ?callable $emit,
        bool $planMode,
        ?Proposal $proposal,
        ?TurnDeadline $deadline,
    ): AgentOutcome {
        $this->assertRunnable($definition, $context, $proposal);

        $emit ??= static function (array $event): void {};
        $conversation ??= new InMemoryConversation;

        $dryRun = $context instanceof DryRunContext;
        $directWrites = $definition->allowDirectWrites() && ! $planMode && ! $dryRun;
        $toolContext = $context instanceof DryRunContext ? $context->inner : $context;

        if (! $this->client->isConfigured()) {
            $emit(['type' => 'error', 'message' => $definition->unavailableMessage()]);

            return new AgentOutcome(AgentOutcome::UNAVAILABLE);
        }

        if ($cap = $this->exceededDailyCap($definition, $toolContext)) {
            $emit(['type' => 'error', 'message' => $definition->capReachedMessage($cap, $toolContext)]);

            return new AgentOutcome(AgentOutcome::CAP_REACHED);
        }

        $sop = $this->resolveSop($definition, $context);

        if ($sop === null && $definition->requiresSop()) {
            $emit(['type' => 'error', 'message' => $definition->missingSopMessage()]);

            return new AgentOutcome(AgentOutcome::SOP_MISSING);
        }

        $userStep = Step::user($input);
        $conversation->record($userStep);

        $systemPrompt = $definition->sopDomain() === null
            ? $definition->systemPrompt($toolContext)
            : SopFrame::wrap($definition->systemPrompt($toolContext), $sop, $definition->hardRules($toolContext));

        $run = $this->startRun($definition, $context, $toolContext, $input, $sop, $systemPrompt, $dryRun, $directWrites, $proposal);
        $this->recordRunStep($run, $userStep);

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ...HistoryRepair::repair(array_map(
                fn (Step $step): array => $step->toMessage(),
                $conversation->recent($definition->historyWindow()),
            )),
        ];

        $tools = $this->indexTools($definition->tools($toolContext));
        $effort = $definition->reasoningEffort();
        $namespaces = $this->toolNamespaces($definition, $toolContext);
        $overResponses = $this->reasons($effort);
        $planned = [];
        $promptTokens = 0;
        $completionTokens = 0;

        /** @var array<string, array<string, mixed>> $earlier successful results this turn, by call */
        $earlier = [];
        $outOfTime = function () use ($definition, $conversation, $run, &$planned, &$promptTokens, &$completionTokens, $sop, $emit, $deadline): AgentOutcome {
            return $this->outOfTime($definition, $conversation, $run, $planned, $promptTokens, $completionTokens, $sop, $emit, $deadline);
        };

        try {
            for ($iteration = 0; $iteration < $definition->maxIterations(); $iteration++) {
                if ($iteration > 0 && $definition instanceof RefreshesTools) {
                    $tools = $this->indexTools($definition->tools($toolContext));
                    $namespaces = $this->toolNamespaces($definition, $toolContext);
                }

                $toolDefinitions = $this->toolDefinitions($tools, $namespaces);
                $overResponses = $overResponses || in_array(ResponsesTranslation::TOOL_SEARCH, $toolDefinitions, true);

                if ($deadline !== null && ! $deadline->allowsModelCall()) {
                    return $outOfTime();
                }

                $started = $deadline?->now();

                try {
                    $completion = $this->client->chat(
                        messages: $messages,
                        tools: $toolDefinitions,
                        model: $definition->model(),
                        reasoningEffort: $effort,
                        options: $overResponses ? [OpenAiClient::OVER_RESPONSES => true] : [],
                    );
                } catch (AiException $e) {
                    // The client's timeout was cut to the time left, so a
                    // model call that ran into the deadline ends the turn
                    // like any other time stop rather than as a failure.
                    if ($deadline !== null && $e->reason === AiException::TIMED_OUT && ! $deadline->allowsModelCall()) {
                        return $outOfTime();
                    }

                    throw $e;
                }

                if ($deadline !== null && $started !== null) {
                    $deadline->recordModelCall($deadline->now() - $started);
                }

                $promptTokens += $completion->promptTokens;
                $completionTokens += $completion->completionTokens;

                if (! $completion->hasToolCalls()) {
                    return $this->answer($definition, $conversation, $run, $completion, $planned, $promptTokens, $completionTokens, $sop, $emit);
                }

                $toolCalls = array_map(fn ($call): array => $call->toArray(), $completion->toolCalls);

                $assistantStep = Step::assistant($completion->content, $toolCalls, $completion->promptTokens, $completion->completionTokens);
                $conversation->record($assistantStep);
                $this->recordRunStep($run, $assistantStep);

                $messages[] = [
                    'role' => 'assistant',
                    'content' => $completion->content ?? '',
                    'tool_calls' => $toolCalls,
                    ...($completion->outputItems === [] ? [] : [ResponsesTranslation::OUTPUT_ITEMS => $completion->outputItems]),
                ];

                foreach ($completion->toolCalls as $index => $call) {
                    if ($deadline !== null && ! $deadline->allowsToolCall($call->name)) {
                        $this->recordNotRun(array_slice($completion->toolCalls, $index), $conversation, $run);

                        return $outOfTime();
                    }

                    $args = $call->args();
                    $key = self::callKey($call->name, $args);

                    $emit(['type' => 'tool_call', 'name' => $call->name, 'label' => $definition->toolLabel($call->name, $args)]);

                    $tool = $tools[$call->name] ?? null;

                    if (isset($earlier[$key]) && ! $tool instanceof AlwaysRuns) {
                        $result = new ToolResult([...$earlier[$key], 'repeated_call' => self::REPEATED_CALL]);
                    } else {
                        $started = $deadline?->now();
                        $result = $this->executeTool($definition, $tool, $call->name, $args, $toolContext, $directWrites, $planned);

                        if ($deadline !== null && $started !== null) {
                            $deadline->recordToolCall($call->name, $deadline->now() - $started);
                        }

                        if ($tool instanceof WriteTool && $directWrites) {
                            $earlier = [];
                        }

                        if (! $result->failed()) {
                            $earlier[$key] = $result->payload;
                        }
                    }

                    $toolStep = Step::tool($call->id, $call->name, $args, $result->payload);
                    $conversation->record($toolStep);
                    $this->recordRunStep($run, $toolStep);

                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $call->id,
                        'content' => $toolStep->content,
                    ];

                    $emit([
                        'type' => 'tool_result',
                        'name' => $call->name,
                        'ok' => ! $result->failed(),
                        ...($result->ui ?? []),
                    ]);
                }
            }
        } catch (Throwable $e) {
            if ($run !== null) {
                $this->recorder->fail($run, $e, $promptTokens, $completionTokens, RunSummary::labelOnly($definition->domainLabel()));
            }

            throw $e;
        }

        $emit(['type' => 'error', 'message' => $definition->iterationLimitMessage()]);

        $outcome = new AgentOutcome(AgentOutcome::ITERATION_LIMIT, null, $planned, $promptTokens, $completionTokens, $run, $sop);

        if ($run !== null) {
            $this->recorder->finish($run, RunStatus::Incomplete, null, $this->recommendation($planned, null), $promptTokens, $completionTokens, $this->summary($definition, $outcome));
        }

        return $outcome;
    }

    private function reasons(?string $effort): bool
    {
        return ! in_array($effort ?? config('ai.openai.reasoning_effort'), [null, '', 'none'], true);
    }

    /**
     * The turn ran out of time: end it with the definition's time-limit
     * line as the reply, so the person sees why and the stored history ends
     * on an assistant message the next turn carries on from.
     *
     * @param  list<PlannedChange>  $planned
     * @param  callable(array<string, mixed>): void  $emit
     */
    private function outOfTime(
        AgentDefinition $definition,
        ConversationStore $conversation,
        ?Run $run,
        array $planned,
        int $promptTokens,
        int $completionTokens,
        ?SopVersion $sop,
        callable $emit,
        ?TurnDeadline $deadline,
    ): AgentOutcome {
        Log::info('AI turn stopped at its time limit', [
            'domain' => $definition->domain(),
            'elapsed_seconds' => $deadline === null ? null : round($deadline->elapsed(), 1),
            'budget_seconds' => $deadline?->budgetSeconds,
        ]);

        $content = $definition->timeLimitMessage();

        $step = Step::assistant($content);
        $conversation->record($step);
        $this->recordRunStep($run, $step);

        $emit(['type' => 'message', 'content' => $content]);

        $outcome = new AgentOutcome(AgentOutcome::TIME_LIMIT, $content, $planned, $promptTokens, $completionTokens, $run, $sop);

        if ($run !== null) {
            $this->recorder->finish($run, RunStatus::Incomplete, $content, $this->recommendation($planned, $content), $promptTokens, $completionTokens, $this->summary($definition, $outcome));
        }

        return $outcome;
    }

    /**
     * Tool calls the model asked for that were not started before the
     * turn's time ran out each get a result saying so: a stored assistant
     * tool_calls message without its results would be refused on replay.
     *
     * @param  list<ToolCall>  $calls
     */
    private function recordNotRun(array $calls, ConversationStore $conversation, ?Run $run): void
    {
        foreach ($calls as $call) {
            $step = Step::tool($call->id, $call->name, $call->args(), ['error' => self::NOT_RUN]);
            $conversation->record($step);
            $this->recordRunStep($run, $step);
        }
    }

    /**
     * The same tool with the same arguments, whatever the key order.
     *
     * @param  array<string, mixed>  $args
     */
    private static function callKey(string $name, array $args): string
    {
        return $name.':'.json_encode(self::canonical($args));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * @param  list<PlannedChange>  $planned
     * @param  callable(array<string, mixed>): void  $emit
     */
    private function answer(
        AgentDefinition $definition,
        ConversationStore $conversation,
        ?Run $run,
        ChatCompletion $completion,
        array $planned,
        int $promptTokens,
        int $completionTokens,
        ?SopVersion $sop,
        callable $emit,
    ): AgentOutcome {
        $content = (string) $completion->content;

        $step = Step::assistant($content, null, $completion->promptTokens, $completion->completionTokens);
        $conversation->record($step);
        $this->recordRunStep($run, $step);

        $emit(['type' => 'message', 'content' => $content]);

        $outcome = new AgentOutcome(AgentOutcome::ANSWERED, $content, $planned, $promptTokens, $completionTokens, $run, $sop);

        if ($run !== null) {
            $this->recorder->finish($run, RunStatus::Completed, $content, $this->recommendation($planned, $content), $promptTokens, $completionTokens, $this->summary($definition, $outcome));
        }

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  list<PlannedChange>  $planned
     */
    private function executeTool(
        AgentDefinition $definition,
        ?Tool $tool,
        string $name,
        array $args,
        AgentContext $context,
        bool $directWrites,
        array &$planned,
    ): ToolResult {
        if ($tool === null) {
            return ToolResult::error("Unknown tool '{$name}'.");
        }

        try {
            if ($tool instanceof WriteTool && ! $directWrites) {
                $change = $tool instanceof DescribesChange
                    ? $tool->describeChange($args, $context)
                    : PlannedChange::fromToolCall(SsoEndpoint::appSlug(), $name, $args);

                $planned[] = $change;

                return new ToolResult(
                    [
                        'planned' => true,
                        'change_number' => count($planned),
                        'note' => 'Recorded as a proposed change. Nothing was written; it runs only if a person approves the plan. Continue as if it will be applied.',
                    ],
                    ['planned_change' => $change->toArray()],
                );
            }

            return $tool->execute($args, $context);
        } catch (ToolFailure $e) {
            return ToolResult::error($e->getMessage());
        } catch (Throwable $e) {
            Log::warning('AI tool failed', ['domain' => $definition->domain(), 'tool' => $name, 'error' => $e->getMessage()]);

            return ToolResult::error($definition->toolErrorMessage($name, $e));
        }
    }

    /**
     * @param  list<Tool>  $tools
     * @return array<string, Tool>
     */
    private function indexTools(array $tools): array
    {
        $indexed = [];

        foreach ($tools as $tool) {
            $indexed[$tool->name()] = $tool;
        }

        return $indexed;
    }

    /**
     * @return list<ToolNamespace>
     */
    private function toolNamespaces(AgentDefinition $definition, AgentContext $context): array
    {
        return $definition instanceof SearchesTools ? $definition->toolNamespaces($context) : [];
    }

    /**
     * Every tool as a function; with namespaces, the tools in none of them
     * first, then each namespace with its tools deferred, then tool search.
     * A name with no tool behind it, or already in an earlier namespace, is
     * left out, and so is a namespace with nothing in it.
     *
     * @param  array<string, Tool>  $tools
     * @param  list<ToolNamespace>  $namespaces
     * @return list<array<string, mixed>>
     */
    private function toolDefinitions(array $tools, array $namespaces): array
    {
        $groups = [];

        foreach ($namespaces as $namespace) {
            $functions = [];

            foreach ($namespace->tools as $name) {
                if (isset($tools[$name])) {
                    $functions[] = $this->functionDefinition($tools[$name], ['defer_loading' => true]);
                    unset($tools[$name]);
                }
            }

            if ($functions !== []) {
                $groups[] = ['type' => 'namespace', 'name' => $namespace->name, 'description' => $namespace->description, 'tools' => $functions];
            }
        }

        $upFront = array_values(array_map(fn (Tool $tool): array => $this->functionDefinition($tool), $tools));

        return $groups === [] ? $upFront : [...$upFront, ...$groups, ResponsesTranslation::TOOL_SEARCH];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function functionDefinition(Tool $tool, array $extra = []): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $tool->name(),
                ...$tool->definition(),
                ...$extra,
            ],
        ];
    }

    private function exceededDailyCap(AgentDefinition $definition, AgentContext $context): ?int
    {
        $cap = $definition->dailyTokenCap($context);

        if ($cap <= 0) {
            return null;
        }

        $spent = $definition instanceof TracksTokenSpend
            ? $definition->tokensSpentToday($context)
            : $this->budget->spentToday($definition->domain(), $context->companyId());

        return $spent >= $cap ? $cap : null;
    }

    private function resolveSop(AgentDefinition $definition, AgentContext $context): ?SopVersion
    {
        $domain = $definition->sopDomain();

        if ($domain === null) {
            return null;
        }

        if ($context instanceof DryRunContext && $context->candidateSop !== null) {
            return $context->candidateSop;
        }

        $companySsoId = $context->companySsoId();

        return $companySsoId === null ? null : $this->sops->active($domain, $companySsoId);
    }

    private function startRun(
        AgentDefinition $definition,
        AgentContext $context,
        AgentContext $toolContext,
        string $input,
        ?SopVersion $sop,
        string $systemPrompt,
        bool $dryRun,
        bool $directWrites,
        ?Proposal $proposal,
    ): ?Run {
        if (! $this->recordsRuns($definition)) {
            return null;
        }

        $snapshot = [
            'input' => $input,
            ...$definition->inputSnapshot($toolContext, $input),
            'writes' => $directWrites ? 'direct' : 'planned',
            'refines_proposal' => $proposal?->uuid,
        ];

        if ($context instanceof DryRunContext) {
            $snapshot['replay_of'] = $context->replayOf?->uuid;
            $snapshot['candidate_sop'] = $context->candidateSop?->isCandidate() ? $context->candidateSop->body : null;
        }

        return $this->recorder->start(
            domain: $definition->domain(),
            context: $toolContext,
            inputSnapshot: $snapshot,
            model: $definition->model(),
            sop: $sop,
            promptHash: hash('sha256', $systemPrompt),
            replay: $dryRun,
        );
    }

    /**
     * Configuration problems that must stop a run before anything is sent:
     * an unenforceable cap, direct writes on a proposal, a replay whose
     * candidate SOP would be ignored, an unsafe run-index summary format.
     */
    public function assertRunnable(AgentDefinition $definition, AgentContext $context, ?Proposal $proposal = null): void
    {
        $name = $definition::class;

        if ($definition->dailyTokenCap($context) > 0 && ! $definition instanceof TracksTokenSpend && ! $this->recordsRuns($definition)) {
            throw new LogicException("{$name} has a daily token cap but records no runs and does not implement TracksTokenSpend, so the cap could not be enforced. Record runs, implement TracksTokenSpend, or set the cap to 0.");
        }

        if ($proposal !== null && $definition->allowDirectWrites()) {
            throw new LogicException("{$name} allows direct writes, so it cannot work on a proposal: proposal changes run only through ProposalService after approval.");
        }

        if ($context instanceof DryRunContext && $context->candidateSop !== null && $definition->sopDomain() === null) {
            throw new LogicException("{$name} is not SOP-driven (sopDomain() is null), so replaying it against a candidate SOP would ignore the candidate.");
        }

        if ($this->recordsRuns($definition)) {
            RunSummary::assertLabel($definition->domainLabel());
            RunSummary::assertTemplate($definition->summaryTemplate());
        }
    }

    private function recordsRuns(AgentDefinition $definition): bool
    {
        return $definition->recordsRuns() && $this->recorder->enabled();
    }

    private function summary(AgentDefinition $definition, AgentOutcome $outcome): string
    {
        return RunSummary::render($definition->domainLabel(), $definition->summaryTemplate(), $definition->summaryCounts($outcome));
    }

    private function recordRunStep(?Run $run, Step $step): void
    {
        if ($run !== null) {
            $this->recorder->step($run, $step);
        }
    }

    /**
     * @param  list<PlannedChange>  $planned
     * @return array<string, mixed>
     */
    private function recommendation(array $planned, ?string $content): array
    {
        return [
            'content' => $content,
            'changes' => array_map(fn (PlannedChange $change): array => $change->toArray(), $planned),
        ];
    }
}
