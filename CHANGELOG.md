# Changelog

Changes to `semitexa/ssr` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

## 2026.12.31.2212 — 2026-12-31

### Changed
- A frame for a page that another worker holds goes to Redis in one step instead of five (0.25 ms -> 0.08 ms each), and a worker that ends in the middle leaves no frame without its mark. The Redis user needs the right to run scripts (`EVAL`), as sessions, the cache and rate limits already did.
- A change of a grid's page, search or sort takes no lock between the server's workers. The latest view was shown without it too, so the warning "View-change coalescer lock not acquired in time" and the wait of 0.1 second behind it are gone.

## 2026.12.30.0435 — 2026-12-30

### Changed
- A class with `#[AsTwigExtension]` gets what it asks for with `#[InjectAsReadonly]`; it needs no `#[AsService]` for that any more. Without
  it the property stayed unset and the page that called the function failed. What cannot be given is an error in the log at boot.

## 2026.12.29.1016 — 2026-12-29

### Fixed
- A live table whose page, search or sort was lost on the way to the browser's stream answered no later one either, until the page was loaded again. It is lost when the shared table for updates is full (without Redis), when too many updates wait for one page, or when the worker process that held it ends. The next press is sent: at once when the table was full, else after five seconds.
- The result of a `Queued` handler, and of an `Async` one, reached its page with an empty `html`: only a template named after the resource's handle was looked for, and the queue worker had no templates at all. It is drawn from the template its `#[AsResource]` declares, or else from the layout of its handle, as in a request. One that cannot be drawn is named in the log (`delivered_result_not_drawn`) with its template and the reason.
- The result of a `Queued` handler is drawn in the language of the page that queued it. A page in Ukrainian got it in the site's first language, with links to the pages of that language, and every click in it was then answered in that language too. Only the drawing: the job itself still runs in the site's language.
- After an upgrade, a page compiled before it could go on calling the old method of a Twig function until `cache:clear`: a rule put around the function was passed by, and a method that was gone was a 500. A page is compiled again when a function or a filter is registered with another method, other options or other parameters. Where a function has an option that is code Twig runs while it compiles (`is_safe_callback`, `parser_callable`, `node_class`), compiled pages are not kept: each worker compiles them itself, and says so in the log (`compiled_pages_not_kept`). All pages are compiled once more after this release.
- In the app shell, a page opened from another one says that a part of it is out of date, or that it stopped updating, in its own language: the words of its scripts came with a full load only.

## 2026.12.26.0253 — 2026-12-26

### Fixed
- A code block with a comment in Ukrainian or Polish could lose its colours, and the readiness check could read a comment of `robots.txt` as a rule and call the site closed: the second byte of letters like «х» or «ą» was taken for the end of a line.

## 2026.12.25.2139 — 2026-12-25

### Fixed
- An answer that came in the moment a page's stream was closing could wait on the server until the page's next request, or be lost: a pressed button seemed to have done nothing. A stream says it is over only when the session has been given up, so the stream the page opens next finds what came too late. Nor does the old connection of a page that has just reconnected take updates from the new one.
- Without Redis, updates that came from another worker process reached the page in any order: of two changes to one place the older could be drawn last. They come in the order they were sent, and what the page's last connection did not take waits for its next one, on whichever worker that is.
- Without Redis, updates left behind by pages that were closed filled their shared table for good, and every later one from another worker was refused until a restart; when it is full, those older than ten minutes are dropped.
- Behind a proxy that adds an `X-Forwarded-For` line of its own to one the visitor sent, a visitor's stream counted against the proxy's address: such visitors shared one `SSE_MAX_CONN_PER_IP`. Each counts for themselves now. A stream asked for with two `Origin` lines is refused as another site's; it was judged by its `Referer` alone.

## 2026.12.25.0702 — 2026-12-25

### Fixed
- A tab left open over a release showed pages without their components. In the app shell a click fetches the next page in parts, and the page's new scripts then ran on the core of the release the tab was opened with. Such a tab now loads the next page whole.
  - Pages are sent in parts to a client that says `X-Semitexa-Shell: 2`, as the `semitexa/platform-ui` of the same release does; `1` gets the document. With an older `semitexa/platform-ui` every click loads the whole page: update the two together.
