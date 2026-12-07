<?php

namespace App\Modules\Auth\Models\Fields\Roles;

use Colibri\Data\Storages\Fields\ObjectField;

# region Uses:
use App\Modules\Auth\Models\Application;
# endregion Uses;

/**
 * Implements field in table Приложения
 * @class
 * @extends ObjectField
 * 
 * region Properties:
 * @property Application|int $application Приложение
 * endregion Properties;
 */
class ApplicationsObjectField extends ObjectField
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
            # region SchemaRequired:
			'application',
            # endregion SchemaRequired;
        ],
        'properties' => [
            # region SchemaProperties:
			'application' => Application::JsonSchema,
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
		
    # endregion Casts;
    ];

}
