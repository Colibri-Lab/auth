<?php

namespace App\Modules\Auth\Models;

use Colibri\Data\DataAccessPoint;
use Colibri\Data\SqlClient\IDataReader;
use Colibri\Data\Storages\Storages;
use Colibri\Data\Storages\Storage;
use Colibri\Utils\Logs\Logger;
use Colibri\Data\SqlClient\QueryInfo;
use Colibri\Data\Storages\Models\DataTable as BaseModelDataTable;
use Colibri\Data\Models\DataRow as BaseDataRow;
use Colibri\Data\Storages\Models\DataRow;
use App\Modules\Auth\Models\OidcClient;
use App\Modules\Auth\Oidc\AdminGuard;
use Colibri\Exceptions\BadRequestException;
use Colibri\Exceptions\PermissionDeniedException;

/**
 * Table class of Клиенты OpenID Connect storage
 * @class
 * @memberof App\Modules\Auth\Models
 * @extends BaseModelDataTable
 * 
 * @method OidcClient[] getIterator()
 * @method OidcClient _createDataRowObject()
 * @method OidcClient _read()
 * @method OidcClient offsetGet(mixed $offset)
 * 
 */
class OidcClients extends BaseModelDataTable 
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
        string $returnAs = 'OidcClient', 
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
     * @return OidcClients
     * @public
     * @static
     * @example
     * ```
     *     $table = OidcClients::LoadByFilter(1, 20, '{field}=[[fieldName:string]]', ['fieldName' => 'field value']);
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
    ) : ?OidcClients
    {
        $storage = Storages::Instance()->Load('oidc_clients', 'auth');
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
     * @return ?OidcClients
     * @public
     * @static
     * @example
     * ```
     *     /// get the rows contains search term in last day
     *     $table = OidcClients::LoadBy(1, 20, 'search term', ['datecreated' => [DateHelper::ToDbString(time()), DateHelper::ToDbString(time() - 86400)]]);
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
    ) : ?OidcClients
    {
        $storage = Storages::Instance()->Load('oidc_clients', 'auth');
        [$filter, $order, $params] = $storage->accessPoint->ProcessFilters($storage, $searchTerm, $filtersArray, $sortField, $sortOrder);
        return parent::_loadByFilter($storage, $page, $pagesize, $filter, $order, $params, $calculateAffected);
    }

    /**
     * Loads all rows from table
     * @param int $page page
     * @param int $pagesize page size
     * @return OidcClients 
     * @public
     * @static
     * @example
     * ```
     *     /// get the rows not filtered
     *     $table = OidcClients::LoadAll(1, 20);
     *     if($table && $table->Count() > 0) {
     *        /// cycle the table to get rows
     *     }
     * ```
     */
    public static function LoadAll(
        int $page = -1, 
        int $pagesize = 20, 
        bool $calculateAffected = false
    ) : ?OidcClients
    {
        return self::LoadByFilter($page, $pagesize, null, null, [], $calculateAffected);
    }

    /**
     * Returns row model by ID
     * @param int $id ID of the row to fetch
     * @return OidcClient|null
     * @public
     * @static
     * @example
     * ```
     *     /// get the rows not filtered
     *     $row = OidcClients::LoadById(1);
     *     if($row) {
     *        /// do something with row
     *     }
     * ```
     */
    public static function LoadById(int $id) : OidcClient|null 
    {
        $table = self::LoadByFilter(1, 1, '{id}=[[id:integer]]', null, ['id' => $id], false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }

    /**
     * Returns an empty row object
     * @return OidcClient
     * @public
     * @static
     * @example
     * ```
     *     /// create empty row
     *     $row = OidcClients::LoadEmpty(1);
     *     /// do something with row
     * ```
     */
    public static function LoadEmpty() : OidcClient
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
     *     $return = OidcClients::DeleteAllByIds([1, 2, 3, 4]);
     * ```
     */
    public static function DeleteAllByIds(array $ids): bool
    {
        foreach ($ids as $id) {
            if (!ctype_digit((string)$id) || (int)$id < 1) {
                throw new BadRequestException('Invalid client ID', 400);
            }
        }
        if (!$ids) {
            throw new BadRequestException('At least one client ID is required', 400);
        }
        return self::DeleteAllByFilter('{id} in (' . implode(',', array_map('intval', $ids)) . ')');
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
     *     $return = OidcClients::RestoreAllByIds([1, 2, 3, 4]);
     * ```
     */
    public static function RestoreAllByIds(array $ids): bool
    {
        AdminGuard::Check('remove');
        throw new BadRequestException('OAuth clients do not support restoration', 400);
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
     *     $return = OidcClients::DeleteAllByFilter('{field}=\'test\'');
     * ```
     */
    public static function DeleteAllByFilter(string $filter): bool
    {
        AdminGuard::Check('remove');
        $storage = Storages::Instance()->Load('oidc_clients', 'auth');
        return self::DeleteByFilter($storage, $filter);
    }

    /**
     * Loads a registration by its exact generated client identifier.
     * @public
     * @static
     * @param string $clientId OAuth client identifier.
     * @return OidcClient|null Matching registration.
     */
    public static function LoadByClientId(string $clientId): ?OidcClient
    {
        $table = self::LoadByFilter(1, 1, '{client_id}=[[client_id:string]]', null, ['client_id' => $clientId], false);
        $client = $table && $table->Count() > 0 ? $table->First() : null;
        return $client && hash_equals((string)$client->client_id, $clientId) ? $client : null;
    }

    /**
     * Checks whether an application has an enabled OpenID Connect client registration.
     * @public
     * @static
     * @param int $applicationId Application identifier.
     * @return bool True when at least one client of the application is available.
     */
    public static function HasAvailableForApplication(int $applicationId): bool
    {
        $table = self::LoadByFilter(-1, 20, '{application}=[[application:integer]]', null, ['application' => $applicationId], false);
        if (!$table) {
            return false;
        }
        foreach ($table as $client) {
            if ($client->IsAvailable()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Rejects bulk imports and other writes that bypass the guarded row.
     * @public
     * @param DataRow|BaseDataRow $row Client registration.
     * @param string|null $idField Optional identifier field.
     * @param bool|null $convert Whether to convert values.
     * @return QueryInfo|bool Persistence result.
     */
    public function SaveRow(DataRow|BaseDataRow $row, ?string $idField = null, ?bool $convert = true): QueryInfo|bool
    {
        if (!$row instanceof OidcClient || !$row->IsSaving()) {
            throw new PermissionDeniedException('Client registrations must be saved through their guarded model', 403);
        }
        return parent::SaveRow($row, $idField, $convert);
    }

    /**
     * Prevents generic XML exports from exposing stored credential hashes.
     * @public
     * @param string $file Destination file.
     * @return void
     */
    public function ExportXML(string $file): void
    {
        throw new PermissionDeniedException('Exporting OAuth client credentials is not supported', 403);
    }

    /**
     * Prevents generic CSV exports from exposing stored credential hashes.
     * @public
     * @param string $file Destination file.
     * @return void
     */
    public function ExportCSV(string $file): void
    {
        throw new PermissionDeniedException('Exporting OAuth client credentials is not supported', 403);
    }

    /**
     * Prevents generic SQL exports from exposing stored credential hashes.
     * @public
     * @param string $file Destination file.
     * @param array $exceptFields Fields excluded from export.
     * @param string $primaryKeyName Primary key name.
     * @param array $typeExchange Database type substitutions.
     * @return void
     */
    public function ExportSQL(
        string $file,
        array $exceptFields = [],
        string $primaryKeyName = 'id',
        array $typeExchange = []
    ): void {
        throw new PermissionDeniedException('Exporting OAuth client credentials is not supported', 403);
    }

    /**
     * Migrates an table data
     * @param ?Logger $logger
     * @public
     * @static
     */
    public static function DataMigrate(?Logger $logger = null): bool
    {
        return true;
    }

}