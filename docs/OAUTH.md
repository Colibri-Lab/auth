---
title: Auth OAuth 2.0 Integration Guide
---

# Работа с OAuth 2.0 / OpenID Connect в Auth

Документ описывает, как стороннее приложение (GitLab, Technitium, собственный
сервис) входит через Auth по протоколу OAuth 2.0 с OpenID Connect: какие
запросы отправлять, что приходит в ответ и какие ограничения действуют.

Настройка провайдера на сервере (ключи, `cookie-domain`, nginx, CI, примеры
`gitlab.rb`) описана в [OIDC.md](OIDC.md). Здесь — сторона клиента.

## 1. Как это устроено

| Роль | Кто |
| --- | --- |
| Провайдер (issuer) | Auth на хосте конкретного OAuth-приложения, например `https://gitlab.auth.atg.loc` |
| Клиент (relying party) | Внешнее приложение, зарегистрированное в Auth как **OpenID Connect client** |
| Пользователь | Участник (member) Auth с ролью в приложении клиента |

Ключевые правила:

- Поддерживается только **authorization code flow** для **конфиденциальных
  клиентов** (с секретом). Браузер получает только одноразовый код, токены
  клиент получает сервер-сервер.
- Каждый клиент привязан к своему Auth-приложению с включённым флагом
  **OAuth 2.0**. У каждого такого приложения свой issuer:
  `https://` + шаблон `hosts.domains.auth` с `*`, заменённой на ключ
  приложения. Клиент работает **только** на хосте своего приложения; токены
  одного issuer недействительны на другом.
- Пользователь допускается, только если он не заблокирован и имеет роль в
  приложении клиента. Это проверяется при выдаче кода, при обмене кода на
  токены и при каждом вызове `userinfo`.
- Экрана согласия (consent) нет: регистрация клиента уже означает разрешение
  выдавать ему запрошенные поддерживаемые данные профиля.

## 2. Что нужно получить у администратора Auth

Клиент регистрируется в административном редакторе хранилищ Auth (порядок —
в разделе «Register a client» файла [OIDC.md](OIDC.md)). Клиенту нужны:

| Параметр | Откуда |
| --- | --- |
| `issuer` | `https://<ключ-приложения>.<auth-домен>`, например `https://gitlab.auth.atg.loc` |
| `client_id` | Генерируется Auth при сохранении записи клиента, неизменяем |
| `client_secret` | Показывается один раз при **Create or rotate secret**; храните только в приватной конфигурации клиента |
| `redirect_uri` | Ровно один HTTPS-адрес, зарегистрированный в записи клиента; сравнение — точное, без шаблонов |

Клиент начинает работать только когда запись включена (`enabled`), у неё есть
секрет и её приложение имеет флаг **OAuth 2.0**.

## 3. Эндпоинты

Все адреса строятся от issuer и доступны только по HTTPS на хосте issuer.

| Эндпоинт | Метод | Назначение |
| --- | --- | --- |
| `/.well-known/openid-configuration` | GET | Discovery-метаданные |
| `/oauth/jwks` | GET | Публичный ключ подписи (JWKS) |
| `/oauth/authorize` | GET | Начало входа в браузере |
| `/oauth/token` | POST, `application/x-www-form-urlencoded` | Обмен кода на токены |
| `/oauth/userinfo` | GET, `Authorization: Bearer` | Данные пользователя |

Пример discovery-документа для `https://gitlab.auth.atg.loc`:

```json
{
  "issuer": "https://gitlab.auth.atg.loc",
  "authorization_endpoint": "https://gitlab.auth.atg.loc/oauth/authorize",
  "token_endpoint": "https://gitlab.auth.atg.loc/oauth/token",
  "userinfo_endpoint": "https://gitlab.auth.atg.loc/oauth/userinfo",
  "jwks_uri": "https://gitlab.auth.atg.loc/oauth/jwks",
  "response_types_supported": ["code"],
  "response_modes_supported": ["query", "form_post"],
  "grant_types_supported": ["authorization_code"],
  "subject_types_supported": ["public"],
  "id_token_signing_alg_values_supported": ["RS256"],
  "token_endpoint_auth_methods_supported": ["client_secret_basic", "client_secret_post"],
  "scopes_supported": ["openid", "profile", "email", "groups"],
  "claims_supported": ["sub", "name", "given_name", "family_name", "preferred_username", "email", "email_verified", "groups"],
  "code_challenge_methods_supported": ["S256"]
}
```

