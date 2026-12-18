<?php

namespace App\Modules\Auth\Controllers;

use App\Modules\Auth\Module;
use App\Modules\Auth\Services\McpTools;
use Colibri\Mcp\Controller as McpBaseController;
use Colibri\Mcp\Server;

/**
 * MCP endpoint for Auth roles and the optional user directory.
 * @class
 * @memberof App\Modules\Auth\Controllers
 * @extends McpBaseController
 */
class McpController extends McpBaseController
{
    /**
     * Registers read-only role tools and the user directory when enabled.
     * @return Server Configured tools server.
     * @protected
     */
    protected function createServer(): Server
    {
        $usersEnabled = Module::Instance()->Config('mcp.users-enabled', false)->GetValue() === true;
        $instructions = 'Auth exposes roles and their application bindings. A role without applications is available in every application.';
        if ($usersEnabled) {
            $instructions .= ' The user directory is also available for lookup.';
        }
        $server = new Server('colibri-auth', '1.0.0', $instructions);
        (new McpTools())->Register($server, $usersEnabled);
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
