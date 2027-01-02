# Changelog

Changes to `semitexa/core` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

## 2027.01.02.0615 — 2027-01-02

### Added
- `ResourceResponse::setExternalRedirect()` sends a visitor to another site that your code or configuration names: the sign-in page of an outside provider, a payment page. `setRedirect()` goes on answering `/` for a host it does not know. The address has to be an absolute https one (http only to a development host: localhost, loopback, or a name under `.localhost` or `.test`), and must never come from the request.

## 2026.12.31.2212 — 2026-12-31

### Added
- `cache:clear` and `server:reload` also clear `var/cache/site`, where a site in an image of its own keeps its cache (`docker-compose.site.yml`). `server:reload` no longer follows a link that stands in place of `var/cache/twig`: it emptied the directory the link named. A link in place of `var/cache/site` itself is removed: mount that directory if the cache is to live elsewhere.
- The PHPStan rule `semitexa.noEval` reports `eval()`, in what a request runs and in commands. `bin/semitexa ai:verify` runs it with the others. Your own code that has one gets `@phpstan-ignore semitexa.noEval` with the reason, or loses it.
- `#[CliOnly]`: a class for a command, a worker or a scheduled job, never for a request. The PHPStan rule `semitexa.cliOnly` reports a class a request may build that draws with imagick, starts a process, calls pcntl, or injects or builds a class with this attribute. The web server gets an image of its own without imagick and pcntl (`semitexa/installer`), and this keeps your code able to run in it. A queued listener runs in the web server where no worker reads its transport (`in-memory`, what `EVENTS_ASYNC=0` gives), so there such work belongs to a scheduled job. A process a request has to start gets `@phpstan-ignore semitexa.cliOnly` with the reason.
- When the memory limit of the worker's container ends one of its processes, the log of `worker:run` names the setting to raise, `WORKER_MEMORY_LIMIT` in `.env`. It said only `killed by signal 9`.
- `WorkWaits::for('media:work')` tells a worker that starts only when there is work (`WORKER_ON_DEMAND`) that there is some, by a file in `var/run/work`. Without that setting it does nothing.

### Changed
- A server starts faster: the build it tries before the start compiles the code for its workers, not for itself alone. The first page of a new container came after 0.77-1.16 s instead of 0.98-1.46 s, and the site took 5 MB less. Without OPcache (`PHP_OPCACHE=0`) nothing changes. When the container does not build, what the build printed stands right above the refusal.
- A server with one worker (`SWOOLE_WORKER_NUM=1`, the default of `semitexa/essential`) renews it as one with several does: it tells its clients to reconnect before it leaves. Swoole cut every request on its way each time, after `SWOOLE_MAX_REQUEST` requests. With eight clients at once a third of those losses is left, with visitors who pause about a tenth. Live pages still reconnect, and new requests wait, as before, until the last request of the old worker is answered and the next one has started.

## 2026.12.31.0130 — 2026-12-31

### Added
- `PrivateSoundingPath`: one rule for which public routes are asked why they are public (`/profile`, `/account`, `/admin` and such). It asks nobody by itself: the releases of `semitexa/authorization` and `semitexa/dev` that need this one use it in `lint:access` and `make:page`.
- `ai:ask mechanisms` can name the HTTP client (`--id=http.client`), with an example: `HttpClientInterface` for the calls your code makes to an external API, and `FakeHttpClient` in place of it in a test.

### Changed
- A server beside Redis (`REDIS_HOST`) does not make the table for rate limits, which it never counted in: 8 MB less at rest. `RATE_LIMIT_STORE=table` makes it as before. A server whose `RATE_LIMIT_STORE` or `REDIS_HOST` was changed and that was only reloaded may have no table: each worker then counts alone until `server:restart`, and the log says so.
- With sealed code (`SEMITEXA_SEALED_CODE=1`) a worker reads Composer's class map again only when the file changed after the server started. It did each time and kept a copy of its own: up to 3 MB for each worker with every package installed.

### Fixed
- The built-in 401 page shows no stack trace in debug mode: a guest asked to sign in is no failure. The built-in error pages say they are in English.

## 2026.12.30.0435 — 2026-12-30

### Fixed
- Six PHPStan rules on injection report again, in `ai:verify` too: an injected property that is private or public, one of a scalar type,
  injection inside a trait, `#[Config]` on an array or on a class, a listener that names no `execution`. They looked for the attributes in
  a namespace that is gone since April and were silent. The container refused most of these when it was built; now you see them before.
- Two PHPStan rules on responses report again: a handler whose `handle()` returns an `HttpResponse`, and an `HttpResponse` built in
  application code, also where the class is imported under another name, which `lint:responses` does not see.
- An `Async` handler beside an answer with no template (plain JSON) runs. The copy of the answer it gets could not be made, the log said
  "Async handler failed", and it never ran; a `Queued` one failed in its worker the same way.
- Handlers of one payload and resource are taken by their `priority`, the highest first, as `routes:show` has always listed them; equal
  ones keep the order they had. It was recorded and never used: a handler that said `priority: -100` to come after a package's own could
  run before it. The ones that run in the request run in that order; an `Async` or `Queued` one is handed on at its turn and works later.
  If you gave a handler a priority, check that this is the order you meant.
- Inside the server the HTTP client calls `https:/host`, `https:///host` and `HTTPS://host` as the console does: they are `https://host`. The first was called in clear as a host named `https`, and the others were refused.

## 2026.12.29.1016 — 2026-12-29

