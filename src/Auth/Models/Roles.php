<?php

namespace App\Modules\Auth\Models;

use Colibri\Data\DataAccessPoint;
use Colibri\Data\SqlClient\IDataReader;
use Colibri\Data\Storages\Storages;
use Colibri\Data\Storages\Storage;
use Colibri\Utils\Logs\Logger;
use Colibri\Data\SqlClient\QueryInfo;
use Colibri\Data\Storages\Models\DataTable as BaseModelDataTable;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\Application;

/**
 * Table class of Роли storage
 * @class
 * @extends BaseModelDataTable
 * 
 * @method Role[] getIterator()
 * @method Role _createDataRowObject()
 * @method Role _read()
 * @method Role offsetGet(mixed $offset)
 * 
 */
class Roles extends BaseModelDataTable 
{

    /**
     * Constructor
     * @param DataAccessPoint $point data access point
     * @param IDataReader|null $reader sql reader
     * @param string|\Closure $returnAs return as this class
     * @param Storage|null $storage storage object
     * @return void 
     * @constructor
     * @public
     */
    public function __construct(
        DataAccessPoint $point, 
        ?IDataReader $reader = null, 
        string $returnAs = 'Role', 
        Storage|null $storage = null
    )
    {
        parent::__construct($point, $reader, $returnAs, $storage);
    }

    
    /**
     * Create table by filters and sort
     * @param int $page page
     * @param int $pagesize page size
     * @param string $filter filters string
     * @param string $order sort order
     * @param array $params params
     * @param bool $calculateAffected if needed to return affected, default true
     * @return Roles
     * @public
     * @static
     * @example
     * ```
     *     $table = Roles::LoadByFilter(1, 20, '{field}=[[fieldName:string]]', ['fieldName' => 'field value']);
     *     if($table && $table->Count() > 0) {
     *        /// cycle the table to get rows
     *     }
     * ```
     */
    public static function LoadByFilter(
        int $page = -1, 
        int $pagesize = 20, 
        ?string $filter = null, 
        ?string $order = null, 
        array $params = [], 
        bool $calculateAffected = true
    ) : ?Roles
    {
        $storage = Storages::Instance()->Load('auth_roles', 'auth');
        return parent::_loadByFilter($storage, $page, $pagesize, $filter, $order, $params, $calculateAffected);
    }

    /**
     * Create table by any filters
     * @param int $page page
     * @param int $pagesize page size
     * @param ?array $filtersArray filters array|object
     * @param string $sortField sort field
     * @param string $sortOrder sort order, default asc
     * @param bool $calculateAffected if needed to return affected, default true
     * @return ?Roles
     * @public
     * @static
     * @example
     * ```
     *     /// get the rows contains search term in last day
     *     $table = Roles::LoadBy(1, 20, 'search term', ['datecreated' => [DateHelper::ToDbString(time()), DateHelper::ToDbString(time() - 86400)]]);
     *     if($table && $table->Count() > 0) {
     *        /// cycle the table to get rows
     *     }
     * ```
     */
    public static function LoadBy(
        int $page = -1, 
        int $pagesize = 20, 
        ?string $searchTerm = null,
        ?array $filtersArray = null,
        ?string $sortField = null,
        string $sortOrder = 'asc', 
        bool $calculateAffected = true
    ) : ?Roles
    {
        $storage = Storages::Instance()->Load('auth_roles', 'auth');
        [$filter, $order, $params] = $storage->accessPoint->ProcessFilters($storage, $searchTerm, $filtersArray, $sortField, $sortOrder);
        return parent::_loadByFilter($storage, $page, $pagesize, $filter, $order, $params, $calculateAffected);
    }

    /**
     * Loads all rows from table
     * @param int $page page
     * @param int $pagesize page size
     * @return Roles 
     * @public
     * @static
     * @example
     * ```
     *     /// get the rows not filtered
     *     $table = Roles::LoadAll(1, 20);
     *     if($table && $table->Count() > 0) {
     *        /// cycle the table to get rows
     *     }
     * ```
     */
    public static function LoadAll(
        int $page = -1, 
        int $pagesize = 20, 
        bool $calculateAffected = false
    ) : ?Roles
    {
        return self::LoadByFilter($page, $pagesize, null, null, [], $calculateAffected);
    }

