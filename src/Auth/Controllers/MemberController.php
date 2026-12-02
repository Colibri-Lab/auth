<?php

namespace App\Modules\Auth\Controllers;

use App\Modules\Auth\Models\AutoLogins;
use App\Modules\Auth\Models\Confirmation;
use App\Modules\Auth\Models\Confirmations;
use App\Modules\Auth\Models\Devices;
use App\Modules\Auth\Models\Invitations;
use App\Modules\Auth\Models\Member;
use App\Modules\Auth\Models\Members;
use App\Modules\Auth\Models\Sessions;
use App\Modules\Auth\Module;
use App\Modules\Tools\Models\Notices;
use Colibri\App;
use Colibri\Common\RandomizationHelper;
use Colibri\Common\StringHelper;
use Colibri\Common\TwoFactorHelper;
use Colibri\Common\VariableHelper;
use Colibri\Data\Storages\Fields\DateTimeField;
use Colibri\Exceptions\ValidationException;
use Colibri\Graphics\QRCode;
use Colibri\Utils\Debug;
use Colibri\Web\Controller as WebController;
use Colibri\Web\PayloadCopy;
use Colibri\Web\RequestCollection;
use Psr\Log\InvalidArgumentException;
use Throwable;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Label\Font\OpenSans;
use Endroid\QrCode\Label\LabelAlignment;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;

/**
 * Members controller
 * @class
 * @extends WebController
 */
class MemberController extends WebController
{

