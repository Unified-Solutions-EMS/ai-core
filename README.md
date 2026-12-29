# unified/ai-core

Shared AI platform for Unified Solutions apps. OpenAI only (the vendor covered by the signed BAA). Extracted from Reporting's analyst chat, Bridge's disclosure rules, CloudPCR's dictation pipeline and Digital-Forms' structured detection.

| Module | What it gives you |
|---|---|
| `Client\OpenAiClient` | Chat completions with tools, Responses API with strict JSON schema and image inputs, Whisper (file, disk, chunked), realtime client secrets for live captions |
| `Agent\Agent` + `AgentDefinition` | The tool loop: SSE-ready step events, history repair, plan mode, daily token cap, SOP framing, automatic run ledger |
| `Proposal\ProposalService` | drafted → refined → approved → executing → executed → verified, or failed / rejected. Approval binds to the plan hash |
| `Ledger\RunRecorder` | `ai_runs` + `ai_run_steps`, PHI-free index row queued to SSO |
| `Replay` | `ReplayableAgent` + `ReplaysWithAgent` + `DryRunContext` for "test this SOP against a past run" |
| `Sop` | `Sops::active($domain, $companySsoId)` from SSO (cached 5 min) and the fixed `SopFrame` |
| `Phi` | `PhiPosture`, `ModelDisclosure`, `PurgeHooks` |
| `Usage` | One `ai.request` usage metric per model call (`UsageScope`, `UsageRecorder`), plus the daily `TokenBudget` |

## Install

```bash
composer require unified/ai-core
php artisan vendor:publish --tag=ai-migrations
php artisan migrate
```

**Publish and run the migrations.** Run recording is on by default (`AgentDefinition::recordsRuns()` returns true and `ai.ledger.enabled` is true), and a recording agent fails on its first turn without the `ai_runs` and `ai_run_steps` tables. Proposals need `ai_proposals`. The only app that can skip the migrations is one where every definition returns `recordsRuns() === false` and nothing uses `ProposalService`.

Schedule the housekeeping commands:

```php
Schedule::command('ai:recover-stuck-proposals')->everyFiveMinutes();
Schedule::command('ai:prune-runs')->daily();
```

Apps install from the GitHub repo (`Unified-Solutions-EMS/ai-core`), like sso-client. `composer.lock` must reference the GitHub dist, never a path repository.

## Configuration

No new environment variables are required. `config/ai.php` reads the names apps already use:

| Key | Env |
|---|---|
| `ai.openai.api_key` | `OPENAI_API_KEY` (unset = every AI feature off; nothing is sent) |
| `ai.openai.base_url` | `OPENAI_BASE_URL` (scheme optional) |
| `ai.openai.organization` / `project` | `OPENAI_ORGANIZATION` / `OPENAI_PROJECT` (sent as headers when set) |
| `ai.openai.timeout` | `OPENAI_TIMEOUT`, then `OPENAI_REQUEST_TIMEOUT` |
| `ai.openai.models.chat` / `extraction` / `transcription` / `captions` | `OPENAI_CHAT_MODEL`, `OPENAI_EXTRACTION_MODEL`, `OPENAI_TRANSCRIPTION_MODEL`, `OPENAI_CAPTIONS_MODEL` |
| `ai.openai.reasoning_effort` | `OPENAI_REASONING_EFFORT` (default `none`; empty omits it; anything else moves agent runs to the Responses API, see Reasoning) |
| `ai.sso.base_url` / `ai.sso.token` | `SSO_BASE_URL` / `CORE_APP_API_KEY` (falls back to sso-client config) |
| `ai.app_slug` | `AI_APP_SLUG`, then `sso.app_slug`, then `metrics.app_key` |
| `ai.token_caps` | `['default' => AI_DAILY_TOKEN_CAP, 'cad.dispatch' => …]`, keyed by domain |
| `ai.phi.posture` | `AI_PHI_POSTURE`, then `CHAT_PHI_POSTURE` |
| `ai.usage.enabled` | `AI_USAGE_ENABLED` (unset = on, except while running unit tests) |
| `ai.agent.time_budget_seconds` | `AI_TURN_TIME_BUDGET` (seconds one turn may take; unset or 0 = no limit) |

