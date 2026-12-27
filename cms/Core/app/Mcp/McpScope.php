<?php

declare(strict_types=1);

namespace Cms\Core\Mcp;

/**
 * One permission an MCP token can be given, for example `webmail.read` or `helpdesk.tickets.read`.
 *
 * A module declares its own on {@see McpScopeRegistry} through {@see McpScopeProvider}; every registered admin resource
 * gets a `<module>.<resource>.read` permission by itself. A permission never widens what the staff account of the token
 * may do in the admin: it only decides which part of that the agent may use.
 */
final class McpScope
{
    /**
     * @param  string  $name  `<module>.<what>`: lower-case letters, digits, `-`, `_` and dots
     * @param  string|null  $label  admin translation key of the name shown to the Webmaster (null = the name itself)
     * @param  string|null  $hint  admin translation key of one sentence saying what the agent can then do
     * @param  bool  $changes  whether tools of this permission change data or send something
     * @param  list<string>  $requires  permissions that come with this one
     * @param  bool  $private  whether it shows data about people (tickets, orders, players); such a permission is ticked by hand, never by the "tick the read permissions" button
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $label = null,
        public readonly ?string $hint = null,
        public readonly bool $changes = false,
        public readonly array $requires = [],
        public readonly bool $private = false,
    ) {}

    /** Token ability that stands for this permission. */
    public function ability(): string
    {
        return McpTokenScope::ability($this->name);
    }
}