- On a page with the language in its address (`/uk/…`) a live component came back in the site's default language after its first click, its links without the prefix. The answer to an event or an upload is in the language the component was drawn in, and the deferred parts of a page whose stream was refused are drawn in the page's. `/__semitexa_kiss` takes the page's language in `locale`, one the site supports, for what its live feeds send.

## 2026.12.24.0813 — 2026-12-24

### Added
- `bin/semitexa lint:components` also compiles every template of every module, without rendering a page: syntax, filters, functions, and the templates it extends, uses, includes or takes a block or the source of; a theme's own versions under `src/theme` too. Each problem in `--json` has a `message`.

### Changed
- A server holds far less memory before its first visitor: the shared tables of live streams get the rows it can use, not 8192 each. With Redis configured and one worker they take 45 MB instead of 158 MB, and 10 MB with `SSE_MAX_CONN_GLOBAL=50`. `SWOOLE_SSE_DELIVER_TABLE_SIZE`, when set, still sizes all of them.
- `SSR_DEFERRED_REQUEST_ROWS` (default 4096, about 20 MB; at least 256) sizes the table of pages whose deferred blocks are on their way.
- One connection holds at most 128 live subscriptions (`SSE_MAX_SUBSCRIPTIONS_PER_CONNECTION`, `0` for no limit): one visitor could take every row of the table all visitors share. One more is answered with `subscribe_limit`.

### Fixed
- Frames kept for sessions that never came back filled their shared table for good, and every later one was refused until a restart; when it is full, those older than ten minutes are dropped.
- A page with deferred blocks answered with an error when their shared table was full; the blocks are drawn with the page now.
- A live block whose update was lost on its way (the shared table of frames was full, a worker died) got no update again until the page was opened anew; the next change asks again after 30 seconds.
- A live subscription that found no room in the shared table opened without updates and said nothing; the log now names it and the setting to raise.
- A live stream whose session id is all digits could end the worker process when its lock was held up as it closed, or fail the sweep of abandoned subscriptions.

## 2026.12.22.1750 — 2026-12-22

### Changed
- The default 404 and 500 pages speak to a visitor unless `APP_DEBUG` is on: "Page not found" or "Something went wrong", one plain sentence and a link to the home page. The "Default SSR Error Page" badge, the sentences about the framework, the HTTP status panel and the Request table now show only with `APP_DEBUG` on, where the page is as it was.
  - Needs the `semitexa/theme` of the same release. With an older one, or a project's own copy of `pages/error-page.html.twig`, the plain words render inside the old layout (a "Semitexa SSR" badge, an empty Request panel): add the `homeHref` branch to the copy, or serve your own `error.404` / `error.500` route.

### Fixed
- A worker that stops no longer logs `SSE wake subscribe loop crashed`: closing its Redis subscription after the connection is already closed is no longer an error.

## 2026.12.13.1727 — 2026-12-13

### Security
- A value printed right after the opener of a URL attribute (`href="{{ link }}"`, also single-quoted or unquoted; `href`, `src`, `action`, `formaction`, `xlink:href`, `poster`, `cite`, `background`, `ping`, `<object data>`) can no longer run script: `javascript:`, `vbscript:` and a `data:` URL a browser could run (HTML, SVG, XML, script) render as `about:invalid`. Autoescape never stopped these, since `javascript:` needs no quote.
  - Passing as before: every other URL, and image (not SVG), video and audio `data:` URLs. The element is never read, so the rest of `data:` needs the template's word: an SVG in an `<img src>` writes `|semitexa_safe_url(true)`, a link to a text, CSV, JSON or PDF `data:` URL `|semitexa_safe_url(false, true)`; only a `poster` passes an SVG by itself. `data=` is filtered on every element.
  - Not covered, add `|semitexa_safe_url` by hand: a value built from several prints (`href="{{ scheme }}:{{ rest }}"`) or whose start comes from an `{% if %}`, a block, an include or a macro (`href="{% if u %}{{ u }}{% endif %}"`), an attribute whose name is printed, a macro argument, and a URL assembled in PHP. A value that starts with the template's own text (`href="/users/{{ id }}"`) and non-HTML templates are untouched.
  - The check reads only the text before the print, so the same text in a comment, a script or a paragraph is filtered too; that changes nothing unless the value is a script URL.
  - Compiled templates move to `var/cache/twig/autoescape-name-safe-url`. Needs `twig/twig` 3.17 or later.

