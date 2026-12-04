/**
 * Standalone profile site page showing sign-in forms or the member profile
 * @class
 * @extends Colibri.UI.FlexBox
 * @memberof App.Modules.Auth.Pages
 */
App.Modules.Auth.Pages.ProfilePage = class extends Colibri.UI.FlexBox {

	/**
	 * Sign-in panel shown to guests.
	 * @var {App.Modules.Auth.Components.SignInPanel|null}
	 * @private
	 * @ignore
	 */
	_signIn = null;

	/**
	 * Profile shown to the signed-in member.
	 * @var {App.Modules.Auth.Components.ProfileView|null}
	 * @private
	 * @ignore
	 */
	_profile = null;

	/**
	 * Whether the page is displaying a fresh OAuth authentication.
	 * @var {Boolean}
	 * @private
	 * @ignore
	 */
	_oidc = false;

	/**
	 * @constructor
	 * @param {string} name name of component
	 * @param {Element|Colibri.UI.component} container container of component
	 */
	constructor(name, container) {
		super(name, container, Colibri.UI.Templates['App.Modules.Auth.Pages.ProfilePage']);
		this.AddClass('app-modules-auth-pages-profilepage');

		this._signIn = this.Children('content/sign-in');
		this._profile = this.Children('content/profile');

		const transaction = new URLSearchParams(location.search).get('oidc');
		this._oidc = /^[a-f0-9]{48}$/.test(transaction || '');
		if (this._oidc) {
			this._signIn.shown = true;
		}
		this.binding = 'app.auth.session';
	}

	/**
	 * Shows the profile for a signed-in member and the sign-in forms for a guest.
	 * @param {Object|null} data Auth session data.
	 * @param {String|null} path Changed store path.
	 * @returns {void}
	 * @protected
	 */
	__renderBoundedValues(data, path) {
		if (this._oidc) {
			this._signIn.shown = true;
			this._profile.shown = false;
			return;
		}
		if (!data || typeof data !== 'object') {
			return;
		}
		const signedIn = Boolean(data.member);
		if (!signedIn && !this._signIn.shown) {
			this._signIn.Reset();
		}
		this._signIn.shown = !signedIn;
		this._profile.shown = signedIn;
	}

}