### Fixed
- Inside the server the HTTP client did not know the proxy of the environment (`HTTPS_PROXY`, `http_proxy`, `ALL_PROXY`), which it obeyed in the console: where that proxy is the only way out, every call ended in "Could not resolve host", a sign-in with Google among them. It goes through the proxy in both now. If such a variable is set, name in `NO_PROXY` each host inside your network that the application calls (an S3 store, a local model), this machine too: `localhost,127.0.0.1,minio,ollama`. A network such as `10.0.0.0/8` is for addresses written in numbers, not for names in it. A call with `pinnedResolve` never goes through a proxy, which would look the name up by itself. What the server cannot do is said, not done another way: a proxy spoken to by `https://` or `socks4://`, one named by an IPv6 address, a user without a password, `user:password` longer than 255 bytes (`socks5://`: 250 each) or with a NUL byte, a `Host` header of another site over plain HTTP.
- A module that is a link in `src/modules` to a directory elsewhere was half there: its classes loaded by name, and none of its commands, handlers and listeners was registered. They are found now. No other link is followed. A project kept under a directory named `tests` had none of its classes found; it has them.
- A boot warning raised after the container is built is written to the log at once. Before, it was kept and never printed: a tenant layer whose provider fails, webhooks whose replays are not checked. `BOOT_STRICT_MODE` still refuses only what the build itself finds; a warning that comes later never fails a request.
- A directory or a file of the code that the application may not read (rights lost in a copy or an image's build) is named in the boot diagnostics. Its commands, handlers and listeners were missing before with no word about it. `code:seal` refuses a directory in `src/` that it can list and not enter, as it refused one it cannot list.
- On a PHP without the mbstring extension a long validation message, a log entry past one datagram, and the errors of `queue:failed` and `app:check` died on a function no polyfill has.

## 2026.12.27.0436 — 2026-12-27

### Fixed
- `app:check` (its part `lint:di`) failed on an install without the dev packages: `Semitexa\Testing\TestCase` "could not be loaded", as PHPUnit is not there. What semitexa/testing has for PHPUnit is not looked at any more.

## 2026.12.26.2232 — 2026-12-26

### Added
- Event `UserDisabled` (in `Semitexa\Core\Auth\Event`): an account is switched off, and what it was given ends for good. The package that keeps accounts dispatches it right after, and once more before the account is let in again, while it is still off; the one that keeps access tokens and connected agents revokes them. A listener that cannot end what it keeps throws, and the account stays off.

## 2026.12.26.1808 — 2026-12-26

### Security
- An exception's trace no longer holds what was being encrypted, the application's secret, or the headers and body of an outgoing request: with `zend.exception_ignore_args=0`, as in the app image, whatever prints or stores a trace could show a password or a provider's key. An address that curl does not take at all (one with a NUL byte) is an `HttpTransportException` now, as every other failed request, no longer curl's own `ValueError`.

## 2026.12.26.1220 — 2026-12-26

### Fixed
- An app whose own route stands at an address where a package has one too did not start, unless its payload extended the package's: "has a handler but never gets a request", or "answers POST in two payloads" where the app's has more methods. A package's payload is not the app's to change, so an update that brought such a route stopped the app. The app's route answers now, the package's handler rests, and `app:check` says so; `overrides:` on your payload says it was meant. A route that yours answers only in part is still refused.

## 2026.12.26.0253 — 2026-12-26

### Added
- A PHPStan rule, `semitexa.patternInsideLetter`, in the list `config/phpstan-rules.neon` and so in `ai:verify`: `\R`, `\v` or `\h` in a pattern without the `u` flag. They match single bytes there, and two of those are the second halves of letters in UTF-8: `preg_split('/\R/', …)` cuts a Ukrainian or Polish text inside its words, and an English test never shows it.

## 2026.12.25.2139 — 2026-12-25

### Changed
- A flash message waits until it is read. It was kept for the next request only, whichever that was: a poll or a stream that came first took it, and nobody saw it.
- A session handler of your own that implements `HeldSessionWriterInterface` needs two other methods: `writeIfHeld()` became `replaceIfSame()`, which writes only over what the request had read, and `prolongIfHeld()`, which gives a session a new lifetime and leaves its data alone. One that implements `SessionHandlerInterface` only needs nothing new. An object such a handler gives back is saved once it is `set()` again, no longer when it was changed in place.

### Fixed
- Requests of one browser that ran side by side undid one another's changes of the session. A session was saved whole, as the request had read it when it began plus its own changes, so the one that ended last put the rest back: a page still loading while a form was saved took the form's "Saved", or what it had put into the session, away again. A request now saves only what it changed, over what the session holds by then. Of two that change the same key the later save holds, for the whole value.
- `/metrics` without `SEMITEXA_METRICS_TOKEN` is for this machine only, and refuses what a proxy on it passes on. It let such a request in when the proxy's header came twice: a visitor who sent an `X-Forwarded-For` of their own, to which the proxy added a second one, read the metrics. `Cf-Connecting-Ip`, `Via` and every `X-Forwarded-*` are a proxy's headers too now.
- A request header that came in several lines, `X-Forwarded-For` or `Accept-Language` for one, was missing from the request. It is one list now, as RFC 9110 has it. Behind a proxy that adds an `X-Forwarded-For` line of its own (HAProxy does), a visitor who sent one as well was taken for the proxy itself: by `ClientIp`, so by the limits per address, and by the check that opens the developer's pages and the Observatory to this machine only.
- Without Redis, a session that grew longer than its row in the session table (`SWOOLE_SESSION_MAX_BYTES`, 65535) was cut there and lost: the visitor was signed out, and nothing said why. It is not stored now, and stays what it was before the request; a sign-in is answered "try again", and the log names the size, the limit and the largest keys.

## 2026.12.25.0702 — 2026-12-25

### Added
- `#[AppWindow]` beside `#[AsApp]` says how a window of the app behaves: whether it asks about unsaved changes before it closes, and which of save, reset and cancel stand at the bottom of a form in it. Without a name it is the app's main window, with a name it is one more, with settings of its own. `AppCatalog::window()` answers with these settings; for an app that says nothing it answers that the window asks and has all three. Semitexa OS does not read them yet: its windows close as before, without asking.
- `app:check` also says what is wrong with an `#[AsApp]`, a `#[PartOfApp]` or an `#[AppWindow]`: a name two apps took, a part of no app, a window declared twice.
- `Semitexa\Core\Support\Str::utf8()` turns somebody else's text (a server's answer, a driver's message, bytes cut at a limit) into valid UTF-8, and `Str::clip()` gives its first characters. A database column and JSON refuse the whole text over one byte that is no part of a character.

### Fixed
- A queued job that failed with an error that is not UTF-8 was in the journal without its reason.
- What is logged while `app:check` runs is not sent to `LOG_REMOTE`: the check uses no network. Where the container does not build, its report names the checks that did not run for it.
- A sealed start (`SEMITEXA_SEALED_CODE=1`) answered from the map in the image, without a word, when code was put into `src/` after `code:seal` where it did not look: outside of `src/modules`, behind a link deeper than a module's own `src`, in an `.inc` or `.hh` file of Composer's class map, in a file Composer loads at once, in a directory the server may not list. It now looks at every file of `src/` that Composer takes code from, and reads the code when one of them is not what the image was sealed with. `code:seal` fails where it cannot list a directory of `src/` or read a file there. Seal the image again after the update: a map of an earlier version is not read.
- A sealed start did not find a class named in another case, or one that is not the first in its file, unless that file was already loaded. A start that reads the code finds both.

## 2026.12.24.0813 — 2026-12-24

### Added
- `bin/semitexa app:check` checks an app's code with no database, no Redis and no network, also when the app cannot start: files parse, classes load, the container builds, handlers, routes and templates hold together. `--json` prints one report, and every problem names its file and line.
- `bin/semitexa code:seal`, the last step of an image's build, writes a map of the code beside Composer's own. With `SEMITEXA_SEALED_CODE=1` a start reads it and no longer reads every source file and loads every class: a start from an image did that each time, since unpacking gives the files a new ctime. Seal again after any change of the code; without the variable nothing changes. A module under `src/modules` that the map was not made with, one mounted into the image for example, is found by reading the code as before, and the log says so.
- `lint:handlers`, `lint:di`, `lint:scoping`, `lint:responses` and `lint:resources` take `--json`.
- `Semitexa\Core\Contract\ServedPerSiteInterface` on a payload says on which sites its route is there; on the others it answers 404, to a visitor who is not signed in as well.

### Changed
- With `REDIS_HOST` set, where sessions are kept in Redis, a server no longer reserves about 20 MB of shared memory for the session table. `SWOOLE_SESSION_TABLE_SIZE`, when set, is used as before.

### Fixed
- The server starts with `proc_open` and the other program functions switched off (`disable_functions`), as a site that runs its owner's code in a sandbox needs.
- One request with two `Origin` headers ended the worker process, and every request and stream it held. It gets no CORS answer now.
- An error in a handler that runs before the app (health, metrics, assets, CORS) is answered with 500 and logged; it no longer ends the worker.

## 2026.12.22.1750 — 2026-12-22

### Added
- App access: one rule says whether a person may open an app on a site.
  - `AppAccessRule::decide($app, $subject, $tenantId)` answers `AppAccessDecision::Granted`, `Refused` or `Unmanaged`. `decideForSite($app, $tenantId)` asks whether the app is on the site at all, for a listing with no person.
  - The rule reads what the site says from an `AppAccessInterface`: `AppSiteState::Off`, `On` or `Restricted`. For a restricted app it also reads whom the app is granted to, a person or one of their groups.
  - The order is: an app not allowed is refused to all, an `operatorOnly` app is the owner's only, and the owner opens every app. An essential app, or one the site says nothing about, is `Unmanaged`, which means the module rule decides as before. A request whose site is unknown (`null`) is refused. A restricted app opens for the site's admins and credentials and for its grantees.
  - The subject is built by `AppAccessSubject::account()`, `owner()`, `adminOf($id, $site)`, `siteCredential($site)` or `guest()`. Being an admin is bound to that one site.
  - A decision never lifts a role's ceiling: callers keep their audience and role checks. A store that cannot be read opens no more than it would have: a failed read of the site's state refuses everyone but the owner, and a failed read of the grants refuses only the accounts that needed one.
- `AppCatalog` lists the apps by name. Its `appOf($class, $routePath)` says which app a class or route belongs to.
  - `#[PartOfApp(NotesApp::class)]` names the app for a class whose route is not under the app's entry path. `#[PartOfApp(null)]` says a class is part of no app, for a public route under one: it stays open when the app is off.
  - A mistake stays with its app. Two apps of one name, an app that cannot be read, or a `#[PartOfApp]` naming no app is listed by `problems()`. `appOf()` throws `UnknownAppException` for such a class, and for a route under the entry path of a twin or an unreadable app; a door refuses it. Neither twin is listed.
  - Two apps on one entry path stay listed and are in `problems()`. A route there is refused unless its class has a `#[PartOfApp]`.
- `#[AsApp]` takes `essential: true` for an app nobody may be shut out of, Settings first. A site's state for such an app is never read.
- A principal that a door's own user model cannot read, such as a desktop that signs nobody in or a service credential, says who it is through `AppAccessSubjectSourceInterface::appAccessSubject($tenantId)`. Any other principal is a guest.
- Nothing changes until a package binds `AppAccessInterface`.
- `Semitexa\Core\Tenant\TenantDirectoryInterface` says which tenants exist and which are active, for code that takes a tenant from somewhere other than the request. Where it is bound, a live stream of a tenant that was suspended after it opened is closed at its next update instead of going on.

## 2026.12.17.1551 — 2026-12-17

### Added
- `Semitexa\Core\Auth\ActsForAccountInterface`: a caller that is not a person but acts as one account (a personal access token an account issued for its own agent) names that account with `actingAccountId()`. The caller stays a service subject and gains no session; code that scopes rows by owner binds this id, never the credential's own.
- Events `MachineCredentialIssued`, `MachineCredentialRevoked` and `MachineCredentialFirstUsed` (in `Semitexa\Core\Auth\Event`): the package that keeps credentials dispatches them and the one that keeps accounts journals them. Each carries the credential id, the account it acts as (or null), the tenant and the name it was given, never the secret.
- Event `UserPasswordReset` (in `Semitexa\Core\Auth\Event`): an account's password was set by someone who did not prove the old one (an operator, or a reset link). The package that keeps accounts dispatches it once the password is saved; the one that keeps personal access tokens revokes the account's tokens on it. A password the account changes itself is not a reset.

## 2026.12.16.0831 — 2026-12-16

### Added
- Limits: `LimitsInterface::check(new LimitRequest($accountId, 'notes.created', $amount))` answers allowed, or refused with a reason for the person (`LimitDecision`). An app or tool asks before a costly action. The bundled `AllowEverythingLimits` allows everything; a product binds its own with `#[SatisfiesServiceContract(of: LimitsInterface::class)]`. The class that asks declares each key with `#[AsLimitKey('notes.created', summary: '…')]`, and `bin/semitexa limits:keys` lists them, so a product knows what it can limit. Plans, prices and quotas are left to the product.
- Usage metrics are declared the same way: `#[AsUsageMetric('notes.created', summary: '…')]` on the class that records one. `limits:keys` lists them under the limit keys, and its `--json` output gains `metrics`, so a product knows what it can read per account.
- `#[AsTool]` and `#[AsApp]` take an `audience`: `ToolAudience::Staff`, the default, or `ToolAudience::Members` for a tool or app the site's members may use too (a member is a signed-in person who is not on the site's staff). `ToolDefinition::$audience` carries it, and `ToolAudience::of($class)` reads it from a class. A declaration that says nothing is for staff. `operatorOnly: true` together with `audience: ToolAudience::Members` is refused. Nothing changes for existing tools and apps.