Если библиотека клиента поддерживает discovery, достаточно указать ей issuer.

## 4. Пошаговый сценарий

```text
Браузер ──1──> клиент ──2 redirect──> /oauth/authorize (issuer)
                                         │ нет сессии → форма входа Auth → обратно в /oauth/authorize
Браузер <──3 redirect / form_post с code── issuer
Браузер ──4 code──> клиент ──5 POST /oauth/token──> issuer ──> access_token + id_token
                     клиент ──6 GET /oauth/userinfo (по желанию)──> issuer
```

### 4.1. Запрос авторизации

Клиент перенаправляет браузер на `/oauth/authorize`:

```text
GET https://gitlab.auth.atg.loc/oauth/authorize
    ?response_type=code
    &client_id=<CLIENT_ID>
    &redirect_uri=https%3A%2F%2Fgitlab.atg.loc%2Fusers%2Fauth%2Fopenid_connect%2Fcallback
    &scope=openid%20profile%20email
    &state=<случайная строка>
    &nonce=<случайная строка>
    &code_challenge=<BASE64URL(SHA256(code_verifier))>
    &code_challenge_method=S256
```

| Параметр | Обязателен | Описание |
| --- | --- | --- |
| `response_type` | да | Только `code` |
| `client_id` | да | Идентификатор клиента |
| `redirect_uri` | да | Должен точно совпадать с зарегистрированным |
| `scope` | да | Через пробел; должен содержать `openid`. Допустимы `openid`, `profile`, `email`, `groups` |
| `state` | рекомендуется | Возвращается без изменений; защищает от CSRF |
| `nonce` | рекомендуется | Попадает в claim `nonce` ID-токена |
| `code_challenge` + `code_challenge_method` | рекомендуется | PKCE, только `S256`; `plain` отклоняется. Передаются только вместе |
| `response_mode` | нет | `query` (по умолчанию) или `form_post` |
| `prompt` | нет | Только `login` — принудительный повторный вход |

Отклоняются: `prompt` со значением, отличным от `login` (в том числе
`prompt=none`), `max_age`, `request`, `request_uri`, повторяющиеся имена
параметров, значения длиннее 4096 символов и запрос целиком длиннее 32 КБ.

### 4.2. Вход пользователя

Auth и OAuth используют одну браузерную сессию — cookie `cc-jwt`:

- **Сессия уже есть** и пользователь допущен к клиенту — код выдаётся сразу,
  без повторного ввода пароля.
- **Сессии нет** — браузер уходит на форму входа Auth
  (`<issuer>/?oauth=<исходный запрос>`). Форма проверяет `client_id` и
  `redirect_uri`, выполняет обычный вход в приложение клиента (пароль, при
  необходимости второй фактор) и возвращает браузер на `/oauth/authorize`.
- **`prompt=login`** — текущая общая сессия завершается, вход требуется заново.
- **MFA**: если у пользователя включён TOTP или email-подтверждение, а у
  приложения включён `askforemail`, принимается только сессия, в которой второй
  фактор был подтверждён при входе. Иначе сессия завершается и показывается форма.
- **Нет роли в приложении** — браузер возвращается на `redirect_uri` с
  `error=access_denied`.

Выход из Auth на любом хосте, разделяющем `cookie-domain`, завершает общую
сессию везде. Уже открытую сессию в самом клиенте (например, в GitLab) это не
завершает: RP-logout не поддерживается.

### 4.3. Ответ на `redirect_uri`

