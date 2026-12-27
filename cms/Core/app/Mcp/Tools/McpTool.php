<?php

declare(strict_types=1);

namespace Cms\Core\Mcp\Tools;

use Closure;

/**
 * One tool of the MCP server: its definition for `tools/list` and the handler `tools/call` runs.
 */
final class McpTool
{
    /**
     * @param  string  $name  stable tool name (letters, digits, `_` and `-`, at most 64 characters)
     * @param  string  $title  display name in English
     * @param  string  $description  what the tool returns, in English
     * @param  array<string, mixed>  $inputSchema  JSON Schema 2020-12 object of the arguments
     * @param  string  $ability  token ability needed to see and call the tool ({@see McpAbility})
     * @param  bool  $readOnly  whether the tool only reads; a tool that writes must ask for {@see McpAbility::WRITE} or a permission that allows changes
     * @param  string|null  $resource  key of the resource the tool reads, for the audit trail
     * @param  Closure(array<string, mixed>): McpToolResult  $handler  runs the call with the given arguments
     * @param  bool  $openWorld  whether the tool deals with people or systems outside the site (mail from strangers, sending)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly array $inputSchema,
        public readonly string $ability,
        public readonly bool $readOnly,
        public readonly ?string $resource,
        private readonly Closure $handler,
        public readonly bool $openWorld = false,
    ) {}

    /**
     * Run the tool.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function call(array $arguments): McpToolResult
    {
        return ($this->handler)($arguments);
    }

    /**
     * Tool definition as `tools/list` returns it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
            'annotations' => [
                'readOnlyHint' => $this->readOnly,
                'destructiveHint' => false,
                'idempotentHint' => $this->readOnly,
                'openWorldHint' => $this->openWorld,
            ],
        ];
    }
}
