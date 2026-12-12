<?php

declare(strict_types=1);

namespace Unified\AiCore\Tests\Feature\Agent;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Unified\AiCore\Agent\Agent;
use Unified\AiCore\Agent\AgentContext;
use Unified\AiCore\Agent\AgentOutcome;
use Unified\AiCore\Agent\AlwaysRuns;
use Unified\AiCore\Agent\InMemoryConversation;
use Unified\AiCore\Agent\Step;
use Unified\AiCore\Agent\ToolResult;
use Unified\AiCore\Agent\TurnDeadline;
use Unified\AiCore\Client\OpenAiClient;
use Unified\AiCore\Ledger\Jobs\RegisterRunWithSso;
use Unified\AiCore\Ledger\Run;
use Unified\AiCore\Ledger\RunStatus;
use Unified\AiCore\Testing\OpenAiFake;
use Unified\AiCore\Tests\Fixtures\ManualClock;
use Unified\AiCore\Tests\Fixtures\SlowTool;
use Unified\AiCore\Tests\Fixtures\TestContext;
use Unified\AiCore\Tests\Fixtures\TestDefinition;
use Unified\AiCore\Tests\TestCase;

class TurnTimeLimitTest extends TestCase
{
    private const LIMIT_LINE = "This is taking longer than expected, so I stopped here. Ask me again and I'll pick up where I left off.";

    /** @var list<array<string, mixed>> */
    private array $events = [];

    private ManualClock $clock;

    private SlowTool $slow;

    private TestDefinition $definition;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([RegisterRunWithSso::class]);