Apps that need `HasCompanyScope` on `ai_runs` / `ai_proposals` extend `Ledger\Run` / `Proposal\Proposal` and point `ai.models.run` / `ai.models.proposal` at the subclass.

## An agent

```php
class DispatchAgent extends AgentDefinition
{
    public function domain(): string { return 'cad.dispatch'; }
    public function sopDomain(): ?string { return 'cad.dispatch'; }
    public function hardRules(AgentContext $c): array { return ['Never assign an out-of-service unit.']; }
    public function systemPrompt(AgentContext $c): string { return '…'; }
    public function tools(AgentContext $c): array { return [$this->candidates, $this->assign]; }
}

$outcome = app(Agent::class)->run($definition, $context, $input, $conversation, $emit);
$proposal = app(ProposalService::class)->draft('cad.dispatch', $outcome->plan('Assign units'), $companyId, $userId, $outcome->run);
```

- `Tool::execute(array $args, AgentContext $context): ToolResult`. `payload` goes to the model, `ui` to the browser. Throw `ToolFailure` for a message the model should read and correct.
- A tool that writes implements `WriteTool` (and optionally `DescribesChange`). By default it is never executed: the call is recorded as a `PlannedChange` for a proposal. An agent that must write directly overrides `allowDirectWrites()` to return true; even then `planMode: true` or a replay keeps writes planned, and running such an agent with `proposal:` throws. A run that wrote directly cannot be drafted into a proposal.
- `tools()` is read once per run. A definition whose tool list can grow during a run (a tool that loads more tools) implements the `RefreshesTools` marker, and the loop re-reads `tools()` before every model call after the first.
- Daily token cap: summed from the run ledger (replays excluded). A definition that does not record runs must implement `TracksTokenSpend` or set `dailyTokenCap()` to 0; otherwise `Agent::run()` throws a `LogicException` before sending anything. Call `Agent::assertRunnable($definition, $context)` in a test or at boot to catch it earlier.
- Time limit: a turn answering inside a web request should end before the server stops it (Octane's `max_execution_time`). Give the definition a `timeBudgetSeconds()` (default `ai.agent.time_budget_seconds`, off) a few seconds under that limit, or pass `deadline: TurnDeadline::start(24)` to `run()` so several runs in one request share one clock. The loop then starts no model call or tool call that would not finish in time (judged from the longest model call and that tool's own earlier time in the turn, with 3 s and 1 s floors), gives the tool calls it did not start a "not run" result, records `timeLimitMessage()` as the reply (emitted as `message`, outcome `time_limit`, run `incomplete`), and the next message carries on from the stored history. While the turn runs, `TurnDeadline::current()` is its deadline: the OpenAI client cuts its timeout to the time left, and a tool making its own HTTP calls should do the same with `cap()`.
- Repeated calls: a tool called again in the same turn with the same arguments (any key order) is not run again; the model gets the earlier result plus a `repeated_call` note. Failed results are run again, a write tool that runs directly clears what is remembered, and a tool whose answer depends on the turn so far (a gate that turns a call back once, then lets it through) implements the `AlwaysRuns` marker to run every time.
- Reasoning: `reasoningEffort()` and `model()` are read from the definition, so one agent (or one instance of it) can think while the rest of the app does not; both default to `ai.openai.*`. With an effort other than `none` or empty, the run's model calls go to `/responses` instead of `/chat/completions`, which refuses a reasoning effort together with tools on newer models (`gpt-5.6-luna`: HTTP 400). Tools, history, events, errors and the ledger work the same. Requests carry `store: false`, and the model's encrypted reasoning goes back to it with each tool result for the length of that `run()`; it is never written to the conversation store or the ledger, so the next turn replays the conversation without it. A refused, incomplete or empty reply throws `AiException` (`refused`, `incomplete`, `unreadable`). With the effort at `none` or empty the requests are plain `/chat/completions`, byte for byte (`ReasoningTest`). A direct `OpenAiClient::chat()` call always stays on `/chat/completions` unless it passes the option `OpenAiClient::OVER_RESPONSES => true`, which is how the loop asks for it; a client subclass that overrides `chat()` therefore sees every call and must pass `$options` through.
- Tool search: a definition with more tools than a model should be shown at once implements `SearchesTools` and returns `ToolNamespace`s (name, description, tool names) from `toolNamespaces()`. Tools named there are sent deferred, the rest are callable from the start, and the vendor's hosted `tool_search` is added, so the model loads what it needs inside the same call. `tools()` still returns every tool, and calls are dispatched by tool name as always, so names stay unique across namespaces. The run's calls go to `/responses` at any effort, `none` included (needs `gpt-5.4` or later). What was searched and loaded, and each call's `namespace`, goes back with the tool results for the length of that `run()` (the API refuses the call without it); none of it is stored, and a stored call is replayed plain, which the API accepts. Returning no namespaces sends the ordinary request, byte for byte. Checked against the live API on 2026-12-29 (`gpt-5.6-luna` at `none` and `low`, `gpt-6.2-sol` at `low`): 720 deferred functions in one request were accepted, and a large namespace loads only the functions that match. Tests fake it with `OpenAiFake::responseToolSearch()`.
- `ConversationStore` is how an app keeps chat history in its own tables; `InMemoryConversation` serves one-shot agents.
- Emitted events: `tool_call {name, label}`, `tool_result {name, ok, …ui}`, `message {content}`, `error {message}`.

