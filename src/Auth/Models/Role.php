<?php

namespace App\Modules\Auth\Models;

# region Uses:
use App\Modules\Auth\Models\Fields\Roles\ApplicationsArrayField;
use Colibri\Data\Storages\Fields\ArrayField;
use Colibri\Data\Storages\Fields\DateTimeField;
# endregion Uses;
use Colibri\Data\Storages\Models\DataRow as BaseModelDataRow;
use Colibri\App;
use Colibri\Utils\Debug;

/**
 * Implements row in table Роли
 * @class
 * @extends BaseModelDataRow
 * 
 * region Properties:
 * @property int $id ID of the row
 * @property DateTimeField $datecreated Creation date of the row
 * @property DateTimeField $datemodified Last modification date of the row
 * @property DateTimeField $datedeleted Deletion date of the row (if soft delete is enabled)
 * @property string $name Название роли
 * @property string|null $desc Описание роли
 * @property int|null $priority Приоритет
 * @property ApplicationsArrayField|null $applications Приложения
 * endregion Properties;
 */
class Role extends BaseModelDataRow 
{

    /**
     * Json schema for the model properties
     * @public
     * @const
     * @var array
     */
    public const JsonSchema = [
        'type' => 'object',
        'required' => [
            'id',
            'datecreated',
            'datemodified',
            # region SchemaRequired:
			'name',
            # endregion SchemaRequired;
        ],
        'properties' => [
            'id' => ['type' => 'integer'],
            'datecreated' => ['type' => 'string', 'format' => 'db-date-time'],
            'datemodified' => ['type' => 'string', 'format' => 'db-date-time'],
            'datedeleted' => [  'oneOf' => [ ['type' => 'null'], ['type' => 'string', 'format' => 'db-date-time'] ] ],
            # region SchemaProperties:
			'name' => ['type' => 'string', 'maxLength' => 255, 'minLength' => 1, ],
			'desc' => [ 'oneOf' => [ [ 'type' => 'null'], ['type' => 'string', 'maxLength' => 255, ] ] ],
			'priority' => [ 'oneOf' => [ [ 'type' => 'null'], ['type' => 'integer', ] ] ],
			'applications' => [  'oneOf' => [ ApplicationsArrayField::JsonSchema, [ 'type' => 'null'] ] ],
            # endregion SchemaProperties;
        ]
    ];

    # region Consts:
    
    # endregion Consts;

    /**
     * Casts for type of model properties
     * @public
     * @const
     * @var array
     */
    protected static array $casts = [
    # region Casts:
    		'applications' => ApplicationsArrayField::class
    # endregion Casts;
    ];

    /**
     * Create a new model or load by ID
     * @param ?int $id id of model if need to load
     * @return Role loaded or created model
     * @public
     * @static
     * @example
     * ```
     *    $rowId = 1;
     *    $row = Role::Create($rowId);
     *    /// $row is a Role representing a item in storage
     * ```
     */
    public static function Create(?int $id = null): Role
    {
        if(!$id) {
            return Roles::LoadEmpty();
        }
        return Roles::LoadById($id);
    }

    /**
     * Returns the IDs of the applications the role is bound to; an empty list means all applications.
     * @public
     * @return int[] Application IDs.
     */
    public function GetApplicationIds(): array
    {
        $raw = $this->GetData(false)[$this->Prefix() . 'applications'] ?? null;
        $items = [];
        if (is_string($raw)) {
            $items = json_decode($raw, true) ?: [];
        } elseif (is_array($raw)) {
            $items = $raw;
        } elseif ($raw instanceof ApplicationsArrayField) {
            foreach ($raw as $item) {
                $items[] = ['application' => $item->application?->id];
            }
        }
        $ids = [];
        foreach ($items as $item) {
            $item = (array)$item;
            $id = (int)($item['application'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    /**
     * Checks whether the role is available in an application.
     * @public
     * @param Application $application Application to check.
     * @return bool Whether the role applies to the application.
     */
    public function IsAvailableIn(Application $application): bool
    {
        $ids = $this->GetApplicationIds();
        return empty($ids) || in_array((int)$application->id, $ids, true);
    }

}