## 2026.12.15.0550 — 2026-12-15

### Changed
- `LOG_LEVEL` set to a name that is not a level (`warn`, `trace`) is now said once per worker in PHP's error log (where PHP's `error_log` setting points: stderr by default, `var/log/error.log` outside dev; a rejected `LOG_SINK`, `LOG_REMOTE` or `LOG_CHANNELS` value is said there too) and by a new `system:doctor` check, `log.level`, which names the valid levels. The default is still used, as before.

## 2026.12.13.1727 — 2026-12-13

### Changed
- `validateNotBlank()` counts a string of only Unicode whitespace as blank: a no-break space (U+00A0, what a paste from a web page often carries), an ideographic space and the other space separators, not only what `trim()` strips. A name of one U+00A0 passed. `validateBlank()`, the conditional validators (`validateSometimes()` skips a blank value; `validateRequiredIf()`, `validateProhibitedIf()`, `validateRequiredWith()`, `validateRequiredWithout()`) and the setter-time `requireNotBlank()` read blank the same way, from one definition (`Semitexa\Core\Validation\BlankText`). For a text field that must be filled, use `validateNotBlank()`: `validateRequired()` refuses only `null`, which a non-nullable `string` never is.
- `validateBefore()`, `validateAfter()`, `validatePast()`, `validateFuture()` and their `OrEqual`/`OrPresent` forms read the user's value strictly: a date (`2030-01-01`) or an RFC 3339 datetime with its offset (`2030-01-01T10:00:00+02:00`, `Z`, fractional seconds of any length) that names a real day and time. They parsed it with PHP's free-form parser, so `tomorrow`, `+1 year`, `next monday` and `@1893456000` passed a future check and `2030-02-31` was compared as 3 March. Anything else, including `2030-01-01 10:00:00` and an HTML `datetime-local` value without an offset, now adds 'This value should be a valid datetime.' Convert such a value to a `DateTimeInterface` before the check if it should be accepted. The developer's threshold may still be relative (`'+1 day'`).
- `validateUrl()` accepts only http and https URLs by default. It accepted any scheme `filter_var` does, so `javascript://%0Aalert(1)`, `data:` and `file:` URLs passed and were later rendered as links. A caller that needs other schemes names them: `$this->validateUrl($errors, 'mirror', $this->mirror, ['https', 'ftp'])`.
- A blank (`''`) or `null` value for a non-nullable `int` or `float` payload field is a 422 naming the field, in every hydration mode, as `' '` and `'abc'` already were. It became `0`: a form whose quantity was left empty ordered zero items. A nullable field (`?int`) still takes a blank as `null`, an absent field keeps its default, and a `bool` still reads a blank as `false` (an unticked checkbox). A query parameter sent empty (`?page=`) to an `int` setter is refused the same way: make the setter `?int` if a blank should mean "not given".

- Event listeners with the same priority run in order of their fully
  qualified class name. They ran in discovery order, which follows the class
  map and the filesystem, so two machines or two workers could run tied
  listeners in a different order.

- `queue:work` no longer declares `--timeout`. The option was documented as a
  worker timeout but never read, and a job attempt has no time limit, so a
  worker started with `--timeout=30` ran without one. Passing it is now an
  error naming the unknown option. Remove it from supervisor commands.

### Fixed

- An empty file input is no upload. Swoole delivers it as an entry with `UPLOAD_ERR_NO_FILE`, and it used to reach a `?UploadedFile` setter as an object, or a setter typed `UploadedFile` as a failed upload (a 422 "No file was uploaded" on a form whose file is optional). Now the field is absent, as an empty text input left out of the form is: `hasFile()` is `false`, a nullable setter stays `null`, and a `name[]` list keeps only the files that were sent. A failed upload (partial, no temp dir, cannot write) is still delivered with its error.