        $this->clock = new ManualClock;
        $this->slow = new SlowTool($this->clock);
        $this->definition = new TestDefinition;
        $this->definition->toolset[] = $this->slow;
    }

    private function runTurn(string $input, InMemoryConversation $conversation, ?TurnDeadline $deadline): AgentOutcome
    {
        return app(Agent::class)->run(
            $this->definition,
            new TestContext,
            $input,
            $conversation,
            function (array $event): void {
                $this->events[] = $event;
            },
            deadline: $deadline,
        );
    }

    private function deadline(float $seconds = 24): TurnDeadline
    {
        return new TurnDeadline($seconds, $this->clock->reader());
    }

    public function test_a_tool_that_would_not_finish_in_time_is_not_started_and_the_turn_ends_with_the_time_limit_line(): void
    {
        OpenAiFake::chat([
            OpenAiFake::toolCalls(['c1' => ['slow', ['seconds' => 10, 'step' => 1]]]),
            OpenAiFake::toolCalls(['c2' => ['slow', ['seconds' => 10, 'step' => 2]], 'c3' => ['slow', ['seconds' => 10, 'step' => 3]]]),
            OpenAiFake::message('never asked for'),
        ]);
        $conversation = new InMemoryConversation;

        $outcome = $this->runTurn('Do the long thing', $conversation, $this->deadline());

        $this->assertSame(AgentOutcome::TIME_LIMIT, $outcome->status);
        $this->assertSame(self::LIMIT_LINE, $outcome->content);
        $this->assertCount(2, $this->slow->calls);
        $this->assertCount(2, OpenAiFake::sentChatBodies());
        $this->assertSame(['type' => 'message', 'content' => self::LIMIT_LINE], end($this->events));
        $this->assertNotContains('error', array_column($this->events, 'type'));

        $steps = $conversation->steps();
        $this->assertSame(['user', 'assistant', 'tool', 'assistant', 'tool', 'tool', 'assistant'], array_map(fn (Step $s): string => $s->role, $steps));
        $this->assertSame('c3', $steps[5]->toolCallId);
        $this->assertSame(['error' => Agent::NOT_RUN], $steps[5]->result);
        $this->assertTrue($steps[6]->isFinalAnswer());
        $this->assertSame(self::LIMIT_LINE, $steps[6]->content);

        $run = Run::query()->sole();
        $this->assertSame(RunStatus::Incomplete, $run->status);
        $this->assertSame(self::LIMIT_LINE, $run->explanation);
        $this->assertSame(['user', 'assistant', 'tool', 'assistant', 'tool', 'tool', 'assistant'], $run->steps()->pluck('role')->all());
    }

    public function test_no_model_call_is_started_without_time_for_it(): void
    {
        OpenAiFake::chat([
            OpenAiFake::toolCalls(['c1' => ['slow', ['seconds' => 22, 'step' => 1]]]),
            OpenAiFake::message('never asked for'),
        ]);
        $conversation = new InMemoryConversation;

        $outcome = $this->runTurn('Do the long thing', $conversation, $this->deadline());

        $this->assertSame(AgentOutcome::TIME_LIMIT, $outcome->status);
        $this->assertCount(1, OpenAiFake::sentChatBodies());
        $this->assertSame(['user', 'assistant', 'tool', 'assistant'], array_map(fn (Step $s): string => $s->role, $conversation->steps()));
    }

    public function test_the_next_message_carries_on_from_what_the_stopped_turn_got_done(): void
    {
        OpenAiFake::chat([
            OpenAiFake::toolCalls(['c1' => ['slow', ['seconds' => 15, 'step' => 1]], 'c2' => ['slow', ['seconds' => 15, 'step' => 2]]]),
            OpenAiFake::message('Step 2 is done too.'),
        ]);
        $conversation = new InMemoryConversation;

        $this->runTurn('Do both steps', $conversation, $this->deadline());
        $outcome = $this->runTurn('Carry on', $conversation, $this->deadline());

        $this->assertTrue($outcome->answered());
        $this->assertSame('Step 2 is done too.', $outcome->content);

        $sent = OpenAiFake::sentChatBodies()[1]['messages'];
        $this->assertSame(['system', 'user', 'assistant', 'tool', 'tool', 'assistant', 'user'], array_column($sent, 'role'));
        $this->assertSame('{"done":1}', $sent[3]['content']);
        $this->assertSame(json_encode(['error' => Agent::NOT_RUN]), $sent[4]['content']);
        $this->assertSame(self::LIMIT_LINE, $sent[5]['content']);
        $this->assertSame('Carry on', $sent[6]['content']);
    }

    public function test_a_model_call_cut_off_by_the_deadline_ends_the_turn_with_the_time_limit_line(): void
    {
        $clock = $this->clock;
        Http::fake(function () use ($clock): never {
            $clock->advance(23);

            throw new ConnectionException('cURL error 28: Operation timed out after 6000 milliseconds');
        });
        $conversation = new InMemoryConversation;

        $outcome = $this->runTurn('Do the long thing', $conversation, $this->deadline());

        $this->assertSame(AgentOutcome::TIME_LIMIT, $outcome->status);
        $this->assertSame(['user', 'assistant'], array_map(fn (Step $s): string => $s->role, $conversation->steps()));
        $this->assertSame(RunStatus::Incomplete, Run::query()->sole()->status);
    }

    public function test_the_client_timeout_is_cut_to_the_time_left_in_the_turn(): void
    {
        config()->set('ai.openai.timeout', 120);
        $deadline = $this->deadline();
        $this->clock->advance(19.5);
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;

            return Http::response(OpenAiFake::message('ok'));
        });

        TurnDeadline::within($deadline, fn () => app(OpenAiClient::class)->chat([['role' => 'user', 'content' => 'hi']]));
        app(OpenAiClient::class)->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertSame([5, 120], $timeouts);
        $this->assertNull(TurnDeadline::current());
    }

    public function test_the_definition_budget_comes_from_config_and_is_off_by_default(): void
    {
        $this->assertNull($this->definition->timeBudgetSeconds());

        config()->set('ai.agent.time_budget_seconds', 24);

        $this->assertSame(24.0, $this->definition->timeBudgetSeconds());
    }

    public function test_without_a_budget_a_long_turn_runs_to_its_answer(): void
    {
        OpenAiFake::chat([
            OpenAiFake::toolCalls(['c1' => ['slow', ['seconds' => 100, 'step' => 1]]]),
            OpenAiFake::message('All done.'),
        ]);

        $outcome = $this->runTurn('Do the long thing', new InMemoryConversation, null);

        $this->assertTrue($outcome->answered());
        $this->assertSame('All done.', $outcome->content);
    }

    public function test_the_same_call_twice_in_one_turn_runs_once_and_the_model_is_told(): void
    {
        OpenAiFake::chat([
            OpenAiFake::toolCalls(['c1' => ['slow', ['seconds' => 1, 'step' => 7]]]),
            OpenAiFake::toolCalls(['c2' => ['slow', ['step' => 7, 'seconds' => 1]]]),
            OpenAiFake::message('done'),
        ]);

        $outcome = $this->runTurn('Look it up', new InMemoryConversation, $this->deadline());

        $this->assertTrue($outcome->answered());
        $this->assertCount(1, $this->slow->calls);

        $repeat = json_decode(OpenAiFake::sentChatBodies()[2]['messages'][5]['content'], true);
        $this->assertSame(['done' => 7, 'repeated_call' => Agent::REPEATED_CALL], $repeat);
    }

    public function test_a_tool_marked_always_runs_runs_every_time(): void
    {
        $gate = new class implements AlwaysRuns
        {
            public int $calls = 0;

            public function name(): string
            {
                return 'gate';
            }

            public function definition(): array
            {
                return ['description' => 'Turns the first call back.', 'parameters' => ['type' => 'object', 'properties' => []]];
            }

            public function execute(array $args, AgentContext $context): ToolResult
            {
                return new ToolResult(['passed' => ++$this->calls > 1]);
            }
        };
        $this->definition->toolset[] = $gate;
        OpenAiFake::chat([
            OpenAiFake::toolCalls(['c1' => ['gate', []]]),
            OpenAiFake::toolCalls(['c2' => ['gate', []]]),
            OpenAiFake::message('Through.'),
        ]);

        $this->runTurn('Go', new InMemoryConversation, null);

        $this->assertSame(2, $gate->calls);
        $this->assertSame('{"passed":true}', OpenAiFake::sentChatBodies()[2]['messages'][5]['content']);
    }

    public function test_a_failed_call_is_run_again_when_repeated(): void
    {
        OpenAiFake::chat([
            OpenAiFake::toolCalls(['c1' => ['echo', ['text' => 'refuse']], 'c2' => ['echo', ['text' => 'refuse']]]),
            OpenAiFake::message('sorry'),
        ]);

        $this->runTurn('Try it', new InMemoryConversation, null);

        $this->assertCount(2, $this->definition->echo->calls);
    }

    public function test_a_write_that_runs_clears_remembered_results(): void
    {
        $this->definition->directWrites = true;
        OpenAiFake::chat([
            OpenAiFake::toolCalls(['c1' => ['echo', ['text' => 'trip 4']]]),
            OpenAiFake::toolCalls(['c2' => ['assign_unit', ['trip' => 4, 'unit' => 'M4']]]),
            OpenAiFake::toolCalls(['c3' => ['echo', ['text' => 'trip 4']]]),
            OpenAiFake::message('Assigned.'),
        ]);

        $this->runTurn('Assign M4 to trip 4', new InMemoryConversation, null);

        $this->assertCount(2, $this->definition->echo->calls);
        $this->assertSame(1, $this->definition->assign->executed);
    }
}
