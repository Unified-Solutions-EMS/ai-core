<?php

declare(strict_types=1);

namespace Unified\AiCore\Agent;

/**
 * A group of a definition's tools the model finds by searching
 * (SearchesTools). Until it does, all it knows of them is this name and
 * description, so the description has to say what the tools are for.
 */
final readonly class ToolNamespace
{
    /**
     * @param  string  $name  letters, digits, underscores and hyphens, at most 128
     * @param  list<string>  $tools  names of tools the definition's tools() returns
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $tools,
    ) {}
}
