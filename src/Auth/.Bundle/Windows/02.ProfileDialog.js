/**
 * Window hosting an Auth form for standalone profile operations.
 * @class
 * @extends Colibri.UI.Window
 * @memberof App.Modules.Auth.Windows
 */
App.Modules.Auth.Windows.ProfileDialog = class extends Colibri.UI.Window {

	/**
	 * Container receiving the Auth form.
	 * @var {Colibri.UI.Pane|null}
	 * @private
	 * @ignore
	 */
	_content = null;

	/**
	 * Auth form currently shown in the window.
	 * @var {Colibri.UI.Component|null}
	 * @private
	 * @ignore
	 */
	_form = null;

	/**
	 * Resolver of the pending Open() promise.
	 * @var {Function|null}
	 * @private
	 * @ignore
	 */
	_resolve = null;

	/**
	 * Result reported by the current Auth form.
	 * @var {Object|null}
	 * @private
	 * @ignore
	 */
	_result = null;

	/**
	 * @constructor
	 * @param {String} name Component name.
	 * @param {Element|Colibri.UI.Component} container Component container.
	 * @param {Number|null} width Window width.
	 * @public
	 */
	constructor(name, container, width = null) {
		super(name, container, Colibri.UI.Templates['App.Modules.Auth.Windows.ProfileDialog'], '', width, null);
		this.AddClass('app-modules-auth-windows-profiledialog');
		this.closable = true;
		this._content = this.Children('content');
		this.AddHandler('WindowClosed', this.__thisWindowClosed, false, this);
	}

	/**
	 * Result reported by the current Auth form, or null when the window was closed without completion.
	 * @type {Object|null}
	 * @public
	 */
	get value() {
		return this._result;
	}

	/**
	 * Initial value passed to the current Auth form.
	 * @type {Object|null}
	 * @public
	 */
	set value(value) {
		this._showValue(this._convertProperty('Object', value));
	}

	/**
	 * Assigns the initial value to the current Auth form.
	 * @param {Object|null} value Form value.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_showValue(value) {
		if (this._form && value) {
			this._form.value = value;
		}
	}

	/**
	 * Opens the window with an Auth form.
	 * @param {String} title Window title.
	 * @param {String} className Fully qualified Auth form class name.
	 * @param {Object} attrs Form properties.
	 * @param {Object|null} value Initial form value.
	 * @returns {Promise<Object|null>} Resolves with the form result, or null when the window is closed.
	 * @public
	 * @async
	 */
	Open(title, className, attrs = {}, value = null) {
		this._finish();
		if (this._form) {
			this._form.Dispose();
			this._form = null;
		}
		// Application namespaces are lexical globals, not window properties.
		const formClass = String(className).split('.').reduce((owner, key) => owner?.[key], { App: App, Colibri: Colibri });
		if (typeof formClass !== 'function') {
			return Promise.reject(new Error('#{auth-windows-profiledialog-unavailable}'));
		}

		this.title = title;
		this._result = null;
		this._form = new formClass(this.name + '-form', this._content);
		Object.forEach(attrs || {}, (key, attrValue) => {
			this._form[key] = attrValue;
		});
		this.value = value;
		this._form.AddHandler('Completed', this.__formCompleted, false, this);
		this._form.AddHandler('PropertyChanged', this.__formCompleted, false, this);
		this._form.AddHandler('Hidden', this.__formHidden, false, this);
		this._form.Show();
		this.shown = true;

		return new Promise(resolve => {
			this._resolve = resolve;
		});
	}

	/**
	 * Resolves the pending Open() promise with the current result.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	_finish() {
		const resolve = this._resolve;
		this._resolve = null;
		if (resolve) {
			resolve(this._result);
		}
	}

	/**
	 * Stores the Auth form result and closes the window.
	 * @param {Colibri.Events.Event} event Completion event.
	 * @param {Object} args Auth form result.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__formCompleted(event, args) {
		this._result = args ?? {};
		this.Close();
	}

	/**
	 * Closes the window after the Auth form hides itself.
	 * @param {Colibri.Events.Event} event Hidden event.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__formHidden(event, args) {
		if (this.shown) {
			this.Close();
		}
	}

	/**
	 * Resolves the pending Open() promise when the window closes.
	 * @param {Colibri.Events.Event} event Window close event.
	 * @param {Object} args Event arguments.
	 * @returns {void}
	 * @private
	 * @ignore
	 */
	__thisWindowClosed(event, args) {
		this._finish();
	}

}
