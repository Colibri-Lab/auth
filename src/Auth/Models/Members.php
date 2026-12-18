<?php

namespace App\Modules\Auth\Models;

use Colibri\Data\DataAccessPoint;
use Colibri\Data\SqlClient\IDataReader;
use Colibri\Data\Storages\Storages;
use Colibri\Data\Storages\Storage;
use Colibri\Utils\Logs\Logger;
use Colibri\Data\Storages\Models\DataTable as BaseModelDataTable;
use App\Modules\Auth\Models\Member;

/**
 * Таблица, представление данных в хранилище Пользователи
 * @class
 *
 * @method Member[] getIterator()
 * @method Member _createDataRowObject()
 * @method Member _read()
 * @method Member offsetGet(mixed $offset)
 *
 */
class Members extends BaseModelDataTable
{
    /**
     * Конструктор
     * @param DataAccessPoint $point точка доступа
     * @param IDataReader|null $reader ридер
     * @param string|\Closure $returnAs возвращать в виде класса
     * @param Storage|null $storage хранилище
     * @return void
     */
    public function __construct(
        DataAccessPoint $point,
        ?IDataReader $reader = null,
        string $returnAs = 'Member',
        Storage|null $storage = null
    ) {
        parent::__construct($point, $reader, $returnAs, $storage);
    }


    /**
     * Создание модели по названию хранилища
     * @param int $page страница
     * @param int $pagesize размер страницы
     * @param string $filter строка фильтрации
     * @param string $order сортировка
     * @param array $params параметры к запросу
     * @return Members
     */
    public static function LoadByFilter(
        int $page = -1,
        int $pagesize = 20,
        ?string $filter = null,
        ?string $order = null,
        array $params = [],
        bool $calculateAffected = true
    ): ?Members {
        $storage = Storages::Instance()->Load('members', 'auth');
        return parent::_loadByFilter(
            $storage,
            $page,
            $pagesize,
            $filter,
            $order,
            $params,
            $calculateAffected
        );
    }

    /**
     * Create table by any filters
     * @param int $page page
     * @param int $pagesize page size
     * @param ?array $filtersArray filters array|object
     * @param string $sortField sort field
     * @param string $sortOrder sort order, default asc
     * @return ?Members
     */
    public static function LoadBy(
        int $page = -1, 
        int $pagesize = 20, 
        ?string $searchTerm = null,
        ?array $filtersArray = null,
        ?string $sortField = null,
        string $sortOrder = 'asc'
    ) : ?Members
    {
        $storage = Storages::Instance()->Load('members', 'auth');
        [$filter, $order, $params] = $storage->accessPoint->ProcessFilters($storage, $searchTerm, $filtersArray, $sortField, $sortOrder);
        return parent::_loadByFilter($storage, $page, $pagesize, $filter, $order, $params);
    }

    /**
     * Загружает без фильтра
     * @param int $page страница
     * @param int $pagesize размер страницы
     * @return Members
     */
    public static function LoadAll(int $page = -1, int $pagesize = 20, bool $calculateAffected = false): ?Members
    {
        return self::LoadByFilter($page, $pagesize, null, null, [], $calculateAffected);
    }