### Security

- A payload setter whose parameter is marked `#[\SensitiveParameter]` no longer
  takes its value from the query string. `?password=x` on a sign-in URL used to
  fill the password when the body left it out. A URL ends up in access logs,
  browser history and Referer headers, so a secret is read from the body only.
  Other fields still read the query as before.

## 2026.12.11.2245 — 2026-12-11

### Changed
- Boot refuses two payloads that would compete for one request: the same route declared twice from one source level (two packages, or two project files) without `overrides`, and the same path in one tenant scope with method sets that intersect (`GET` and `GET,POST`). Until now one of them was silently never reached. A project or module payload still replaces a package's on the same route, and the boot now says so. Paths of the same shape with different parameter names (`/x/{id}` and `/x/{slug}`) are reported, not refused. A handler whose payload lost its route that way gets an error naming the winner.

### Fixed
- A page asked for JSON (or text) whose render context cannot be encoded (invalid UTF-8, NAN, INF) answers a reported 500 naming the first bad key, not a 200 with an empty body.
- Validating many bad items is linear again. Every composing validator copied the whole error list per item, so 64,000 bad list items took 34 s; they now take 0.04 s.
- A 422 from payload validation holds at most 1,000 fields and 256 KB of field names and messages. The first error always stays, and a `_truncated` entry says how many more were not reported.
- A route requirement holding its own regex group no longer shifts later path parameters. With `requirements: ['locale' => '(en|uk)']` on `/{locale}/posts/{id}`, `/uk/posts/42` hydrated `id` as `uk`. Parameters are now captured as named groups, and the router and the hydrator build the regex in one place.

## 2026.12.11.0646 — 2026-12-11

### Changed
- core declares a conflict on `semitexa/locale` older than 2026.07.07.1936. core's locale phase calls `LocaleBootstrapper::getEffectiveConfig()`, `LocaleContextStore::getSupportedLocales()` and the bootstrapper's `packProvider:` argument (`LocalePackProviderInterface`), which an older locale lacks; composer now refuses that pair instead of failing on the first localized request.
- `lint:templates` no longer asks for a CSRF field in a POST form whose Twig action holds another site's URL when the form, or the submit button whose `formaction` it is, says a bare `data-csrf-external` (no value). The marker is the author's word; the lint does not check where the action points. A token there would go to that site. An action that begins with a path, and a marker in a tag with a `{% %}` block, are still checked.

## 2026.12.10.1734 — 2026-12-10

### Added
- `#[AsTool]` (`Semitexa\Core\Tool`) marks a console command, or a class implementing `ToolInterface::call(array $arguments, ToolCall $call): ToolResult`, as a tool an agent may call. It uses the Model Context Protocol's words. `title`, and the hints `readOnly`, `destructive`, `idempotent` and `openWorld`, are MCP's own tool fields. Their defaults are pessimistic, as MCP's are: a tool that says nothing is taken to change and destroy things. `summary`, `useWhen` and `avoidWhen` make up the description. The input schema comes from the command's options. `surfaces` (`web`, `console`, `telegram`, `mcp`) replaces `channels`. `confirmation`, `supportsDryRun`, `operatorOnly` and `allowed` stay as the host's policy. `ToolRegistry` reads them all, and `ai:tools` (`--surface`, `--json`) lists them. It replaces `#[AsAiSkill]` from semitexa/llm, which stays as a deprecated shim for two releases. A window the shell opens is an app of semitexa/os, not a tool: `ui` is refused as a surface. `ToolInterface::call()` takes a `ToolCall` (surface, dry run, actor, tenant). A command name such as `cache:clear` is `cache.clear` to an MCP client. A surface lists no operator-only tool unless asked.

