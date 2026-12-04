/**
 * Login form component for the Auth module
 * @class
 * @extends {Colibri.UI.Component}
 * @memberof App.Modules.Auth.Components
 */
App.Modules.Auth.Components.LoginForm = class extends Colibri.UI.Component  {

    /**
     * Active OAuth transaction, if this form requires fresh authentication.
     * @var {String|null}
     * @private
     * @ignore
     */
    _oidcTransaction = null;

    /**
     * Current OAuth authentication phase.
     * @var {String}
     * @private
     * @ignore
     */
    _oidcPhase = 'password';

    /**
     * Password-reset links container.
     * @var {Colibri.UI.FlexBox|null}
     * @private
     * @ignore
     */
    _linksContainer = null;

    /**
     * Registration links container.
     * @var {Colibri.UI.FlexBox|null}
     * @private
     * @ignore
     */
    _registerContainer = null;

    /**
     * Current dynamically rendered OAuth verification field.
     * @var {Colibri.UI.Forms.Field|null}
     * @private
     * @ignore
     */
    _oidcCode = null;

    /**
     * @constructor
     * @param {string} name name of component
     * @param {Element|Colibri.UI.component} container container of component
     */
    constructor(name, container) {
        /* создаем компонент и передаем шаблон */
        super(name, container, Colibri.UI.Templates['App.Modules.Auth.Components.LoginForm']);
 
        this.AddClass('app-auth-form-component'); 
        this.AddClass('app-auth-login-form-component'); 

        this._form = this.Children('form-container/form');
        this._validator = new Colibri.UI.SimpleFormValidator(this._form); 
   
        this._loginButton = this.Children('button-container/login');
        this._registerButton = this.Children('button-container2/register');
        this._resetButton = this.Children('links-container/reset');
        this._buttonContainerFingerprint = this.Children('button-container/fingerprint');
        this._linksContainer = this.Children('links-container');
        this._registerContainer = this.Children('button-container2');
        

        this._timerContainer = this.Children('timer-container');
        this._timer = this.Children('timer-container/timer');
        this._timerTemplate = this._timer.value;
        this._requestCode = this.Children('timer-container/request-code-again');

        this._timeLeft = 60;
        this._timer.value = this._timerTemplate.replaceAll('%s', this._timeLeft);
        
        this._registerButton.AddHandler('Clicked', this.__registerButtonClicked, false, this);
        this._resetButton.AddHandler('Clicked', this.__resetButtonClicked, false, this);
        this._loginButton.AddHandler('Clicked', this.__loginFormLoginButtonClicked, false, this);
        this._requestCode.AddHandler('Clicked', this.__requestCodeAgainClicked, false, this);
        this._buttonContainerFingerprint.AddHandler('Clicked', this.__buttonContainerFingerprintClicked, false, this);

        const transaction = new URLSearchParams(location.search).get('oidc');
        if (/^[a-f0-9]{48}$/.test(transaction || '')) {
            this._oidcTransaction = transaction;
            this._linksContainer.shown = false;
            this._registerContainer.shown = false;
            this._buttonContainerFingerprint.shown = false;
            this._renderFields(false);
        } else {
            Auth.App.Settings().then((settings) => {
                this._renderFields(settings.params.askforemail);
                this._buttonContainerFingerprint.shown = settings.params.enable_device_authentification;
                if(settings.params.enable_device_authentification) {
                    this.__buttonContainerFingerprintClicked(null, null);
                }
            });
        }

    } 

    /**
     * @ignore
     * @private
     */
    _renderFields(withEmail) {
        const fields = {
            login: {
                component: 'Text', 
                desc: '#{auth-loginform-login-desc}',
                params: {   
                    required: true,
                    readonly: false,
                    validate: [
                        { 
                            message: '#{auth-loginform-login-validation1}',
                            method: '(field, validator) => !!field.value'
                        }
                    ]
                }, 
                attrs: {
                    width: '100%'
                }
            },
            email: {
                component: 'Text', 
                desc: '#{auth-loginform-email-desc}',
                params: {   
                    required: true,
                    readonly: false,
                    validate: [
                        { 
                            message: '#{auth-loginform-email-validation1}',
                            method: '(field, validator) => !!field.value'
                        },
                        {
                            message: '#{auth-loginform-email-validation2}',
                            method: '(field, validator) => field.value.isEmail()'
                        }
                    ]
                }, 
                attrs: {
                    width: '100%'
                }
            },
            password: {
                component: 'Password',
                desc: '#{auth-loginform-password-desc}',
                params: {
                    required: true,
                    readonly: false,
                    validate: [
                        {
                            message: '#{auth-loginform-password-validation1}',
                            method: '(field, validator) => !!field.value'
                        }
                    ],
                    eyeicon: true                        
                },
                attrs: {
                    width: '100%'
                }
            },
            code: {
                component: 'Text',
                desc: '#{auth-loginform-code-desc}',
                params: {
                    hidden: true,
                    required: true,
                    readonly: false,
                    validate: [
                        {
                            message: '#{auth-loginform-code-validation1}',
                            method: '(field, validator) => !!field.value && field.value.length === 6'
                        }
                    ],
                },
                attrs: {
                    width: '100%'
                }
            }
        };
        if(!withEmail) {
            delete fields.email;
        } else {
            delete fields.login;
        }
        this._form.fields = fields;
    }
    
    /**
     * Event handler for the reset button click event 
     * @param {Colibri.UI.Event} event event object
     * @param {object} args event arguments
     * @returns {boolean|void} return false to stop event propagation
     * @private
     * @ignore
     */
    __resetButtonClicked(event, args) {
        return this.Dispatch('ResetButtonClicked', args);
    }

    /**
     * Event handler for the register button click event 
     * @param {Colibri.UI.Event} event event object
     * @param {object} args event arguments
     * @returns {boolean|void} return false to stop event propagation
     * @private
     * @ignore
     */
    __registerButtonClicked(event, args) {
        return this.Dispatch('RegisterButtonClicked', args);
    }

    /**
     * Event handler for the fingerprint button click event
     * @param {Colibri.UI.Event} event event object
     * @param {object} args event arguments
     * @returns {boolean|void} return false to stop event propagation
     * @private
     * @ignore
     */
    __buttonContainerFingerprintClicked(event, args) {
        App.Device.Auth.IsAvailable().then(() => {
            App.Device.Auth.Authenticate().then((credentials) => {
                this.LoginByCreds(credentials);
            });
        }).catch(() => {
            this._buttonContainerFingerprint.shown = false;
        });
    }

    /**
     * @ignore
     * @private
     * @param {Colibri.Events.Event} event event object
     * @param {*} args event arguments
     */ 
    __requestCodeAgainClicked(event, args) {
        this._form.enabled = false;
        this.Login(true);
    }

    /** 
     * @protected
     * @ignore
     */
    _registerEvents() {
        this.RegisterEvent('RegisterButtonClicked', true, 'Когда нажата кнопка регистрации');
        this.RegisterEvent('ResetButtonClicked', true, 'Когда нажата кнопка восстановления пароля');
    }

    /**
     * Shows the component
     * @type {boolean}
     */
    set shown(value) {
        super.shown = value;
        this._form.Focus();
    }

    /**
     * Event handler for the login button click event
     * @param {Colibri.Events.Event} event event object
     * @param {*} args event arguments
     * @returns {boolean|void} return false to stop event propagation
     * @ignore
     * @private
     */ 
    __loginFormLoginButtonClicked(event, args) {

        if(!this._validator.ValidateAll()) {

            const component = this._form.container.querySelector('.app-validate-error').tag('component');
            if(component) {
                component.Focus();
            }

            return;
        }

        this.Login();

    }

    /**
     * @private
     * @ignore
     */
    _startTimer() {
        this._timerContainer.shown = true;
        this._timer.shown = true;
        this._requestCode.shown = false;
        this._timeLeft = 60;
        this._timer.value = this._timerTemplate.replaceAll('%s', this._timeLeft);
        Colibri.Common.StartTimer('request-code-timer', 1000, () => {
            if(this._timeLeft <= 2) {
                Colibri.Common.StopTimer('request-code-timer');
                this._timer.shown = false;
                this._requestCode.shown = true;
                return;
            }
            this._timeLeft --;
            this._timer.shown = true;
            this._requestCode.shown = false;
            this._timer.value = this._timerTemplate.replaceAll('%s', this._timeLeft);
        });
    }

    /**
     * Login method to authenticate the user with the provided credentials
     * @param {boolean} [rerequestCode=false] - Flag indicating whether to re-request the code for two-factor authentication
     * @public
     */
    Login(rerequestCode = false) {
        if (this._oidcTransaction) {
            this._loginOidc();
            return;
        }
        const value = Object.cloneRecursive(this._form.value);
        this._form.enabled = false;
        this._loginButton.enabled = false;
        Auth.Session.Login(value.login ?? value.email, value.password, !rerequestCode ? (value.code ?? null) : null).then((sessionAndCode) => {
            let session = sessionAndCode;
            let code = 206;
            if(sessionAndCode?.code) {
                session = sessionAndCode.session;
                code = sessionAndCode.code;
            }
            this._form.enabled = true;
            this._loginButton.enabled = true;

            if(!session && code === 206) { // 2-х факторка
                const fields = Object.cloneRecursive(this._form.fields);
                fields.login && (fields.login.params.readonly = true);
                fields.email && (fields.email.params.readonly = true);
                fields.password.params.readonly = true;
                fields.code.params.hidden = false;
                this._form.fields = fields;
                this._form.value = value;
                this._form.Children('code').Focus();

                this._confirming = false;
                this._startTimer();
            } else if(!session && code === 207) {
                const fields = Object.cloneRecursive(this._form.fields);
                fields.login && (fields.login.params.readonly = true);
                fields.email && (fields.email.params.readonly = true);
                fields.password.params.readonly = true;
                fields.code.params.hidden = false;
                fields.code.desc = '#{auth-loginform-appcode-desc}';
                this._form.fields = fields;
                this._form.value = value;
                this._form.Children('code').Focus();

                this._confirming = false;
                this._startTimer();
            }

        }).catch(response => {
            response.result = (typeof response.result === 'string' ? JSON.parse(response.result) : response.result);
            this._validator.Invalidate('form', response.result.message);
            this._form.enabled = true;
            this._loginButton.enabled = true;
            this._form.Focus();
        });
    }

    /**
     * Delivers an OAuth form_post authorization response to the registered redirect URI.
     * @private
     * @ignore
     * @param {String} action Registered redirect URI.
     * @param {Object} fields Authorization response parameters.
     * @returns {void}
     */
    _postOidcResponse(action, fields) {
        // A top-level form submission is required by the OAuth form_post response mode.
        const form = document.createElement('form');
        form.method = 'post';
        form.action = action;
        form.style.display = 'none';
        Object.entries(fields).forEach(([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = String(value);
            form.appendChild(input);
        });
        document.body.appendChild(form);
        form.submit();
    }

    /**
     * Submits only the credentials required by the current OAuth phase.
     * @private
     * @ignore
     * @returns {void}
     */
    _loginOidc() {
        const value = this._form.value;
        const params = {transaction: this._oidcTransaction};
        if (this._oidcPhase === 'password') {
            params.login = value.login;
            params.password = value.password;
        } else {
            params.code = value.code;
        }
        this._form.enabled = false;
        this._loginButton.enabled = false;
        Auth.Authenticate(params).then(response => {
            const result = response.result;
            this._form.value = {};
            if (result?.stage === 'complete' && typeof result.redirect === 'string') {
                if (result.method === 'post') {
                    this._postOidcResponse(result.redirect, result.fields ?? {});
                } else {
                    window.location.assign(result.redirect);
                }
                return;
            }
            if (result?.stage !== 'totp' && result?.stage !== 'email') {
                throw new Error('Invalid OAuth authentication response');
            }
            this._oidcPhase = result.stage;
            const fields = Object.cloneRecursive(this._form.fields);
            fields.login.params.hidden = true;
            fields.password.params.hidden = true;
            fields.code.params.hidden = false;
            fields.code.desc = result.stage === 'totp'
                ? '#{auth-loginform-appcode-desc}'
                : '#{auth-loginform-code-desc}';
            fields.code.params.validate[0].message = '#{auth-loginform-oidc-code-validation}';
            fields.code.params.validate[0].method = '(field) => /^[0-9]{6}$/.test(field.value ?? "")';
            this._form.fields = fields;
            this._oidcCode = this._form.Children('code');
            this._form.enabled = true;
            this._loginButton.enabled = true;
            this._oidcCode.Focus();
        }).catch(response => {
            let message = '#{auth-loginform-oidc-unavailable}';
            if (response?.result?.error === 'invalid_grant') {
                message = '#{auth-loginform-oidc-invalid}';
            } else if (response?.result?.error === 'invalid_request' || response?.result?.error === 'access_denied') {
                message = '#{auth-loginform-oidc-restart}';
            } else if (response?.result?.error === 'slow_down') {
                message = '#{auth-loginform-oidc-rate-limit}';
            }
            this._validator.Invalidate('form', message);
            this._form.enabled = true;
            this._loginButton.enabled = true;
            this._form.Focus();
        });
    }
    
    /**
     * Login method to authenticate the user with the provided credentials
     * @param {object} credentials - The credentials object containing the necessary authentication information
     * @public
     */
    LoginByCreds(credentials) {
        const value = Object.cloneRecursive(this._form.value);
        this._form.enabled = false;
        this._loginButton.enabled = false;
        Auth.Session.LoginByCreds(credentials).then((session) => {
            this._form.enabled = true;
            this._loginButton.enabled = true;
        }).catch(response => {
            response.result = (typeof response.result === 'string' ? JSON.parse(response.result) : response.result);
            this._validator.Invalidate('form', response.result.message);
            this._form.enabled = true;
            this._loginButton.enabled = true;
            this._form.Focus();
        });
    }

}