## 2026.12.11.2245 — 2026-12-11

### Fixed
- A path-only `og:image`, `og:image:secure_url`, `og:video`, `og:audio`, `og:url` or `twitter:image` (`/media/cover.png`, as the CMS editor field gives it) is printed as an absolute URL against the site's origin; crawlers drop a relative one. An absolute URL is printed as written; a value with no scheme and no leading slash is printed as written and logged in dev.
- A live-update frame the socket refused goes back to the head of the session's Redis queue, so a reconnecting client receives frames in their order (it got 2, 3, 1).
- `/sitemap-{part}.xml` serves its part. The route's payload had no setter for `{part}`, so every request reached the handler with an empty part and answered 404: a generated part (sites above 50,000 URLs) and a project's own `sitemap-*.xml` file alike.

## 2026.12.10.1734 — 2026-12-10

### Changed
- Works with Predis 3, which semitexa/core now requires (`predis/predis` `^3.7.1`, for two security advisories against every Predis 2). The two standing subscribers (live invalidations and the SSE wake) subscribe the Predis 3 way: the Predis 2 call, `pubSubLoop(['subscribe' => [...]])`, throws a `TypeError` there before anything is sent, and no live push would have arrived. The consumer class is `Predis\Consumer\PubSub\Consumer` (was `Predis\PubSub\Consumer`). Needs the semitexa/core release that requires Predis 3.

## 2026.12.09.0110 — 2026-12-09

### Added
- On a shadow host (semitexa/core `SHADOW_HOSTS`) a page links its modules' files at `/_/<id>/<path>` instead of `/assets/<module>/<path>`, so no URL names a package. The id is the first 10 hex of an HMAC of the module name under a key derived from `APP_SECRET`: stable across workers and restarts, and not guessable from a list of package names. `AssetManager::getUrl()`, `AssetEntry::toUrl()` and the stylesheet bundle (its file URL and the `url()`s inside it) all follow it; every other host is unchanged. `StaticAssetHandler::handleShadow()` serves those paths (GET and HEAD) and leaves anything else to the caller, whose answer there is the neutral 404; it serves no `.twig`, and the bundles have an id of their own that serves bundle files only. Needs semitexa/core 2026.12.08.0801. Without `APP_SECRET` (dev and test only) the key comes from `APP_NAME`, `APP_HOST` and `APP_PORT`, so the ids are guessable there; production requires `APP_SECRET`.
- A shadow host renders a page's deferred slots and components in full, as for a crawler (whatever `SSR_CRAWLER_FULL_RENDER` says): no `data-ssr-*` placeholder, no deferred manifest and no `semitexa-twig.js`, which needed the `/__semitexa_kiss` stream a shadow host never opens.
- On a shadow host the request-limit meta tag is `<meta name="request-max">` instead of `<meta name="semitexa-request-max">`. semitexa/platform-ui's `ui-core.js` reads both from its next release on; an older one there skips its file-size check.

### Fixed
- When a session's queue overflows `SSE_SESSION_QUEUE_MAX`, the backlog now collapses to one re-run per live subscription of the session, each naming its `streaming_id`. It used to collapse to a single re-run naming none, which the control router drops, so a live grid behind a stalled tab never resynced. The backlog collapses to its net effect per subscription, at most three frames each: a last unsubscribe alone; or an unsubscribe, the last subscribe and a view change made after it; or the re-run followed by the last view change (the re-run first, since the router refuses a view stamped for another feed without re-running). A view queued before a re-subscribe is not replayed on the new subscription. The collapsed queue is held to the cap too, so a stalled session that keeps receiving subscribes stays bounded; past it the oldest subscriptions' frames are dropped, with a warning in the log.
- The public-page branch of the `ssr.transport` recipe (`ai:ask mechanisms --id=ssr.transport`) now shows how the page reaches `openFeedChannel`: an `import { openFeedChannel, onReady } from 'platform-ui/core'` in a page script, that script's `assets.json` entry as a page module (`"attributes": {"type": "module"}`), and the `asset_require()` that loads it. It said only "a small script with openFeedChannel(...)"; `openFeedChannel` is not a global, and a bare call in an inline `<script>` opened no feed.

