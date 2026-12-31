# Changelog

## Unreleased

### Fixed
- Fixed code that’s deprecated in PHP 8.2 and later.

## 2.2.1 - 2026-12-27

### Changed
- The default Redirect URI no longer has a `site` parameter on multi-site installs that use headless mode or an empty `cpTrigger`. It changed with the site selected in the control panel, and Microsoft refuses it for apps that allow personal accounts. If you registered a Redirect URI ending in `site=…` with a provider, update it before reconnecting.
- A stored token is now deleted when a provider permanently refuses to refresh it. This applies to more providers, including Spotify and Box, so their accounts no longer appear connected when they aren’t.
- Relative HubSpot endpoints now start from `https://api.hubapi.com`, so ones for `oauth/v1` need that in the path. Relative GitLab endpoints use version 4 of its API.
- Constant Contact token requests, and Keap (Infusionsoft) token refreshes, now send the client ID and secret in a header, as their docs ask for.
- Buddy, DeviantArt and Tumblr connections now match their current docs.

### Fixed
- Fixed request options such as `timeout` being ignored for OAuth requests.
- Fixed requests failing when `config/guzzle.php` has `curl` options.
- Fixed OAuth requests dropping repeated query params, renaming ones with dots, and failing when `query` is a string.
- Fixed the `multipart` option failing for OAuth requests when given as an array.
- Fixed OAuth requests replacing a `Content-Type` header passed with `json` or `form_params`.
- Fixed OAuth requests having no body when `json` was an empty array.
- Fixed a slash being added to the URL when an OAuth request has no endpoint.
- Fixed being signed out after connecting an account with a provider that sends you back with a POST request, such as Apple, on sites where `userSessionDuration` is `0` or `sameSiteCookieValue` is `Strict`.
- Fixed connecting an account failing after connecting one that uses PKCE, such as Salesforce, in the same session.
- Fixed accounts being disconnected when a token was refreshed during a save that then failed.
- Fixed a new token sometimes being deleted when two requests refresh at once.
- Fixed an expired token being sent in the URL of the first request after it’s refreshed.
- Fixed GoToWebinar being unable to connect, now that GoTo has moved its login address. Connect existing GoToWebinar accounts again.
- Fixed SoundCloud being unable to connect, now that SoundCloud requires PKCE and has moved its login address.
- Fixed DeviantArt being unable to connect for new apps, which must use PKCE.
- Fixed Etsy connections and requests not including the PKCE challenge and shared secret Etsy requires.
- Fixed Dropbox connections expiring after a few hours. Connect existing Dropbox accounts again to apply this.
- Fixed Square connections expiring after 30 days, as their tokens weren’t refreshed.
- Fixed WeChat tokens not being refreshed.
- Fixed Snapchat requests using the wrong API address, and sending the access token in the URL instead of a header.
- Fixed Meetup and Yahoo requests using the addresses of APIs that have been shut down. Other Yahoo APIs need a full address.
- Fixed VK requests being sent without the access token.
- Fixed Weibo requests sending the access token in a form Weibo doesn’t accept.
- Fixed Heroku requests missing the API version header.
- Fixed Harvest requests sending blank headers and ignoring any that were passed.
- Fixed Bitbucket, FreshBooks, SoundCloud, Deezer and WeChat requests failing when the response isn’t JSON.
- Fixed successful Basecamp and Uber requests being treated as errors when the status wasn’t 200.

## 2.2.0 - 2026-12-19

