<?php

namespace App\Modules\Auth\Controllers;

use App\Modules\Auth\Module;
use App\Modules\Auth\Services\McpTools;
use Colibri\Mcp\Controller as McpBaseController;
use Colibri\Mcp\Server;

/**
 * MCP endpoint exposing Auth roles with their application bindings
 * @class
 * @memberof App\Modules\Auth\Controllers
 * @extends McpBaseController
 */
class McpController extends McpBaseController
{
    /**
     * Registers only the read-only role tools.
     * @return Server Configured tools server.
     * @protected
     */
    protected function createServer(): Server
    {
        $server = new Server('colibri-auth', '1.0.0', 'Auth exposes only roles and the applications each role is bound to. A role without applications is available in every application.');
        (new McpTools())->Register($server);
        return $server;
    }

    /**
     * Returns the explicit browser-origin allowlist.
     * @return array Allowed browser origins.
     * @protected
     */
    protected function allowedOrigins(): array
    {
        return Module::Instance()->Config('mcp.allowed-origins', [])->ToArray();
    }

    /**
     * Disables the endpoint unless the module explicitly enables it.
     * @return bool Whether MCP is enabled for this environment.
     * @protected
     */
    protected function isEnabled(): bool
    {
        return (bool)Module::Instance()->Config('mcp.enabled', false)->GetValue();
    }
}