- `#[AsApp]` (`Semitexa\Core\Tool`) declares an app: a window the shell opens on its `entry` route, with a `name`, a `title`, and an optional `icon`, `summary`, `useWhen`, `avoidWhen`, `operatorOnly` and `allowed`. An app is not a tool. It has no surfaces, hints or confirmation, `ToolRegistry` never lists it, and an MCP client never sees it. It may take launch arguments, `exposeArguments` with `argumentHints` (what to open it at, such as a page's name), and refuses an argument that is not a lowercase word or a hint for an argument it does not take. A class that carries both `#[AsTool]` and `#[AsApp]` is left out with a warning. Apps replace `#[AsAiSkill]` with the `ui` channel. Until semitexa/llm reads `#[AsApp]` into the assistant's manifest (its next release), keep an existing UI skill on `#[AsAiSkill]`.
- `ToolTenantScope` (`Semitexa\Core\Tool`) answers which tools one caller may see: the operator sees every tool; a tenant sees tools of modules mapped to it by `TENANT_*_MODULES` and of semitexa/* packages, never an `operatorOnly` tool or one from an unmapped project module or a consumer's own package. The rule semitexa/llm applies to the assistant's manifest, in core so the MCP endpoint applies the same one. `moduleAllows($class, $tenantId)` answers the module half alone, for classes that are not tool definitions (llm's skills).
- A declared `inputSchema`'s `required` list now has `requiredArguments` added to it. An empty `required` no longer drops them.

### Changed
- `ModuleRegistry::getModuleNameForClass()` names the module with the longest matching namespace: a module nested in another's namespace owns its classes. `getModuleForClass()` returns that module's whole record.
- `cache:clear` and `contracts:list` are declared with `#[AsTool]`. Core no longer names `semitexa/llm` classes.
- A Redis that cannot be reached opens the circuit breaker on Predis 3 as it did on Predis 2. Predis 3 reports a refused connect, a failed DNS lookup and a connect timeout as `Predis\Connection\Resource\Exception\StreamInitException`, and a read or write that timed out as `Predis\TimeoutException`; neither is a `Predis\Connection\ConnectionException` any more. `RedisCircuitBreaker` and `RedisConnectionPool` count all three, and `RedisUnavailableException::from()` takes any `Predis\PredisException`. Code of yours that catches `ConnectionException` to survive a Redis outage has to catch the other two as well.

### Security
- Requires `predis/predis` `^3.7.1` (was `^2.0`). Every Predis 2 release is blocked by Composer for two advisories: command injection through `AbstractAggregateConnection::write()` on cluster and replication connections (PKSA-f9j7-4qg7-xnh7, fixed in 3.6.1) and a quadratic-time regex in `MONITOR` parsing (PKSA-b567-hr8h-6y87, fixed in 3.7.1), so `composer install` of semitexa/core failed. `^3.7.1` is also past PKSA-rsrk-k4fb-2km5 (a cluster transaction abort that leaves `MULTI` open, Predis 3.0.0 to 3.6.x, fixed in 3.7.0), so a project needs no advisory ignore. Every connection now opens with `HELLO` and names itself `predis` (`CLIENT SETNAME`), as Predis 3 does. The password `0` still authenticates: Predis 3 tests the password with `empty()` and sends no `AUTH` for it, so the pool's connections come from `RedisConnectionFactory`, which sends it.

## 2026.12.09.0110 — 2026-12-09

### Fixed
- `RedisConnectionPool` serves a call made outside a coroutine from its one shared CLI client, even after a coroutine has booted its channel pool. It popped the channel there, and Swoole ended the process with "API must be called in the coroutine", an error nothing can catch. A combined test run (core, ssr, locale, os, testing, src/modules) died that way with exit 255 and no message: an os test's ORM write published an SSE invalidation through a pool that an earlier coroutine test had booted. A server request always runs in a coroutine and is unchanged.
- A JSON request body that is not a JSON object is a 400 before any setter runs, with
  `MalformedRequestBodyException` naming the reason (a syntax error, nesting deeper
  than 64 levels, a control character, or a string, number or list at the top). Before,
  it left the payload on its defaults and the handler ran on them. Invalid UTF-8 stays a
  422 naming the body. An empty body, or one of whitespace only, still leaves the
  defaults for `validate()` to judge. A body sent as `text/plain` is not read as JSON,
  so its fields stay at their defaults; check required fields in `validate()`.
- A JSON number under a string payload setter keeps the digits PHP decoded. A whole
  number past `PHP_INT_MAX` (a 20-digit id) arrived as `1.2345678901235E+19` and
  `123456789012.345` as `123456789012.35`. The body is now decoded with
  `JSON_BIGINT_AS_STRING` (`Request::getJsonBody()` too), so such an id arrives as its
  digits, and a finite float arrives in the shortest form that reads back as the same
  float, in plain digits (`0.10` as `0.1`, `1e20` as `100000000000000000000`); one
  that decodes to infinity (`1e309`) is a 422 naming the field. Digits a float
  cannot hold are still lost in decoding, without an error (`0.1000000000000000001`
  arrives as `0.1`): when exact digits or formatting matter, send the value as a JSON
  string.
- A shadow host's static files (`SHADOW_STATIC_ROOT`): a 304 now carries the file's
  `Content-Length` and no `Content-Type`, and a 301 to the directory's `/` no
  `Content-Type`. Both carried Swoole's defaults, `Content-Type: text/html` and
  `Content-Length: 0`, which no file server sends with a 304 and which named the server.

## 2026.12.08.0801 — 2026-12-08

### Added

- Shadow hosts: `SHADOW_HOSTS` (a comma list, or `*` for every host but those in `SHADOW_EXCEPT_HOSTS`) serves hosts that show nothing naming Semitexa, Swoole or PHP. There only routes whose payload carries `#[ServedOnShadowHosts]` answer, without a session (no session or `XSRF-TOKEN` cookie). Everything else is a plain 404: framework routes, `/os`, `/__*`, `/health`, `/metrics`, `/assets`, `OPTIONS` and a wrong method (no `Allow`). Responses carry no `Server` header (`SHADOW_SERVER_HEADER` sets one), no `X-Semitexa-*`, `Server-Timing` or `Vary: X-Semitexa-Shell`. Every 4xx or 5xx there, the pipeline's own refusals included (415, a validation 422, a 401 or 403, `#[RateLimit]`'s 429), is a neutral page, or the app's own `SHADOW_ERROR_PAGES/<host>/<status>.html` (for a host `SHADOW_HOSTS` names) or `<status>.html`; no error route runs on a shadow host. `SHADOW_CACHE_CONTROL` is used when a route sets no `Cache-Control`. A locale redirect is not followed there, and a tenancy refusal is the plain 404. Other hosts are unchanged. The gate trusts the `Host` header: keep the origin reachable only through the CDN, or a client can name the console's host. `SHADOW_HOSTS` takes effect on `server:reload`. Swoole itself still answers a malformed request or an unknown method with a bare `400` before PHP runs.
- Shadow hosts are capped per worker: `SHADOW_MAX_CONCURRENT` (unset or `0`: no cap) is how many shadow-host requests one worker handles at once (a static file leaves the count once Swoole's sendfile has it: measured, 20 slow downloads under a cap of 1 all answered); past it a shadow request is the neutral 503 with `Retry-After: 1`, and requests to other hosts are neither counted nor refused, so a flood on the public hosts leaves the console room.
- Shadow hosts serve prebuilt files: with `SHADOW_STATIC_ROOT`, a GET or HEAD on a shadow host is answered from `SHADOW_STATIC_ROOT/<host>/<path>` before any route (`/` and `/dir/` serve `index.html`, `/dir` redirects to `/dir/`), with a weak ETag (real path, inode, mtime, size: publish by a new version or a rename; a rewrite in place of equal size within one second keeps its tag) and 304, `public, max-age=3600` for non-HTML files (`SHADOW_STATIC_CACHE_CONTROL`) and `SHADOW_CACHE_CONTROL` for HTML. The host's directory may be a symlink to a built version, directly or through further links: switching or removing one takes effect with the next request. Keep nothing but host directories in `SHADOW_STATIC_ROOT`: under `*` every directory there answers as a host. A HEAD carries the file's `Content-Length`; a file removed between the lookup and the send is a plain 404 with `no-store`, not an empty 200. Nothing outside it is served (no `..`, no dot files but `.well-known`, symlinks resolved inside it). A path with no file, and every other method, goes on to the host's routes. `SHADOW_ERROR_PAGES` is read relative to the project root, and under `*` a host's own `<host>/<status>.html` is used too (read each time, not kept).

### Changed

- `CookieJar::set()` now sends `HttpOnly` and `SameSite=Lax` unless you pass `httpOnly` or `sameSite`, and `Secure` as `SESSION_COOKIE_SECURE` decides for the request (on HTTPS by default). A cookie that a script reads or writes needs `'httpOnly' => false`: a browser will not let a script overwrite an HttpOnly cookie. The framework's own locale cookie already passes it.
- `CookieJar::set()` throws `InvalidArgumentException` for an option it does not know (`httponly`, `samesite`, `max_age` used to be dropped without a word), for a name and value over 4096 bytes encoded, for `SameSite=None` without `Secure`, and for a `sameSite` other than lax, strict or none. Browsers drop each of these cookies silently. `remove()` is unchanged.

### Fixed

- In dev mode the developer tools open again at a project's `.test` name through the shared local router (`http://<name>.test/__observatory`). The router reaches the app by its container name, so the app saw the router's own address instead of the Docker gateway and refused it. Inside a container, a request from the address of `semitexa-router-proxy` on the project's network now counts as this machine, under the same conditions as one from the gateway, and only when it forwards an `X-Forwarded-For` from this machine. Another container on that network is still refused. The router's name is looked up only by the running server, with a 0.5 s limit, and the result is kept for 10 s.

## 2026.12.04.1103 — 2026-12-04

### Changed

- In dev mode the developer tools (`/__observatory`, the Workbench, the source) no longer open at `http://localhost:<port>` or `http://127.0.0.1:<port>` when the request comes through Docker's published port. A proxy on the same host sends that same name, so a dev-mode app on a public server showed the tools to every visitor. Open them at `http://<project>.localhost:<port>`, which `bin/semitexa server:start` now prints. With semitexa/dev, a page opened at the old address is redirected there. Scripts, fetches and frames are not redirected: they get a 404, so tooling that calls a `/__` endpoint has to use the new name or the Observatory token.
- From the Docker gateway, a dev-tools request is also refused when it carries `Via`, an `X-Forwarded-Host` or `X-Forwarded-Server` that is not a name under `.localhost` or `.test` (such as `shop.localhost`; a bare `localhost` is refused too), or speaks HTTP/1.0 without a forwarding header. `Cf-Connecting-Ip` now counts as a forwarded visitor.

### Added

- `SEMITEXA_DEV_SURFACES=off` in `.env` closes the developer tools for a server that runs dev mode on purpose. The Observatory token still opens the Observatory.
- `ThisMachine::localhostUrl()` returns the same URL under `<project>.localhost` for a request refused only because it named bare `localhost` or a loopback address such as `127.0.0.1`, and null for any other request.

## 2026.12.02.2150 — 2026-12-02

### Added

- `system:doctor` has a new check, `server.image-php-version`. It warns when the running PHP is not the release your `Dockerfile` pins. `bin/semitexa update` brings the new pin but does not rebuild the image, so the hint names `bin/semitexa server:restart`. It also warns when the `Dockerfile` builds from a tag with no patch release, such as `php:8.4-cli-alpine`: a build then reuses whatever the cache holds and never picks up a PHP security release.

## 2026.12.02.0845 — 2026-12-02

### Fixed

- A test that calls a route in the process (semitexa/testing's `CallsRoutes`) no longer gets a 500 from every route that renders a resource object ("No ResourceObjectMetadata registered"). The in-process start-up now warms the resource metadata registry, as a worker does at start; a test no longer needs `ensureWarmed()` in `setUpBeforeClass()`.

## 2026.12.02.0258 — 2026-12-02

### Fixed

- A resource declared JSON (`#[AsResource(format: ResponseFormat::Json)]`) now answers its own body to `Accept: application/json`, as it already did to `*/*`. Before, its automatic render handle made the framework wrap the documented body in a page document (`{"page":…,"content":{…}}`), the `GET /status` example in the routing docs included.
- A record not found on an `#[ExternalApi]` route (`NotFoundException`) now answers with the API error envelope, status 404 and code `not_found`, like every other domain error on that route. Before, it skipped the envelope and the client got the site's HTML 404 page. Other routes still show the `error.404` page.

## 2026.12.01.1406 — 2026-12-01

### Fixed

- The session cookie is now refreshed once a quarter of `SESSION_LIFETIME` has
  passed, not half. A refresh whose response is lost (a tab closed
  mid-request, a dropped connection) leaves the browser on the old cookie;
  the next refresh is now due before that cookie expires, where with a half
  step it fell due on the expiry itself. This holds when the lost refresh went
  out with more than a quarter of the cookie's lifetime (plus a second) left
  and `SESSION_LIFETIME` has not changed since the old cookie was issued, and it
  helps only if the visitor makes another request before the old cookie
  expires. An idle visitor is now signed out after between three quarters and
  all of `SESSION_LIFETIME`.

## 2026.12.01.0453 — 2026-12-01

### Fixed

- Ordinary requests that already carry the current `semitexa_session` and
  matching `XSRF-TOKEN` cookies no longer re-send them unless the cookie is
  past half its lifetime or the CSRF token changed, so a response saved before
  a sign-in retired its id and delivered after the sign-in's response cannot
  restore the retired cookie in the browser. Because the cookie's expiry now
  moves only once per half-lifetime, a visitor who goes idle is signed out
  after between half and all of `SESSION_LIFETIME`, not after all of it.

- Raising `SESSION_LIFETIME` no longer signs active visitors out. The session
  remembers when the cookie it sent expires, not when it was sent. A cookie
  sent under the old, shorter lifetime is refreshed before it runs out, and one
  that would outlive a lowered lifetime is sent again shorter. Sessions stored
  before this release send their cookie once more on the next request.

- A response that used a session, or came with a stored one, now carries
  `Cache-Control: private` unless the handler set its own, even when the
  session could not be saved or the store was down. Most such responses no
  longer send `Set-Cookie`, and `Set-Cookie` was what kept shared caches
  (nginx `proxy_cache` by default) from storing a signed-in page or a form
  with its CSRF token. A response that used no session stays cacheable.

- On a full Swoole session table, making room no longer evicts a sign-in's or
  a sign-out's retirement marker. It used to go first, since a marker expires
  soonest, and a request still carrying the retired id was then read as
  unknown: its response could expire the new sign-in cookie. A row replaced
  since the scan with the same expiry is no longer deleted either: the reclaim
  compares the data as well. `Session::RETIRED_MARKER` is public for the stores.

## 2026.11.25.2141 — 2026-11-25

### Security
- **A sign-out is no longer undone by a request that was on its way.** A
  request that had read the session before a sign-out (or a sign-in) saved, and
  finished after it, wrote the old session back under the old id with a full
  lifetime and sent that cookie again: after a sign-out the signed-in session
  was back for anyone holding the old cookie, and after a sign-in the visitor
  was signed out. A session id a browser holds is now written only while the
  store still holds a session under it; otherwise the request stores nothing and
  sends no session cookie. In Redis the check and the write are one script. On
  the Swoole table they are made under a lock all workers share, and so is every
  other change of that session's row (64 locks, created with the table before
  the workers fork; a session write waits for another only on the same lock,
  and the wait lets the worker's other coroutines run). A lock that does not
  come in 0.1 s (its holder is slow, or died) changes nothing of a session a
  browser holds and deletes no row to make room: the save is lost, a sign-in or
  a sign-out is answered "try again", and a full table stays full. If a worker died holding
  it, that lasts for 1 in 64 session ids until the server restarts, with a
  warning at most once a minute naming `server:restart`. A
  custom `SessionHandlerInterface` gets a read followed by a write: a sign-out
  that lands exactly between them is still written over; implementing
  `HeldSessionWriterInterface` closes that. To notice: a session that expired or
  was evicted while its request ran is no longer started again by that request.

### Fixed
- **A request sent just before a sign-in no longer signs the visitor out.**
  `regenerate()` deleted the old session id at once, so a poll or a reconnecting
  stream that left the browser with the old cookie and was answered after the
  sign-in found an id the store did not know. Its response expired that cookie
  (before 2026.11.25.1338: set a guest's), and in the browser that replaced the
  signed-in one. The old id is now kept for 10 seconds
  (`Session::RETIRED_ID_GRACE_SECONDS`) as a marker without data, and a request
  that presents it is served as a guest and sent no session cookie and no
  `XSRF-TOKEN`; what it writes to its session is not stored. The marker does not
  lead to the new session: the id from before a sign-in still opens nothing. To
  notice: for those 10 seconds the store holds one more key per sign-in or
  sign-out (`{"__retired__":1}`), and a sign-in whose handler runs on a retired
  id, or beside another sign-in on the same session, answers 503 with
  `Retry-After`. On a full Swoole table the sign-in no longer evicts its own
  marker.

## 2026.11.25.1338 — 2026-11-25

### Security
- **A guest request that does not use the session no longer creates one.** Every
  response used to write a session row and send `semitexa_session` and
  `XSRF-TOKEN`: an anonymous 404, a 401 of a webhook route, each probe of a
  scanner. A flood of them filled the store, and on the Swoole table (4096 rows
  by default) evicted the sessions of signed-in visitors. A session is now stored,
  and its cookies sent, when the visitor presented one the store holds, when the
  request wrote to it, or when it read its id or its CSRF token (`csrf_field()`,
  `csrf_token()`). A stored session is still written on every request, so its
  lifetime slides as before. To notice: a guest page with no form sets no
  `XSRF-TOKEN` cookie, and a script's first POST from it carries no session
  cookie, so it is not CSRF-checked, as any request without one. A POST refused
  by the CSRF check stores no session either. A session cookie the store no
  longer knows (expired, evicted, lost with a restart of the store) is expired
  in the browser, with its `XSRF-TOKEN`, unless the request starts a new session. Composer installs this version only
  with a `semitexa/ssr` newer than 2026.11.25.0522 (a `conflict`): on an older
  one, a guest's page with deferred or live components would lose its stream's
  session.

### Changed
- **`lint:templates` refuses a POST form without a CSRF token.** Such a form works
  for a new guest, who has no session yet and is not checked, and answers 403 for
  every visitor who has one. With guest sessions created only on use, a page no
  longer shows this by itself, so the lint does, as an error. A form passes with
  `{{ csrf_field() }}` directly inside it, or an `<input>` named `_csrf`; a field
  printed by an included template, a macro or a `{% set %}` variable is not seen. Not checked: a GET
  form, a form without a method, a form that posts to an absolute URL written in
  the template (`http://`, `https://`, `//`), markup in a comment or
  `{% verbatim %}`. A literal absolute URL is taken for another site: a form that
  posts to this app uses a path, or a Twig expression, which is checked. A method
  written as a Twig expression counts as POST, and so does a button with
  `formmethod="post"`; a submit button with its own `formaction` posts there
  with the form's method.
  After the update, run `bin/semitexa
  lint:templates` and add the field where it reports one.

## 2026.11.25.0522 — 2026-11-25

### Fixed
- **A project event listener in its module's `Application/Handler/DomainListener/`
  is registered.** The module-structure guide puts it there, but only
  `Event/DomainListener/` was read, so such a listener never ran and boot said
  nothing. Both directories are read now, and an `#[AsEventListener]` class under
  `App\` outside them is reported at boot instead of skipped. After the update
  such listeners start running: check what they do before deploying. In strict
  boot mode a misplaced listener now stops boot.

## 2026.11.23.1729 — 2026-11-23

### Added
- **`contracts:list` says what decided each contract's active implementation,
  and `lint:di` warns about a tie between two project modules.** For a contract
  with two or more implementations, `decided_by` names what separated the active
  one from its closest rival:
  - `extends`: a declared relation, `extra.semitexa-module.extends`;
  - `project-module`: a project module over a package;
  - `core-default`: any module over Core;
  - `discovery-order`: nothing relates them, so the module found first won.

  `tied_with` lists the implementations it beat only by that order, and
  `ServiceContractRegistry::getDecisions()` and `getProjectModuleTies()` carry
  the same. Until now such a tie resolved silently. `lint:di` prints a warning,
  without failing, when both tied modules are the project's own, naming both and
  the `extends` that would decide it.

### Changed
- **The service contract registry alone decides a contract's active
  implementation.** The container also asked a generated
  `src/registry/Contracts/*Resolver.php` for it, in `get()` and for a factory's
  default, while property injection followed the registry, so an edited
  `getContract()` split the container and `contracts:list` showed neither side.
  No edit survived anyway: `registry:sync:contracts` rewrote every resolver after
  each composer install or update. Resolvers are no longer read, and
  `registry:sync:contracts` no longer writes them: it removes the generated ones
  it finds (a file without the generated header stays) and still generates the
  factory classes. To choose between two implementations, declare the relation
  (`extends`) in the module's `composer.json`.

### Fixed
- **A queue worker runs only the jobs this boot queues.** A queue message names
  the classes the worker builds and runs, and whoever can write to the broker
  chooses them. The worker built the request, response or event a message named
  first, through `set*()` methods of any visibility, and then ran any container
  service with a `handle()`: every synchronous payload handler, or a service that
  is no listener at all. A handler message now runs only a handler discovery
  registered as `Queued`, for the request and response classes it is registered
  for, and an event message only a listener registered as `Queued` for exactly
  that event class. Anything else goes to the dead letter before anything of it
  is built. `PayloadSerializer::hydrate()` calls only public, non-static setters,
  as `PayloadHydrator` does: a DTO that relied on a private or static `set*()`
  to come back from a queue loses that field.

## 2026.11.23.1215 — 2026-11-23

### Changed
- **A session cookie is used only when the server issued its id and still holds
  the session.** Any 32-byte cookie value used to be taken as the session id,
  stored under and sent back, so a client could choose the id a session lives
  under (session fixation; sign-in and sign-out already replaced the id). The
  id must now be 32 lowercase hex characters and present in the session store;
  anything else gets a new id. Noticeable in one case: a browser whose session
  the store no longer has (expired, or the in-memory table lost at a restart)
  gets a new cookie value instead of an empty session under the old one.

### Fixed
- **`CrossSiteRead` compares an `Origin` as scheme, host and port.** With no
  `Sec-Fetch-Site`, a page on another port or scheme of the same host was taken
  for the app's own when the `Host` header named no port: `http://localhost:3000`
  could read a developer surface (the Observatory, the UI Workbench) served at
  `Host: localhost`, and so could `https://` beside `http://`. A port left out
  is now the scheme's default on both sides, so `Host: example.test:80` with
  `Origin: http://example.test` is the same origin; it was refused before.
  Browsers send no `Sec-Fetch-*` to a plain-http host that is not localhost,
  `127.0.0.1` or a `*.localhost` name (a LAN address, `myapp.test`), so there the
  `Origin` is the only check. Behind a TLS-terminating proxy the request is
  `https` only when a trusted `X-Forwarded-Proto` says so (`TRUSTED_PROXIES`;
  loopback by default): from a proxy that is not listed, the requests of an
  `https` page that carry an `Origin` (a fetch, a form POST) are refused, the
  safe side. A `Host` that is more than a host and a port
  (`localhost@evil.example`) is refused too.

## 2026.11.23.0659 — 2026-11-23

### Added
- **`worker:run`, a new command: the worker's roles as forks of one process.**
  It runs every line of `worker:processes`, each started again after its
  pause. Nothing uses it yet: the scaffold's worker container, which starts a
  `php` for each line, switches to it in the next semitexa/installer release.
  Measured on a new project: five roles each loaded the framework for
  themselves, about 74 MB of private memory a role (370 MB at rest); forked
  from the one process that loaded it they add 3 to 6 MB each (about 95 MB in
  all). Each role is still its own process, named `semitexa <command>`:
  `kill <pid>` restarts one, and one that dies is reported and started again.
  A role started again runs the code loaded when `worker:run` started, not
  what is on disk: `kill -HUP` on `worker:run` makes every role finish the work
  in hand and loads the code again without the process exiting, and a role
  started again while a loaded file has changed names the files in the log.

### Changed
- **A worker that finds a valid classmap cache no longer reads every source
  file to learn what it declares.** The classmap discovery builds by walking
  the sources is kept in `var/cache/discovery` and checked against them on
  every boot by each file's mtime, size and ctime: an edited, new or removed
  file is still seen with nothing to clear, and only changed files are read.
  On an empty cache (a first boot, or the one after `cache:clear`) every file
  is read as before, then the result is stored. Attribute lookups are not
  cached: every process still loads the classes of the map to read them.
  `cache:clear` removes the cache; `cache:clear --twig` does not.

## 2026.11.21.1434 — 2026-11-21

### Changed
- **`APP_SECRET` is required outside dev and test, and has been since
  2026.10.29.1052.** That release did not say so here. With `APP_ENV` set to
  anything but `dev` or `test` and no `APP_SECRET`, signed components, encrypted
  values and signed links each fail with a 500 at their first use. Set it in
  `.env` to a long random value, for example `openssl rand -hex 32`.
  `bin/semitexa system:doctor` reports a missing one (check `app.secret`).

### Added
- **The server refuses to start when it cannot write where it logs.** A
  command run as root (`bin/semitexa update`, for one) can leave `var/` owned by
  root; the server, running as another user, then could not create its daily
  `swoole.log.<date>` and hung at every start with no log line. Now the start
  stops with an `[Semitexa] THE SERVER WILL NOT START` block on stderr naming
  the path, its owner and mode, the process uid and the fix, and exits with
  code 1. The fix is `chown -R <uid>:<gid> var` (or `bin/semitexa server:start`,
  which reclaims ownership) for another owner, and `chmod u+w <path>` when the
  server's user owns the path and the mode forbids the write. Checked: the
  directory of `SWOOLE_LOG_FILE`, `var/log` and `var/run`. With Swoole's
  log rotation off (`single`) an existing log file is checked itself, so a
  writable file in a read-only directory still starts.
- **`system:doctor` check `var.writable`.** It fails when one of those paths
  cannot be written by, or is not owned by, the user running the check. It
  creates nothing: a missing directory is reported, and made by the server at
  its start. Run it as the server's user; run as root it only warns.

## 2026.11.03.2020 — 2026-11-03

### Added
- **`Http\ThisMachine::sent()`** — whether a request came from the machine the
  app runs on (loopback or the container's gateway, forwarded hops on a Docker
  bridge gateway, a local Host name). The bar for developer surfaces that
  answer without a sign-in. Core alone gates nothing: the Observatory,
  Explorer and Workbench switch to it in their own packages' next release
  (semitexa/dev, semitexa/platform-ui), which require this core.

## 2026.11.03.0259 — 2026-11-03

### Changed
- **A guest POST is CSRF-checked too.** Every unsafe request (POST, PUT, PATCH,
  DELETE) that carries the session cookie must present the session's token,
  signed in or not. A guest form without `{{ csrf_field() }}` (or a script
  without the `X-CSRF-Token` header) now gets **403**. Add the field, or mark
  a machine route `#[CsrfExempt]`. Before, such a form worked for guests and
  was refused once its user signed in.

## 2026.10.09.0942 — 2026-10-09

### Changed
- **`FrameworkVersion::current()` names the release, not core's tag.** It now
  reads the `semitexa/ultimate` release the updater recorded in
  `var/run/semitexa-release.json`, between `SEMITEXA_RELEASE_VERSION` and the
  core tag. A cut that did not re-tag core (2026.10.09.0714) left every footer
  on the release before. A changed record is picked up without a restart.

### Added
- `FrameworkVersion::record()` / `forget()` and `FrameworkVersion::RECORD_PATH`.

## 2026.10.08.0620 — 2026-10-08

### Changed
- **Request size limit is 32 MiB** (`SWOOLE_PACKAGE_MAX_LENGTH`, checked at boot,
  minimum 64 KiB). Swoole's 2 MiB default silently dropped phone-photo uploads.
  A request is buffered up to this size in worker memory.
- **`Session::regenerate()` changes the id at once**; `save()` destroys the old
  one. Contexts and state bound later in the same request follow the new id.
- Live re-runs and KISS work run as the page's visitor (session and auth).

### Added
- `WatchScopesOf`, `DeclaresWatchScopesInterface`, `DeclaresRequiredPermissionsInterface`.
- `gte` / `lte` collection filters; `csrf_field()`; `PageTimeline` (dev).

## 2026.09.27.0404 — 2026-09-27

### Added
- **405 Method Not Allowed.** A path that exists for other methods now answers
  405 with an `Allow` header instead of 404 (`POST /` on a GET-only page).
- **HEAD on every GET route**, without a body — including `/health`, `/metrics`,
  the boot-gate 503 and the fallback 500. SSE and stream routes are excluded.
- `Request::isTrustedForwardedRequest()` is public, so packages can gate a
  proxy-set header on the same loopback / `TRUSTED_PROXIES` rule as
  `X-Forwarded-Proto`.
- `#[InjectAsFactory]` accepts the generated `Factory*` type or `of: Contract::class`.
- `#[WorkerState]` and an opt-in PHPStan rule (`config/phpstan-state-lifetime.neon`)
  requiring every static to declare that it outlives a request.

### Changed
- **Numeric payload fields reject values the cast would change.** `"abc"`,
  `"1.5"` or a 20-digit id for an `int` field is now a 422 field error, instead
  of reaching the handler as `0`, `1` or `PHP_INT_MAX`.
- **`.env` follows dotenv rules.** An inline comment after an unquoted value is
  no longer part of it (`CORS_ALLOW_ORIGIN=https://x # note`), `export KEY=v`
  works, indented `#` lines are comments, and single quotes are literal. Check
  values that relied on a trailing ` # …` being kept.
- Requests that reach a worker still booting wait up to 30 s, then get 503.

### Fixed
- Async event listeners are deferred only inside a request coroutine, and
  post-dispatch hooks run even when a listener throws.
- `server:stop` signals every process on the port.
- Less reflection per request (payload/session attributes, container clones).

## 2026.09.23.1717 — 2026-09-23

### Changed
- **A JSON body is no longer labelled `text/html`.** A route that declares a data
  profile (`json`, `json-ld`, `graphql`) now sends that profile's type when the
  response set none, and keeps the type its response class set instead of
  replacing it. One exception: when content negotiation explicitly picks the
  HTML layout, a body with no `Content-Type` of its own stays on the layout path
  — it may well be HTML. Before, a route with no render handle (`/platform/calendar/events`)
  went out as `text/html`, and any `Accept` other than `application/json` on a
  JSON route with a handle — `text/html`, `*/*`, `application/ld+json` — sent
  its JSON as `text/html; charset=utf-8`. Bodies are unchanged. A client that
  sniffed the body because the header was wrong keeps working; a client that
  trusted the header now reads JSON as JSON.

## 2026.09.22.1020 — 2026-09-22

### Added
- `Semitexa\Core\Support\FrameworkVersion::current()` — the release of Semitexa
  that is running: `SEMITEXA_RELEASE_VERSION` when it holds a release version,
  otherwise the installed version of `semitexa/core`. Returns `null` for a
  working tree or a dev branch, so a footer never advertises a version nobody
  can install.

## 2026.09.19.1020 — 2026-09-19

### Added
- **HSTS, opt-in.** `HSTS_MAX_AGE` (seconds) turns on `Strict-Transport-Security`
  on every response, including health, metrics, static assets and CORS preflight.
  `HSTS_INCLUDE_SUBDOMAINS` and `HSTS_PRELOAD` add the flags; `preload` does not
  imply `includeSubDomains`. Off by default: a browser that has cached the policy
  refuses plain HTTP to the host until it expires, so a lapsed certificate locks
  people out. `HSTS_MAX_AGE=0` withdraws a policy already sent — leave it in
  place until the longest `max-age` you sent has expired; removing the variable
  withdraws nothing. A value that is not a non-negative integer turns the header
  off, and `system:doctor` fails on it (`http.strict-transport-security`).
- `SESSION_COOKIE_SECURE` (`auto` | `always` | `never`, default `auto`) — force
  the `Secure` flag on the session cookie for a deployment behind proxies it
  cannot list.
- `Request::getServedPath()` — the address the visitor is actually at. Differs
  from `getPath()`, which is the path the router matched, once a locale prefix
  has been stripped.
- `system:doctor` check `http.forwarded-proxy-trust`: fails when `APP_URL` is
  `https` and `TRUSTED_PROXIES` is empty or holds no usable entry.

### Changed
- **A route that declares `RenderProfile::Json` is no longer turned into a page
  document.** Before, `Accept: application/json` on such a route answered
  `{"page":…,"content":{"data":[]}}` instead of the handler's own body. Pages,
  which declare no profile, are unchanged.
- When `X-Forwarded-Proto: https` arrives from a peer that is not trusted, the
  session cookie still loses `Secure` (that is correct) but the worker now logs
  one warning naming the peer and the two settings that fix it. Before, it was
  silent.

## 2026.09.17.1352 — 2026-09-17

### Changed
- **The page-JSON decision honours quality values.** Whether a request gets the
  page as a JSON document is now negotiated, not a substring match on `Accept`:
  - `Accept: text/html,application/json;q=0.9` → HTML (was JSON)
  - `Accept: application/json;q=0` → **406** (was JSON)
  - `application/json`, `application/ld+json`, `*/*`, an empty or missing
    `Accept`, and `?_format=json` behave as before.

  A client that sends a mixed `Accept` and expected JSON must now prefer JSON
  (drop HTML, or give it a lower `q`), or use `?_format=json`.