## Usage metrics

Every call `OpenAiClient` makes to the vendor records exactly one `UsageSample` (the `ai.request` metric): feature, purpose (`chat`, `extraction`, `transcription`, `captions`), model as returned by the vendor, input/output/cached tokens, reasoning tokens on `/responses` calls (already counted inside the output tokens; `SsoClientUsageRecorder` does not forward them), how many functions the model could call from the start and how many were deferred (not forwarded either), Whisper audio seconds, duration, and outcome (`ok`, `error`, `timeout`, `busy`, `rejected`, `refused`). Failures are recorded too; a call refused because no key is configured never left the process and is not. No prompt text, transcript or file name is ever in a sample. `transcribeChunks()` records one sample per chunk.

The bound `UsageRecorder` (singleton, default `SsoClientUsageRecorder`) forwards to sso-client's `Unified\SsoClient\Metrics\AiUsage::record()`, which handles SSO id translation and queueing. Without sso-client installed it does nothing; an app without sso-client (SSO itself) binds its own recorder. Recording is best-effort: a recorder that throws never reaches the caller. It is off while running unit tests unless a test sets `config(['ai.usage.enabled' => true])`; bind a spy `UsageRecorder` to assert on samples.

**Agent runs are automatic.** `Agent::run()` (and so replays) scopes every model call in the run: feature = `AgentDefinition::usageFeature()` (the domain with dots as dashes, `cad.dispatch` becomes `cad-dispatch`; override it to name the product feature, e.g. `trip-assignment`), and `local_company_id` / `local_user_id` / `sso_company_id` from the context. A scope the caller already set wins for `feature` and `surface`; the context wins for ids it has.

**Direct calls need a scope**, or they are recorded as `unscoped-{purpose}`:

```php
use Unified\AiCore\Usage\UsageScope;

$explanation = UsageScope::within([
    'feature' => 'run-explain',          // [a-z0-9_-], at most 40 characters
    'local_company_id' => $companyId,
    'local_user_id' => $userId,
    'surface' => 'web',                  // web | mobile | api | queue
], fn () => $client->respond($input, $format));
```

