<?php

declare(strict_types=1);

namespace Unified\AiCore\Client;

use stdClass;

/**
 * The agent loop's conversation, kept in the /chat/completions shape,
 * written for and read from the Responses API.
 *
 * An assistant message made from a Responses reply carries that reply's own
 * output items (ChatCompletion::$outputItems) under OUTPUT_ITEMS, and they
 * are sent back exactly as they came, reasoning items first among them:
 * nothing is stored at the vendor (`store: false`), so the encrypted
 * reasoning only carries over to the next step if the caller returns it with
 * the tool results. The same goes for what a hosted tool search loaded and
 * for the `namespace` on a call to a tool found that way: the API refuses
 * the call back without it. A stored call from an earlier run has neither
 * and is accepted plain, because nothing is loaded yet at that point.
 *
 * @internal
 */
final class ResponsesTranslation
{
    public const OUTPUT_ITEMS = 'output_items';

    /** The tool that lets the model search the namespaces beside it. */
    public const TOOL_SEARCH = ['type' => 'tool_search'];

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public static function input(array $messages): array
    {
        $input = [];

        foreach ($messages as $message) {
            if (is_array($message[self::OUTPUT_ITEMS] ?? null)) {
                array_push($input, ...array_map(self::replayed(...), $message[self::OUTPUT_ITEMS]));

                continue;
            }

            $role = (string) $message['role'];
            $content = $message['content'] ?? '';

            if ($role === 'tool') {
                $input[] = ['type' => 'function_call_output', 'call_id' => $message['tool_call_id'], 'output' => $content];

                continue;
            }

            // An assistant step that only called tools has no text to send.
            if ($content !== '' || $role !== 'assistant') {
                $input[] = ['role' => $role, 'content' => is_array($content) ? array_map(self::part(...), $content) : $content];
            }

            foreach ($message['tool_calls'] ?? [] as $call) {
                $input[] = [
                    'type' => 'function_call',
                    'call_id' => $call['id'],
                    'name' => $call['function']['name'],
                    'arguments' => $call['function']['arguments'],
                ];
            }
        }

        return $input;
    }

    /**
     * Decoding a reply turns `{}` into `[]`, and the API refuses a tool whose
     * parameters or properties come back as a list. A search returns the
     * definitions it loaded, so a tool that takes no input broke the next step.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private static function replayed(array $item): array
    {
        return match ($item['type'] ?? null) {
            'tool_search_output' => [...$item, 'tools' => array_map(self::loadedTool(...), (array) ($item['tools'] ?? []))],
            'tool_search_call' => ($item['arguments'] ?? null) === [] ? [...$item, 'arguments' => new stdClass] : $item,
            default => $item,
        };
    }

    private static function loadedTool(mixed $tool): mixed
    {
        if (! is_array($tool)) {
            return $tool;
        }

        if (is_array($tool['tools'] ?? null)) {
            $tool['tools'] = array_map(self::loadedTool(...), $tool['tools']);
        }

        if (array_key_exists('parameters', $tool)) {
            $tool['parameters'] = $tool['parameters'] === [] ? new stdClass : self::schema($tool['parameters']);
        }

        return $tool;
    }

    private static function schema(mixed $schema): mixed
    {
        if (! is_array($schema)) {
            return $schema;
        }

        foreach ($schema as $key => $value) {
            $schema[$key] = $value === [] && in_array($key, ['properties', 'patternProperties', '$defs', 'definitions', 'items', 'additionalProperties'], true)
                ? new stdClass
                : self::schema($value);
        }

        return $schema;
    }

    /**
     * `strict` is always sent: the Responses API turns strict schemas on by
     * itself when it is left out, /chat/completions does not. A namespace
     * holds functions of its own; tool search goes as it is.
     *
     * @param  list<array<string, mixed>>  $tools
     * @return list<array<string, mixed>>
     */
    public static function tools(array $tools): array
    {
        return array_map(fn (array $tool): array => match ($tool['type'] ?? null) {
            'namespace' => [...$tool, 'tools' => self::tools($tool['tools'])],
            'tool_search' => $tool,
            default => [
                'type' => 'function',
                'strict' => false,
                'parameters' => ['type' => 'object', 'properties' => new stdClass],
                ...$tool['function'],
            ],
        }, $tools);
    }

    /**
     * How many functions the model can call from the start, and how many it
     * has to search for.
     *
     * @param  list<array<string, mixed>>  $tools  as tools() returns them
     * @return array{0: int, 1: int}
     */
    public static function countTools(array $tools): array
    {
        $upFront = 0;
        $deferred = 0;

        foreach ($tools as $tool) {
            if ($tool['type'] === 'namespace') {
                $deferred += count($tool['tools']);
            } elseif ($tool['type'] === 'function') {
                $upFront++;
            }
        }

        return [$upFront, $deferred];
    }

    /**
     * @param  array<string, mixed>  $reply
     */
    public static function completion(array $reply, string $requestedModel): ChatCompletion
    {
        $items = array_values(array_filter((array) ($reply['output'] ?? []), 'is_array'));
        $calls = [];

        foreach ($items as $item) {
            if (($item['type'] ?? null) === 'function_call') {
                $calls[] = new ToolCall((string) ($item['call_id'] ?? ''), (string) ($item['name'] ?? ''), (string) ($item['arguments'] ?? '{}'));
            }
        }

        return new ChatCompletion(
            content: self::text($items),
            toolCalls: $calls,
            promptTokens: (int) ($reply['usage']['input_tokens'] ?? 0),
            completionTokens: (int) ($reply['usage']['output_tokens'] ?? 0),
            model: is_string($reply['model'] ?? null) ? $reply['model'] : $requestedModel,
            outputItems: $items,
        );
    }

    /**
     * The reply's text. A model may write working notes (phase
     * "commentary") before the answer (phase "final_answer"): once there is
     * an answer, only the answer is the reply. A message with no text is
     * still an answer (the model ends a turn that way when a tool's result
     * is the reply), so it reads as '' and only a reply with no message at
     * all has no text.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private static function text(array $items): ?string
    {
        $all = [];
        $final = [];
        $answered = false;

        foreach ($items as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }

            $answered = true;

            $text = implode('', array_map(
                fn (mixed $part): string => is_array($part) && ($part['type'] ?? null) === 'output_text' ? (string) ($part['text'] ?? '') : '',
                (array) ($item['content'] ?? []),
            ));

            if ($text === '') {
                continue;
            }

            $all[] = $text;

            if (($item['phase'] ?? null) === 'final_answer') {
                $final[] = $text;
            }
        }

        $texts = $final === [] ? $all : $final;

        if ($texts === []) {
            return $answered ? '' : null;
        }

        return implode("\n\n", $texts);
    }

    /**
     * One part of a multi-part message (text and images).
     *
     * @param  array<string, mixed>  $part
     * @return array<string, mixed>
     */
    private static function part(array $part): array
    {
        return match ($part['type'] ?? null) {
            'text' => ['type' => 'input_text', 'text' => $part['text']],
            'image_url' => [
                'type' => 'input_image',
                'image_url' => $part['image_url']['url'],
                'detail' => $part['image_url']['detail'] ?? 'auto',
            ],
            default => $part,
        };
    }
}
