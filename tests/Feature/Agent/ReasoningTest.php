<?php

declare(strict_types=1);

namespace Unified\AiCore\Tests\Feature\Agent;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Unified\AiCore\Agent\Agent;
use Unified\AiCore\Agent\AgentOutcome;
use Unified\AiCore\Agent\InMemoryConversation;
use Unified\AiCore\Agent\Step;
use Unified\AiCore\Client\AiException;
use Unified\AiCore\Client\ChatCompletion;
use Unified\AiCore\Client\OpenAiClient;
use Unified\AiCore\Ledger\Jobs\RegisterRunWithSso;
use Unified\AiCore\Testing\OpenAiFake;
use Unified\AiCore\Tests\Feature\Usage\UsageTestCase;
use Unified\AiCore\Tests\Fixtures\TestContext;
use Unified\AiCore\Tests\Fixtures\TestDefinition;
use Unified\AiCore\Usage\UsageSample;

/**
 * An agent run with a reasoning effort goes over the Responses API; without
 * one it is the same /chat/completions request as ever.
 */
class ReasoningTest extends UsageTestCase
{
    private const CHAT_BODY = '{"model":"gpt-5.1","messages":[{"role":"system","content":"You dispatch for company 7."},{"role":"user","content":"Who goes?"}],"tools":[{"type":"function","function":{"name":"echo","description":"Echo the text back.","parameters":{"type":"object","properties":{"text":{"type":"string"}}}}}]%s}';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([RegisterRunWithSso::class]);
    }

    private function definition(?string $effort = null): TestDefinition
    {
        $definition = new TestDefinition;
        $definition->toolset = [$definition->echo];
        $definition->effort = $effort;

        return $definition;
    }

    private function runAgent(TestDefinition $definition, ?InMemoryConversation $conversation = null): AgentOutcome
    {
        return app(Agent::class)->run($definition, new TestContext, 'Who goes?', $conversation);
    }

    /**
     * @return array<string, array{0: string|null, 1: string}>
     */
    public static function withoutReasoning(): array
    {
        return [
            'none' => ['none', ',"reasoning_effort":"none"'],
            'empty' => ['', ''],
            'unset' => [null, ''],
        ];
    }

    #[DataProvider('withoutReasoning')]
    public function test_without_an_effort_the_chat_request_is_unchanged(?string $configured, string $tail): void
    {
        config()->set('ai.openai.reasoning_effort', $configured);
        OpenAiFake::chat([OpenAiFake::toolCalls(['c1' => ['echo', ['text' => 'hello']]]), OpenAiFake::message('Medic 4.')]);

        $this->assertSame('Medic 4.', $this->runAgent($this->definition())->content);

        $requests = Http::recorded()->map(fn (array $pair): array => [$pair[0]->url(), $pair[0]->body()])->all();
        $this->assertCount(2, $requests);
        $this->assertSame(['https://api.openai.test/v1/chat/completions', sprintf(self::CHAT_BODY, $tail)], $requests[0]);
        $this->assertSame(sprintf(str_replace(
            '"content":"Who goes?"}]',
            '"content":"Who goes?"},{"role":"assistant","content":"","tool_calls":[{"id":"c1","type":"function","function":{"name":"echo","arguments":"{\"text\":\"hello\"}"}}]},{"role":"tool","tool_call_id":"c1","content":"{\"echo\":\"hello\"}"}]',
            self::CHAT_BODY,
        ), $tail), $requests[1][1]);
    }

    public function test_a_direct_chat_call_with_an_effort_stays_on_chat_completions(): void
    {
        OpenAiFake::chat([OpenAiFake::message('ok')]);

        $this->client()->chat([['role' => 'user', 'content' => 'hi']], reasoningEffort: 'low');

        $this->assertSame([['model' => 'gpt-5.1', 'messages' => [['role' => 'user', 'content' => 'hi']], 'reasoning_effort' => 'low']], OpenAiFake::sentChatBodies());
    }

    public function test_an_effort_sends_tools_and_reasoning_over_the_responses_api(): void
    {
        $definition = $this->definition('low');
        $definition->modelName = 'gpt-named';
        OpenAiFake::responses([OpenAiFake::response('Medic 4.', 30, 6)]);

        $outcome = $this->runAgent($definition);

        $this->assertSame('Medic 4.', $outcome->content);
        $this->assertSame([30, 6], [$outcome->promptTokens, $outcome->completionTokens]);
        $this->assertSame([[
            'model' => 'gpt-named',
            'input' => [
                ['role' => 'system', 'content' => 'You dispatch for company 7.'],
                ['role' => 'user', 'content' => 'Who goes?'],
            ],
            'store' => false,
            'include' => ['reasoning.encrypted_content'],
            'reasoning' => ['effort' => 'low'],
            'tools' => [[
                'type' => 'function',
                'strict' => false,
                'parameters' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]],
                'name' => 'echo',
                'description' => 'Echo the text back.',
            ]],
        ]], OpenAiFake::sentResponsesBodies());
        $this->assertSame([], OpenAiFake::sentChatBodies());
    }

    public function test_the_configured_default_effort_counts_too(): void
    {
        config()->set('ai.openai.reasoning_effort', 'medium');
        OpenAiFake::responses([OpenAiFake::response('ok')]);

        $this->runAgent($this->definition());

        $this->assertSame(['effort' => 'medium'], OpenAiFake::sentResponsesBodies()[0]['reasoning']);
    }

    public function test_each_step_gets_the_reasoning_of_the_steps_before_it(): void
    {
        $first = OpenAiFake::responseToolCalls(['c1' => ['echo', ['text' => 'one']], 'c2' => ['echo', []]], 'thought-1', 100, 50, 30);
        $second = OpenAiFake::responseToolCalls(['c3' => ['echo', ['text' => 'two']]], 'thought-2', 120, 40, 20);
        OpenAiFake::responses([$first, $second, OpenAiFake::response('done', 140, 10)]);
        $conversation = new InMemoryConversation;

        $outcome = $this->runAgent($this->definition('low'), $conversation);

        $this->assertSame('done', $outcome->content);
        $this->assertSame([360, 100], [$outcome->promptTokens, $outcome->completionTokens]);

        $start = [['role' => 'system', 'content' => 'You dispatch for company 7.'], ['role' => 'user', 'content' => 'Who goes?']];
        $afterFirst = [
            ...$start,
            ...$first['output'],
            ['type' => 'function_call_output', 'call_id' => 'c1', 'output' => '{"echo":"one"}'],
            ['type' => 'function_call_output', 'call_id' => 'c2', 'output' => '{"echo":null}'],
        ];
        $bodies = OpenAiFake::sentResponsesBodies();
        $this->assertSame($start, $bodies[0]['input']);
        $this->assertSame($afterFirst, $bodies[1]['input']);
        $this->assertSame([
            ...$afterFirst,
            ...$second['output'],
            ['type' => 'function_call_output', 'call_id' => 'c3', 'output' => '{"echo":"two"}'],
        ], $bodies[2]['input']);

        $this->assertSame([30, 20, 0], array_map(fn (UsageSample $s): int => $s->reasoningTokens, $this->spy->samples));
        $this->assertSame([50, 40, 10], array_map(fn (UsageSample $s): int => $s->outputTokens, $this->spy->samples));
        $this->assertSame(['chat', 'chat', 'chat'], array_map(fn (UsageSample $s): string => $s->purpose, $this->spy->samples));
        $this->assertStringNotContainsString('thought-', serialize($conversation->steps()), 'reasoning is never stored');
    }

    public function test_stored_history_is_replayed_without_reasoning(): void
    {
        $conversation = new InMemoryConversation;
        $conversation->record(Step::user('Earlier'));
        $conversation->record(Step::assistant('Looking.', [['id' => 'h1', 'type' => 'function', 'function' => ['name' => 'echo', 'arguments' => '{"text":"x"}']]]));
        $conversation->record(Step::tool('h1', 'echo', ['text' => 'x'], ['echo' => 'x']));
        $conversation->record(Step::assistant('Said x.'));
        OpenAiFake::responses([OpenAiFake::response('ok')]);

        $this->runAgent($this->definition('low'), $conversation);

        $this->assertSame([
            ['role' => 'user', 'content' => 'Earlier'],
            ['role' => 'assistant', 'content' => 'Looking.'],
            ['type' => 'function_call', 'call_id' => 'h1', 'name' => 'echo', 'arguments' => '{"text":"x"}'],
            ['type' => 'function_call_output', 'call_id' => 'h1', 'output' => '{"echo":"x"}'],
            ['role' => 'assistant', 'content' => 'Said x.'],
            ['role' => 'user', 'content' => 'Who goes?'],
        ], array_slice(OpenAiFake::sentResponsesBodies()[0]['input'], 1));
    }

    public function test_working_notes_are_not_part_of_the_answer(): void
    {
        $reply = OpenAiFake::response('Medic 4.');
        $reply['output'][0]['phase'] = 'final_answer';
        array_unshift($reply['output'], ['type' => 'message', 'role' => 'assistant', 'phase' => 'commentary', 'content' => [['type' => 'output_text', 'text' => 'Checking.']]]);
        OpenAiFake::responses([$reply]);

        $this->assertSame('Medic 4.', $this->runAgent($this->definition('low'))->content);
    }

    public function test_an_empty_answer_after_a_tool_call_ends_the_run(): void
    {
        $empty = OpenAiFake::response('');
        $empty['output'][0]['phase'] = 'final_answer';
        OpenAiFake::responses([OpenAiFake::responseToolCalls(['call_1' => ['echo', ['text' => 'hi']]]), $empty]);

        $outcome = $this->runAgent($this->definition('low'));

        $this->assertSame(AgentOutcome::ANSWERED, $outcome->status);
        $this->assertSame('', $outcome->content);
    }

    public function test_a_reply_with_no_message_and_no_tool_call_is_unreadable(): void
    {
        $reply = OpenAiFake::response('x');
        $reply['output'] = [['type' => 'reasoning', 'encrypted_content' => 'e']];
        OpenAiFake::responses([$reply]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('no text and no tool call in reply');

        $this->runAgent($this->definition('low'));
    }

    public function test_a_client_that_overrides_chat_still_shapes_the_call(): void
    {
        $client = new class extends OpenAiClient
        {
            public function chat(array $messages, array $tools = [], ?string $model = null, ?string $reasoningEffort = null, array $options = []): ChatCompletion
            {
                $messages[1]['content'] = [
                    ['type' => 'text', 'text' => $messages[1]['content']],
                    ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,AA', 'detail' => 'high']],
                ];

                return parent::chat($messages, $tools, $model, $reasoningEffort, [...$options, 'tool_choice' => 'none']);
            }
        };
        $this->app->instance(OpenAiClient::class, $client);
        OpenAiFake::responses([OpenAiFake::response('ok')]);

        $this->runAgent($this->definition('low'));

        $body = OpenAiFake::sentResponsesBodies()[0];
        $this->assertSame('none', $body['tool_choice']);
        $this->assertSame([
            ['type' => 'input_text', 'text' => 'Who goes?'],
            ['type' => 'input_image', 'image_url' => 'data:image/png;base64,AA', 'detail' => 'high'],
        ], $body['input'][1]['content']);
    }

    public function test_errors_are_mapped_as_on_chat_completions(): void
    {
        $refusal = OpenAiFake::response('');
        $refusal['output'][0]['content'] = [['type' => 'refusal', 'refusal' => 'no']];
        $cases = [
            [AiException::BUSY, UsageSample::OUTCOME_BUSY, fn () => Http::response(['error' => ['message' => 'slow down']], 429)],
            [AiException::UNAVAILABLE, UsageSample::OUTCOME_ERROR, fn () => Http::response([], 500)],
            [AiException::REJECTED, UsageSample::OUTCOME_REJECTED, fn () => Http::response(['error' => ['message' => 'bad']], 400)],
            [AiException::TIMED_OUT, UsageSample::OUTCOME_TIMEOUT, fn () => throw new ConnectionException('cURL error 28: Operation timed out')],
            [AiException::REFUSED, UsageSample::OUTCOME_REFUSED, fn () => Http::response($refusal)],
            [AiException::INCOMPLETE, UsageSample::OUTCOME_ERROR, fn () => Http::response([...OpenAiFake::response('par'), 'status' => 'incomplete'])],
            [AiException::UNREADABLE, UsageSample::OUTCOME_ERROR, fn () => Http::response([...OpenAiFake::response(''), 'output' => []])],
        ];
        $reply = fn () => null;
        Http::fake(function () use (&$reply) {
            return $reply();
        });

        foreach ($cases as [$reason, $outcome, $reply]) {
            $this->spy->samples = [];

            try {
                $this->runAgent($this->definition('low'));
                $this->fail("expected {$reason}");
            } catch (AiException $e) {
                $this->assertSame($reason, $e->reason);
                $this->assertSame($outcome, $this->onlySample()->outcome);
            }
        }
    }
}
