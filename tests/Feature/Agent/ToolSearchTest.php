<?php

declare(strict_types=1);

namespace Unified\AiCore\Tests\Feature\Agent;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Unified\AiCore\Agent\Agent;
use Unified\AiCore\Agent\AgentOutcome;
use Unified\AiCore\Agent\InMemoryConversation;
use Unified\AiCore\Agent\Step;
use Unified\AiCore\Agent\ToolNamespace;
use Unified\AiCore\Ledger\Jobs\RegisterRunWithSso;
use Unified\AiCore\Testing\OpenAiFake;
use Unified\AiCore\Tests\Feature\Usage\UsageTestCase;
use Unified\AiCore\Tests\Fixtures\SearchingDefinition;
use Unified\AiCore\Tests\Fixtures\TestContext;
use Unified\AiCore\Usage\UsageSample;

/**
 * A definition that groups its tools gets the vendor's hosted tool search,
 * over the Responses API at any effort; one that names no group is the same
 * request as ever.
 */
class ToolSearchTest extends UsageTestCase
{
    private const ECHO = [
        'type' => 'function',
        'strict' => false,
        'parameters' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]],
        'name' => 'echo',
        'description' => 'Echo the text back.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([RegisterRunWithSso::class]);
    }

    /**
     * @param  list<ToolNamespace>|null  $namespaces
     */
    private function definition(?string $effort = 'none', ?array $namespaces = null): SearchingDefinition
    {
        $definition = new SearchingDefinition;
        $definition->effort = $effort;
        $definition->namespaces = $namespaces ?? [new ToolNamespace('dispatch', 'Assign units to trips.', ['assign_unit'])];

        return $definition;
    }

    private function runAgent(SearchingDefinition $definition, ?InMemoryConversation $conversation = null): AgentOutcome
    {
        return app(Agent::class)->run($definition, new TestContext, 'Who goes?', $conversation);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function efforts(): array
    {
        return ['none' => ['none'], 'low' => ['low']];
    }

    #[DataProvider('efforts')]
    public function test_grouped_tools_are_deferred_beside_tool_search(string $effort): void
    {
        OpenAiFake::responses([OpenAiFake::response('ok')]);

        $this->runAgent($this->definition($effort));

        $body = OpenAiFake::sentResponsesBodies()[0];
        $this->assertSame([], OpenAiFake::sentChatBodies());
        $this->assertSame(['effort' => $effort], $body['reasoning']);
        $this->assertSame([
            self::ECHO,
            ['type' => 'namespace', 'name' => 'dispatch', 'description' => 'Assign units to trips.', 'tools' => [[
                'type' => 'function',
                'strict' => false,
                'parameters' => ['type' => 'object', 'properties' => ['trip' => ['type' => 'integer'], 'unit' => ['type' => 'string']]],
                'name' => 'assign_unit',
                'description' => 'Assign a unit to a trip.',
                'defer_loading' => true,
            ]]],
            ['type' => 'tool_search'],
        ], $body['tools']);
    }

    public function test_a_definition_with_no_groups_is_an_ordinary_chat_request(): void
    {
        OpenAiFake::chat([OpenAiFake::message('ok')]);

        $this->runAgent($this->definition(namespaces: [new ToolNamespace('empty', 'Nothing here.', ['no_such_tool'])]));

        $this->assertSame([], OpenAiFake::sentResponsesBodies());
        $this->assertSame(['echo', 'assign_unit'], array_column(array_column(OpenAiFake::sentChatBodies()[0]['tools'], 'function'), 'name'));
        $this->assertStringNotContainsString('tool_search', (string) json_encode(OpenAiFake::sentChatBodies()));
    }

    public function test_a_tool_is_in_the_first_group_that_names_it(): void
    {
        OpenAiFake::responses([OpenAiFake::response('ok')]);

        $this->runAgent($this->definition(namespaces: [
            new ToolNamespace('one', 'One.', ['echo', 'echo', 'gone']),
            new ToolNamespace('two', 'Two.', ['echo', 'assign_unit']),
        ]));

        $tools = OpenAiFake::sentResponsesBodies()[0]['tools'];
        $this->assertSame(['namespace', 'namespace', 'tool_search'], array_column($tools, 'type'));
        $this->assertSame([['echo'], ['assign_unit']], [array_column($tools[0]['tools'], 'name'), array_column($tools[1]['tools'], 'name')]);
    }

    public function test_a_found_tool_runs_and_the_search_goes_back_with_its_result(): void
    {
        $definition = $this->definition(namespaces: [new ToolNamespace('words', 'Say things back.', ['echo'])]);
        $first = OpenAiFake::responseToolSearch(['words' => ['c1' => ['echo', ['text' => 'hello']]]]);
        OpenAiFake::responses([$first, OpenAiFake::response('It said hello.')]);
        $conversation = new InMemoryConversation;

        $outcome = $this->runAgent($definition, $conversation);

        $this->assertSame('It said hello.', $outcome->content);
        $this->assertSame([['text' => 'hello']], array_column($definition->echo->calls, 'args'));
        $this->assertSame(['tool_search_call', 'tool_search_output', 'function_call'], array_column($first['output'], 'type'));

        $bodies = OpenAiFake::sentResponsesBodies();
        $this->assertSame([
            ...$bodies[0]['input'],
            ...$first['output'],
            ['type' => 'function_call_output', 'call_id' => 'c1', 'output' => '{"echo":"hello"}'],
        ], $bodies[1]['input'], 'the call keeps its namespace, which the API asks for');
        $this->assertSame($bodies[0]['tools'], $bodies[1]['tools'], 'an unchanged list keeps the cached prefix');
        $this->assertStringNotContainsString('tool_search', serialize($conversation->steps()), 'a search is never stored');
    }

    public function test_a_found_tool_that_takes_no_input_goes_back_as_an_object(): void
    {
        $definition = $this->definition(namespaces: [new ToolNamespace('words', 'Say things back.', ['echo'])]);
        $first = OpenAiFake::responseToolSearch(['words' => ['c1' => ['echo', ['text' => 'hello']]]]);
        $first['output'][0]['arguments'] = [];
        $first['output'][1]['tools'][0]['tools'] = [
            ['type' => 'function', 'name' => 'echo', 'defer_loading' => true, 'parameters' => ['type' => 'object', 'properties' => [], 'required' => []]],
            ['type' => 'function', 'name' => 'bare', 'defer_loading' => true, 'parameters' => []],
            ['type' => 'function', 'name' => 'nested', 'defer_loading' => true, 'parameters' => ['type' => 'object', 'properties' => ['filter' => ['type' => 'object', 'properties' => []]]]],
        ];
        OpenAiFake::responses([$first, OpenAiFake::response('done')]);

        $this->runAgent($definition);

        $sent = Http::recorded(fn ($request): bool => str_ends_with($request->url(), '/responses'))->values()[1][0]->body();
        $input = json_decode($sent)->input;
        $search = array_values(array_filter($input, fn (object $item): bool => ($item->type ?? null) === 'tool_search_call'))[0];
        $loaded = array_values(array_filter($input, fn (object $item): bool => ($item->type ?? null) === 'tool_search_output'))[0]->tools[0]->tools;

        $this->assertEquals(new \stdClass, $search->arguments);
        $this->assertEquals(new \stdClass, $loaded[0]->parameters->properties);
        $this->assertSame([], $loaded[0]->parameters->required, 'a list stays a list');
        $this->assertEquals(new \stdClass, $loaded[1]->parameters);
        $this->assertEquals(new \stdClass, $loaded[2]->parameters->properties->filter->properties);
    }

    public function test_a_stored_call_to_a_deferred_tool_is_replayed_plain(): void
    {
        $conversation = new InMemoryConversation;
        $conversation->record(Step::user('Earlier'));
        $conversation->record(Step::assistant(null, [['id' => 'h1', 'type' => 'function', 'function' => ['name' => 'assign_unit', 'arguments' => '{"trip":1}']]]));
        $conversation->record(Step::tool('h1', 'assign_unit', ['trip' => 1], ['assigned' => true]));
        $conversation->record(Step::assistant('Assigned.'));
        OpenAiFake::responses([OpenAiFake::response('ok')]);

        $this->runAgent($this->definition(), $conversation);

        $this->assertSame(
            ['type' => 'function_call', 'call_id' => 'h1', 'name' => 'assign_unit', 'arguments' => '{"trip":1}'],
            OpenAiFake::sentResponsesBodies()[0]['input'][2],
        );
    }

    public function test_a_run_stays_on_the_responses_api_when_its_groups_go_away(): void
    {
        $definition = $this->definition(namespaces: [new ToolNamespace('words', 'Say things back.', ['echo'])]);
        $definition->groupsUntilCall = 1;
        OpenAiFake::responses([OpenAiFake::responseToolSearch(['words' => ['c1' => ['echo', ['text' => 'hi']]]]), OpenAiFake::response('done')]);

        $this->assertSame('done', $this->runAgent($definition)->content);
        $this->assertSame(['function', 'function'], array_column(OpenAiFake::sentResponsesBodies()[1]['tools'], 'type'));
    }

    public function test_the_usage_sample_counts_tools_up_front_and_deferred(): void
    {
        OpenAiFake::responses([OpenAiFake::response('ok')]);
        $this->runAgent($this->definition());
        $this->assertSame([1, 1], [$this->onlySample()->tools, $this->onlySample()->deferredTools]);

        $this->spy->samples = [];
        OpenAiFake::chat([OpenAiFake::message('ok')]);
        $this->runAgent($this->definition(namespaces: []));
        $this->assertSame([[2, 0]], array_map(fn (UsageSample $sample): array => [$sample->tools, $sample->deferredTools], $this->spy->samples));
    }
}
