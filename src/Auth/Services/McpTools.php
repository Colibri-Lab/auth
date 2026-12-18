<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Models\Application;
use App\Modules\Auth\Models\Applications;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\Roles;
use Colibri\Mcp\Server;
use InvalidArgumentException;
use RuntimeException;

/**
 * Read-only MCP tools exposing Auth roles and their application bindings only.
 * @class
 * @memberof App\Modules\Auth\Services
 * @extends Object
 */
class McpTools
{
    /**
     * Applications already resolved during the current request, keyed by ID.
     * @var array
     * @private
     * @ignore
     */
    private array $_applications = [];

    /**
     * Registers role tools on the core MCP protocol dispatcher.
     * @param Server $server Reusable core server.
     * @return void
     * @public
     */
    public function Register(Server $server): void
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $server->AddTool(
            'roles_list',
            'List roles ordered by priority with the applications each role is bound to. allApplications is true when the role is not restricted to specific applications. Optionally filter by search text, applicationId or applicationKey (roles available in that application). Results are explicitly paginated using page and pageSize.',
            $this->_schema([
                'search' => ['type' => 'string', 'maxLength' => 255],
                'applicationId' => $id,
                'applicationKey' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'page' => ['type' => 'integer', 'minimum' => 1],
                'pageSize' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]
            ]),
            fn(array $args): array => $this->_roles($args),
            $read
        );
        $server->AddTool(
            'roles_get',
            'Get a role by ID with the applications it is bound to.',
            $this->_schema(['id' => $id], ['id']),
            fn(array $args): array => $this->_serializeRole($this->_role($args['id'])),
            $read
        );
    }

    /**
     * Creates a strict arguments object schema.
     * @param array $properties Supported named arguments.
     * @param array $required Required argument names.
     * @return array JSON Schema.
     * @private
     * @ignore
     */
    private function _schema(array $properties, array $required = []): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }

    /**
     * Resolves an existing role.
     * @param int $id Role identifier.
     * @return Role Existing role.
     * @private
     * @ignore
     */
    private function _role(int $id): Role
    {
        $role = Roles::LoadById($id);
        if ($role === null) {
            throw new InvalidArgumentException('Role not found');
        }
        return $role;
    }

    /**
     * Loads a page of roles, optionally limited to an application and search text.
     * @param array $args Validated filter and page parameters.
     * @return array Role page.
     * @private
     * @ignore
     */
    private function _roles(array $args): array
    {
        $page = $args['page'] ?? 1;
        $size = $args['pageSize'] ?? 50;
        $search = trim($args['search'] ?? '');
        $application = $this->_filterApplication($args);
        if ($application === null) {
            $rows = Roles::LoadByFilter(
                $page,
                $size,
                $search === '' ? null : '({name} like [[search:string]] or {desc} like [[search:string]])',
                '{priority} asc, {id} asc',
                $search === '' ? [] : ['search' => '%' . $search . '%'],
                true
            );
            if ($rows === null) {
                throw new RuntimeException('Unable to load roles');
            }
            $roles = [];
            foreach ($rows as $role) {
                $roles[] = $role;
            }
            $total = $rows->Affected() ?? count($roles);
        } else {
            $roles = Roles::LoadForApplication($application);
            if ($search !== '') {
                $roles = array_values(array_filter($roles, static fn(Role $role): bool => mb_stripos((string)$role->name, $search) !== false || mb_stripos((string)$role->desc, $search) !== false));
            }
            $total = count($roles);
            $roles = array_slice($roles, ($page - 1) * $size, $size);
        }
        return [
            'items' => array_map(fn(Role $role): array => $this->_serializeRole($role), $roles),
            'page' => $page,
            'pageSize' => $size,
            'total' => $total,
            'hasMore' => $page * $size < $total
        ];
    }

    /**
     * Resolves the optional application filter.
     * @param array $args Validated filter parameters.
     * @return Application|null Application to filter by, or null when no filter is supplied.
     * @private
     * @ignore
     */
    private function _filterApplication(array $args): ?Application
    {
        if (isset($args['applicationId'], $args['applicationKey'])) {
            throw new InvalidArgumentException('Specify either applicationId or applicationKey, not both');
        }
        if (isset($args['applicationId'])) {
            $application = Applications::LoadById($args['applicationId']);
        } elseif (isset($args['applicationKey'])) {
            $application = Applications::LoadByKey($args['applicationKey']);
        } else {
            return null;
        }
        if ($application === null) {
            throw new InvalidArgumentException('Application not found');
        }
        return $application;
    }

    /**
     * Serializes a role with its application bindings, exposing only application IDs and keys.
     * @param Role $role Role to serialize.
     * @return array Role data.
     * @private
     * @ignore
     */
    private function _serializeRole(Role $role): array
    {
        $applications = [];
        foreach ($role->GetApplicationIds() as $applicationId) {
            $applications[] = ['id' => $applicationId, 'key' => $this->_applicationKey($applicationId)];
        }
        return [
            'id' => (int)$role->id,
            'name' => (string)$role->name,
            'desc' => $role->desc,
            'priority' => $role->priority,
            'allApplications' => empty($applications),
            'applications' => $applications
        ];
    }

    /**
     * Returns the key of a bound application without exposing any other application data.
     * @param int $id Application identifier.
     * @return string|null Application key, or null when the application no longer exists.
     * @private
     * @ignore
     */
    private function _applicationKey(int $id): ?string
    {
        if (!array_key_exists($id, $this->_applications)) {
            $application = Applications::LoadById($id);
            $this->_applications[$id] = $application?->key;
        }
        return $this->_applications[$id];
    }
}