    /**
     * Returns row model by ID
     * @param int $id ID of the row to fetch
     * @return Role|null
     * @public
     * @static
     * @example
     * ```
     *     /// get the rows not filtered
     *     $row = Roles::LoadById(1);
     *     if($row) {
     *        /// do something with row
     *     }
     * ```
     */
    public static function LoadById(int $id) : Role|null 
    {
        $table = self::LoadByFilter(1, 1, '{id}=[[id:integer]]', null, ['id' => $id], false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }

    /**
     * Returns an empty row object
     * @return Role
     * @public
     * @static
     * @example
     * ```
     *     /// create empty row
     *     $row = Roles::LoadEmpty(1);
     *     /// do something with row
     * ```
     */
    public static function LoadEmpty() : Role
    {
        $table = self::LoadByFilter(-1, 20, '{id}=0', null, [], false);
        return $table->CreateEmptyRow();
    }

    /**
     * Deletes a rows by array of ID
     * @param int[] $ids ID array of ID
     * @return bool
     * @public
     * @static
     * @example
     * ```
     *     /// delete rows with id 1, 2, 3, 4
     *     $return = Roles::DeleteAllByIds([1, 2, 3, 4]);
     * ```
     */
    public static function DeleteAllByIds(array $ids): bool
    {
        return self::DeleteAllByFilter('{id} in ('.implode(',', $ids).')');
    }

    /**
     * Restores a rows by array of ID, works only in softdelete mode
     * @param int[] $ids array of ID
     * @return bool
     * @public
     * @static
     * @example
     * ```
     *     /// restore rows with id 1, 2, 3, 4 if soft-deletes enabled in storage
     *     $return = Roles::RestoreAllByIds([1, 2, 3, 4]);
     * ```
     */
    public static function RestoreAllByIds(array $ids): bool
    {
        $storage = Storages::Instance()->Load('auth_roles', 'auth');
        return self::RestoreByFilter($storage, '{id} in ('.implode(',', $ids).')');
    }

    /**
     * Deletes a rows by filter
     * @param string $filter filter string, {field} form can be used
     * @return bool
     * @public
     * @static
     * @example
     * ```
     *     /// delete all rows where field equals test
     *     $return = Roles::DeleteAllByFilter('{field}=\'test\'');
     * ```
     */
    public static function DeleteAllByFilter(string $filter): bool
    {
        $storage = Storages::Instance()->Load('auth_roles', 'auth');
        return self::DeleteByFilter($storage, $filter);
    }

    /**
     * Migrates an table data
     * @param ?Logger $logger
     * @public
     * @static
     */
    public static function DataMigrate(?Logger $logger = null): bool
    {
        $storage = Storages::Instance()->Load('applications', 'Auth');
        $table = $storage->table;
        if (!preg_match('/\A[a-zA-Z0-9_]+\z/', $table)) {
            throw new \InvalidArgumentException('Invalid applications table name');
        }
        $column = '`' . $table . '_params`';
        $point = $storage->accessPoint;
        $reader = $point->Query('SELECT `' . $table . '_id` AS id, JSON_EXTRACT(' . $column . ', \'$.roles\') AS roles FROM `'
            . $table . '` WHERE JSON_CONTAINS_PATH(' . $column . ', \'one\', \'$.roles\') ORDER BY `' . $table . '_id`');
        if ($reader instanceof QueryInfo) {
            throw new \RuntimeException($reader->error);
        }
        $legacy = [];
        while ($row = $reader->Read()) {
            $legacy[(int)$row->id] = json_decode((string)$row->roles, true) ?: [];
        }
        if (empty($legacy)) {
            return true;
        }

        $reader = $point->Query('SELECT COUNT(*) AS cnt FROM `' . $table . '`');
        if ($reader instanceof QueryInfo) {
            throw new \RuntimeException($reader->error);
        }
        $applicationCount = (int)$reader->Read()->cnt;

        $merged = self::MergeLegacyRoles($legacy, $applicationCount);

        $point->Begin();
        try {
            foreach ($merged as $name => $data) {
                if (self::LoadByName($name)) {
                    $logger?->info('roles: ' . $name . ' already exists, legacy definition skipped');
                    continue;
                }
                $role = self::LoadEmpty();
                $role->name = $name;
                $role->desc = $data['desc'];
                $role->priority = $data['priority'];
                $role->applications = array_map(fn (int $id) => ['application' => $id], $data['applications']);
                if (($result = $role->Save(true)) !== true) {
                    throw new \RuntimeException('Role ' . $name . ' was not saved: ' . ($result->error ?? ''));
                }
                $logger?->info('roles: ' . $name . ' migrated');
            }
            $result = $point->Query('UPDATE `' . $table . '` SET ' . $column . ' = JSON_REMOVE(' . $column . ', \'$.roles\') '
                . 'WHERE JSON_CONTAINS_PATH(' . $column . ', \'one\', \'$.roles\')', ['type' => DataAccessPoint::QueryTypeNonInfo]);
            if ($result->error) {
                throw new \RuntimeException($result->error);
            }
            $point->Commit();
        } catch (\Throwable $e) {
            $point->Rollback();
            throw $e;
        }
        return true;
    }

    /**
     * Merges legacy per-application role lists into shared role definitions.
     * The first description and the lowest priority win; a role present in every application is bound to all of them.
     * @public
     * @static
     * @param array<int, array> $legacy Legacy role lists keyed by application ID.
     * @param int $applicationCount Total number of applications.
     * @return array<string, array{desc: string, priority: int|null, applications: int[]}> Merged roles keyed by name.
     */
    public static function MergeLegacyRoles(array $legacy, int $applicationCount): array
    {
        $merged = [];
        foreach ($legacy as $applicationId => $roles) {
            foreach ($roles as $role) {
                $name = trim((string)($role['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $priority = isset($role['priority']) && $role['priority'] !== '' ? (int)$role['priority'] : null;
                if (!isset($merged[$name])) {
                    $merged[$name] = ['desc' => (string)($role['desc'] ?? ''), 'priority' => $priority, 'applications' => []];
                } else {
                    if ($merged[$name]['desc'] === '') {
                        $merged[$name]['desc'] = (string)($role['desc'] ?? '');
                    }
                    if ($priority !== null && ($merged[$name]['priority'] === null || $priority < $merged[$name]['priority'])) {
                        $merged[$name]['priority'] = $priority;
                    }
                }
                $merged[$name]['applications'][$applicationId] = $applicationId;
            }
        }
        foreach ($merged as $name => $data) {
            $merged[$name]['applications'] = count($data['applications']) >= $applicationCount ? [] : array_values($data['applications']);
        }
        return $merged;
    }

    /**
     * Loads a role by its unique name.
     * @public
     * @static
     * @param string $name Role name.
     * @return Role|null Matching role.
     */
    public static function LoadByName(string $name): ?Role
    {
        $table = self::LoadByFilter(1, 1, '{name}=[[name:string]]', null, ['name' => $name], false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }

    /**
     * Loads roles available in an application: roles without applications and roles bound to it.
     * @public
     * @static
     * @param Application $application Application whose roles are requested.
     * @return Role[] Roles ordered by priority, the highest priority first.
     */
    public static function LoadForApplication(Application $application): array
    {
        $table = self::LoadByFilter(
            -1,
            1000,
            '({applications} IS NULL OR JSON_LENGTH({applications}) = 0'
                . ' OR JSON_CONTAINS({applications}, JSON_OBJECT(\'application\', [[id:integer]]))'
                . ' OR JSON_CONTAINS({applications}, JSON_OBJECT(\'application\', [[sid:string]])))',
            '{priority} asc, {id} asc',
            ['id' => (int)$application->id, 'sid' => (string)$application->id],
            false
        );
        $roles = [];
        foreach ($table ?? [] as $role) {
            $roles[] = $role;
        }
        return $roles;
    }

}