    /**
     * Возвращает модель по ID
     * @param int $id ID строки
     * @return Member|null
     */
    public static function LoadById(int $id): Member|null
    {
        $table = self::LoadByFilter(1, 1, '{id}=[[id:integer]]', null, ['id' => $id], false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }

    /**
     * Возвращает модель по token
     * @param string $token ID строки
     * @return Member|null
     */
    public static function LoadByToken(string $token): Member|null
    {
        $table = self::LoadByDirectoryFilters(1, 1, token: $token, order: null, calculateAffected: false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }

    /**
     * Возвращает модели по token-ам
     * @param array $tokens
     * @return Members|null
     */
    public static function LoadByTokens(array $tokens): Members|null
    {
        return self::LoadByFilter(1, 100, '{token} in (\'' . implode('\',\'', $tokens) . '\')', null, [], false);
    }

    /**
     * Loads members assigned any of the requested roles.
     * @public
     * @static
     * @param string|array $role Role name or list of role names.
     * @param int $page Page number.
     * @param int $pagesize Maximum members per page.
     * @param string|null $order Sort expression.
     * @param bool $calculateAffected Whether to count all matching members.
     * @return Members|null Matching members, or null on query failure.
     */
    public static function LoadByRole(
        string|array $role,
        int $page = 1,
        int $pagesize = 100,
        ?string $order = null,
        bool $calculateAffected = false
    ): ?Members {
        return self::LoadByDirectoryFilters($page, $pagesize, $role, order: $order, calculateAffected: $calculateAffected);
    }

    /**
     * Loads a page of members matching the supplied directory filters.
     * @public
     * @static
     * @param int $page Page number.
     * @param int $pagesize Maximum members per page.
     * @param string|array|null $role Assigned role name or list of acceptable role names.
     * @param string|null $token Exact member identifier.
     * @param string|null $order Sort expression.
     * @param bool $calculateAffected Whether to count all matching members.
     * @return Members|null Matching members, or null on query failure.
     */
    public static function LoadByDirectoryFilters(
        int $page,
        int $pagesize,
        string|array|null $role = null,
        ?string $token = null,
        ?string $order = '{id} asc',
        bool $calculateAffected = true
    ): ?Members {
        $filters = [];
        $params = [];
        if ($role !== null) {
            $roles = is_array($role) ? array_values($role) : [$role];
            $roleFilters = [];
            foreach ($roles as $index => $name) {
                if (!is_string($name) || $name === '') {
                    throw new \InvalidArgumentException('Invalid role filter', 400);
                }
                $key = 'role' . $index;
                $roleFilters[] = 'JSON_CONTAINS({role}, JSON_OBJECT(\'role\', [[' . $key . ':string]]))';
                $params[$key] = $name;
            }
            $filters[] = $roleFilters ? '(' . implode(' OR ', $roleFilters) . ')' : '1=0';
        }
        if ($token !== null) {
            $filters[] = '{token}=[[token:string]]';
            $params['token'] = $token;
        }
        $filter = $filters ? implode(' AND ', $filters) : null;
        return self::LoadByFilter($page, $pagesize, $filter, $order, $params, $calculateAffected);
    }

    /**
     * Возвращает модель по email
     * @param string $email ID строки
     * @return Member|null
     */
    public static function LoadByEmail(string $email): Member|null
    {
        $table = self::LoadByFilter(1, 1, '{email}=[[email:string]]', null, ['email' => $email], false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }

    /**
     * Возвращает модель по login
     * @param string $login member login
     * @return Member|null
     */
    public static function LoadByLogin(string $login): Member|null
    {
        $table = self::LoadByFilter(1, 1, '{login}=[[login:string]]', null, ['login' => $login], false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }

    /**
     * Возвращает модель по phone
     * @param string $phone ID строки
     * @return Member|null
     */
    public static function LoadByPhone(string $phone): Member|null
    {
        $table = self::LoadByFilter(1, 1, '{phone}=[[phone:string]]', null, ['phone' => $phone], false);
        return $table && $table->Count() > 0 ? $table->First() : null;
    }

    /**
     * Создание модели по названию хранилища
     * @return Member
     */
    public static function LoadEmpty(): Member
    {
        $table = self::LoadByFilter(-1, 20, 'false', null, [], false);
        return $table->CreateEmptyRow();
    }

    /**
     * Регистрация пользователя
     * @return Member
     */
    public static function Register(string $login, string $email, string $phone, string $password): Member
    {
        $model = self::LoadEmpty();
        $model->login = $login;
        $model->email = $email;
        $model->phone = $phone;
        $model->password = $password;
        return $model;
    }



    /**
     * Удаляет все по списку ID
     * @param int[] $ids ID строки
     * @return bool
     */
    public static function DeleteAllByIds(array $ids): bool
    {
        return self::DeleteAllByFilter('{id} in (' . implode(',', $ids) . ')');
    }

    /**
     * Удаляет все по фильтру
     * @param string $filter фильтр, допускается использование элементов вида {field}
     * @return bool
     */
    public static function DeleteAllByFilter(string $filter): bool
    {
        $storage = Storages::Instance()->Load('members');
        return self::DeleteByFilter($storage, $filter);

    }

    public static function DataMigrate(?Logger $logger = null): bool
    {
        // миграция данных
        return true;
    }

}
