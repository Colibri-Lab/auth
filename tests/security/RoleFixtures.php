<?php

namespace App\Modules\Auth\Tests\Security;

use App\Modules\Auth\Models\Application;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\Roles;
use RuntimeException;

/**
 * Temporarily makes shared roles available in a fixture application and restores them afterwards.
 *
 * @class
 * @memberof App\Modules\Auth\Tests\Security
 * @extends Object
 */
class RoleFixtures
{
    /**
     * Original application bindings of modified roles keyed by role ID.
     * @var array<int, int[]>
     * @private
     */
    private array $_original = [];

    /**
     * IDs of roles created only for the fixture.
     * @var int[]
     * @private
     */
    private array $_created = [];

    /**
     * Ensures a shared role exists and is available in the fixture application.
     * @public
     * @param Application $application Fixture application.
     * @param string $name Role name.
     * @param string $desc Description used when the role must be created.
     * @param int $priority Priority used when the role must be created.
     * @return Role Available role.
     */
    public function Bind(Application $application, string $name, string $desc, int $priority): Role
    {
        $role = Roles::LoadByName($name);
        if (!$role) {
            $role = Roles::LoadEmpty();
            $role->name = $name;
            $role->desc = $desc;
            $role->priority = $priority;
            $role->applications = [['application' => (int)$application->id]];
            $this->_save($role);
            $this->_created[] = (int)$role->id;
            return $role;
        }
        if (!$role->IsAvailableIn($application)) {
            $ids = $role->GetApplicationIds();
            $this->_original[(int)$role->id] ??= $ids;
            $ids[] = (int)$application->id;
            $role->applications = array_map(fn (int $id) => ['application' => $id], $ids);
            $this->_save($role);
        }
        return $role;
    }

    /**
     * Restores modified role bindings and removes roles created for the fixture.
     * @public
     * @return void
     */
    public function Restore(): void
    {
        foreach ($this->_original as $id => $ids) {
            $role = Roles::LoadById($id);
            if ($role) {
                $role->applications = array_map(fn (int $applicationId) => ['application' => $applicationId], $ids);
                $this->_save($role);
            }
        }
        foreach ($this->_created as $id) {
            $role = Roles::LoadById($id);
            $result = $role ? $role->Delete() : true;
            if ($result !== true && (!is_object($result) || $result->error)) {
                throw new RuntimeException('Cannot delete fixture role');
            }
        }
        $this->_original = [];
        $this->_created = [];
    }

    /**
     * Persists a role or fails the run.
     * @private
     * @ignore
     * @param Role $role Role to save.
     * @return void
     */
    private function _save(Role $role): void
    {
        if ($role->Save(true) !== true) {
            throw new RuntimeException('Cannot save fixture role ' . $role->name);
        }
    }
}
