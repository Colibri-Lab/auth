/**
 * Auth module class
 * @class
 * @namespace
 * @extends {Colibri.Modules.Module}
 * @memberof App.Modules
 */
App.Modules.Auth = class extends Colibri.Modules.Module {

    /** 
     * Is module ready
     * @private
     * @var {boolean}
     */
    _ready = false;
    /**
     * Application token 
     * @private
     * @var {string}
     */ 
    _app_token = null;

    /**
     * Standalone profile page.
     * @private
     * @ignore
     * @var {App.Modules.Auth.Pages.ProfilePage|null}
     */
    _profilePage = null;

    /**
     * Pending avatar image loads keyed by avatar URL.
     * @private
     * @ignore
     * @var {Map<string, Promise<string|null>>}
     */
    _avatarLoads = new Map();

    /** @constructor */
    constructor() { 
        super('Auth');
        
    }

    /**
     * Initializes the module
     * @public
     * @param {boolean} useCookie - indicates using of authorization cookie in requests
     * @param {string} cookieName - change the authorization cookie name
     * @param {string} remoteDomain - remote domain for requests
     * @param {string} appToken - application token for requests
     * @param {string} useLanguage - language to use for requests
     * @returns {void} 
     */
    InitializeModule(useCookie = true, cookieName = 'ss-jwt', remoteDomain = null, appToken = null, useLanguage = null) {
        super.InitializeModule();
        console.log('Initializing module Auth'); 
        
        this._store = App.Store.AddChild('app.auth', {}, this); 
        this._store.AddPathLoader('auth.settings', () => this.Settings());
        this._store.AddPathLoader('auth.profile', () => this.ProfileSettings());


        this._app_token = appToken;
        this.useAuthorizationCookie = useCookie;
        this.authorizationCookieName = cookieName; 
        if(remoteDomain) {
            this.remoteDomain = remoteDomain;
        }

        this._session = new App.Modules.Auth.Session();
        this._app = new App.Modules.Auth.Application();
        this._members = new App.Modules.Auth.Members();

        this._ready = true;
        this._currentLang = useLanguage;

        this._store.AddHandler('StoreLoaderCrushed', (event, args) => {
            if(args.status === 403) {
                location.reload();
            }
        });
        this.AddHandler('CallError', (event, args) => {
            // On the standalone profile site a 403 is an expected failed sign-in attempt,
            // and reloading would wipe the form together with its error message.
            if(args.status === 403 && !this._profilePage) {
                location.reload();
            }
        });

    }

    /**
     * Renders the standalone profile site when Sites selects the Auth module for the current domain
     * @public
     * @async
     * @param {Object|null} domainSettings - Sites domain settings
     * @returns {Promise<void>}
     */
    async Render(domainSettings = null) {
        console.log('Rendering Module Auth');
        // The Auth domain itself has no page component; it is rendered only on an OAuth 2.0 application's own host to sign in.
        const componentName = domainSettings?.additional?.settings?.component || (domainSettings?.name === 'auth' ? 'ProfilePage' : null);
        if (!componentName || this._profilePage) {
            return;
        }

        const settings = await this._store.AsyncQuery('auth.profile');
        this._app_token = settings?.token || null;
        if (settings?.oauth) {
            this._useOAuthApplication(settings.oauth);
        }
        this._currentLang = settings?.lang?.name || null;
        const cookieName = settings?.['lang-cookie-name'];
        if (cookieName && this._currentLang && !Colibri.Common.Cookie.Get(cookieName)) {
            // Persist the default locale once so every request uses the same language;
            // reload only when the cookie was accepted to avoid a reload loop on a foreign host.
            this._setLanguageCookie(settings, this._currentLang);
            if (Colibri.Common.Cookie.Get(cookieName)) {
                location.reload();
                return;
            }
        }

        const PageComponent = App.Modules.Auth.Pages[componentName];
        if (!PageComponent) {
            console.error('Auth page component is unavailable: ' + componentName);
            return;
        }
        this._profilePage = new PageComponent('main', document.body);
        this._profilePage.shown = true;
        await this._session.Start();
    }

    /**
     * Signs in through the OAuth 2.0 client's application host and returns to the authorization request once a member is signed in
     * @private
     * @ignore
     * @param {Object} oauth - application key, token, host and authorize URL resolved by the server
     * @returns {void}
     */
    _useOAuthApplication(oauth) {
        this._app_token = oauth.token;
        this.remoteDomain = oauth.domain;
        this._session.remoteDomain = oauth.domain;
        this._members.remoteDomain = oauth.domain;
        this._app.remoteDomain = oauth.domain;
        this._store.AddPathHandler('auth.session', (session) => {
            if (session?.member) {
                location.replace(oauth.authorize);
            }
        });
    }

    /**
     * Loads the standalone profile site settings
     * @public
     * @async
     * @returns {Promise<Object>} - resolves with the response whose result contains the profile settings
     */
    ProfileSettings() {
        const params = {_requestMethod: 'get'};
        const oauth = new URLSearchParams(location.search).get('oauth');
        if (oauth) {
            params.oauth = oauth;
        }
        return this.Call('Profile', 'Settings', params, {'DeviceId': App.Device.id});
    }

    /**
     * Stores the selected language for the standalone profile site and reloads the page
     * @public
     * @async
     * @param {string} language - language code
     * @returns {Promise<void>}
     */
    async ChangeLanguage(language) {
        const settings = await this._store.AsyncQuery('auth.profile');
        const cookieName = settings?.['lang-cookie-name'];
        if (!cookieName) {
            return;
        }
        this._setLanguageCookie(settings, language);
        await Colibri.Common.Delay(100);
        location.reload();
    }

    /**
     * Stores the profile site language in the native host or in the configured cookie
     * @private
     * @ignore
     * @param {Object} settings - profile site settings
     * @param {string} language - language code
     * @returns {void}
     */
    _setLanguageCookie(settings, language) {
        const cookieName = settings['lang-cookie-name'];
        if (App.Browser && App.Native) {
            App.Browser.Set(cookieName, language);
        } else {
            Colibri.Common.Cookie.Set(cookieName, language, 365, '/', settings['lang-cookie-domain'] || undefined);
        }
    }

    /**
     * Uploads a new avatar image for the current member
     * @public
     * @async
     * @param {File|Blob} file - avatar image
     * @returns {Promise<Object>} - resolves with the updated session
     */
    UpdateAvatar(file) {
        return this.Call('Profile', 'UpdateAvatar', {file: file}, {'DeviceId': App.Device.id}).then(response => {
            const session = response?.result?.session;
            return this._store.Set('auth.session', session).then(() => session);
        });
    }

    /**
     * Returns the avatar stream URL of a member
     * @public
     * @param {Object|null} member - member data
     * @returns {string|null} - avatar URL, or null when the member has no avatar
     */
    AvatarUrl(member) {
        const guid = member?.avatar?.guid;
        if (!guid) {
            return null;
        }
        return '/modules/auth/profile/avatar.stream?v=' + encodeURIComponent(guid);
    }

    /**
     * Preloads the member avatar and resolves its URL only when the image is available
     * @public
     * @async
     * @param {Object|null} member - member data
     * @returns {Promise<string|null>} - loaded avatar URL or null
     */
    LoadAvatar(member) {
        const url = this.AvatarUrl(member);
        if (!url) {
            return Promise.resolve(null);
        }
        if (!this._avatarLoads.has(url)) {
            this._avatarLoads.set(url, new Promise(resolve => {
                const image = new Image();
                image.onload = () => resolve(url);
                image.onerror = () => {
                    this._avatarLoads.delete(url);
                    resolve(null);
                };
                image.src = url;
            }));
        }
        return this._avatarLoads.get(url);
    }

    /**
     * Registers events for the module
     * @protected
     */
    RegisterEvents() {
        console.log('Registering module events for Auth');
    }

    /**
     * Registers event handlers for the module
     * @protected
     */
    RegisterEventHandlers() {
        console.log('Registering event handlers for Auth');
    }

    /**
     * Registers module event handlers
     * @var {Colibri.Storages.Store}
     */
    get Store() {
        return this._store;
    }

    /**
     * Indicates if module is ready
     * @var {boolean}
     */
    get IsReady() {
        return this._ready;
    }

    /**
     * Gets the current session
     * @var {App.Modules.Auth.Session}
     */
    get Session() {
        return this._session;
    }

    /**
     * Gets the members
     * @var {App.Modules.Auth.Members}
     */
    get Members() {
        return this._members;
    }

    /**
     * Gets the current application
     * @type {App.Modules.Auth.Application}
     */
    get App() {
        return this._app;
    }

    /**
     * Gets the application token
     * @type {string}
     */
    get appToken() {
        return this._app_token;
    }

    /**
     * Sets the application token
     * @type {string}
     */
    set appToken(value) {
        this._app_token = value;
    }

    /**
     * Sets the language to use for requests
     * @type {string}
     */
    set useLanguage(value) {
        this._currentLang = value;
    }

    /**
     * Gets the language to use for requests
     * @type {string}
     */
    get useLanguage() {
        return this._currentLang;
    }

    /**
     * Get the module settings
     * @param {boolean} returnPromise - indicates if the method should return a promise
     * @returns {Promise} - returns a promise if returnPromise is true
     * @public 
     * @async
     */
    Settings(returnPromise = true) {
        const promise = this.Call('App', 'Settings', {}, {'X-AppToken': Auth.appToken, 'DeviceId': App.Device.id, 'Colibri-Language': Auth.useLanguage});
        if(returnPromise) {
            return promise;
        }
        promise.then((settings) => {
            Auth.Store.Set('auth.settings', settings.result);
            resolve(settings.result);
        }).catch(response => reject(response)); 
    }

    /**
     * Replaces an OAuth client's secret.
     * @public
     * @async
     * @param {Number} id Client registration ID.
     * @returns {Promise<Object>} The one-time client credentials.
     */
    RotateSecret(id) {
        return this.Call('OidcAdmin', 'RotateSecret', {id: id});
    }

    /**
     * Gets additional methods for data pages
     * @param {App.Modules.Sites.DataPage} dataPage - the data page
     * @param {object} storage - the storage object
     * @returns {Promise} - returns a promise with additional methods
     * @public
     * @async
     */
    DataPageAdditionalMethods(dataPage, storage) {
        return new Promise((resolve, reject) => {
            if (storage.name === 'members') {
                resolve({
                    contextmenu: [
                        { name: 'create-autologin', title: 'Создать Автовход', icon: Colibri.UI.MeasureIcon },
                        { name: 'change-password', title: 'Изменить пароль', icon: Colibri.UI.ChangePassIcon },
                    ]
                });
            } else if (storage.name === 'oidc_clients') {
                resolve({
                    contextmenu: [
                        { name: 'rotate-oidc-secret', title: '#{auth-oidc-rotate-secret}', icon: Colibri.UI.ChangePassIcon }
                    ]
                });
            } else {
                resolve({});
            }
        });

    }

    /**
     * Executes additional methods for data pages
     * @param {object} command - the command object
     * @param {object} storage - the storage object
     * @param {object} data - the data object
     * @returns {Promise} - returns a promise with the result of the execution
     * @public
     * @async
     */
    DataPageAdditionalExecuteMethod(command, storage, data) {
        return new Promise((resolve, reject) => {
            try {
                if (command.name === 'rotate-oidc-secret') {
                    if (!data || Array.isArray(data)) {
                        App.Notices.Add(new Colibri.UI.Notice('#{auth-oidc-select-client}', Colibri.UI.Notice.Error));
                        resolve({reload: false});
                        return;
                    }
                    App.Confirm.Show(
                        '#{auth-oidc-rotate-secret}',
                        '#{auth-oidc-rotate-confirm}',
                        '#{auth-oidc-rotate-secret}'
                    ).then(() => this.RotateSecret(data.id)).then(response => {
                        const secret = String(response.result.client_secret);
                        const dialog = App.Prompt.Show('#{auth-oidc-secret-title}', {
                            client_secret: {
                                component: 'Text',
                                desc: '#{auth-oidc-secret-once}',
                                params: {
                                    readonly: true
                                }
                            }
                        }, null, {client_secret: secret});
                        resolve();
                        return dialog.catch(error => {
                            if (error) {
                                throw error;
                            }
                        });
                    }).catch(error => {
                        if (error) {
                            App.Notices.Add(new Colibri.UI.Notice('#{auth-oidc-secret-error}', Colibri.UI.Notice.Error));
                        }
                        resolve({reload: false});
                    });
                } else if (command.name === 'create-autologin') {

                    App.Prompt.Show('Создание ссылки для автологина', {
                        domain: {
                            component: 'Text',
                            desc: 'Введите адрес (только домен)',
                        },
                        app: {
                            component: 'Select',
                            desc: 'Выберите приложение',
                            lookup: {
                                storage: {
                                    module: 'Auth',
                                    name: 'applications',
                                    select: '*',
                                    title: 'key',
                                    value: 'token',
                                    controller: {
                                        module: 'Manage',
                                        class: 'Lookup',
                                        method: 'Get'
                                    }
                                }
                            },
                            selector: {
                                title: 'key',
                                value: 'token'
                            }
                        }
                    }, 'Создать').then(d => {
                        Auth.Members.RequestAutoLoginBackend(d.app, data.token, 'https://' + d.domain);
                    });
                    

                } else if (command.name === 'change-password') {

                    App.Prompt.Show('Изменение пароля', {
                        pass: {
                            component: 'Password',
                            desc: 'Введите новый пароль',
                        }
                    }, 'Изменить').then(d => {
                        Auth.Members.ChangePasswordBackend(data.token, d.pass).then(() => {
                            App.Notices.Add(new Colibri.UI.Notice('Пароль успешно изменен', Colibri.UI.Notice.Success));
                        }).catch((e) => {
                            App.Notices.Add(new Colibri.UI.Notice(e.result, Colibri.UI.Notice.Error));
                        });
                    });
                    

                } else {
                    resolve();
                }
            } catch (e) {
                resolve();
            }
        });
    }

}

const Auth = new App.Modules.Auth();
