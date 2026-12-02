/**
 * Sign-in panel hosting the Auth login, registration and password reset forms
 * @class
 * @extends Colibri.UI.FlexBox
 * @memberof App.Modules.Auth.Components
 */
App.Modules.Auth.Components.SignInPanel = class extends Colibri.UI.FlexBox {

	/**
	 * Active Auth form.
	 * @var {Colibri.UI.Component|null}
	 * @private
	 * @ignore
	 */
	_form = null;

	/**
	 * Container for the active Auth form.
	 * @var {Colibri.UI.FlexBox|null}
	 * @private
	 * @ignore
	 */
	_formHost = null;

	/**
	 * Active Auth form type.
	 * @var {String|null}
	 * @private
	 * @ignore
	 */
	_formType = null;
	
	/**
	 * @constructor
	 * @param {string} name name of component
	 * @param {Element|Colibri.UI.component} container container of component
	 */
	constructor(name, container) {
		super(name, container, Colibri.UI.Templates['App.Modules.Auth.Components.SignInPanel']);
		this.AddClass('app-modules-auth-components-signinpanel');
		this._formHost = this.Children('form-host');
		this._showForm('login');
	}

	/**
	 * Shows the login form again, discarding a registration or reset form.
	 * @returns {void}
	 * @public
	 */
	Reset() {
		this._showForm('login');
	}

	/**
	 * Creates and displays the requested Auth form.
	 * @param {String} formType Auth form type.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_showForm(formType) {
		if (this._form && this._formType === formType) {
			return;
		}
		this._disposeForm();

		const forms = {
			login: App.Modules.Auth.Components.LoginForm,
			register: App.Modules.Auth.Components.RegisterForm,
			reset: App.Modules.Auth.Components.ResetForm
		};
		const FormComponent = forms[formType];
		if (!FormComponent) {
			return;
		}

		this._formType = formType;
		this._form = new FormComponent('auth-form', this._formHost);
		if (formType === 'login') {
			this._form.AddHandler('RegisterButtonClicked', this.__registerRequested, false, this);
			this._form.AddHandler('ResetButtonClicked', this.__resetRequested, false, this);
		} else {
			this._form.AddHandler('LoginButtonClicked', this.__loginRequested, false, this);
			if (formType === 'register') {
				this._form.AddHandler('ExternalValidation', this.__registrationExternalValidation, false, this);
			}
		}
		this._form.Show();
	}

	/**
	 * Disposes the active Auth form.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_disposeForm() {
		if (this._form) {
			this._form.Dispose();
		}
		this._form = null;
		this._formType = null;
	}

	/**
	 * Opens the registration form.
	 * @param {Colibri.Events.Event} event Event object.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__registerRequested(event, args) {
		this._showForm('register');
	}

	/**
	 * Opens the password-reset form.
	 * @param {Colibri.Events.Event} event Event object.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__resetRequested(event, args) {
		this._showForm('reset');
	}

	/**
	 * Returns to the login form.
	 * @param {Colibri.Events.Event} event Event object.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__loginRequested(event, args) {
		this._showForm('login');
	}

	/**
	* Lets Auth handle registration validation when the form is submitted.
	 * @param {Colibri.Events.Event} event Event object.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__registrationExternalValidation(event, args) {
		if (args?.submit) {
			args.submit.enabled = true;
		}
	}

}