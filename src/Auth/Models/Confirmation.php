<?php

namespace App\Modules\Auth\Models;

# region Uses:
use App\Modules\Auth\Models\Fields\Confirmations\PropertyEnum;
use Colibri\Data\Storages\Fields\DateTimeField;
use Colibri\Data\Storages\Fields\ValueField;
# endregion Uses;
use Colibri\Data\Storages\Models\DataRow as BaseModelDataRow;
use App\Modules\Tools\Models\Notices;
use Colibri\App;
use Colibri\IO\Request\Encryption;
use Colibri\IO\Request\Request;
use Colibri\IO\Request\Type;

/**
 * Представление строки в таблице в хранилище Коды верификации
 * @class
 * 
 * region Properties:
 * @property int $id ID of the row
 * @property DateTimeField $datecreated Creation date of the row
 * @property DateTimeField $datemodified Last modification date of the row
 * @property DateTimeField $datedeleted Deletion date of the row (if soft delete is enabled)
 * @property PropertyEnum|ValueField|ValueField $property Свойство
 * @property string|null $value Значение свойства
 * @property string|null $valuebefore Предыдущее значение
 * @property string|null $member Пользователь
 * @property string $code Код
 * @property bool $verified Верифицирован
 * endregion Properties;
 */
class Confirmation extends BaseModelDataRow
{

	public const JsonSchema = [
		'type' => 'object',
		'required' => [
			'id',
			'datecreated',
			'datemodified',
			# region SchemaRequired:
			'property',
			'code',
			'verified',
			# endregion SchemaRequired;

		],
		'properties' => [
			'id' => ['type' => 'integer'],
			'datecreated' => ['type' => 'string', 'format' => 'db-date-time'],
			'datemodified' => ['type' => 'string', 'format' => 'db-date-time'],
			# region SchemaProperties:
			'property' => PropertyEnum::JsonSchema, 
			'value' => [ 'oneOf' => [ [ 'type' => 'null'], ['type' => 'string', 'maxLength' => 255, ] ] ],
			'valuebefore' => [ 'oneOf' => [ [ 'type' => 'null'], ['type' => 'string', 'maxLength' => 255, ] ] ],
			'member' => [ 'oneOf' => [ [ 'type' => 'null'], ['type' => 'string', 'maxLength' => 36, ] ] ],
			'code' => ['type' => 'string', 'maxLength' => 10, ],
			'verified' => ['type' => ['boolean','number'], 'enum' => [true, false, 0, 1],],
			# endregion SchemaProperties;

		]
	];

	# region Consts:
	/** 
     * Эл. адрес
     * @const string
     * @public
     */
	public const PropertyEmail = 'email';
	/** 
     * Телефон
     * @const string
     * @public
     */
	public const PropertyPhone = 'phone';
	/** 
     * Восстановление пароля
     * @const string
     * @public
     */
	public const PropertyReset = 'reset';
	/** 
     * Вход/Двух-факторная авторизация
     * @const string
     * @public
     */
	public const PropertyLogin = 'login';
	# endregion Consts;

	public function Send(?string $value = null, mixed $proxies = null): bool
	{

		$langModule = App::$moduleManager->{'lang'};
		$property = (string) $this->property;
		if ($property === Confirmation::PropertyLogin || $property === Confirmation::PropertyReset) {
			$member = Members::LoadByToken($this->member);
			if (!$member) {
				return false;
			}

			$confirmationData = $member->ExportForUserInterface();
			$value = $value ?: $member->email;
			$property = 'email';
		} else {
			$confirmationData = [
				$property => $this->value
			];
			$value = $value ?: $this->value;
		}

		$confirmationData['code'] = $this->code;

		$noticeName = 'confirmation_' . $this->property . ($langModule ? '_' . $langModule->current : '');
		$notice = Notices::LoadByName($noticeName);
		$notice->Apply($confirmationData);
		
		if (!is_null($proxies) && isset($proxies->$property)) {

			$url = $proxies->$property;
			$request = new Request($url, Type::Post, Encryption::JsonEncoded);
			$request->timeout = 60;
			$request->sslVerify = false;
			$response = $request->Execute(json_encode([
				'recipient' => $value,
				'subject' => $notice->subject,
				'body' => $notice->body,
				'attachments' => []
			]));

			if ($response->status !== 200) {
				return false;
			}

			return true;


		} else {
			return Notices::Send(($value ? $value : $member->email), $notice);
		}


	}

}