### Changed
- Added an index to the OAuth token table, so finding a token stays fast on sites with many stored tokens, such as from Social Login sign-ins.
- Update the [docs](https://verbb.io/packages/auth) example for connecting an account. If your module is based on the earlier example, compare its connect and callback actions with the new one.

### Fixed
- Fixed a low-severity information disclosure vulnerability.
- Fixed AWeber, CleverReach, Front, Help Scout, Intercom, LiveChat and Procurios tokens not refreshing in Formie 4, which stopped submissions being sent once the token expired.
- Fixed all Marketo requests failing in Formie 4.
- Fixed API requests for Drip, Foursquare, HubSpot, LiveChat, Vend and WeChat being sent without the access token.
- Fixed an error when fetching Slack account details.
- Fixed Yahoo account details using a profile API that Yahoo has shut down. They now come from Yahoo’s OpenID Connect API, so your Yahoo app needs **OpenID Connect Permissions** with **Email** and **Profile** enabled.
- Fixed Square account details using an API that Square has removed. Square’s replacement doesn’t include an email address.
- Fixed Twitch account details being requested from the wrong URL.
- Fixed an error when fetching FreshBooks, GitLab, GoToWebinar, Infusionsoft, Linode, Mail.ru, Shopify, Stripe and Twitch account details that don’t include an email address.
- Fixed Stack Exchange connections failing to start, and custom scopes not being sent correctly.
- Fixed the Trello provider being unable to connect. It now uses Trello’s OAuth 2, which needs a client ID and secret from an OAuth 2.0 client in your Trello app instead of the API key and secret.
- Fixed the Telegram provider being unable to connect. It now uses Telegram’s OpenID Connect login, which needs the client ID and secret from your bot’s **Login Widget** settings in BotFather instead of the bot’s access token.
- Fixed people who are required to reset their password being able to finish connecting an account.

## 2.1.0 - 2026-12-11

### Added
- Added `OAuth::reloadCrossSiteCallback()`, so OAuth callbacks keep the signed-in user’s session on sites that set `sameSiteCookieValue` to `Strict`. ([verbb/xero#14](https://github.com/verbb/xero/issues/14))

### Fixed
- Fixed the Instagram provider using the retired Instagram Basic Display API. It now uses Instagram API with Instagram Login, which needs an Instagram professional account and an app set up for Instagram Login.

## 2.0.62 - 2026-11-24

### Fixed
- Fixed a moderate-severity information disclosure vulnerability.

## 2.0.61 - 2026-11-21

### Fixed
- Fix OAuth callback errors from providers like LinkedIn being reported as “Invalid callback authorization code” instead of the provider’s error message.

## 2.0.60 - 2026-11-02

### Fixed
- Fix Neon CRM token requests failing for organizations using a custom domain. ([#21](https://github.com/verbb/auth/issues/21))
- Fix Neon CRM error responses not being reported as provider errors. ([#21](https://github.com/verbb/auth/issues/21))

## 2.0.59 - 2026-11-01

### Fixed
- Fix an error when fetching Envato account details.
- Fix an error when fetching Harvest account details.
- Fix an error when fetching Pipedrive account details.
- Fix Disqus account detail requests not including the access token.
- Fix OAuth callbacks containing a provider error throwing a PHP error instead of the intended exception.
- Fix the Etsy and HubSpot providers causing a PHP fatal error when loaded.
- Fix the Okta provider causing a PHP fatal error when loaded.
- Fix an error when fetching Square account details.
- Fix an error when fetching MYOB account details.
- Fix an error when reading Intercom account details.
- Fix Weibo account details and the Zendesk missing-subdomain error failing to load their classes on case-sensitive filesystems.
- Fix the MYOB company lookup error message throwing a PHP error instead of the intended exception.

## 2.0.58 - 2026-10-29

### Fixed
- Fix LinkedIn requests reporting errors for successful responses with an empty body.

## 2.0.57 - 2026-10-28

### Fixed
- Fix Azure authorization requests ignoring configured prompt options.

## 2.0.56 - 2026-10-23

### Fixed
- Fix SuiteCRM token refreshes being rejected during Formie integration deliveries. ([#20](https://github.com/verbb/auth/issues/20))

## 2.0.55 - 2026-10-17

### Fixed
- Fix SuiteCRM API requests using the installation root instead of the V8 API URL. ([formie#3010](https://github.com/verbb/formie/issues/3010))

## 2.0.54 - 2026-10-16

### Fixed
- Fix the SuiteCRM OAuth authorization URL using an incorrect endpoint. ([#19](https://github.com/verbb/auth/issues/19))

## 2.0.53 - 2026-10-16

### Fixed
- Fix the SuiteCRM OAuth client failing to load. ([#18](https://github.com/verbb/auth/issues/18))
- Fix OAuth and API errors omitting provider descriptions across multiple providers, including Salesforce, Google, Microsoft, LinkedIn, Mailchimp, and Docusign.
- Fix PayPal, Constant Contact, Drip, Shopify, and Square failing to report some rejected requests.
- Fix IdentityServer4, Etsy, Harvest, and GoToWebinar errors preventing provider failures from being reported.

## 2.0.52 - 2026-10-15

### Fixed
- Fixed a low-severity external identity validation vulnerability.
- Fixed a low-severity information disclosure vulnerability.

## 2.0.51 - 2026-10-09

### Fixed
- Fix SugarCRM API errors omitting provider messages. ([formie#2988](https://github.com/verbb/formie/issues/2988))

## 2.0.50 - 2026-10-08

### Fixed
- Fix OAuth password grants failing to create secure callback transactions. ([formie#2988](https://github.com/verbb/formie/issues/2988))

## 2.0.49 - 2026-10-02

### Fixed
- Fix Client Credentials API requests discarding provider response values required to resolve API URLs.

## 2.0.48 - 2026-09-29

### Fixed
- Fixed a high-severity external identity verification vulnerability. ([GHSA-h53r-cx6j-9m93](https://github.com/verbb/auth/security/advisories/GHSA-h53r-cx6j-9m93))
- Fixed a high-severity OAuth callback integrity vulnerability.
- Fixed OAuth callbacks retaining authority after the initiating Craft user loses access.
- Fixed OAuth callbacks accepting unsigned external return URLs.
- Fixed a high-severity external service transport vulnerability.

## 2.0.47 - 2026-09-23

### Changed
- Switch to RFC 3986 URI parser.

## 2.0.46 - 2026-09-18

### Fixed
- Return token persistence failures instead of reporting a successful save, and report missing stored tokens before constructing OAuth API requests.

## 2.0.45 - 2026-08-25

### Added
- Add `Tokens::EVENT_TOKEN_REFRESH_FAILED`, fired when a refresh token is permanently rejected (e.g. Google `invalid_grant`).
- Add `OAuthTokenRefreshException` so consumers can detect “reconnect required” without parsing provider error bodies.

### Fixed
- On `invalid_grant` (and similar permanent refresh failures), delete the stored OAuth token and throw instead of retrying API calls with a dead access token. Fixes integrations that appeared “Connected” for ~a week then failed until reconnect (common when a Google OAuth app is still in **Testing** publishing status).

## 2.0.44 - 2026-08-11

### Added
- Add PKCE (S256) support for Salesforce OAuth authorization-code flows.
- Persist and restore League OAuth2 PKCE verifiers across the OAuth redirect for any provider that enables PKCE.

## 2.0.43 - 2026-07-30

### Fixed
- Fix OAuth 401 retries skipping token refresh for providers that omit access-token expiry (for example Salesforce), which caused repeated `INVALID_SESSION_ID` failures until reconnecting.

## 2.0.42 - 2026-07-21

### Fixed
- Fix `client_credentials` API requests discarding the request payload (empty body), introduced in 2.0.41.

## 2.0.41 - 2026-07-11

### Fixed
- Fix `client_credentials` API requests sending an empty `scope` parameter for providers like Marketo that reject it.

## 2.0.40 - 2026-07-09

### Fixed
- Fix Apple sign-in fatal when is_private_email claim is omitted from the id_token.

## 2.0.39 - 2026-07-07

### Changed
- Update `lcobucci/jwt` to support `5.x`.

## 2.0.38 - 2026-06-30

### Fixed
- Fix `RedirectUri::getCallbackUri()` using a CP URL for detached installs (`cpTrigger = null`) when front-end login plugins expect a site URL.

## 2.0.37 - 2026-06-16

### Fixed
- Fix intermittent 401 errors for OAuth integrations when multiple queue workers refresh the same token concurrently.
- Reload OAuth tokens from the database before refreshing and before retrying 401 responses.
- Improve logging when token refresh fails due to `invalid_grant` (rotated refresh tokens).

## 2.0.36 - 2026-06-11

### Fixed
- Update `client_credentials` clients handling of scopes.

## 2.0.35 - 2026-04-29

### Changed
- Update `pkceVerifier` check logic.

## 2.0.34 - 2026-03-25

### Added
- Add RedirectUri helper to assist with redirection handling.

## 2.0.33 - 2026-02-18

### Changed
- Update `firebase/php-jwt` to support `7.x`.

### Removed
- Remove direct `paragonie/random-lib` dependency and use native PHP randomness for Twitter PKCE verifier generation.

## 2.0.32 - 2026-02-11

### Fixed
- Update Marketo to use `access_token` params.

## 2.0.31 - 2026-02-07

### Fixed
- Fix client credentials based grants throwing an error for scopes for some providers.

## 2.0.30 - 2026-02-06

### Fixed
- Update Marketo to use `client_credentials` grant.

## 2.0.29 - 2026-01-19

### Fixed
- Fix Client Credentials grants to using `getAccessTokenOptions()` and `scopes` in request.

## 2.0.28 - 2025-11-12

### Fixed
- Fix `GithubResourceOwner` typing.

## 2.0.27 - 2025-10-31

### Fixed
- Fix Client Credentials grants to using `getAccessTokenOptions()` and `scopes` in request.
- Fix type error for `AuthorizationUrlEvent`.

## 2.0.26 - 2025-07-22

### Fixed
- Fix PSR autoloading issue for Procurios due to typo.

## 2.0.25 - 2025-07-18

### Added
- Add SuiteCRM provider.
- Add Procurios provider.
- Add Marketo provider.
- Add LiveChat provider.
- Add Intercom provider.
- Add HelpScout provider.
- Add Front provider.
- Add CleverReach provider.
- Add the ability for providers to modify the options for a request.

## 2.0.24 - 2025-06-17

### Fixed
- Fix a merge issue with `AzureResourceOwner`.

## 2.0.23 - 2025-05-15

### Added
- Add support for `psr/http-message` "^1.0 || ^2.0".
- Add Bluesky icon.

## 2.0.22 - 2025-04-24

### Added
- Add `email` for Azure provider resources for common scenarios.

## 2.0.21 - 2025-04-12

### Changed
- Update GitHub, GitLab and PayPal provider classes to be proper case.

## 2.0.20 - 2025-03-01

### Changed
- Update `league/oauth2-client` dependency with refresh token fix. Provides official compatibility with PHP 8.3+.

### Fixed
- Fix OneCRM provider.

## 2.0.19 - 2025-01-03

### Changed
- Lock `league/oauth2-client` to `2.7.0` to prevent an issue with refresh token scopes on some providers.

## 2.0.18 - 2024-10-20

### Added
- Add Xero provider.
- Add CA domain to Zoho provider.

## 2.0.17 - 2024-09-27

### Fixed
- Update handling for `getBaseApiUrl()` when a token doesn’t yet exist.

## 2.0.16 - 2024-09-26

### Fixed
- Update handling for `getBaseApiUrl()` when a token doesn’t yet exist.
- Fix an error when logging error codes.

## 2.0.15 - 2024-09-26

### Fixed
- Fix an error when making a request with a query string, and refreshing an expired token in the same request.

## 2.0.14 - 2024-09-12

### Added
- Add Microsoft Entra provider.

## 2.0.13 - 2024-08-29

### Fixed
- Fix Constant Contact client not working.

## 2.0.12 - 2024-08-27

### Fixed
- Add conditional for Twitter `code_verifier` check to prevent errors when already supplied.
- Fix an error with token values not being typed correctly.

## 2.0.11 - 2024-08-09

### Fixed
- Fix an issue with the Generic provider.

## 2.0.10 - 2024-08-09

### Fixed
- Fix an issue with the Generic provider and duplicate `baseApiUrl`.

## 2.0.9 - 2024-08-02

### Added
- Add the ability to set `baseApiUrl` for providers as part of their config. This can be a string, or a callback function.

### Fixed
- Fix Zoho base API URL not taking into account `useDeveloper` setting.

## 2.0.8 - 2024-07-17

### Changed
- Updated Amazon Cognito provider.

## 2.0.7 - 2024-07-17

### Fixed
- Fix an error for IdentityServer4 `getBaseApiUrl()`.
- Fix an error for Fedex `getBaseApiUrl()`.
- Fix errors for Amazon Cognito Provider. (thanks @lucbernard).

## 2.0.6 - 2024-07-15

### Added
- Add Amazon Cognito provider.

## 2.0.5 - 2024-06-21

### Fixed
- Fix an error with Azure/Entra with login approval.

## 2.0.4 - 2024-06-21

### Fixed
- Fix Slack provider not setting correct auth token for requests.

## 2.0.3 - 2024-05-25

### Fixed
- Fix LinkedIn client to support v2 API.

## 2.0.2 - 2024-05-24

### Fixed
- Fix LinkedIn client to support v2 API.
- Fix an error with URL generation for authenticated requests.
- Fix error handling for IdentityServer4 provider.

## 2.0.1 - 2024-05-15

### Fixed
- Fix an error with Google provider

## 2.0.0 - 2024-05-11

### Added
- Add improved session-storage and restoration between authorization and callback methods, to improve failed sessions in some cases.
- Add IdentityServer4 provider.

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.

### Fixed
- Fix Apple provider token.
- Fix an error with Spotify error handling.
- Fix some Salesforce provider settings.
- Fix namespace for IdentityServer4 provider.
- Fix an error with URL generation for authenticated requests.
- Fix error handling for IdentityServer4 provider.

## 1.0.44 - 2026-02-18

### Changed
- Update `firebase/php-jwt` to support `7.x`.

### Removed
- Remove direct `paragonie/random-lib` dependency and use native PHP randomness for Twitter PKCE verifier generation.

## 1.0.43 - 2026-01-19

### Fixed
- Fix Client Credentials grants to using `getAccessTokenOptions()` and `scopes` in request.

## 1.0.42 - 2025-11-12

### Fixed
- Fix `GithubResourceOwner` typing.

## 1.0.41 - 2025-10-31

### Fixed
- Fix Client Credentials grants to using `getAccessTokenOptions()` and `scopes` in request.
- Fix type error for `AuthorizationUrlEvent`.

## 1.0.40 - 2025-07-16

### Added
- Unlock `league/oauth2-client` from `2.7.0`.

## 1.0.39 - 2025-05-15

### Added
- Add support for `psr/http-message` "^1.0 || ^2.0".

## 1.0.38 - 2025-04-24

### Added
- Add `email` for Azure provider resources for common scenarios.

## 1.0.37 - 2025-03-07

### Added
- Add Bluesky icon.

## 1.0.36 - 2025-01-03

### Changed
- Lock `league/oauth2-client` to `2.7.0` to prevent an issue with refresh token scopes on some providers.

## 1.0.35 - 2024-10-20

### Added
- Add Xero provider.
- Add CA domain to Zoho provider.

## 1.0.34 - 2024-09-13

### Fixed
- Fix an error with Microsoft Entra provider.

## 1.0.33 - 2024-09-13

### Added
- Add Microsoft Entra provider.

## 1.0.32 - 2024-08-29

### Fixed
- Fix Constant Contact client not working.

## 1.0.31 - 2024-08-27

### Fixed
- Add conditional for Twitter `code_verifier` check to prevent errors when already supplied.

## 1.0.30 - 2024-08-09

### Fixed
- Fix an issue with the Generic provider.

## 1.0.29 - 2024-08-09

### Fixed
- Fix an issue with the Generic provider and duplicate `baseApiUrl`.

## 1.0.28 - 2024-07-17

### Changed
- Updated Amazon Cognito provider.

## 1.0.27 - 2024-07-12

### Added
- Add Amazon Cognito provider.

## 1.0.26 - 2024-06-21

### Fixed
- Fix an error with Azure/Entra with login approval.

## 1.0.25 - 2024-06-21

### Fixed
- Fix Slack provider not setting correct auth token for requests.

## 1.0.24 - 2024-05-24

### Fixed
- Fix LinkedIn client to support v2 API.

## 1.0.23 - 2024-05-09

### Fixed
- Fix an error with URL generation for authenticated requests.
- Fix error handling for IdentityServer4 provider.

## 1.0.22 - 2024-04-05

### Added
- Add improved session-storage and restoration between authorization and callback methods, to improve failed sessions in some cases.

## 1.0.21 - 2024-04-04

### Fixed
- Fix Apple provider token.
- Fix an error with Spotify error handling.

## 1.0.20 - 2024-03-26

### Fixed
- Fix some Salesforce provider settings.

## 1.0.19 - 2024-03-23

### Fixed
- Fix namespace for IdentityServer4 provider.

## 1.0.18 - 2024-03-22

### Added
- Add IdentityServer4 provider.

## 1.0.17 - 2024-02-08

### Added
- Add JP Zoho data center.

### Fixed
- Fix Zoho using incorrect authorization URL for data center.

## 1.0.16 - 2024-01-30

### Added
- Add support for `multipart` request shortcut.
- Add `user-read-email` as default scope for Spotify client.

## 1.0.15 - 2023-12-18

### Fixed
- Fix `baseUri` normalization for credentials clients.

## 1.0.14 - 2023-12-17

### Fixed
- Fix requests not working correctly when either the `uri`, `url` or `baseUri` contained a dot character, or ended in a filename.

### Removed
- Removed `UrlHelper::normalizeBaseUri()` which is no longer required.

## 1.0.13 - 2023-12-17

### Added
- Add Fedex client.
- Add the ability to set the grant on providers, for providers that strictly accept only one kind.

### Fixed
- Fix incorrect base URI handling.

## 1.0.12 - 2023-12-08

### Added
- Add support for Craft’s custom Guzzle config when making requests.

### Fixed
- Fix trailing slash on `base_uri` for requests.

## 1.0.11 - 2023-11-07

### Fixed
- Fix `firebase/php-jwt` change causing issues with Apple and Azure providers.

## 1.0.10 - 2023-10-06

### Added
- Add support for LinkedIn REST APIs.
- Add `beforeFetchAccessToken` and `afterFetchAccessToken` to providers.
- Allow `uri` param for `getApiRequest()` to be an absolute URL.

## 1.0.9 - 2023-10-05

### Added
- Add FreeAgent provider.

### Changed
- Change LinkedIn to use new OpenID Connect API.

## 1.0.8 - 2023-09-13

### Added
- Add X (Twitter) helpers.

## 1.0.7 - 2023-09-07

### Added
- Add Telegram provider.

### Fixed
- Fix not returning most recent token for `getTokenByOwnerReference()`.

## 1.0.6 - 2023-05-27

### Changed
- Update PayPal client to work with latest API.

## 1.0.5 - 2023-05-17

### Changed
- Update PayPal API endpoint to support sandbox.

## 1.0.4 - 2023-04-12

### Added
- Add `defaultScopes()` to get the default scopes for clients.

## 1.0.3 - 2023-04-07

### Fixed
- Fix an error with Auth0 provider.

## 1.0.2 - 2023-04-07

### Added
- Add Neon CRM as a client.

## 1.0.1 - 2023-04-05

### Fixed
- Fix some providers’ base URI not normalizing correctly (Facebook).

## 1.0.0 - 2023-02-01

- Initial release.