    /**
     * Registers a member
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function Register(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $session = Sessions::LoadFromRequest();
        $app = Module::Instance()->application;

        $payloadArray = $payload->ToArray();
        $login = $payloadArray['login'] ?? $post->{'login'};
        $email = $payloadArray['email'] ?? $post->{'email'};
        $phone = $payloadArray['phone'] ?? $post->{'phone'};
        $firstName = $payloadArray['first_name'] ?? $post->{'first_name'};
        $lastName = $payloadArray['last_name'] ?? $post->{'last_name'};
        $patronymic = $payloadArray['patronymic'] ?? $post->{'patronymic'};
        $gender = $payloadArray['gender'] ?? $post->{'gender'};
        $birthdate = $payloadArray['birthdate'] ?? $post->{'birthdate'};
        $password = $payloadArray['password'] ?? $post->{'password'};
        $confirmation = $payloadArray['confirmation'] ?? $post->{'confirmation'};

        //! CRITICAL ISSUE FROM AI: Email and phone confirmation should not be directly set from user input for security reasons. They should only be assigned based on trusted sources like the invitation or system-generated values.
        // $email_confirmed = $payloadArray['email_confirmed'] ?? $post->{'email_confirmed'};
        // $phone_confirmed = $payloadArray['phone_confirmed'] ?? $post->{'phone_confirmed'};

        $emailConfirmation = Confirmations::LoadByValue(Confirmation::PropertyEmail, $email);
        $phoneConfirmation = Confirmations::LoadByValue(Confirmation::PropertyPhone, $phone);

        if($emailConfirmation && $emailConfirmation->member == $session->key) {
            $email_confirmed = $emailConfirmation->verified;    
        } else {
            $email_confirmed = false;
        }

        if($phoneConfirmation && $phoneConfirmation->member == $session->key) {
            $phone_confirmed = $phoneConfirmation->verified;    
        } else {
            $phone_confirmed = false;
        }

        $emailConfirmation->Delete();
        $phoneConfirmation->Delete();
        
        //! CRITICAL ISSUE FROM AI: Role should not be directly set from user input for security reasons. It should only be assigned based on the invitation or other trusted sources.
        // $role = $payloadArray['role'] ?? $post->{'role'};

        $invitationCode = $payloadArray['invitation'] ?? $post->{'invitation'};
        if($invitationCode) {
            $invitation = Invitations::LoadByCode($invitationCode);
            if(!$invitation || $invitation->accepted) { 
                return $this->Finish(400, 'Bad Request', [
                    'message' => 'Invalid data in request',
                    'code' => 400
                ]);
            }

            $inviterMember = Members::LoadByToken($invitation->inviter);
            if(!$inviterMember || $inviterMember->blocked) {
                $invitation->Delete();
                return $this->Finish(400, 'Bad Request', [
                    'message' => 'Inviter is blocked or not known',
                    'code' => 400
                ]);
            }


            // $email = $invitation->email;
            // $phone = $invitation->phone ?: $phone;
            
            $roleFrom = $inviterMember->GetApplicationRole($app);
            $roleTo = $app->GetRole((string)$invitation->params?->role);

            if(!$roleFrom || !$roleTo) {
                $invitation->Delete();
                return $this->Finish(400, 'Bad Request', [
                    'message' => 'Role is not allowed',
                    'code' => 400
                ]);
            }

            if($roleFrom->priority <= $roleTo->priority) {
                $role = $invitation->params?->role;
            } else {
                $invitation->Delete();
                return $this->Finish(400, 'Bad Request', [
                    'message' => 'Role is not allowed',
                    'code' => 400
                ]);
            }
            
            $role = $invitation->params?->role;

            $invitation->accepted = new DateTimeField('now');
            $invitation->Save(true);
        }

        if(!$role) {
            $role = Module::Instance()->application->params->defaultrole;
        }

        if(!$app->params->askforemail) {
            $email = Module::Instance()->GenerateLocalEmail($login);
            $email_confirmed = true;
        } else {
            $login = $email;
        }

        if(!$app->params->askforphone) {
            $phone = Module::Instance()->GenerateLocalPhoneNumber();
            $phone_confirmed = true;
        }

        if (!$login || !$email || !$phone || !$password || !$confirmation) {
            $validation = [];
            if (!$login) {
                $validation['login'] = 'Field «login» is required';
            }
            if (!$email) {
                $validation['email'] = 'Field «email» is required';
            }
            if (!$phone) {
                $validation['phone'] = 'Field «phone» is required';
            }
            if (!$password) {
                $validation['password'] = 'Field «password» is required';
            }
            if (!$confirmation) {
                $validation['confirmation'] = 'Field «confirmation» is required';
            }
            return $this->Finish(400, 'Bad Request', [
                'message' => 'Invalid data in request',
                'code' => 400,
                'validation' => $validation
            ]);
        }

        if (!StringHelper::IsEmail($email)) {
            $validation['email'] = 'Field «email» contains invalid email address';
        }

        if (Members::LoadByLogin($login) !== null) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-with-login-exists}',
                'code' => 400,
                'validation' => [
                    'login' => '#{auth-errors-member-with-login-exists}'
                ]
            ]);
        }
        if (Members::LoadByEmail($email) !== null) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-with-email-exists}',
                'code' => 400,
                'validation' => [
                    'email' => '#{auth-errors-member-with-email-exists}'
                ]
            ]);
        }
        if (Members::LoadByPhone($phone) !== null) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-with-phone-exists}',
                'code' => 400,
                'validation' => [
                    'phone' => '#{auth-errors-member-with-phone-exists}'
                ]
            ]);
        }

        if ($password != $confirmation) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-password-not-confirmed}',
                'code' => 400,
                'validation' => [
                    'confirmation' => '#{auth-errors-member-password-not-confirmed}'
                ]
            ]);
        }

        if (!$role) {
            $role = Module::Instance()->application->params->defaultrole;
        }

        if (!Module::Instance()->application->CheckRole($role)) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-role-not-exists}', 'code' => 400]);
        }

        if (($strength = Member::CheckPasswordStrength($email, $password)) < 40) {
            return $this->Finish(400, 'Bad request', [
                'message' => sprintf('#{auth-errors-member-password-strength-not-match}', $strength),
                'code' => 400,
                'validation' => [
                    'password' => sprintf('#{auth-errors-member-password-strength-not-match}', $strength)
                ]
            ]);
        }

        try {
            $member = Members::Register($login, $email, $phone, $password);
            $member->first_name = $firstName;
            $member->last_name = $lastName;
            $member->patronymic = $patronymic;
            $member->birthdate = $birthdate ? new DateTimeField($birthdate) : null;
            $member->gender = $gender;
            $member->role = $role;
            $member->email_confirmed = $email_confirmed ?: false;
            $member->phone_confirmed = $phone_confirmed ?: false;
            $member->blocked = false;
            $member->two_factor = true;

            if (($res = $member->Save(true)) !== true) {
                /** @var \Colibri\Data\SqlClient\QueryInfo $res */
                throw new InvalidArgumentException($res->error, 400);
            }

            $session->member = $member->token;
            if (($res = $session->Save(true)) !== true) {
                /** @var \Colibri\Data\SqlClient\QueryInfo $res */
                throw new InvalidArgumentException($res->error, 400);
            }

        } catch (InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }

        // финишируем контроллер
        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Begins a confirmation process
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function BeginConfirmationProcess(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $session = Sessions::LoadFromRequest();

        /** @var \App\Modules\Auth\Models\Application|null $app */
        $app = Module::Instance()->application;
        if (!$app) {
            throw new InvalidArgumentException('Application not found', 404);
        }

        $payloadArray = $payload->ToArray();
        $property = $payloadArray['property'] ?? $post->{'property'};
        $value = $payloadArray['value'] ?? $post->{'value'};
        if (!$property || !$value) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        }

        // проверяем нет ли пользователя с такими свойством и значением этого свойства
        if($property === Confirmation::PropertyEmail) {
            $member = Members::LoadByEmail($value);
        } else if($property === Confirmation::PropertyPhone) {
            $member = Members::LoadByPhone($value);
        }

        // if($member && $member->{$property.'_verified'}) {
        //     return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        // }

        $confirmation = Confirmations::LoadByValue($property, $value);
        if(!$confirmation) {
            $confirmation = Confirmations::LoadEmpty();
            $confirmation->property = $property;
            $confirmation->value = $value;
            $confirmation->valuebefore = $member?->{$property} ?? null; 
        }

        $confirmation->member = $session->key;
        $confirmation->code = RandomizationHelper::Numeric(6);
        $confirmation->verified = false;
        $confirmation->Save();

        if(App::$isDev) {

            return $this->Finish(
                200,
                'ok',
                ['session' => $session->ExportForUserInterface(), 'code' => $confirmation->code],
                'utf-8',
                [],
                [$session->GenerateCookie(true)]
            );
    
        }

        $res = $confirmation->Send($value, $app->params->proxies);
        if (!$res) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-property-send-error}', 'code' => 400]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Begins a password reset process
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function BeginPasswordResetProcess(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if ($session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-logged}', 'code' => 400]);
        }

        $payloadArray = $payload->ToArray();
        $email = $payloadArray['email'] ?? $post->{'email'};
        $phone = $payloadArray['phone'] ?? $post->{'phone'} ?? null;

        $app = Module::Instance()->application;
        if(!$app->params->askforphone) {
            $requestNOk = !$email;
        } else {
            $requestNOk = !$email || !$phone;
        }

        if ($requestNOk) {
            $validation = [];
            if (!$email) {
                $validation['email'] = '#{auth-errors-member-field-required}';
            }
            if (!$phone) {
                $validation['phone'] = '#{auth-errors-member-field-required}';
            }
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-data-incorrect}',
                'code' => 400,
                'validation' => $validation
            ]);
        }

        $member = Members::LoadByEmail($email);
        if (!$member) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-not-found}',
                'code' => 400,
                'validation' => [
                    'email' => '#{auth-errors-member-with-email-not-exists}'
                ]
            ]); 
        }

        if ($app->params->askforphone && $member->phone != $phone) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-phone-incorrect}',
                'code' => 400,
                'validation' => [
                    'phone' => '#{auth-errors-member-with-phone-not-exists}'
                ]
            ]);
        }

        if(App::$isDev) {

            /** @var \App\Modules\Auth\Models\Application|null $app */
            $app = Module::Instance()->application;

            $confirmation = Confirmations::LoadByMember(Confirmation::PropertyReset, $member->token);
            if (!$confirmation) {
                $confirmation = Confirmations::LoadEmpty();
                $confirmation->property = Confirmation::PropertyReset;
                $confirmation->member = $member->token;
                $confirmation->valuebefore = $member->email;
            }

            $confirmation->code = RandomizationHelper::Numeric(6);
            if (($res = $confirmation->Save(true)) !== true) {
                throw new InvalidArgumentException($res->error, 500);
            }

            return $this->Finish(
                200,
                'ok',
                ['session' => $session->ExportForUserInterface(), 'code' => $confirmation->code],
                'utf-8',
                [],
                [$session->GenerateCookie(true)]
            );
    
        }

        if (!$member->SendResetMessage()) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-property-send-error}',
                'code' => 400,
                'validation' => [
                    'email' => '#{auth-errors-member-property-send-error}'
                ]
            ]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }


    /**
     * Begins an identity update process
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function BeginIdentityUpdateProcess(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        if (!$member) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $payloadArray = $payload->ToArray();
        $property = $payloadArray['property'] ?? $post->{'property'};
        $value = $payloadArray['value'] ?? $post->{'value'};

        if (!$property || !$value) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        }

        if (($property === 'email' && $member->email === $value) || ($property === 'phone' && $member->phone === $value)) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        }

        if ($property === 'email' && Members::LoadByEmail($value)) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-with-email-exists}', 'code' => 400]);
        } elseif ($property === 'phone' && Members::LoadByPhone($value)) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-with-phone-exists}', 'code' => 400]);
        }

        if(App::$isDev) {

            /** @var \App\Modules\Auth\Models\Application|null $app */
            $app = Module::Instance()->application;

            $confirmation = Confirmations::LoadByMember($property, $member->token);
            if (!$confirmation) {
                $confirmation = Confirmations::LoadEmpty();
                $confirmation->property = $property;
                $confirmation->member = $member->token;
                $confirmation->valuebefore = $member->{$property};
            }

            $confirmation->code = RandomizationHelper::Numeric(6);
            if (($res = $confirmation->Save(true)) !== true) {
                throw new InvalidArgumentException($res->error, 500);
            }

            return $this->Finish(
                200,
                'ok',
                ['session' => $session->ExportForUserInterface(), 'code' => $confirmation->code],
                'utf-8',
                [],
                [$session->GenerateCookie(true)]
            );
    
        }


        if (!$member->SendConfirmationMessage($property, $value)) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-property-send-error}',
                'code' => 400,
                'validation' => [
                    'property' => '#{auth-errors-member-property-send-error}'
                ]
            ]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Confirms a property
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function ConfirmProperty(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();

        $payloadArray = $payload->ToArray();
        $property = $payloadArray['property'] ?? $post->{'property'};
        $value = $payloadArray['value'] ?? $post->{'value'};
        $code = $payloadArray['code'] ?? $post->{'code'};

        if (!$property || !$code || !$value) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        }

        $confirmation = Confirmations::LoadByValue($property, $value);
        if(!$confirmation || $confirmation->verified) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        }

        if($session->member) {
            if($session->member !== $confirmation->member) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
            }
        } else {
            if($session->key !== $confirmation->member) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
            }
        }

        try {
            
            if($confirmation->code !== $code) {
                throw new InvalidArgumentException('Invalid code', 403);
            }

            $confirmation->verified = true;
            if( ($res = $confirmation->Save()) !== true) {
                throw new InvalidArgumentException($res->error, 500);
            }

        } catch (\InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-confirmation-code-error}',
                'code' => 400,
                'validation' => [
                    'code' => '#{auth-errors-member-confirmation-code-error}'
                ]
            ]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-confirmation-error}', 'code' => 400]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Resets a password
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function ResetPassword(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if ($session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-logged}', 'code' => 400]);
        }

        $payloadArray = $payload->ToArray();
        $email = $payloadArray['email'] ?? $post->{'email'};
        $phone = $payloadArray['phone'] ?? $post->{'phone'} ?? null;
        $code = $payloadArray['code'] ?? $post->{'code'};
        $password = $payloadArray['password'] ?? $post->{'password'};
        $confirmation = $payloadArray['confirmation'] ?? $post->{'confirmation'};

        $app = Module::Instance()->application;

        if(!$app->params->askforphone) {
            if (!$email || !$code || !$password) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
            }
        } else {
            if (!$email || !$phone || !$code || !$password) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
            }
        }

        $member = Members::LoadByEmail($email);
        if (!$member) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-not-found}',
                'code' => 400,
                'validation' => [
                    'email' => '#{auth-errors-member-with-email-not-exists}'
                ]
            ]);
        }

        if($app->params->askforphone) {
            if ($member->phone != $phone) {
                return $this->Finish(400, 'Bad Request', [
                    'message' => '#{auth-errors-phone-incorrect}',
                    'code' => 400,
                    'validation' => [
                        'phone' => '#{auth-errors-member-with-phone-not-exists}'
                    ]
                ]);
            }
        }

        if ($password != $confirmation) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-password-not-confirmed}',
                'code' => 400,
                'validation' => [
                    'confirmation' => '#{auth-errors-member-password-not-confirmed}'
                ]
            ]);
        }

        try {
            $member->ResetPassword($code, $password);
        } catch (\InvalidArgumentException $e) {
            if ($e->getCode() == 400) {
                return $this->Finish(400, 'Bad Request', [
                    'message' => '#{auth-errors-member-reset-code-error}',
                    'code' => 400,
                    'validation' => [
                        'code' => '#{auth-errors-member-reset-code-error}'
                    ]
                ]);
            }
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-reset-error}', 'code' => 400]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }


    /**
     * Changes an identity
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function ChangeIdentity(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        if (!$member) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $payloadArray = $payload->ToArray();
        $property = $payloadArray['property'] ?? $post->{'property'};
        $code = $payloadArray['code'] ?? $post->{'code'};
        $value = $payloadArray['value'] ?? $post->{'value'};

        if (!$property || !$code || !$value) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        }

        if (($property === 'email' && $member->email === $value) || ($property === 'phone' && $member->phone === $value)) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        }

        if ($property === 'email' && Members::LoadByEmail($value)) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-with-email-exists}', 'code' => 400]);
        } elseif ($property === 'phone' && Members::LoadByPhone($value)) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-with-phone-exists}', 'code' => 400]);
        }

        try {

            if (!$member->UpdateIdentify($property, $code, $value)) {
                throw new InvalidArgumentException('#{auth-errors-member-update-error}', 400);
            }

            $session->member = $member->token;
            if (($res = $session->Save(true)) !== true) {
                /** @var \Colibri\Data\SqlClient\QueryInfo $res */
                throw new InvalidArgumentException($res->error, 400);
            }

        } catch (InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }


        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Changes a password
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function ChangePassword(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);

        $payloadArray = $payload->ToArray();
        $original = $payloadArray['original'] ?? $post->{'original'};
        $password = $payloadArray['password'] ?? $post->{'password'};
        $confirmation = $payloadArray['confirmation'] ?? $post->{'confirmation'};

        if (!$original || !$password || !$confirmation) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        }

        if (!$member->Authorize($original)) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-password-error}',
                'code' => 400,
                'validation' => [
                    'original' => '#{auth-errors-member-password-error}'
                ]
            ]);
        }

        if ($password != $confirmation) {
            return $this->Finish(400, 'Bad Request', [
                'message' => '#{auth-errors-member-password-not-confirmed}',
                'code' => 400,
                'validation' => [
                    'confirmation' => '#{auth-errors-member-password-not-confirmed}'
                ]
            ]);
        }

        try {

            $member->password = $password;
            if (($res = $member->Save(true)) !== true) {
                /** @var \Colibri\Data\SqlClient\QueryInfo $res */
                throw new InvalidArgumentException($res->error, 400);
            }

        } catch (InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Blocks a member account
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function BlockAccount(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        try {

            $member = Members::LoadByToken($session->member);
            $member->blocked = 1;
            if (($res = $member->Save(true)) !== true) {
                /** @var \Colibri\Data\SqlClient\QueryInfo $res */
                throw new InvalidArgumentException($res->error, 400);
            }

            $session->member = null;
            if (($res = $session->Save(true)) !== true) {
                /** @var \Colibri\Data\SqlClient\QueryInfo $res */
                throw new InvalidArgumentException($res->error, 400);
            }

        } catch (InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Toggles a two-factor authorization on or off
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function ToggleTwoFactorAuth(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        try {
            $member->two_factor = !$member->two_factor;
            if (($res = $member->Save(true)) !== true) {
                /** @var \Colibri\Data\SqlClient\QueryInfo $res */
                throw new InvalidArgumentException($res->error, 400);
            }
        } catch (InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Toggles a two-factor authorization on or off
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function ToggleTwoFactorAppAuth(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        try {
            if(!$member->two_factor_application) {
                $member->two_factor_application = TwoFactorHelper::Generate();
            } else {
                $member->two_factor_application = null;
            }
            
            if (($res = $member->Save(true)) !== true) {
                /** @var \Colibri\Data\SqlClient\QueryInfo $res */
                throw new InvalidArgumentException($res->error, 400);
            }
        } catch (InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }

        if($member->two_factor_application) {

            $totplink = 'otpauth://totp/'.Module::Instance()->application->key.':'.rawurlencode($member->email).'?secret='.$member->two_factor_application.'&issuer='.Module::Instance()->application->key.'&algorithm=SHA1&digits=6&period=30';
            
            $builder = new Builder(
                writer: new PngWriter(),
                writerOptions: [],
                validateResult: false,
                data: $totplink,
                encoding: new Encoding('UTF-8'),
                errorCorrectionLevel: ErrorCorrectionLevel::High,
                size: 300,
                margin: 10,
            );
    
            $qrcode = $builder->build();

            return $this->Finish(
                200,
                'ok',
                [
                    'session' => $session->ExportForUserInterface(), 
                    'code' => $member->two_factor_application,
                    'totp' => $totplink, 
                    'qrcode' => 'data:image/png;base64,' . base64_encode($qrcode->getString())
                ],
                'utf-8',
                [],
                [$session->GenerateCookie(true)]
            );
            
        } else {
    
            return $this->Finish(
                200,
                'ok',
                [
                    'session' => $session->ExportForUserInterface(), 
                ],
                'utf-8',
                [],
                [$session->GenerateCookie(true)]
            );
        }

    }
    /**
     * Toggles a two-factor authorization on or off
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function CheckTwoFactorAppAuth(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);

        $payloadArray = $payload->ToArray();
        $code = $payloadArray['code'] ?? $post->{'code'};

        return $this->Finish(
            200,
            'ok',
            [
                'session' => $session->ExportForUserInterface(),
                'checked' => TwoFactorHelper::Verify($member->two_factor_application, $code)
            ],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Updates a member profile
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function UpdateProfile(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        if (!$member) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $payloadArray = $payload->ToArray();
        $firstName = $payloadArray['first_name'] ?? $post->{'first_name'};
        $lastName = $payloadArray['last_name'] ?? $post->{'last_name'};
        $patronymic = $payloadArray['patronymic'] ?? $post->{'patronymic'};
        $gender = $payloadArray['gender'] ?? $post->{'gender'};
        $birthdate = $payloadArray['birthdate'] ?? $post->{'birthdate'};
        if (array_key_exists('avatar', $payloadArray) || $post->{'avatar'} !== null) {
            $avatar = $payloadArray['avatar'] ?? $post->{'avatar'};
        } else {
            // Profile edits without an avatar field must keep the current avatar.
            $avatar = $member->avatar;
        }

        if (!$firstName || !$lastName) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        }

        try {
            if (!$member->UpdateProfile($firstName, $lastName, $patronymic, $gender, $birthdate, $avatar)) {
                throw new InvalidArgumentException('#{auth-errors-member-error-profile}', 400);
            }
        } catch (InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }


    /**
     * Updates a password
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function UpdatePassword(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {
        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        if (!$member) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $payloadArray = $payload->ToArray();
        $currentPassword = $payloadArray['current'] ?? $post->{'current'};
        $newPassword = $payloadArray['new'] ?? $post->{'new'};

        if (!$currentPassword || !$newPassword) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-data-incorrect}', 'code' => 400]);
        }

        try {
            if (!$member->UpdatePassword($currentPassword, $newPassword)) {
                throw new InvalidArgumentException('#{auth-errors-member-error-password}', 400);
            }
        } catch (InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Returns a list of members for moderators and administrators
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function List(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        if (!$member) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $roles = $member->GetRoleNames();
        if (!$roles || $roles === ['user']) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $payloadArray = $payload->ToArray();
        $tokens = $payloadArray['tokens'] ?? $post->{'tokens'};

        $ret = [];
        $members = Members::LoadByTokens((array) $tokens);
        foreach ($members as $member) {
            /** @var Member $member */
            $ret[$member->token] = $member->ExportForUserInterface(true);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface(), 'list' => $ret],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Returns a list of roles
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function ListByRole(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        if (!$member) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $payloadArray = $payload->ToArray();
        $role = $payloadArray['role'] ?? $post->{'role'};
        if (!$role) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $ret = [];
        $members = Members::LoadByRole($role);
        foreach ($members as $member) {
            /** @var Member $member */
            $ret[$member->token] = $member->ExportForUserInterface(true);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface(), 'list' => $ret],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Searches for members
     * @param RequestCollection $get data from get request
     * @param RequestCollection $post a request post data
     * @param mixed $payload payload object in POST/PUT request
     * @return object
     * @public
     */
    public function Search(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $currentMember = Members::LoadByToken($session->member);
        if (!$currentMember) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        // if ($member->role === 'user') {
        //     return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        // }

        $payloadArray = $payload->ToArray();
        $term = $payloadArray['term'] ?? $post->{'term'};

        $ret = [];
        if(is_string($term)) {
            $found = Members::LoadByToken($term);
            if($found) {
                $ret[$found->token] = $found->ExportForUserInterface(true);
            } else {
                $found = Invitations::LoadByCode($term);
                if($found) {
                    $ret[$found->code] = $found->ExportForUserInterface();
                } else {

                    $members = Members::LoadByFilter(
                        -1, 
                        20, 
                        '(concat({last_name}, \' \', {first_name}, \' \', {patronymic}, \' \', {phone}, \' \', {email}) like \'%' . $term . '%\') and ({token} <> \''.$currentMember->token.'\')'
                    );
                    foreach ($members as $member) {
                        /** @var Member $member */
                        $ret[$member->token] = $member->ExportForUserInterface(true);
                    }
    
                    $invitations = Invitations::LoadByFilter(-1, 20, '(concat({fio}, \' \', {email}) like \'%' . $term . '%\') and ({code} <> \''.$currentMember->token.'\')');
                    foreach($invitations as $invite) {
                        $ret[$invite->token] = $invite->ExportForUserInterface();
                    }
                }
            }
        } elseif (is_array($term)) {
            // it is list of token
            foreach($term as $t) {
                $found = Members::LoadByToken($t);
                if($found) {
                    $ret[$found->token] = $found->ExportForUserInterface(true);
                }
                $found = Invitations::LoadByCode($t);
                if($found) {
                    $ret[$found->code] = $found->ExportForUserInterface();
                }
            }
        }
    
        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface(), 'list' => $ret],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Performs a mutation fo member data
     * @param RequestCollection $get
     * @param RequestCollection $post
     * @param PayloadCopy|null $payload
     * @return object
     * @public
     */
    public function PerformMutation(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        if (!$member) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        if (!$member->HasRole('administrator')) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $payloadArray = $payload->ToArray();
        $memberToken = $payloadArray['member'] ?? $post->{'member'};
        $mutation = $payloadArray['mutation'] ?? $post->{'mutation'};

        $member = Members::LoadByToken($memberToken);

        try {

            $member->Update($mutation);

            $data = [];
            foreach ($mutation as $key => $value) {
                $field = $member->Storage()->fields->$key;
                if ($field->type === 'bool') {
                    $data[] = $field->desc . ': ' . ($value ? '#{auth-bool-data-true}' : '#{auth-bool-data-false}');
                } else {
                    $data[] = $field->desc . ': ' . $value;
                }
            }

            $dataAsString = implode('<br />', $data);
            if (App::$moduleManager->Get('lang')) {
                /** @var \App\Modules\Lang\Module */
                $langModule = App::$moduleManager->Get('lang');
                $dataAsString = $langModule->ParseString($dataAsString);
            }

            $langModule = App::$moduleManager->{'lang'};
            $notice = Notices::LoadByName('administrator_reset' . ($langModule ? '_' . App::$moduleManager->{'lang'}->current : ''));
            $notice->Apply(['data' => $dataAsString, 'first_name' => $member->first_name]);
            Notices::Send($member->email, $notice);

        } catch (InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface(), 'member' => $member->ExportForUserInterface(true)],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Changes a member role
     * @param RequestCollection $get
     * @param RequestCollection $post
     * @param PayloadCopy|null $payload
     * @return object
     * @public
     */
    public function ChangeRole(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        if (!$member) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        if (!$member->HasRole('administrator')) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $payloadArray = $payload->ToArray();
        $memberEmail = $payloadArray['email'] ?? $post->{'email'};
        $memberRole = $payloadArray['role'] ?? $post->{'role'};

        $member = Members::LoadByEmail($memberEmail);
        if (!$member) {
            return $this->Finish(404, 'Not Found', ['message' => '#{auth-errors-member-not-found}', 'code' => 404]);
        }

        try {
            if (!$member->UpdateRole($memberRole)) {
                return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-role-incorrect}', 'code' => 500]);
            }
        } catch (\InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }

        $langModule = App::$moduleManager->{'lang'};
        $notice = Notices::LoadByName('administrator_invite' . ($langModule ? '_' . App::$moduleManager->{'lang'}->current : ''));
        if ($notice) {
            $notice->Apply(['first_name' => $member->first_name]);
            Notices::Send($member->email, $notice);
        } else {
            App::$log->warning('Auth role-change notification template is not configured');
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface(), 'member' => $member->ExportForUserInterface(true)],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Logout member from all windows
     * @param RequestCollection $get данные GET
     * @param RequestCollection $post данные POST
     * @param mixed $payload данные payload обьекта переданного через POST/PUT
     * @return object
     * @public
     * ! SECURITY PROBLEM: This action will force logout the member from all sessions using the provided token.
     */
    public function ForceLogout(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $result = [];
        $message = 'Result message';
        $code = 200;

        try {
            
            $session = Sessions::LoadFromRequest();
            if (!$session->member) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
            }

            
            /** @var \App\Modules\Auth\Models\Application|null $app */
            $app = Module::Instance()->application;
            if (!$app) {
                throw new InvalidArgumentException('Application not found', 404);
            }

            if(!$app->params->forcelogout) {
                throw new InvalidArgumentException('Function is not allowed', 403);
            }

            $payloadArray = $payload->ToArray();
            $token = $payloadArray['token'] ?? $post->{'token'};

            $loggedMember = Members::LoadByToken($session->member);
            if(!$loggedMember->blocked) {
                throw new InvalidArgumentException('Member blocked', 403);
            }
            $member = Members::LoadByToken($token);

            $roleFrom = $loggedMember->GetApplicationRole($app);
            $roleTo = $member->GetApplicationRole($app);

            if(!$roleFrom || !$roleTo) {
                throw new InvalidArgumentException('Function is not allowed', 403);
            }

            if($roleFrom->priority >= $roleTo->priority) {
                throw new InvalidArgumentException('Function is not allowed', 403);
            }

            $sessions = Sessions::LoadByMember($token);
            foreach ($sessions as $s) {
                /** @var \App\Modules\Auth\Models\Session $s */
                $s->member = null;
                $s->Save(true);
            }

        } catch (\InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => $e->getExceptionDataAsArray()]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }
                    
        return $this->Finish(
            $code,
            $message,
            $result,
            'utf-8'
        );

    }

    /**
     * Block account
     * @param RequestCollection $get данные GET
     * @param RequestCollection $post данные POST
     * @param mixed $payload данные payload обьекта переданного через POST/PUT
     * @return object
     * @public
     * ! SECURITY PROBLEM: This action will force logout the member from all sessions using the provided token and block the account.
     */
    public function ForceBlock(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        /** @var \App\Modules\Auth\Models\Application|null $app */
        $app = Module::Instance()->application;
        if (!$app) {
            throw new InvalidArgumentException('Application not found', 404);
        }

        if(!$app->params->forceblock) {
            throw new InvalidArgumentException('Function is not allowed', 403);
        }

        try {

            $payloadArray = $payload->ToArray();
            $token = $payloadArray['token'] ?? $post->{'token'};

            
            $loggedMember = Members::LoadByToken($session->member);
            if(!$loggedMember->blocked) {
                throw new InvalidArgumentException('Member blocked', 403);
            }
            $member = Members::LoadByToken($token);

            $roleFrom = $loggedMember->GetApplicationRole($app);
            $roleTo = $member->GetApplicationRole($app);

            if(!$roleFrom || !$roleTo) {
                throw new InvalidArgumentException('Function is not allowed', 403);
            }

            
            if($roleFrom->priority >= $roleTo->priority) {
                throw new InvalidArgumentException('Function is not allowed', 403);
            }

            $member->blocked = 1;
            if (($res = $member->Save(true)) !== true) {
                /** @var \Colibri\Data\SqlClient\QueryInfo $res */
                throw new InvalidArgumentException($res->error, 400);
            }

            $sessions = Sessions::LoadByMember($token);
            foreach ($sessions as $s) {
                /** @var \App\Modules\Auth\Models\Session $s */
                $s->member = null;
                $s->Save(true);
            }

        } catch (InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => Debug::Rout($e->getExceptionData())]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }

        return $this->Finish(
            200,
            'ok',
            ['session' => $session->ExportForUserInterface()],
            'utf-8',
            [],
            [$session->GenerateCookie(true)]
        );

    }

    /**
     * Request autologin for member
     * @param RequestCollection $get данные GET
     * @param RequestCollection $post данные POST
     * @param mixed $payload данные payload обьекта переданного через POST/PUT
     * @return object
     * @public
     */
    public function RequestAutologin(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $result = [];
        $message = 'Result message';
        $code = 200;

        try {
            
            $session = Sessions::LoadFromRequest();
            if (!$session->member) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
            }

            $app = Module::Instance()->application;
            if(!$app->params->autologin) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-autologin}', 'code' => 400]);
            }


            $payloadArray = $payload->ToArray();
            $token = $payloadArray['token'] ?? $post->{'token'};
            $returnTo = $payloadArray['return'] ?? $post->{'return'};
            if(!$token) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-provide-token}', 'code' => 400]);
            }

            $member = Members::LoadByToken($token);
            if(!$member) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-found}', 'code' => 400]);
            }

            $autologin = AutoLogins::CreateForMember($app, $member, $returnTo);
            $result['link'] = $autologin->GenerateLink();
            $result['session'] = $session->ExportForUserInterface();

        } catch (\InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => $e->getExceptionDataAsArray()]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }
            
        return $this->Finish(
            $code,
            $message,
            $result,
            'utf-8'
        );

    }


    /**
     * Decrypts message encrypted by my public key
     * @param RequestCollection $get данные GET
     * @param RequestCollection $post данные POST
     * @param mixed $payload данные payload обьекта переданного через POST/PUT
     * @return object
     * @public
     */
    public function DecryptMessage(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $result = [];
        $message = 'Result message';
        $code = 200;

        try {
            
            $session = Sessions::LoadFromRequest();
            if (!$session->member) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
            }

            $payloadArray = $payload->ToArray();
            $message = $payloadArray['message'] ?? $post->{'message'};

            $member = Members::LoadByToken($session->member);
            $result['decrypted'] = $member->Decrypt($message);


        } catch (\InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => $e->getExceptionDataAsArray()]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }
            
        return $this->Finish(
            $code,
            $message,
            $result,
            'utf-8'
        );

    }
    
    /**
     * Encrypts a message
     * @param RequestCollection $get данные GET
     * @param RequestCollection $post данные POST
     * @param mixed $payload данные payload обьекта переданного через POST/PUT
     * @return object
     * @public
     */
    public function EncryptMessage(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $result = [];
        $message = 'Result message';
        $code = 200;

        try {
            
            $session = Sessions::LoadFromRequest();
            if (!$session->member) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
            }

            $payloadArray = $payload->ToArray();
            $message = $payloadArray['message'] ?? $post->{'message'};
            $formember = $payloadArray['for'] ?? $post->{'for'};

            $member = Members::LoadByToken($session->member);
            if(!$member) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-autologin}', 'code' => 400]);
            }

            $formember = Members::LoadByToken($formember);
            $result['encrypted'] = $formember->Encrypt($message);


        } catch (\InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => $e->getExceptionDataAsArray()]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }
            
        return $this->Finish(
            $code,
            $message,
            $result,
            'utf-8'
        );

    }
    
    /**
     * Saves a local public key for member
     * @param RequestCollection $get данные GET
     * @param RequestCollection $post данные POST
     * @param mixed $payload данные payload обьекта переданного через POST/PUT
     * @return object
     * @public
     */
    public function SaveLocalPublicKey(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $result = [];
        $message = 'Result message';
        $code = 200;

         try {
            
            $session = Sessions::LoadFromRequest();
            if (!$session->member) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
            }

            $payloadArray = $payload->ToArray();
            $public = $payloadArray['public'] ?? $post->{'public'};

            $member = Members::LoadByToken($session->member);
            if(!$member) {
                return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-autologin}', 'code' => 400]);
            }

            $member->SetLocalPublicKey($public);


        } catch (\InvalidArgumentException $e) {
            return $this->Finish(400, 'Bad request', ['message' => $e->getMessage(), 'code' => 400]);
        } catch (ValidationException $e) {
            return $this->Finish(500, 'Application validation error', ['message' => $e->getMessage(), 'code' => 400, 'data' => $e->getExceptionDataAsArray()]);
        } catch (Throwable $e) {
            return $this->Finish(500, 'Application error', ['message' => $e->getMessage(), 'code' => 500]);
        }
            
        return $this->Finish(
            $code,
            $message,
            $result,
            'utf-8'
        );

    }

    
    
    /**
     * Create the device credentials
     * @param RequestCollection $get данные GET
     * @param RequestCollection $post данные POST
     * @param mixed $payload данные payload обьекта переданного через POST/PUT
     * @return object
     * @public
     */
    public function CreateDevice(RequestCollection $get, RequestCollection $post, ? PayloadCopy $payload = null): object
    {

        $result = [];
        $message = 'Result message';
        $code = 200;

        $session = Sessions::LoadFromRequest();
        if (!$session->member) {
            return $this->Finish(400, 'Bad Request', ['message' => '#{auth-errors-member-not-logged}', 'code' => 400]);
        }

        $member = Members::LoadByToken($session->member);
        if (!$member) {
            return $this->Finish(500, 'Application error', ['message' => '#{auth-errors-member-data-consistency}', 'code' => 500]);
        }

        $payloadArray = $payload->ToArray();
        $credentials = $payloadArray['credentials'] ?? $post->{'credentials'};

        $device = Devices::LoadEmpty();
        $device->token = $member->token;
        $device->device = $credentials['deviceId'] ?? '';
        $device->rawid = $credentials['rawId'] ?? '';
        $device->Save(true);
            
        return $this->Finish(
            $code,
            $message,
            $result,
            'utf-8'
        );

    }


    
}