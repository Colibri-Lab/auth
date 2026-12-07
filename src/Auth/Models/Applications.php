<?php

namespace App\Modules\Auth\Models;

use Colibri\Data\DataAccessPoint;
use Colibri\Data\SqlClient\IDataReader;
use Colibri\Data\Storages\Storages;
use Colibri\Data\Storages\Storage;
use Colibri\Utils\Logs\Logger;
use Colibri\Data\Storages\Models\DataTable as BaseModelDataTable;
use App\Modules\Auth\Models\Application;
use Colibri\App;

/**
 * Таблица, представление данных в хранилище Приложения
 * @class
 * 
 * @method Application[] getIterator()
 * @method Application _createDataRowObject()
 * @method Application _read()
 * 
 */
class Applications extends BaseModelDataTable
{

    /**
     * Конструктор
     * @param DataAccessPoint $point точка доступа
     * @param IDataReader|null $reader ридер
     * @param string|\Closure $returnAs возвращать в виде класса
     * @param Storage|null $storage хранилище
     * @return void 
     */
    public function __construct(DataAccessPoint $point, ?IDataReader $reader = null, string $returnAs = 'Application', Storage|null $storage = null)
    {
        parent::__construct($point, $reader, $returnAs, $storage);
    }


    /**
     * Создание модели по названию хранилища
     * @param int $page страница
     * @param int $pagesize размер страницы
     * @param string $filter строка фильтрации
     * @param string $order сортировка
     * @param array $params параметры к запросу
     * @return Applications
     */
    static function LoadByFilter(int $page = -1, int $pagesize = 20, ?string $filter = null, ?string $order = null, array $params = [], bool $calculateAffected = true): ? Applications
    {
        $storage = Storages::Instance()->Load('applications', 'auth');
        return parent::_loadByFilter($storage, $page, $pagesize, $filter, $order, $params, $calculateAffected);
    }

    /**
     * Create table by any filters
     * @param int $page page
     * @param int $pagesize page size
     * @param ?array $filtersArray filters array|object
     * @param string $sortField sort field
     * @param string $sortOrder sort order, default asc
     * @return ?Applications
     */
    public static function LoadBy(
        int $page = -1, 
        int $pagesize = 20, 
        ?string $searchTerm = null,
        ?array $filtersArray = null,
        ?string $sortField = null,
        string $sortOrder = 'asc'
    ) : ?Applications
    {
        $storage = Storages::Instance()->Load('applications', 'auth');
        [$filter, $order, $params] = $storage->accessPoint->ProcessFilters($storage, $searchTerm, $filtersArray, $sortField, $sortOrder);
        return parent::_loadByFilter($storage, $page, $pagesize, $filter, $order, $params);
    }

    /**
     * Загружает без фильтра
     * @param int $page страница
     * @param int $pagesize размер страницы
     * @return Applications 
     */
    static function LoadAll(int $page = -1, int $pagesize = 20, bool $calculateAffected = false): ? Applications
    {
        return self::LoadByFilter($page, $pagesize, null, null, [], $calculateAffected);
    }

    /**
     * Возвращает модель по ID
     * @param int $id ID строки
     * @return Application|null
     */
    static function LoadById(int $id): Application|null
    {
        $table = self::LoadByFilter(1, 1, '{id}=[[id:integer]]', null, ['id' => $id], false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }

    /**
     * Возвращает модель по ключу
     * @param string $key Ключ приложения
     * @return Application|null
     */
    static function LoadByKey(string $key): Application|null
    {
        $table = self::LoadByFilter(1, 1, '{key}=[[key:string]]', null, ['key' => $key], false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }

    /**
     * Возвращает модель по ключу
     * @param string $token
     * @return Application|null
     */
    static function LoadByToken(string $token): Application|null
    {
        $table = self::LoadByFilter(1, 1, '{token}=[[token:string]]', null, ['token' => $token], false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }    

    /**
     * Loads an application with native or OAuth 2.0 sign-in identified by the request headers.
     * @public
     * @static
     * @return Application|null Application or null when the headers do not match one.
     */
    static function LoadFromRequest(): ? Application
    {
        $appName = App::$request->headers->{'X-AppName'} ?? App::$request->headers->{'http_x_appname'};
        $appToken = App::$request->headers->{'X-AppToken'} ?? App::$request->headers->{'http_x_apptoken'};
        $table = self::LoadByFilter(1, 1, '{key}=[[name:string]] and {token}=[[token:string]] and ({native}=1 or {oauth}=1)', '', ['name' => $appName, 'token' => $appToken]);
        return $table->Count() > 0 ? $table->First() : null;
    }


    /**
     * Создание модели по названию хранилища
     * @return Application
     */
    static function LoadEmpty(): Application
    {
        $table = self::LoadByFilter(-1, 20, 'false', null, [], false);
        return $table->CreateEmptyRow();
    }

    /**
     * Удаляет все по списку ID
     * @param int[] $ids ID строки
     * @return bool
     */
    static function DeleteAllByIds(array $ids): bool
    {
        return self::DeleteAllByFilter('{id} in (' . implode(',', $ids) . ')');
    }

    /**
     * Удаляет все по фильтру
     * @param string $filter фильтр, допускается использование элементов вида {field}
     * @return bool
     */
    static function DeleteAllByFilter(string $filter): bool
    {
        $storage = Storages::Instance()->Load('applications');
        return self::DeleteByFilter($storage, $filter);

    }

    static function DataMigrate(? Logger $logger = null): bool
    {
        // миграция данных
        return true;
    }

    /**
     * Collects the shared roles together with the keys of the applications they apply to.
     * @public
     * @static
     * @return array<string, array{name: string, desc: string, applications: string[]}> Roles keyed by name.
     */
    public static function LoadRoles(): array
    {
        $keys = [];
        foreach (self::LoadAll(-1, 1000) ?? [] as $application) {
            $keys[(int)$application->id] = (string)$application->key;
        }
        $roles = [];
        foreach (Roles::LoadAll(-1, 1000) ?? [] as $role) {
            $name = (string)$role->name;
            if ($name === '') {
                continue;
            }
            $ids = $role->GetApplicationIds();
            $applications = empty($ids) ? array_values($keys) : array_values(array_intersect_key($keys, array_flip($ids)));
            $roles[$name] = ['name' => $name, 'desc' => (string)$role->desc, 'applications' => $applications];
        }
        return $roles;
    }

}