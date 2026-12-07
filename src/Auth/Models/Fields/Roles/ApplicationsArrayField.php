<?php

namespace App\Modules\Auth\Models\Fields\Roles;

use Colibri\Data\Storages\Fields\ArrayField;

# region Uses:
use App\Modules\Auth\Models\Fields\Roles\ApplicationsObjectField;
# endregion Uses;

/**
 * Implements field in table Приложения
 * @class
 * @extends ArrayField
 * @method ApplicationsObjectField Item(int $index)
 * @method ApplicationsObjectField offsetGet(mixed $offset)
 */
class ApplicationsArrayField extends ArrayField
{
    /**
     * Json schema for the model properties
     * @public
     * @const
     * @var array
     */
    public const JsonSchema = [
        'type' => 'array',
        'items' => ApplicationsObjectField::JsonSchema
    ];

    /**
     * Returns an item by index
     * @returns ApplicationsObjectField
     */
    public function Item(int $index): ApplicationsObjectField
    {
        return $this->data[$index] instanceof ApplicationsObjectField ? $this->data[$index] : new ApplicationsObjectField($this->data[$index], $this->_storage, $this->_field);
    }

}
