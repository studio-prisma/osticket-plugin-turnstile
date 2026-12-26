# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.3.0] - 2026-12-26

### Security

- The `action` of the siteverify response is now compared with the form being submitted. A
  token solved on the ticket form, for example, no longer works for a login. The ticket form
  that osTicket loads through `ajax.php` had no action at all; it now carries `ticket`.
- With an empty *Expected hostname*, tokens from any domain of the same widget were accepted.
  Now the token must come from the helpdesk URL in the osTicket settings or from the host the
  visitor addressed. Existing installations keep working without saving the configuration again.

### Upgrade notes

- **Enter the expected hostname.** The fallback above relies on the `Host` header, which can be
  forged where the web server answers for unknown hosts. The configured hostname cannot.
  osTicket asks for the secret key again when saving, so have it at hand.
- Behind a reverse proxy that replaces the `Host` header, an additional domain that is not the
  helpdesk URL can be rejected (`reason=hostname_mismatch` in the log). Enter all hostnames,
  separated by commas. If `Host` is an internal name or an IP address, the token is accepted
  and logged as `hostname_unverified`.
- Forms opened before the update may need one page reload.

### Changed

- *Expected hostname* is mandatory when saving with an active protection area, and accepts
  several hostnames separated by commas. Exempt are Cloudflare's test keys, which now raise a
  warning. A hostname that does not match the current address raises a warning too.
- CI: all GitHub actions pinned to commit SHAs instead of tags; actionlint runs from the shared
  action in `github-config-security-workflow` with checksum check (security workflow v1.2.1).

## [1.2.0] - 2026-11-24

### Security

- The "forgot password" forms for clients (`pwreset.php`) and agents
  (`scp/pwreset.php`) are now protected. Before, a script could trigger reset
  mails in bulk and probe which usernames exist, past an otherwise protected
  login. New area *Password reset*, on by default. Installations updated from
  1.1.x are protected immediately, without saving the configuration again;
  switching the area off is respected. Every POST to these scripts is checked,
  including one with an empty username.

### Changed

- `LICENSE` contains only the GPL-2.0 text, so GitHub detects the licence. The
  README now states that releases up to 1.0.3 remain available under MIT.

### Planned

- Make `TurnstileFormField` immune to the `Required` flag, so the setting cannot
  break the API and agent channels in the first place
- Localisation of the admin UI strings (currently German only)
- Optional allowlist for IPs that bypass the challenge

## [1.1.0] - 2026-10-27

Extends the client-login protection to the ticket access-link form and
moves the plugin to the GNU General Public License, version 2 or later.

### Security

- The ticket access-link form (email + ticket number) is now covered by the
  client-login protection. osTicket treats the ticket number there like a
  password (`UserAuthenticationBackend::process($lemail, $lticket)`) and sends
  an access link on success, so without a check ticket numbers could be
  guessed and mails triggered at will. A POST with `lticket` outside `scp/`
  and `api/` now needs a token, and the widget appears in the access-link
  form on `login.php` and `view.php`.

### Changed

- **License: GNU General Public License, version 2 or later**, instead of MIT.
  The plugin extends osTicket classes (`Plugin`, `PluginConfig`, `FormField`,
  `Widget`), and osTicket is GPL-2.0. Releases up to and including 1.0.3 stay
  available under MIT.

## [1.0.3] - 2026-10-26

A security release. A client login posted to `tickets.php` instead of
`login.php` reached osTicket's login logic without a Turnstile token. Update if
the client-login protection is on.

### Security

- Closed a bypass of the client-login check. osTicket's `secure.inc.php` pulls
  in `login.php` with `require` for logged-out visitors of `tickets.php` and
  `profile.php`, so the login logic runs while `SCRIPT_NAME` still names the
  calling script. The gate keyed on the script name and never saw a login POST
  sent to `/tickets.php`. It now treats `tickets.php` and `profile.php` as login
  pages, and any POST carrying `luser` or `lpasswd` outside `scp/` and `api/` as
  a login attempt.