При `response_mode=query`:

```text
302 Location: https://gitlab.atg.loc/users/auth/openid_connect/callback?code=<CODE>&state=<STATE>
```

При `response_mode=form_post` Auth отдаёт HTML-страницу, которая автоматически
отправляет POST с полями `code` и `state` на `redirect_uri`.

Клиент обязан сверить `state` с сохранённым значением. Код одноразовый и живёт
**2 минуты**.

### 4.4. Обмен кода на токены

```sh
curl -sS https://gitlab.auth.atg.loc/oauth/token \
  -u "$CLIENT_ID:$CLIENT_SECRET" \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  --data-urlencode grant_type=authorization_code \
  --data-urlencode code="$CODE" \
  --data-urlencode redirect_uri='https://gitlab.atg.loc/users/auth/openid_connect/callback' \
  --data-urlencode code_verifier="$CODE_VERIFIER"
```

- Аутентификация клиента: HTTP Basic (`client_secret_basic`) или поля
  `client_id`/`client_secret` в теле (`client_secret_post`).
- `Content-Type` строго `application/x-www-form-urlencoded`; JSON не принимается.
- `redirect_uri` должен совпадать с использованным в запросе авторизации.
- `code_verifier` обязателен, если в запросе был `code_challenge`.
- Запрос нужно отправлять на тот же issuer, что выдал код.

Успешный ответ:

```json
{
  "token_type": "Bearer",
  "expires_in": 600,
  "access_token": "<JWT>",
  "id_token": "<JWT>"
}
```

`refresh_token` не выдаётся. Access- и ID-токены живут **10 минут**; после
истечения нужен новый проход через `/oauth/authorize` (при живой сессии Auth
он проходит без ввода пароля).

### 4.5. Проверка ID-токена

ID-токен подписан RS256. Клиент должен проверить:

1. Подпись — по ключу из `/oauth/jwks` (по `kid`).
2. `iss` — равен issuer приложения.
3. `aud` — содержит `client_id`.
4. `exp` — не истёк.
5. `nonce` — совпадает с отправленным.

Идентификатором пользователя служит `sub` — неизменяемый ID участника в базе
Auth. Не используйте как ключ логин или email: они могут меняться.

Access-токен считайте непрозрачным: передавайте его только в `userinfo`.

### 4.6. Данные пользователя

```sh
curl -sS https://gitlab.auth.atg.loc/oauth/userinfo \
  -H "Authorization: Bearer $ACCESS_TOKEN"
```

```json
{
  "sub": "42",
  "name": "Иван Петров",
  "given_name": "Иван",
  "family_name": "Петров",
  "preferred_username": "ipetrov",
  "email": "ipetrov@example.com",
  "email_verified": true,
  "groups": ["admin"]
}
```

`userinfo` повторно проверяет, что пользователь не заблокирован и сохранил роль
в приложении; иначе — `access_denied`. Без `openid` в scope токена
`userinfo` недоступен. На невалидный токен ответ — `401` с
`WWW-Authenticate: Bearer`.

## 5. Scope и claims

| Scope | Claims | Источник в Auth |
| --- | --- | --- |
| `openid` | `sub` | ID участника |
| `profile` | `name`, `given_name`, `family_name`, `preferred_username` | `first_name`, `last_name`; `preferred_username` — логин, а если его нет — email |
| `email` | `email`, `email_verified` | `email`, `email_confirmed` |
| `groups` | `groups` | Имена ролей участника, определённых в приложении клиента (тот же набор, что LDAP `memberOf`) |

`groups` добавляется в ID-токен и в `userinfo` только при запрошенном scope
`groups`. Роли без привязки к приложениям действуют везде, но в `groups`
попадают только роли, которые возвращает приложение клиента.

## 6. Ошибки

Ошибки возвращаются в формате OAuth 2.0:

```json
{ "error": "invalid_request", "error_description": "...", "hint": "..." }
```