## 2026.12.08.0801 — 2026-12-08

### Fixed
- The Redis queue of an SSE session is held to `SSE_SESSION_QUEUE_MAX` frames (256),
  the cap of the worker-local queue; past it the oldest frames are dropped and a
  warning is logged at most once a minute per session. Every push renewed the list's
  two-hour TTL, so a tab that closed while a live grid kept broadcasting to it grew
  its list for as long as the broadcasts went on (5000 pushes, 5000 frames).

## 2026.12.02.0258 — 2026-12-02

### Added
- `SsrFacadeWiring::wire()`: a process that is not the HTTP worker (a scheduled job,
  a console command) can wire the facades that render a template before it renders
  one. They were wired only by the worker's start-up, so such a process failed on its
  first template with "ModuleTemplateCatalog requires ModuleRegistry instance"
  (`semitexa/mail` calls it, so a templated mail sent from a scheduled job renders).
  Safe to call twice; the HTTP worker still wires them at start, every time it boots.

## 2026.11.25.1338 — 2026-11-25

### Fixed
- A guest's page that is sent a stream keeps its session: a page that rendered a
  deferred slot or component, or asked for a live stream
  (`ui_page_sse_session_meta()`). `semitexa/core` now stores a guest session only
  once a request uses it, and the components rendered on the stream are bound to
  the session the browser presents there. A page that defers nothing, an error
  page included, stores no session, also in an app that has deferred components
  elsewhere.

## 2026.11.25.0522 — 2026-11-25

### Changed
- `SSE_MAX_CONN_GLOBAL` now caps the whole server at its value × `SWOOLE_WORKER_NUM`,
  counted across the workers, instead of each worker at its value. Connections do
  not spread evenly over the workers, so one worker reached its 500 and answered
  429 while the server held about 900 of 2000. One worker may hold up to 2 × the
  value. The refusal says which cap it was: "for this server" or "for this worker".

### Security
- A deferred SSE stream checks its bind token before it opens. A request naming
  another page's SSE session with a wrong or missing bind token used to take that
  session over from its live connection and be sent its waiting frames before it
  was refused. It is now refused first: it gets the closing frame and nothing else.

### Fixed
- The error page renders on a worker that has just started. During a restart burst,
  a request could render with the template environment while it was still being
  built. Twig then refused the build's `sse_port` global, and the error page fell
  back to its plain version. The environment is now visible only once complete.
  When the error page itself fails, the log names the error it was rendering for:
  status, path, exception class and route.

## 2026.11.24.1611 — 2026-11-24

### Fixed
- The SSE per-IP connection cap (`SSE_MAX_CONN_PER_IP`) counts the client, not the
  proxy in front of it: behind a trusted proxy (loopback, or an address in
  `TRUSTED_PROXIES`) the key is the address it forwarded. Before, every visitor
  behind a reverse proxy shared one count, and a few idle anonymous streams made
  `/__semitexa_kiss` answer 429 to everyone. Behind a proxy that is not on
  loopback, set `TRUSTED_PROXIES`.

## 2026.10.08.0620 — 2026-10-08

### Removed
- `#[AsComponent(event:, triggers:)]`, `component_event_attrs()` and
  `component-events.js`. Component events are Platform UI `#[UiOn]` methods. Upgrade guide: docs `migration/one-component-model`.
- The `/__semitexa_component_event` door. UI traffic is HUG in, KISS out.

### Changed
- An unknown `component('…')` name throws with `APP_ENV=dev` (with a suggestion)
  and logs `component_not_found` elsewhere. `lint:components` finds them first.
- Signed UI contexts are bound to session and tenant — also those minted on the
  KISS stream — and follow the session through a sign-in.
- A deferred render timeout is logged with the components it left unrendered.

### Added
- HUG multipart uploads; resumable KISS stream (`ui.stream.reset`); keyed
  `ui.collection.patch`; `AssetCollector::headTag()`.