### Fixed

- The widget now also appears on the login form that `tickets.php` and
  `profile.php` render inline. Before, that form posted to `login.php` without a
  token and was rejected. On the client side the widget goes only into the form
  holding `lpasswd`, not into the change-password form on `profile.php`.

### Changed

- `plugin.php` carries the repository `url`. osTicket links it in the plugin
  list, and its Plugin Update Check resolves the repository from this field;
  without it, installations could not check for releases.
- The release workflow reads the tag from `env` and accepts `vX.Y.Z` and
  `vX.Y.Z-rc.N` only, instead of expanding the tag input straight into shell
  code.

### Documentation

- Stated in both READMEs and both installation guides that the osTicket
  **Required** flag must not be set on the Turnstile field. It protects nothing
  — the plugin rejects an empty token locally as `missing` — but osTicket's own
  required check in `FormField::validateEntry()` runs for every origin, and
  `Ticket::create()` discards field errors only for `origin = email`. With the
  flag set, `POST /api/tickets.json` fails with `… is a required field`,
  surfaced as HTTP 500 because `include/api.tickets.php` maps validation errors
  without an `errno` to 500. No payload can work around it: the token arrives as
  `cf-turnstile-response`, not under the field's variable name.

## [1.0.2] - 2026-08-09

### Fixed

- Email intake was blocked whenever the Turnstile field sat on the ticket form.
  `TurnstileSettings::currentArea()` returned `ticket` for every script except
  `account.php`, so `validateEntry()` also ran during the mail fetcher's
  `api/cron.php` pass, found no token, and called `addError()`. osTicket does
  discard field errors for `origin = email` (`Ticket::create()`, `$field_filter`),
  but `FormField::addError()` writes straight into the parent form's error list
  as a side effect, and `Form::isValid()` returns `!$this->_errors` — the entry
  is already there before the filter is consulted. Every incoming message was
  counted and none was processed. Enforcement is now limited to the scripts that
  can render the widget (`open.php`, `account.php`); everywhere else
  `validateEntry()` returns without touching the error list. This restores the
  boundary `SECURITY.md` already declared: email intake and the JSON API are out
  of scope for this plugin.
- The `DISABLED` kill switch took the whole helpdesk down instead of silencing
  the plugin. The check sat before `FormField::addFieldTypes()`, so pulling it
  unregistered the `turnstile` field type. With a form row of that type in
  `ost_form_field`, every subsequent form instantiation died in
  `FormField::getImpl()` with `Class name must be a valid object or a string` —
  agent panel, customer portal, and mail import at once. The documented way out
  of a lockout led into a full outage. The field type is now registered
  unconditionally; `DISABLED` only suppresses verification and widget rendering.

### Added

- `TurnstileSettings::areaForScript()` — the enforcement allowlist as a pure,
  publicly testable string decision, mirroring `TurnstileLoginGate::needsBuffer()`.
- Tests: the `areaForScript()` allowlist table, regression group T10b (no error
  is raised on `api/cron.php`, `api/http.php`, `ajax.php`, `scp/tickets.php`,
  with a counter-check that `open.php` still enforces), and T13 covering the kill
  switch (field type stays registered, no enforcement, widget renders nothing).

## [1.0.1] - 2026-08-09

### Fixed

- Configuration could not be saved in two valid states. `pre_save()` reported
  warnings through the `$errors` array, but osTicket treats a non-empty
  `$errors` as an abort (`count($errors) === 0` in `PluginConfig::store()`).
  Enabling staff login with `fail_mode = closed` — the combination the install
  guide recommends — therefore blocked the save. Warnings now go through
  `osTicket::setWarning()` and no longer prevent saving.