| Ситуация | Ответ |
| --- | --- |
| Неизвестный/выключенный клиент, клиент другого issuer, несовпадающий `redirect_uri` | `invalid_client`, JSON в браузере; редиректа на клиент нет |
| Неверные `code_challenge_method`, `response_mode`, `prompt`, лишние `max_age`/`request` | `invalid_request` (400) |
| Запрос не по HTTPS или не на хост issuer; хост без OAuth-приложения | `access_denied` |
| Неверный HTTP-метод | `invalid_request` (405) |
| Пользователь без роли / заблокирован при авторизации | Редирект на `redirect_uri` с `error=access_denied` |
| Неверный секрет или клиент на чужом issuer при обмене кода | `invalid_client` (401) |
| Код просрочен, использован повторно, неверный `code_verifier`, пользователь потерял доступ | `invalid_grant` |
| Неверный `Content-Type` на `/oauth/token` | `invalid_request` |
| Более 100 запросов авторизации с одного IP за 10 минут | `slow_down` (429) |
| Недоступны ключи, Memcached или конфигурация | `server_error` (500) |

Подробности ошибок в логи Auth не пишутся (параметры и секреты не логируются).

## 7. Время жизни и состояние

| Объект | Срок |
| --- | --- |
| Код авторизации | 2 минуты, одноразовый |
| Access-токен, ID-токен | 10 минут |
| Код подтверждения, отправленный на email | до 5 минут |

Коды и токены хранятся в Memcached. Перезапуск или вытеснение кэша делает
незавершённые входы и выданные токены недействительными — клиент должен
корректно обрабатывать `invalid_grant`/`access_denied` и начинать вход заново.

Смена ключа шифрования провайдера требует перевыпуска всех секретов клиентов;
смена ключа подписи меняет JWKS (см. «Rotation» в [OIDC.md](OIDC.md)).
Кэшируйте JWKS с учётом `kid`.

## 8. Не поддерживается

- Refresh-токены.
- Implicit, password и client-credentials grant; публичные клиенты без секрета.
- Экран согласия и управление согласиями.
- RP-initiated logout / front- и back-channel logout.
- `prompt=none`, `max_age`, request objects (`request`, `request_uri`).
- Несколько `redirect_uri` на клиента и шаблоны в `redirect_uri`.
- Динамическая регистрация клиентов.

## 9. Рекомендации для клиента

- Всегда используйте `state`, `nonce` и PKCE `S256`, даже для конфиденциального
  клиента.
- Храните `client_secret` только на сервере клиента; не помещайте его в
  браузерный код, аргументы командной строки, логи и репозитории.
- Доверяйте сертификату issuer штатными средствами (например, для GitLab —
  `/etc/gitlab/trusted-certs/`); не отключайте проверку TLS.
- Связывайте учётные записи по `sub`, а не по email.
- Готовьтесь к повторному входу каждые 10 минут, если клиенту нужен
  действующий access-токен: refresh-токенов нет.

## 10. Готовые конфигурации

- GitLab OmniAuth — раздел «GitLab OmniAuth» в [OIDC.md](OIDC.md).
- Technitium DNS Server — раздел «Technitium DNS Server SSO» в [OIDC.md](OIDC.md).

## Где это в коде

| Компонент | Файл |
| --- | --- |
| HTTP-эндпоинты | `src/Auth/Controllers/OidcController.php` |
| Настройка провайдера, discovery, токены, userinfo | `src/Auth/Oidc/Provider.php` |
| Браузерный вход и общая сессия | `src/Auth/Oidc/BrowserFlow.php` |
| Хранение кодов/токенов, проверка секрета | `src/Auth/Oidc/Repositories.php` |
| Claims и `groups` | `src/Auth/Oidc/Identity.php`, `src/Auth/Oidc/IdTokenResponse.php` |
| Модель клиента и допуск участника | `src/Auth/Models/OidcClient.php` |
| Маршруты | `src/Auth/config-template/auth-routes.yaml` |
| Регрессионные тесты | `tests/security/OidcRegression.php` |