Allowed keys: `feature`, `local_company_id`, `local_user_id`, `sso_company_id`, `sso_user_id`, `surface` (anything else throws). `within()` layers onto the current scope and restores it on exit, exception or not. A job or controller can instead call `UsageScope::set([...])` once at its boundary; the scope is bound as `scoped`, so it resets between Octane requests and queued jobs.

## Approval

Every transition (refine, approve, reject, verify, execute) is a compare-and-set on the status the caller loaded, plus the plan hash for refine, approve and execute. The losing request gets `ProposalStateChanged` and writes nothing. Refining, rejecting or verifying while a proposal is being applied throws `ProposalStateException` (map both to HTTP 409), and abandoned-cleanup purge hooks never run against an executing row. The execution claim requires `plan_hash = approved_plan_hash` = the hash of the plan being run in the same conditional update; if the plan no longer matches, the proposal goes back to `refined` for a fresh approval.

**Executors must be idempotent per change.** A worker that dies mid-execution (timeout, out of memory, deploy) leaves the row `executing`. `ai:recover-stuck-proposals --minutes=30` (or `Proposal::isStale()` + `ProposalService::markStuck()`) moves it to `failed` with a reason, and a person may then retry changes that were already applied. `execute(..., executedBy: $userId)` records who started it in `executing_by`; `executing_at` is the claim time.

```php
$service->approve($proposal, $userId, 'Approve and apply', $hashShownOnTheButton);
$service->execute($proposal, fn (PlannedChange $change, int $i, Proposal $p) => $this->apply($change));
$service->verify($proposal, $userId);
```

The plan hash is taken over canonical JSON (keys sorted at every depth, whole floats written as integers), so a plan hashes the same before and after it is stored and reloaded. A refined plan clears the approval. Execution re-checks the hash and claims the proposal with a conditional update, so overlapping requests cannot both run it. The package never writes app data: the executor does.

## Run index and SOPs

`RegisterRunWithSso` posts `{app_slug, domain, run_id, company_sso_id, sop_version_id, summary, outcome, approved_by_sso_id, created_at}` to `{SSO}/api/internal/ai-runs/register`. One try, failures logged and swallowed, a 404 logged at debug.

`summary` is built by the package (`RunSummary`), never passed as free text. A definition supplies `domainLabel()` ("CAD dispatch"), `summaryTemplate()` with integer placeholders only (`'{trips} trips, {assigned} assigned, {unassignable} unassignable'`) and `summaryCounts()` (`['trips' => 3, …]`). The index line reads `CAD dispatch: 3 trips, 3 assigned, 0 unassignable, approved`. Labels and templates outside letters, digits, spaces and `, . ; : ( ) / _ -` are refused before the run starts.

`Sops::active()` reads `{SSO}/api/internal/sops/{company}/{domain}/active`. Call `Sops::forget()` from the `sop.activated` webhook handler.

## Testing

```php
use Unified\AiCore\Testing\OpenAiFake;

OpenAiFake::chat([
    OpenAiFake::toolCalls(['call_1' => ['list_sources', []]]),
    OpenAiFake::message('You ran 42 transports.'),
]);
// …
OpenAiFake::sentChatBodies();

// An agent with a reasoning effort:
OpenAiFake::responses([
    OpenAiFake::responseToolCalls(['call_1' => ['list_sources', []]]),
    OpenAiFake::response('You ran 42 transports.'),
]);
// …
OpenAiFake::sentResponsesBodies();
```

Set `OPENAI_API_KEY` to any value in `phpunit.xml`, otherwise the client reports itself unconfigured.

```bash
composer test      # phpunit (Testbench)
composer lint      # pint
composer analyse   # larastan level 5
```

`ai:prune-runs --days=365` deletes old ledger rows and finished proposals (executed, verified, rejected, failed), running each proposal's purge hooks first. Open proposals are never pruned.
