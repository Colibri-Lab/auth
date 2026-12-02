/**
 * Standalone profile site language selector popup for switching the current application language
 * @class
 * @extends Colibri.UI.Pane
 * @memberof App.Modules.Auth.Components
 */
App.Modules.Auth.Components.LangSelector = class extends Colibri.UI.Pane {

	/**
	 * Selected-language icon.
	 * @var {Colibri.UI.Icon|null}
	 * @private
	 * @ignore
	 */
	_icon = null;

	/**
	 * Popup containing available languages.
	 * @var {Colibri.UI.List|null}
	 * @private
	 * @ignore
	 */
	_list = null;

	/**
	 * List group containing available languages.
	 * @var {Colibri.UI.List.Group|null}
	 * @private
	 * @ignore
	 */
	_group = null;

	/**
	 * @constructor
	 * @param {string} name name of component
	 * @param {Element|Colibri.UI.component} container container of component
	 */
	constructor(name, container) {
		super(name, container, Colibri.UI.Templates['App.Modules.Auth.Components.LangSelector']);
		this.AddClass('app-modules-auth-components-langselector');

		this._icon = this.Children('icon');
		this._list = new Colibri.UI.List(this.name + '-languages', document.body);
		this._list.AddClass('auth-language-list');
		this._list.AddHandler('ShadowClicked', this.__listShadowClicked, false, this);
		this._list.AddHandler('ItemClicked', this.__languageSelected, false, this);
		this._group = this._list.AddGroup('languages', '');
		this._list.__renderItemContent = (data, item) => {
			const icon = new Colibri.UI.Icon(item.name + '-icon', item);
			const label = new Colibri.UI.TextSpan(item.name + '-label', item);
			icon.shown = true;
			label.shown = true;
			label.value = data.desc;
			icon.value = eval(data.icon);
		};

		this.AddHandler('Clicked', this.__selectorClicked, false, this);
		Auth.Store.AsyncQuery('auth.profile').then(settings => this.__settingsLoaded(settings));
	}

	/**
	 * Populates the current-language icon and available language items.
	 * @param {Object} settings Auth profile site settings.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__settingsLoaded(settings) {
		const languages = settings?.langs || {};
		const languageNames = Object.keys(languages);
		let currentLanguage = settings?.lang?.name;
		if (!languages[currentLanguage]) {
			currentLanguage = languageNames[0];
		}

		if (!currentLanguage) {
			this.shown = false;
			return;
		}

		const current = languages[currentLanguage];
		this._icon.iconSVG = current.icon;
		for (const languageName of languageNames) {
			if (languageName !== currentLanguage) {
				this._group.AddItem(Object.assign({}, languages[languageName], { name: languageName }));
			}
		}

		this.shown = languageNames.length > 1;
	}

	/**
	 * Opens the language popup below the selector.
	 * @param {Colibri.Events.Event} event Event object.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__selectorClicked(event, args) {
		this._list.Show();
		this._list.BringToFront();
		this._list.hasShadow = true;
		this._setListPosition();
	}

	/**
	 * Hides the language popup when its shadow is clicked.
	 * @param {Colibri.Events.Event} event Event object.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__listShadowClicked(event, args) {
		this._list.hasShadow = false;
		this._list.Hide();
	}

	/**
	 * Changes the profile site language to the selected language.
	 * @param {Colibri.Events.Event} event Event object.
	 * @param {Object} args Event arguments.
	 * @returns {Promise<void>} Resolves after the language switch reloads the page.
	 * @private
	 * @ignore
	 * @async
	 */
	async __languageSelected(event, args) {
		await Auth.ChangeLanguage(args.item.value.name);
	}

	/**
	 * Positions the language popup within the viewport.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_setListPosition() {
		const selectorBounds = this.container.bounds();
		const viewportBounds = document.body.bounds();
		viewportBounds.height = window.clientHeight;
		const listBounds = this._list.container.bounds();

		this._list.left = selectorBounds.left;
		this._list.top = selectorBounds.top + selectorBounds.height;
		if (this._list.left + this._list.width > viewportBounds.width) {
			this._list.left = selectorBounds.left + selectorBounds.width - listBounds.width;
		}
		if (this._list.top + this._list.height > viewportBounds.height) {
			this._list.top = selectorBounds.top - listBounds.height;
		}
	}

}