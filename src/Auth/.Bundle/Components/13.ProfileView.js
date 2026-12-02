/**
 * Full-page profile of the authenticated member on the standalone profile site.
 * @class
 * @extends Colibri.UI.FlexBox
 * @memberof App.Modules.Auth.Components
 */
App.Modules.Auth.Components.ProfileView = class extends Colibri.UI.FlexBox {

	/**
	 * Heading displaying the member's full name.
	 * @var {Colibri.UI.H2|null}
	 * @private
	 * @ignore
	 */
	_title = null;

	/**
	 * Error message line.
	 * @var {Colibri.UI.TextSpan|null}
	 * @private
	 * @ignore
	 */
	_error = null;

	/**
	 * Avatar image.
	 * @var {Colibri.UI.Image|null}
	 * @private
	 * @ignore
	 */
	_avatar = null;

	/**
	 * Initials shown when the member has no avatar.
	 * @var {Colibri.UI.TextSpan|null}
	 * @private
	 * @ignore
	 */
	_initials = null;

	/**
	 * Button choosing a new avatar image.
	 * @var {Colibri.UI.UploadButton|null}
	 * @private
	 * @ignore
	 */
	_avatarUpload = null;

	/**
	 * Read-only member contact and personal fields.
	 * @var {Colibri.UI.FieldsViewer|null}
	 * @private
	 * @ignore
	 */
	_fields = null;

	/**
	 * Button opening the profile editor.
	 * @var {Colibri.UI.SimpleButton|null}
	 * @private
	 * @ignore
	 */
	_editProfile = null;

	/**
	 * Button opening the password change form.
	 * @var {Colibri.UI.SimpleButton|null}
	 * @private
	 * @ignore
	 */
	_changePassword = null;

	/**
	 * Button opening the email change form.
	 * @var {Colibri.UI.SimpleButton|null}
	 * @private
	 * @ignore
	 */
	_changeEmail = null;

	/**
	 * Button opening the phone change form.
	 * @var {Colibri.UI.SimpleButton|null}
	 * @private
	 * @ignore
	 */
	_changePhone = null;

	/**
	 * Security settings block.
	 * @var {Colibri.UI.FlexBox|null}
	 * @private
	 * @ignore
	 */
	_security = null;

	/**
	 * Two-factor authentication toggle.
	 * @var {Colibri.UI.Checkbox|null}
	 * @private
	 * @ignore
	 */
	_twoFactor = null;

	/**
	 * Authenticator application toggle.
	 * @var {Colibri.UI.Checkbox|null}
	 * @private
	 * @ignore
	 */
	_twoFactorApp = null;

	/**
	 * Button ending the current session.
	 * @var {Colibri.UI.SimpleButton|null}
	 * @private
	 * @ignore
	 */
	_logout = null;

	/**
	 * Button ending all member sessions.
	 * @var {Colibri.UI.SimpleButton|null}
	 * @private
	 * @ignore
	 */
	_logoutAll = null;

	/**
	 * Window hosting Auth profile forms.
	 * @var {App.Modules.Auth.Windows.ProfileDialog|null}
	 * @private
	 * @ignore
	 */
	_dialog = null;

	/**
	 * Auth member data rendered by the panel.
	 * @var {Object|null}
	 * @private
	 * @ignore
	 */
	_member = null;

	/**
	 * Whether an operation is running.
	 * @var {Boolean}
	 * @private
	 * @ignore
	 */
	_busy = false;

	/**
	 * @constructor
	 * @param {String} name Component name.
	 * @param {Element|Colibri.UI.Component} container Component container.
	 * @public
	 */
	constructor(name, container) {
		super(name, container, Colibri.UI.Templates['App.Modules.Auth.Components.ProfileView']);
		this.AddClass('app-modules-auth-components-profileview');

		this._title = this.Children('panel/header/heading/title');
		this._error = this.Children('panel/error');
		this._avatar = this.Children('panel/identity/avatar-box/avatar-frame/avatar');
		this._initials = this.Children('panel/identity/avatar-box/avatar-frame/initials');
		this._avatarUpload = this.Children('panel/identity/avatar-box/avatar-upload');
		this._fields = this.Children('panel/identity/fields');
		this._editProfile = this.Children('panel/profile-actions/edit-profile');
		this._changePassword = this.Children('panel/profile-actions/change-password');
		this._changeEmail = this.Children('panel/profile-actions/change-email');
		this._changePhone = this.Children('panel/profile-actions/change-phone');
		this._security = this.Children('panel/security');
		this._twoFactor = this.Children('panel/security/two-factor');
		this._twoFactorApp = this.Children('panel/security/two-factor-app');
		this._logout = this.Children('panel/session/logout');
		this._logoutAll = this.Children('panel/session/logout-all');

		this._avatarUpload.AddHandler('Changed', this.__avatarUploadChanged, false, this);
		this._editProfile.AddHandler('Clicked', this.__editProfileClicked, false, this);
		this._changePassword.AddHandler('Clicked', this.__changePasswordClicked, false, this);
		this._changeEmail.AddHandler('Clicked', this.__changeEmailClicked, false, this);
		this._changePhone.AddHandler('Clicked', this.__changePhoneClicked, false, this);
		this._twoFactor.AddHandler('Changed', this.__twoFactorChanged, false, this);
		this._twoFactorApp.AddHandler('Changed', this.__twoFactorAppChanged, false, this);
		this._logout.AddHandler('Clicked', this.__logoutClicked, false, this);
		this._logoutAll.AddHandler('Clicked', this.__logoutAllClicked, false, this);

		this.binding = 'app.auth.session.member';
	}

	/**
	 * Auth member data rendered by the panel.
	 * @type {Object|null}
	 * @public
	 */
	get value() {
		return this._member;
	}

	/**
	 * Auth member data rendered by the panel.
	 * @type {Object|null}
	 * @public
	 */
	set value(value) {
		this._member = this._convertProperty('Object', value) || null;
		this._showValue();
	}

	/**
	 * Error message shown above the profile details.
	 * @type {String}
	 * @public
	 */
	get error() {
		return this._error.value;
	}

	/**
	 * Error message shown above the profile details.
	 * @type {String}
	 * @public
	 */
	set error(value) {
		this._error.value = this._convertProperty('String', value || '');
		this._showError();
	}

	/**
	 * Shows the error line only when it has text.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_showError() {
		this._error.shown = String(this._error.value || '') !== '';
	}

	/**
	 * Whether an operation is running.
	 * @type {Boolean}
	 * @public
	 */
	get busy() {
		return this._busy;
	}

	/**
	 * Whether an operation is running.
	 * @type {Boolean}
	 * @public
	 */
	set busy(value) {
		this._busy = this._convertProperty('Boolean', value);
		this._showBusy();
	}

	/**
	 * Disables actions while an operation is running.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_showBusy() {
		for (const control of [this._avatarUpload, this._editProfile, this._changePassword, this._changeEmail, this._changePhone, this._twoFactor, this._twoFactorApp]) {
			control.enabled = !this._busy;
		}
	}

	/**
	 * Renders the Auth member bound at app.auth.session.member.
	 * @param {Object|null} data Auth member data.
	 * @param {String|null} path Changed store path.
	 * @returns {void}
	 * @protected
	 */
	__renderBoundedValues(data, path) {
		this.value = data && typeof data === 'object' ? data : null;
	}

	/**
	 * Renders the member data and the Auth application options.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_showValue() {
		const member = this._member || {};
		const fullName = [member.last_name, member.first_name, member.patronymic]
			.map(part => String(part ?? '').trim())
			.filter(Boolean)
			.join(' ');
		this._title.value = fullName;
		this._initials.value = [member.first_name, member.last_name]
			.map(part => String(part ?? '').trim().charAt(0).toUpperCase())
			.join('');
		this._showAvatar(member);

		this._fields.value = {
			email: String(member.email ?? ''),
			phone: String(member.phone ?? ''),
			birthdate: this._formatDate(member.birthdate),
			gender: this._genderTitle(member.gender)
		};

		this._twoFactor.checked = Number(member.two_factor) === 1;
		this._twoFactorApp.checked = Number(member.two_factor_application) === 1;
		this._showSettings();
	}

	/**
	 * Shows the avatar image or the member initials.
	 * @param {Object} member Auth member data.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_showAvatar(member) {
		const expectedUrl = Auth.AvatarUrl(member);
		this._avatar.shown = false;
		this._initials.shown = true;
		Auth.LoadAvatar(member).then(url => {
			if (!url || url !== Auth.AvatarUrl(this._member)) {
				return;
			}
			this._avatar.source = 'url("' + url + '")';
			this._avatar.shown = true;
			this._initials.shown = false;
		});
	}

	/**
	 * Applies Auth application options to contact and security controls.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_showSettings() {
		Auth.App.Settings().then(settings => {
			const params = settings?.params || {};
			this._changeEmail.shown = Boolean(params.askforemail);
			this._changePhone.shown = Boolean(params.askforphone);
			this._twoFactor.shown = Boolean(params.enable_two_factor_authentication ?? params.enable_two_factor_authentification);
			this._twoFactorApp.shown = Boolean(params.enable_two_factor_authentification_applications);
			this._security.shown = this._twoFactor.shown || this._twoFactorApp.shown;
		}).catch(error => {
			this._security.shown = false;
			this.error = this._errorMessage(error);
		});
	}

	/**
	 * Formats a birth date for display.
	 * @param {String|null} value Stored birth date.
	 * @returns {String} Localized date or an empty string.
	 * @private
	 * @ignore
	 */
	_formatDate(value) {
		if (!value) {
			return '';
		}
		const date = String(value).toDate();
		return date instanceof Date && !isNaN(date) ? date.toLocaleDateString(App.DateFormat || undefined) : String(value);
	}

	/**
	 * Returns the translated gender title.
	 * @param {String|Object|null} gender Stored gender value.
	 * @returns {String} Gender title or an empty string.
	 * @private
	 * @ignore
	 */
	_genderTitle(gender) {
		const value = gender?.value ?? gender;
		if (value === 'male') {
			return '#{auth-components-profileview-gender-male}';
		}
		if (value === 'female') {
			return '#{auth-components-profileview-gender-female}';
		}
		return '';
	}

	/**
	 * Converts an Auth error into a displayable message.
	 * @param {*} error Rejected request value.
	 * @returns {String} Error message.
	 * @private
	 * @ignore
	 */
	_errorMessage(error) {
		let result = error?.result;
		if (typeof result === 'string') {
			try {
				result = JSON.parse(result);
			} catch {
				result = { message: result };
			}
		}
		return result?.message || error?.message || '#{auth-components-profileview-error}';
	}

	/**
	 * Runs a profile operation with busy state and error reporting.
	 * @param {Function} operation Operation returning a Promise.
	 * @returns {Promise<void>} Resolves after the operation finishes.
	 * @private
	 * @ignore
	 * @async
	 */
	async _run(operation) {
		if (this._busy) {
			return;
		}
		this.error = '';
		this.busy = true;
		try {
			await operation();
		} catch (error) {
			if (error !== null) {
				this.error = this._errorMessage(error);
			}
		} finally {
			this.busy = false;
			this._showValue();
		}
	}

	/**
	 * Crops the chosen image and stores it as the member avatar.
	 * @param {Colibri.Events.Event} event Upload event.
	 * @param {Object} args Chosen files and validation errors.
	 * @returns {Promise<void>} Resolves after the avatar is updated.
	 * @private
	 * @ignore
	 * @async
	 */
	async __avatarUploadChanged(event, args) {
		if (args?.errors?.length) {
			this.error = args.errors[0].error;
			return;
		}
		const file = args?.success?.[0];
		if (!file) {
			return;
		}
		await this._run(async () => {
			const preview = await Colibri.Common.Graphics.CreatePreviewCrop(file, 'avatar.png', 300, 300);
			await Auth.UpdateAvatar(preview);
		});
	}

	/**
	 * Opens a remote Auth form and shows a failure in the panel.
	 * @param {String} title Dialog title.
	 * @param {String} className Fully qualified Auth form class name.
	 * @param {Object} attrs Form properties.
	 * @param {Object|null} value Initial form value.
	 * @returns {Promise<Object|null>} Form result or null when it was not completed.
	 * @private
	 * @ignore
	 * @async
	 */
	_openAuthForm(title, className, attrs, value) {
		this.error = '';
		if (!this._dialog) {
			this._dialog = new App.Modules.Auth.Windows.ProfileDialog(this.name + '-dialog', document.body, 480);
		}
		return this._dialog.Open(title, className, attrs, value).catch(error => {
			this.error = error?.message || '#{auth-components-profileview-error}';
			return null;
		});
	}

	/**
	 * Opens the Auth profile editor.
	 * @param {Colibri.Events.Event} event Click event.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__editProfileClicked(event, args) {
		const member = this._member || {};
		this._openAuthForm(
			'#{auth-components-profileview-edit-profile}',
			'App.Modules.Auth.Components.ProfileForm',
			{ simple: false },
			{
				first_name: member.first_name,
				last_name: member.last_name,
				patronymic: member.patronymic,
				birthdate: member.birthdate,
				gender: member.gender
			}
		);
	}

	/**
	 * Opens the Auth password change form.
	 * @param {Colibri.Events.Event} event Click event.
	 * @param {Object} args Event arguments.
	 * @returns {Promise<void>} Resolves after the form is closed.
	 * @private
	 * @ignore
	 * @async
	 */
	async __changePasswordClicked(event, args) {
		const result = await this._openAuthForm(
			'#{auth-components-profileview-change-password}',
			'App.Modules.Auth.Components.ChangePassForm',
			{},
			{}
		);
		if (result) {
			App.Notices.Add(new Colibri.UI.Notice('#{auth-components-profileview-password-changed}', Colibri.UI.Notice.Success));
		}
	}

	/**
	 * Opens the Auth form changing an identity property.
	 * @param {String} property Identity property: email or phone.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_changeIdentity(property) {
		const texts = {
			email: {
				title: '#{auth-components-profileview-change-email}',
				desc: '#{auth-components-profileview-email}',
				message1: '#{auth-components-profileview-change-email-message1}',
				message2: '#{auth-components-profileview-change-email-message2}',
				message3: '#{auth-components-profileview-change-email-message3}'
			},
			phone: {
				title: '#{auth-components-profileview-change-phone}',
				desc: '#{auth-components-profileview-phone}',
				message1: '#{auth-components-profileview-change-phone-message1}',
				message2: '#{auth-components-profileview-change-phone-message2}',
				message3: '#{auth-components-profileview-change-phone-message3}'
			}
		}[property];
		this._openAuthForm(texts.title, 'App.Modules.Auth.Components.ChangeIdentityForm', {
			property: property,
			current: this._member?.[property] ?? '',
			desc: texts.desc,
			message1: texts.message1,
			message2: texts.message2,
			message3: texts.message3
		}, {});
	}

	/**
	 * Opens the email change form.
	 * @param {Colibri.Events.Event} event Click event.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__changeEmailClicked(event, args) {
		this._changeIdentity('email');
	}

	/**
	 * Opens the phone change form.
	 * @param {Colibri.Events.Event} event Click event.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__changePhoneClicked(event, args) {
		this._changeIdentity('phone');
	}

	/**
	 * Toggles two-factor authentication, confirming before it is disabled.
	 * @param {Colibri.Events.Event} event Change event.
	 * @param {Object} args Checkbox state.
	 * @returns {Promise<void>} Resolves after the setting is changed.
	 * @private
	 * @ignore
	 * @async
	 */
	async __twoFactorChanged(event, args) {
		await this._run(async () => {
			if (!args.value) {
				await this._confirmDisable('#{auth-components-profileview-two-factor-disable-confirm}');
			}
			await Auth.Members.ToggleTwoFactorAuth();
		});
	}

	/**
	 * Toggles authenticator application sign-in, confirming before it is disabled.
	 * @param {Colibri.Events.Event} event Change event.
	 * @param {Object} args Checkbox state.
	 * @returns {Promise<void>} Resolves after the setting is changed.
	 * @private
	 * @ignore
	 * @async
	 */
	async __twoFactorAppChanged(event, args) {
		await this._run(async () => {
			if (!args.value) {
				await this._confirmDisable('#{auth-components-profileview-two-factor-app-disable-confirm}');
			}
			await Auth.Members.ToggleTwoFactorAppAuth();
		});
	}

	/**
	 * Asks the member to confirm disabling a security option.
	 * @param {String} message Confirmation text.
	 * @returns {Promise<void>} Resolves when confirmed; rejects with null when cancelled.
	 * @private
	 * @ignore
	 * @async
	 */
	async _confirmDisable(message) {
		try {
			await App.Confirm.Show(
				'#{auth-components-profileview-security}',
				message,
				'#{auth-components-profileview-disable}',
				'#{auth-components-profileview-cancel}'
			);
		} catch {
			throw null;
		}
	}

	/**
	 * Ends the current Auth session.
	 * @param {Colibri.Events.Event} event Click event.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__logoutClicked(event, args) {
		Auth.Session.Logout().catch(error => {
			this.error = this._errorMessage(error);
		});
	}

	/**
	 * Ends all Auth sessions of the member after confirmation.
	 * @param {Colibri.Events.Event} event Click event.
	 * @param {Object} args Event arguments.
	 * @returns {Promise<void>} Resolves after the request is sent.
	 * @private
	 * @ignore
	 * @async
	 */
	async __logoutAllClicked(event, args) {
		try {
			await App.Confirm.Show(
				'#{auth-components-profileview-logout-all}',
				'#{auth-components-profileview-logout-all-confirm}',
				'#{auth-components-profileview-logout-all}',
				'#{auth-components-profileview-cancel}'
			);
		} catch {
			return;
		}
		try {
			await Auth.Session.LogoutFromAll();
		} catch (error) {
			this.error = this._errorMessage(error);
		}
	}

}