- The output buffer is no longer started on every request. It is limited to the
  scripts that can render a widget (`login.php`, `scp/login.php`, `open.php`,
  `account.php`). `ob_start()` with a callback holds the whole response in
  memory until the request ends, so on an attachment download the entire file
  was buffered although the callback had nothing to do there.
- Replaced three references to a file that does not exist in this repository
  with `docs/INSTALL.md`. One of them was rendered in the admin panel.
- Corrected the PHP version claims, which contradicted each other across the
  badge, the manifest gate, and CI: the plugin is PHP 8.0 compatible, CI lints
  and tests 8.0 to 8.4, production runs 8.3.33. The claim that osTicket 1.18
  supports only PHP 8.1–8.2 was wrong; 1.18.2 and newer support 8.3 and 8.4.
- `README` listed the guest ticket form as off by default; it is on.

### Changed

- `isCompatible()` now requires PHP 8.0 instead of 7.4, matching the CI floor.
  A runtime that is never tested is no longer accepted.
- The expected hostname is presented as recommended rather than optional. Saving
  with an active protection area and no hostname raises a warning, and the field
  hint states the consequence: a token minted on another domain using the same
  widget is accepted.

### Added

- Security gate cases 11 (hostname mismatch is rejected) and 12 (large
  attachment download starts no output buffer) in the installation guide.
- Tests: `needsBuffer()` allowlist table in `unit.php`, integration case I7
  proving that a script without a widget gets neither a buffer nor a CSP rewrite.

## [1.0.0] - 2026-08-09

First public release.

### Added

- Cloudflare Turnstile verification for four independently switchable areas:
  guest ticket form, client registration, client login, and staff login.
- Server-side token validation against the Cloudflare `siteverify` endpoint,
  with a per-token result cache so a repeated validation inside the same request
  cannot be skipped or replayed.
- Optional hostname enforcement — the `hostname` field of the siteverify response
  is matched against the configured value, rejecting tokens minted for other domains.
- Configurable fail mode (`closed` / `open`) governing behaviour when Cloudflare
  is unreachable, plus a configurable siteverify timeout covering both the total
  and the connect timeout.
- `TurnstileLoginGate`, which injects the widget into the rendered client and staff
  login forms and relaxes osTicket's hardcoded Content-Security-Policy from within
  an output-buffer callback — no core patch, survives osTicket updates.
- `TurnstileFormField`, registering a `Cloudflare Turnstile` field type usable on any
  osTicket form, rendered in `render=explicit` mode with a re-render poller so it also
  works when osTicket loads the form via AJAX.
- File-based kill switch: `touch include/plugins/turnstile/DISABLED` aborts `bootstrap()`
  immediately, without database access and while locked out.
- Configuration validation on save: empty site or secret key rejected, hostname
  normalised to lowercase and syntax-checked, explicit warning when staff login is
  enabled together with `fail_mode = closed`.
- Failure logging with area, reason, IP, and a truncated detail — the secret key
  and Cloudflare error codes never reach the client.
- Guard rails against pointless outbound requests: tokens over 2048 characters and
  empty tokens are rejected locally.
- Test suite: lint, unit, fail-mode, integration, and an end-to-end harness against a
  real osTicket installation. siteverify is exercised against the real Cloudflare API
  using the official test keys.
- Installation guide with abort points, smoke test, and a ten-case security gate
  (English and German).

[Unreleased]: https://github.com/studio-prisma/osticket-plugin-turnstile/compare/v1.3.0...HEAD
[1.3.0]: https://github.com/studio-prisma/osticket-plugin-turnstile/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/studio-prisma/osticket-plugin-turnstile/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/studio-prisma/osticket-plugin-turnstile/compare/v1.0.3...v1.1.0
[1.0.3]: https://github.com/studio-prisma/osticket-plugin-turnstile/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/studio-prisma/osticket-plugin-turnstile/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/studio-prisma/osticket-plugin-turnstile/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/studio-prisma/osticket-plugin-turnstile/releases/tag/v1.0.0
