<?php

namespace App\Modules\Auth\Models;

# region Uses:
use App\Modules\Auth\Models\Fields\Applications\ParamsObjectField;
use Colibri\Data\Storages\Fields\DateTimeField;
use Colibri\Data\Storages\Fields\ObjectField;
# endregion Uses;
use Colibri\App;
use Colibri\Data\NoSqlClient\ICommandResult;
use Colibri\Data\SqlClient\QueryInfo;
use Colibri\Data\Storages\Models\DataRow as BaseModelDataRow;
use Colibri\Exceptions\BadRequestException;

/**
 * Представление строки в таблице в хранилище Приложения
 * @class
 * 
 * region Properties:
 * @property int $id ID of the row
 * @property DateTimeField $datecreated Creation date of the row
 * @property DateTimeField $datemodified Last modification date of the row
 * @property DateTimeField $datedeleted Deletion date of the row (if soft delete is enabled)
 * @property string|null $key Ключ приложения  (наименование)
 * @property string|null $token Токен приложения (постоянный)
 * @property ParamsObjectField|null $params Параметры
 * @property bool|null $native Нативный вход
 * @property bool|null $oauth Вход через OAuth 2.0
 * endregion Properties;
 */
class Application extends BaseModelDataRow
{

    public const JsonSchema = [
        'type' => 'object',
        'required' => [
            'id',
            'datecreated',
            'datemodified',
            # region SchemaRequired:

			# endregion SchemaRequired;

        ],
        'properties' => [
            'id' => ['type' => 'integer'],
            'datecreated' => ['type' => 'string', 'format' => 'db-date-time'],
            'datemodified' => ['type' => 'string', 'format' => 'db-date-time'],
            # region SchemaProperties:
			'key' => [ 'oneOf' => [ [ 'type' => 'null'], ['type' => 'string', 'maxLength' => 255, ] ] ],
			'token' => [ 'oneOf' => [ [ 'type' => 'null'], ['type' => 'string', 'maxLength' => 32, ] ] ],
			'params' => [  'oneOf' => [ ParamsObjectField::JsonSchema, [ 'type' => 'null'] ] ],
			'native' => [ 'oneOf' => [ [ 'type' => 'null'], ['type' => ['boolean','number'], 'enum' => [true, false, 0, 1],] ] ],
			'oauth' => [ 'oneOf' => [ [ 'type' => 'null'], ['type' => ['boolean','number'], 'enum' => [true, false, 0, 1],] ] ],
			# endregion SchemaProperties;

        ]
    ];

    # region Consts:

	# endregion Consts;

    public function ExportForUserInterface(): array
    {
        $arr = $this->ToArray(true);
        unset($arr['id']);
        unset($arr['datecreated']);
        unset($arr['datemodified']);
        unset($arr['params']['domains']);
        return $arr;
    }

    /**
     * Saves the application, requiring its default role to be available in it when the parameters change.
     * @public
     * @param bool $performValidationBeforeSave Whether to validate the row.
     * @return QueryInfo|ICommandResult|bool Persistence result.
     * @throws BadRequestException If the default role is not available in the application.
     */
    public function Save(bool $performValidationBeforeSave = false): QueryInfo|ICommandResult|bool
    {
        if (!$this->id || $this->IsPropertyChanged('params')) {
            $defaultRole = trim((string)($this->params?->defaultrole ?? ''));
            if ($defaultRole !== '' && !$this->CheckRole($defaultRole)) {
                throw new BadRequestException('The default role "' . $defaultRole . '" is not available in this application', 400);
            }
        }
        return parent::Save($performValidationBeforeSave);
    }

    /**
     * Loads the shared roles available in this application.
     * @public
     * @return Role[] Roles ordered by priority, the highest priority first.
     */
    public function GetRoles(): array
    {
        return Roles::LoadForApplication($this);
    }

    /**
     * Checks whether a role is available in this application.
     * @public
     * @param string $role Role name.
     * @return bool Whether the role exists and applies to this application.
     */
    public function CheckRole(string $role): bool
    {
        return $this->GetRole($role) !== null;
    }

    /**
     * Finds a role available in this application by name.
     * @public
     * @param string $name Role name.
     * @return Role|null Matching role.
     */
    public function GetRole(string $name): ?Role
    {
        $role = Roles::LoadByName($name);
        return $role && $role->IsAvailableIn($this) ? $role : null;
    }

    /**
     * Returns the application's own Auth host, built from the wildcard Auth domain pattern.
     * @public
     * @return string Absolute HTTPS link to the application host.
     */
    public function GetLink(): string
    {
        $hosts = (array)App::$config->Query('hosts.domains.auth', [])->AsArray();
        $host = (string)($hosts[0] ?? '');
        foreach ($hosts as $candidate) {
            if (is_string($candidate) && str_contains($candidate, '*')) {
                $host = $candidate;
                break;
            }
        }
        return 'https://' . str_replace('*', $this->key, $host);
    }

}