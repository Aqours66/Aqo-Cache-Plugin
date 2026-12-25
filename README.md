# Speedlane Cache (v1.80.39)

Free in-house cache + performance plugin for WordPress / Elementor on **Apache, LiteSpeed and Nginx** (PHP 7.4+).
Works without any other cache plugin. **Do not run it together with WP Rocket, W3TC, WP Super Cache, LiteSpeed Cache, etc.**

> **About this file.** This is the developer reference. It is not part of the plugin zip (see `.distignore`). What people actually read is inside the plugin (Settings -> Speedlane Cache -> Test -> How it works, source in `includes/data/guide.php`) and in `readme.txt`. When behaviour changes, update the guide first, then this file.

## Install (staging site first!)
1. Deactivate/delete any other cache plugin.
2. Zip the `speedlane-cache` folder (or use the supplied zip) -> Plugins -> Add New -> Upload.
3. Activate. Open **Settings -> Speedlane Cache -> Overview** and check the Status table.
4. Make sure Settings -> Permalinks is not "Plain".

## Check it works
```
curl -sI https://your-site/ | grep -i x-speedlane   # run twice: first MISS, then HIT
```
- `HIT` = served by the web server (Apache, LiteSpeed or Nginx) from the rules, without PHP (fastest).
- `HIT (php)` = served by the PHP fallback (still fast, but loads WordPress core).
- Test while logged in: you must always see **no** cache header (logged-in users are never cached).

## Default settings
ON: page cache (10 h lifespan), preload, browser cache, GZIP, pre-compressed copies, lazy load images/iframes, preload main image.
OFF (turn on one at a time and test): minify CSS/JS, combine CSS/JS, defer JS, delay JS, local Google Fonts, all "Extras".

## Suggested test order for the optimizations
1. Page cache only -> check home, a post, an Elementor page, forms, popups, WooCommerce cart/checkout (if any).
2. Local Google Fonts -> Minify CSS -> Delay JS (analytics) -> Defer JS -> Minify JS -> Combine CSS -> Combine JS -> Extras.
3. After each toggle: click "Clear all cache", reload logged out (private window), check layout, sliders, menus, forms.
If something breaks, add the file/keyword to the matching exclude box, or switch that single toggle off.

## What is never cached
Logged-in users, POST requests, URLs with query strings (except the tracking params in *Ignore these URL parameters*, which are served from the normal cached copy, and the parameters in *Cache these URL parameters*, which get their own copy), requests for a hostname that is not this site (see *Cacheable hostnames*), search, 404, feeds, previews,
password-protected posts, cart/checkout/account (WooCommerce), URLs in your exclude list, Elementor editor/preview and
Elementor maintenance mode, responses that set cookies or send no-cache headers.

## Automatic purge
Post/page save, status change, delete, slug change, comments, terms, menus, widgets, theme switch, plugin activation,
Elementor save and Elementor "Regenerate CSS", permalink/home settings. Related pages (home, archives, categories, author, dates) are cleared too.

Plugin, theme and WordPress core updates and installs made from the WordPress dashboard, with WP-CLI or by automatic updates clear all pages too, and the Overview says why (*Last purge ... After plugin elementor was updated*). Updates made outside WordPress are found by *Update detection* (below).

Some content is not a page but changes many pages, so saving it clears **all** cached pages (and re-warms them when preload is on):
- **Elementor templates** (header, footer, popups, loop items, the global Site Settings kit) - when a published one is saved, published or taken down. Drafts are ignored.
- **ACF options pages** (and any other ACF location that is not a post, user, term or comment).
- **WPCode snippets** - saving an active snippet, activating or deactivating one.
- **Block-theme templates, template parts, global styles and navigation menus.**
Developers can change the list of post types with the `slc_purge_all_post_types` filter.

## WP-CLI
`wp speedlane clear [--page=...] [--prefix=...] [--tag=...] [--minified]` - `wp speedlane refresh` - `wp speedlane preload --status` - `wp speedlane preload` - `wp speedlane stats` - `wp speedlane url-stats` - `wp speedlane health [--send]` - `wp speedlane autoload [--limit=20]` - `wp speedlane expire`

## Files
- `.htaccess` - block `# BEGIN Speedlane Cache` is added at the TOP. A backup is saved as `.htaccess.slc-backup` (first write only) and removed when the plugin is deleted.
  If the homepage returns a 5xx right after writing, the old file is restored automatically.
- `wp-content/cache/speedlane/{pages,min,fonts,locks}` - generated files. Deleting the plugin removes them.

## Known limits (v1)
- Nginx needs the generated rules to be added by hand (see *Web servers*); until then the PHP fallback serves the pages.
- Not multisite compatible.
- "Minify JS" removes comments and whitespace only. It never renames variables or rewrites code, so it saves less than Terser/UglifyJS but the program stays identical.
- No object-cache drop-in is shipped (use Redis Object Cache, Object Cache Pro or your host's). Speedlane reports whether one is running and can flush it on *Clear all* (see below). WebP / AVIF conversion, Cloudflare purge and CDN URL rewrite are built in (see below).
- Translations: the settings screens, notices, admin bar and the page meta box can be translated (`languages/speedlane-cache.pot`). The Overview, Tools, Cloudflare and Database screens and the Debug report are still English only.

## Behind a proxy, load balancer or CDN (HTTPS)
Pages are stored in separate files for http and https. When a proxy terminates HTTPS and tells WordPress through the `X-Forwarded-Proto` header, Speedlane only believes that header when it comes from a private or local address (the proxy is on the same network), because any visitor can send it and it decides which copy is written and served.
- Proxy on a **public** address (Cloudflare, many hosted load balancers): turn on **Settings -> Cache -> Trust the proxy HTTPS header**. It is already treated as on while Cloudflare is switched on in Speedlane.
- Updating from an older version as an administrator through such a proxy turns the setting on for you.
- For developers: `define( 'SLC_TRUST_FORWARDED_PROTO', true );` or the `slc_trust_forwarded_proto` filter. Changing the filter result does not rewrite `.htaccess` by itself; press **Rewrite .htaccess rules** (or save the settings) afterwards.
- Symptom of getting it wrong: https visitors only ever see `HIT (php)` or a MISS, or an http copy is served over https. The Debug report shows the header and the connecting address.

## Requests Speedlane makes to your own site
Preload, background refresh (stale-while-revalidate), the `.htaccess` safety check and the Debug tests request your own pages. These requests **check the SSL certificate**. If one fails because of the certificate (a self-signed staging site, a host that cannot reach itself over HTTPS), Speedlane stops checking it **for that one address of your site, for one hour**, writes a line to the debug log and shows an **SSL certificate** health warning, so caching keeps working. Requests to any other address never switch the check off. While a check is off, the secret header of the background refresh is **not sent** (that refresh is paused for the address); preload and the other requests carry no secret and keep working.
- Always check: `define( 'SLC_SSL_VERIFY', true );` (no fallback). Never check: `define( 'SLC_SSL_VERIFY', false );`.
- Filters: `slc_ssl_verify` (the value to use; also gets the address), `slc_ssl_fallback` (return `false` to forbid the automatic fallback) and `slc_ssl_relax_seconds` (how long the check stays off, default 3600, minimum 300). `define( 'SLC_SSL_VERIFY', false )` is the only way to also send the refresh secret without checking.

## Page expiry (important on busy sites)
Apache serves a cached file without checking how old it is. Pages are deleted by an hourly job (`slc_expire`) that runs through WP-Cron, and **WP-Cron only runs when PHP runs**.
On a site where Apache answers almost every request, PHP runs rarely, so that job can be late and pages can outlive the "Cache lifespan" setting.

What the plugin does about it:
- Re-creates the hourly job if another plugin removed it (checked whenever an admin page loads).
- If the job has not run for 3 hours, the next ordinary PHP request (a cache miss, a logged-in user, the admin) runs it after the response has been sent.
- **Overview -> Status -> Page expiry** (and the Debug report) shows a warning when the job is overdue, and an error when the oldest cached page is older than the lifespan + 2 h.

The reliable fix is a real system cron. Pick one:
```
# Option A - WP-CLI (recommended), every 15 minutes:
*/15 * * * * cd /path/to/site && wp cron event run --due-now --quiet

# Option B - plain HTTP, every 15 minutes (also add define( 'DISABLE_WP_CRON', true ); to wp-config.php):
*/15 * * * * curl -s https://your-site/wp-cron.php?doing_wp_cron > /dev/null
```
With Option B the same cron job also drives preload and the scheduled database cleanup. If you only want the expiry, `wp speedlane expire` does exactly that and can be scheduled by itself.

## Different lifespan for some pages
Settings -> Cache -> *Different lifespan for some pages* (empty by default, so every page uses the general lifespan). One rule per line, `address = time`:

```
home = 1h
/blog/* = 7d
/about/$ = 0
```
- The address matches the beginning of the page address (like *Never cache these URLs*). `*` is a wildcard, a closing `$` means exactly that address, and `home` is the front page.
- The time is a number of hours, or a number followed by `h` (hours) or `d` (days). `0` means the page is not thrown away by age (it is still cleared when it is edited or purged).
- The first matching line wins. Pages that match no line, and logged-in member copies, use the general lifespan. A line that cannot be read is ignored.
- It applies to pages served by Apache or LiteSpeed (the hourly expiry job uses each page's own lifespan), pages served by PHP, *Serve expired pages while refreshing* and preload. The job runs once an hour, so a time under 1 hour is rounded up to the next run.
- *Debug -> Test a URL* shows the rule that applies to a page and when its saved copy expires. The *Page expiry* health check compares the oldest page with the longest lifespan.
- The Cloudflare edge lifespan stays one value (*Cloudflare -> edge lifespan*); a purge still clears Cloudflare as before.

## Cacheable hostnames
Pages are cached only when the request's `Host` header is this site's Home URL / Site URL host, or its `www.` / non-`www.` twin (ports are honoured). Any other `Host` value (a made-up name sent to a server that answers for every host, for example) is served normally but **never written to the cache**, so the pages folder cannot be filled with arbitrary hostnames.
If a second domain really serves this same site, add it in Settings -> Cache -> **Extra hostnames** (one per line), or use the filter:
```php
add_filter( 'slc_allowed_hosts', function ( $hosts ) { $hosts[] = 'shop.example.org'; return $hosts; } );
```
When 1.4.1 is installed over an older version the cache is cleared once, which also removes any folders that older versions created for unknown hostnames.

## Tracking parameters on the fast path
The `.htaccess` rule used to require an empty query string, so `?utm_source=...` / `?fbclid=...` visits always went through PHP (`HIT (php)`). The rule is now generated from *Ignore these URL parameters*: an empty query string, or one made only of those names, is served by Apache (`HIT`). Names are matched literally and case-insensitively. A name with a dot or another unusual character, an array-style parameter (`utm_source[]=1`) or an encoded name is left to the PHP fallback, which makes the same decision as before. Changing the list rewrites the `.htaccess` block automatically.

## Cached query-string parameters
By default any query string that is not made only of *Ignore these URL parameters* skips the cache. *Settings -> Cache -> Cache these URL parameters* lets chosen parameters get their own cached copy, for multilingual or filtered pages. One entry per line:
```
lang=en,fr,de
sort
```
- `lang=en,fr,de` caches `?lang=en`, `?lang=fr` and `?lang=de` only. Any other value (`?lang=xx`) is built fresh and not cached.
- `sort` (no values) caches any value made of letters, numbers, `_`, `-` and `.` (1 to 64 characters). Prefer the list form where you can: with an open name, anyone can request `?sort=1`, `?sort=2`, ... and make Speedlane write one file each.
- Names are case-sensitive (`?Lang=fr` is not `?lang=fr`). Parameter order does not matter (`?a=1&b=2` and `?b=2&a=1` share one copy), and ignored tracking parameters are left out (`?lang=fr&utm_source=x` uses the `lang=fr` copy).
- A URL that also has a parameter on neither list, an array parameter (`lang[]=fr`) or an empty value is never cached. `noslc` and `slc_*` can not be listed.
- Copies are stored beside the normal page, for example `index-https.q-lang~fr.html`, and are removed together with it by every purge, expiry and *Clear cache* action. Saving the setting clears the cache once.
- These copies are served by the PHP fallback (`X-Speedlane-Cache: HIT (php)`), not directly by Apache, because Apache's rewrite rules can not map arbitrary query strings to files safely. The normal page and ignored tracking parameters stay on the Apache fast path; a name that is on both lists is left to PHP.
- The parameter has to change the page on the server (a language plugin, a filter in the theme). If it is only read by JavaScript, every value stores the same page.
- Preload warms only the plain URLs. Copies for chosen parameters are created by the first visit.

## Pre-compressed copies
Settings -> Cache -> *Pre-compressed copies* (on by default). When a page is cached, Speedlane also saves `index.html.gz` beside it (and `index.html.br` when PHP has the `brotli` extension). Apache sends that file unchanged with `Content-Encoding`, so no visit pays for compression. On a 360 KB test page, Apache served about 3,600 requests/s from the copy against about 100 with `mod_deflate` compressing every request (loopback test, your numbers will differ).
- Which copy a visitor gets follows `Accept-Encoding`: Brotli first, then gzip, none when the browser refuses (`q=0`) or sends nothing. Those visitors get the normal page. `Vary: Accept-Encoding` is sent so a CDN keeps the variants apart.
- Brotli needs the PHP extension (`pecl install brotli`); without it only gzip copies are made. Compression runs once, when the page is cached: gzip level 9, Brotli quality 9. Filters: `slc_gzip_level`, `slc_brotli_quality`, `slc_precompress_encodings`.
- A copy is only valid next to the page it was made from. Rebuilding a page removes its old copies first; purging, expiry and *Clear cache* remove them with the page. With stale-while-revalidate the copies stay with the stale page until it is refreshed. The PHP fallback also ignores a copy that is older than its page.
- The `.htaccess` part needs `mod_mime` (it labels the files with their encoding); `mod_deflate` and `mod_brotli` are told to leave them alone. Without `mod_mime` the rules are skipped and pages are served as before.
- Pages cached before the setting was turned on have no copies until they are rebuilt (saving settings clears the cache and starts preload). The PHP fallback skips copies when `zlib.output_compression` or `ob_gzhandler` is active, to avoid compressing twice.
- Independent of *GZIP compression*, which still covers CSS, JS and pages without a copy. Shown as *Compressed copies* on the Overview and in `wp speedlane stats`.

## Object cache
Speedlane does not install an object cache. It only reports on the one you have:
- The Overview shows an **Object cache** tile: the engine (Redis, Object Cache Pro, Memcached, APCu, LiteSpeed, W3 Total Cache, read from the first lines of `wp-content/object-cache.php`), or *Installed, not running* when the file exists but WordPress is not using it, or *Not used*. The Debug report lists the same.
- Settings -> Cache -> Object cache -> *Also clear the object cache when you press Clear all* (on by default). Only the **Clear all** button (Overview or admin bar) calls `wp_cache_flush()`. Automatic purges, saving settings, updates and the deploy hooks never do, because on a Redis or Memcached server shared by several sites without key prefixes a flush empties all of them. Turn the option off on a shared server.
- Nothing is flushed when no persistent object cache is running. The result shows as *All cache cleared, and the object cache was flushed too*, or as an error if the cache server reported a failure.

## Per-URL statistics
Settings -> Cache -> *Per-URL statistics* (on by default). The Overview shows, for the 25 pages you sort to the top, how each one behaves:
- **Misses**: visitors who found no saved copy and waited while WordPress built the page. **Avg build / Slowest / Last build**: how long that took, from the start of the request to the saved file (WordPress, theme, optimizer, writing the copies). Preload, the stale-while-revalidate refresh and *Refresh this page* also add a build time, but not a miss, because nobody was waiting.
- **PHP hits** and **Hit rate**: counted only when PHP served the saved copy (`HIT (php)`, `HIT (php, role)`, `HIT (php, waited)`, `STALE (php)`). A copy that Apache sends straight from disk never starts PHP, so it cannot be counted without giving up the speed of the fast path. The hit rate is therefore *the share of PHP-handled requests that found a saved page*, not the share of all visits. On a site where Apache serves nearly everything, read it together with the miss count and build times, which are complete; for visit totals use your analytics, server log or Cloudflare.
- Pages are listed by host, path and chosen parameter (`example.com/shop/?lang=fr`). Role copies count under the same URL as the normal page; http and https count together.
- Storage: each PHP-handled request appends one short line to `wp-content/cache/speedlane/stats/events.php`. The hourly expiry job, opening the Overview, or the log reaching 512 KB folds those lines into `urls.php`, which keeps the busiest 1,000 URLs (filter `slc_url_stats_max`, minimum 50). No database writes. Both files begin with a PHP exit line and the folder has an `.htaccess` deny rule, so they are not readable over the web.
- **Hints**: under each address a short line says what is most likely slowing the page, from the figures above and your settings, at most three, most serious first. Examples: *Takes about 2.1 s to build. 12 visitors waited for it.*, *Slow to build: about 3.4 s on average ...* (3 s or more), *One build took 9 s, far slower than usual*, *30 visitors met this page before it was saved*, *No critical CSS generated for this page* (only when Critical CSS is on; a fallback gives a softer note), or *Builds quickly* when nothing is wrong. The checks cost nothing on visitor requests: they use the stored figures and look for one file.
- Purging the cache does not reset the figures (build-time history is the point). *Reset statistics* on the Overview or `wp speedlane url-stats --reset` clears them; uninstalling removes the folder.
- WP-CLI: `wp speedlane url-stats [--sort=misses|hits|rate|avg|slowest|recent] [--limit=25] [--format=table|json|csv|yaml]`.

## Serve expired pages while refreshing
Settings -> Cache -> *Serve expired pages while refreshing* (off by default). Normally a page that reaches its lifespan is deleted and the next visitor waits while WordPress builds it again. With this on, the expired page is kept and the hourly expiry job asks the site for a fresh copy in the background (oldest first, up to about 40 seconds per run; a follow-up run is scheduled if more are waiting). Until the new copy replaces it, visitors keep getting the old one. Pages served by PHP (copies for chosen parameters, or sites without the `.htaccess` rules) are also refreshed right after a visitor receives the stale copy, once the response is finished (PHP-FPM).
- *Longest time to serve an expired page* (default 2 hours): a page that could not be refreshed in that time is deleted as before. Keep it small: the older a cached page is, the more likely the nonces in its forms have expired.
- The refresh request is sent by the site to itself with a secret header (`X-SLC-Refresh`, generated on first use) and skips the `.htaccess` fast path so PHP builds the page. The secret is stored in the `slc_refresh_key` option.
- Copies for logged-in roles are never refreshed in the background (they need a logged-in request); they are deleted at expiry.
- A big site may have more expired pages than one run can refresh. The rest wait for the next run and, if they pass the window, are deleted and rebuilt on demand (or by preload) as before.

## Cached copies for logged-in roles
Settings -> Cache -> *Cache pages for logged-in roles* (empty by default). One role slug per line, for example `subscriber` or `customer`. Members of a listed role share one cached copy per role (`index-https.r-subscriber.html`), served by PHP (`X-Speedlane-Cache: HIT (php, role)`) after WordPress has checked who is logged in; the cookie name alone is never trusted.
Only use it where every member of a role sees the same page, such as a shop front or a members-only blog.
- Roles that can edit posts or manage the site (administrator, editor, author, contributor) are ignored. A user with several roles is cached only if all of them are listed.
- The admin bar is hidden for these roles, and the "no-cache" headers WordPress sends to logged-in users are removed so the page can be stored.
- A page is never stored when it contains a nonce (`_wpnonce`, `"nonce":`, `data-nonce`) or the visitor's own login, display name or e-mail, because those belong to one person. Debug -> *Why is this URL (not) cached* and the debug log give the reason.
- Cart and checkout pages, WooCommerce cart cookies and your own *Never cache* rules still apply.
- Test with two different accounts of the same role, and one of a different role, before relying on it.

## Adding a new feature

1. Make `includes/class-slc-yourfeature.php` with a `boot()` method, load it in `speedlane-cache.php` and call it from `SLC_Plugin::boot()`.
2. Add its settings (with defaults) in `SLC_Settings` and its fields in `includes/data/tab-fields.php`.
3. If it changes the page HTML, add one step in `SLC_Optimizer::process()` behind its own on/off setting.
4. Add a test for it in `SLC_Tests::all()`, so the Test tab can prove it works.

## Tests
`composer install`, then `composer test` (or just `phpunit`). The tests do not need WordPress: `tests/bootstrap.php` replaces the few WordPress functions the code uses and works on a throwaway folder in the system temp directory. Suites:

- `CacheKeysTest` - query-string rules (ignored, chosen and refused parameters), request paths, host checks, https and phone copies, the file names built from them.
- `PurgeTest` - deleting one URL, a section or everything, and what must never be deleted.
- `HtaccessGenerationTest` - the text of the block (regexes checked against the PHP rules, balanced tags, uploads-folder block).
- `HtaccessWriteTest` - writing and removing the block: one-step replace, permissions, links, rollback, the lock (a second process is started for it).
- `StaleFilesTest` - expiry and lifespan rules, orphaned copies, leftover temporary files, lock files, the size limit.
- `CacheWriteTest` - all-or-nothing saving, including a simulated full disk, and two requests building the same page.
- `OptimizerExceptionTest` - what happens when the optimizer throws or returns half a page.

They check the code, not a real web server: the Test tab inside the plugin still checks Apache itself, real requests and the other things a unit test cannot see.

## Clearing the cache
- **Clear all** (Overview > Actions, and the admin bar) - deletes cached pages and minified files at once, flushes the object cache when one is running and the option is on (see *Object cache*), then starts the preload.
- **Clear pages** - deletes cached pages, keeps the minified CSS/JS so pages rebuild fast. Used by saving settings and by automatic purges.
- **Clear minified files** - deletes the minified files *and* the cached pages (cached pages link to those files, so they cannot be kept).
- Minified files are named after their source file (path, modified time, size), so a changed theme/plugin file gets a fresh copy automatically.
  Unused minified files older than 30 days are removed by the hourly job. Changing the Home/Site URL clears them too.

## Refresh this page (admin bar)
While you look at a page on the front end, **Speedlane -> Refresh this page** in the admin bar deletes that page's cached copies and builds the page again right away, so the next visitor gets a fresh page from the cache instead of waiting for it. A short message appears at the bottom of the page when it is done. (**Clear this page** only deletes the copy.)
- It is also cleared at Cloudflare, when Cloudflare is set up, like any other page purge.
- Only the plain copy for logged-out visitors is rebuilt. Copies for chosen URL parameters, logged-in roles and the other scheme are deleted and come back on their first visit.
- If the page cannot be cached (it is on the exclude list, has a query string, sets a cookie, or the page cache is off) you get a message saying so. The button is hidden when the page cache is off.
- Needs the same permission as the settings (`manage_options`). The request that rebuilds the page is anonymous and checks the SSL certificate like the other requests Speedlane makes to your site.

## Staggered purge (busy sites)
Settings -> Speedlane Cache -> Cache -> Purge -> **Staggered purge** (off by default). Without it, a full clear deletes every saved page in one go, and on a busy site every visitor then renders pages that nobody has warmed yet. With it, the pages stay, visitors keep getting the old copy, and Speedlane builds each page again **in place** in the background (the file is replaced when the new copy is ready), a few at a time. It uses the preload settings: *Pages per batch*, *Pause between pages* and *Wait when the server is busy*; with *Preload order* = *Most visited first* the busiest pages go first.

- Applies to the automatic full clears (menu, widget, theme, Elementor template and similar changes) and to **Clear cached pages**. **Clear all** and **Clear minified files** always delete at once, because saved pages point at the minified files.
- Copies for logged-in roles and for URL parameters cannot be rebuilt by the background request, so they are deleted right away; the next visit builds them under stampede protection.
- A page that cannot be rebuilt (deleted, redirected, error) is removed, so it is not served old. A copy that was saved after the purge started is kept.
- Cloudflare is purged once, when the last page is done (not at the start, which would only make it cache the old pages again).
- Until the queue is empty a few pages can still show the old content. While the server stays busy the queue waits (30 s up to 5 minutes between tries); a page that is never reached is still replaced at the end of the cache lifespan. Watch it with `wp speedlane preload --status` (the `refresh` part) or the REST `status` call.

## Stampede protection
When a page is not cached yet and many visitors request it at once, only the first request builds it. The others wait up to 3 seconds and are served the
finished copy (`X-Speedlane-Cache: HIT (php, waited)`). Uses file locks in `cache/speedlane/locks`, so a crashed request never blocks anyone.
Switch it off in Settings -> Cache, or change the wait with the `slc_lock_wait_ms` filter.

Waiting requests keep a PHP worker busy, so on a busy site the wait is a cost too (lower it with `slc_lock_wait_ms`, or use *Staggered purge* so a clear does not leave pages cold). Two details protect the site under load: a page that could not be saved (it sets a cookie, for example) leaves a short-lived `.skip` marker next to its lock, so the visitors behind it build at once instead of queueing one after the other; and the hourly cleanup removes only lock files that nobody holds. Speedlane's own background refresh never takes the finished copy from the lock: it exists to replace it.

## Cloudflare cache rule, purge by prefix and tag
Settings -> Speedlane Cache -> **Cloudflare**.
- **Cache rule** (*Create rule* / *Update rule* / *Check* / *Remove rule*, or `wp speedlane cloudflare-rule apply|check|remove|show`): one Cloudflare Cache Rule named *Speedlane Cache: cache HTML pages* with "eligible for cache", edge TTL overriding the origin (setting *Keep pages at the edge for*, default 4 hours; the free plan has a minimum), browser TTL left to the origin. It matches plain GET requests of this site **without a query string**, and leaves out `/wp-admin`, `/wp-login.php`, `/wp-json`, `/wp-cron.php`, `/xmlrpc.php`, your *Never cache these URLs* list (cut at a `*`) and visitors with a login, password, comment or cart cookie, or one of your excluded cookies. Only this rule is created, changed or deleted; the zone's other cache rules are kept (it is added to the existing list, or a new list is created). Press *Update rule* after changing those lists. Needs **Zone > Cache Rules > Edit** on the token. Keep *Purge Cloudflare automatically* on: it removes a page from the edge when the content changes. Pages that set cookies for anonymous visitors should not be edge-cached: try it on staging first.
- **Purge by path or by tag** (same card area, `wp speedlane cloudflare --prefix=example.com/blog/` or `--tag=a,b`): a prefix also clears the saved pages below it on this server; tag values are Cache-Tag header values purged at Cloudflare only (Speedlane sends those headers itself when **Send Cache-Tag headers** is on: `post:ID`, `term:ID`, `type:name`, `author:ID`, `home`, `site`, with an optional prefix; the tags are saved as a comment at the end of each page file and PHP serves requests that carry a `CF-Ray` header so the header can be added). Both are available on every Cloudflare plan since April 2025; the free plan has tighter rate limits. Requests go out 30 values at a time.

## Web servers
Speedlane finds out which server runs the site (`SERVER_SOFTWARE`, `LSWS_EDITION`, PHP SAPI; filter `slc_server_type` to override).
- **Apache**: the rules are written into `.htaccess`, as always.
- **LiteSpeed (Enterprise)**: reads `.htaccess` and mod_rewrite rules, so the same block is used. The `X-Speedlane-Cache: HIT` header is matched on both `REDIRECT_SLC_HIT` and `SLC_HIT`, because LiteSpeed does not always add the `REDIRECT_` prefix. Do not run it together with the LiteSpeed Cache plugin. This path has not been tested on a real LiteSpeed server yet: use *Debug -> Run self-test* and look for `HIT` without `(php)`.
- **OpenLiteSpeed**: reads only the rewrite rules of `.htaccess`, and only when *Auto Load from .htaccess* is on for the virtual host (restart after changing it). Header, Expires and compression lines of the block are ignored by it, so there may be no `HIT` header even when pages are served from disk; compress and set expiry in the OpenLiteSpeed configuration instead.
- **Nginx**: does not read `.htaccess`, so nothing is written there. **Settings -> Nginx rules** (in the menu on Nginx servers; from Tools on others) shows the rules for this site, with a **Copy** button:
  1. *Serve saved pages*: replaces `location / { ... }` inside the site's `server { }` block and adds `location @slc_php { ... }`. It uses only core directives (`set`, `if`, `try_files`, `add_header`), so it also fits the "additional Nginx directives" box of panels. The same decisions as the `.htaccess` block: plain GET, URL ending in `/`, no query string (or only ignored tracking parameters), no login / cart / comment / excluded cookie, no excluded user agent, separate https copies with the same X-Forwarded-Proto trust rule. `gzip_static on;` sends the pre-compressed `.html.gz` copies (needs the gzip_static module; a note in the rules says what to delete if `nginx -t` does not know it).
  2. *Optional*: gzip types, browser caching headers, and WebP/AVIF selection by the `Accept` header, only for the options that are switched on.
  3. Run `nginx -t`, reload Nginx, press **Test the Nginx rules** (two requests for the home page; the second must be a `HIT` without `(php)`). The Overview shows *Nginx rules active* only after a test has seen that.
  Copy the rules again after changing cookies, agents, ignored parameters, proxy trust or the image / compression settings. If the cache folder is not inside the document root, no rules are made and the PHP fallback keeps working. Hosts that do not allow editing the Nginx configuration still get the PHP fallback.
- **Other servers**: unchanged: the `.htaccess` block is written, and the PHP fallback serves pages when it is not read.

## Preload from sitemap
After the normal preload (home page + recently updated posts) starts, a background job reads your XML sitemap and adds those URLs to the end of the queue.
Auto-detects `/wp-sitemap.xml`, `/sitemap_index.xml` and `/sitemap.xml` (WordPress, Yoast, Rank Math, AIOSEO...), or use your own list in
Settings -> Cache -> Sitemap URLs. Only URLs on this site are used; URLs with query strings, file extensions or on your exclude list are skipped.
Limit per run: "Sitemap preload limit" (default 300). The result of the last run is shown in the Debug report.

## Preload order and server load
Settings -> Cache -> Preload.
- **Preload order**: *Recently modified first* (default, the old behaviour) or *Most visited first*. With the second, the pages with the most visits in the per-URL statistics (PHP hits + misses) are warmed first, then the recently modified ones, up to the preload limit; sitemap URLs are sorted the same way (visited ones first). Until the statistics have data, or when they are switched off, it falls back to recently modified. The statistics only count requests that reach PHP, so a page Apache serves from disk is under-counted; the ranking is a guide.
- **Pages per batch** (default 5, 1 to 50) and **Pause between pages** (default 500 ms): how much one background run does, and the breathing space after each page. A run also stops after about 25 seconds (filter `slc_preload_time_budget`), whatever the batch size.
- **Wait when the server is busy** (default 80, 0 = off): before each page, the 1-minute load average from `sys_getloadavg()` is compared with this percentage of the CPU cores (read from `/proc/cpuinfo`; 1 when unknown). When it is higher, the page stays in the queue and preload tries again after 30 s, then 60 s, 120 s, 240 s and at most 300 s. It continues by itself when the load drops. If the server does not report a load, the check is skipped. The Debug tab log shows the first wait and the return to normal.
- `wp speedlane preload` uses the same order, batch size and pause, and waits 15 s at a time while the server is busy; `--ignore-load` skips that.
- Filters: `slc_preload_server_load` (return a number to replace the measured load), `slc_preload_cpu_cores`, `slc_preload_time_budget`.

## Update detection (changes made outside WordPress)
Settings -> Cache -> Purge -> **Notice updates made outside WordPress** (on by default).
WordPress tells Speedlane when it updates something itself. It does not when files are copied over by FTP or cPanel, pulled by git, or updated by the host. Speedlane keeps a list of the WordPress version, the active theme (and parent) and the active plugins with their versions, and compares it
- every hour (with the expiry job), and
- when an administrator opens an admin page (at most every 10 minutes).
When a version differs, or an active plugin or theme appears or disappears, all pages are cleared once and the Overview shows the reason (*Change found outside the WordPress updater: elementor 3.30.0 to 3.31.0*). Every full clear stores the current list, so one update never clears twice.
- It only compares **version numbers**. Editing a theme or plugin file without changing its version is not noticed: press *Clear pages* after such an edit.
- Needs the page cache to be on. The first check only stores the list.

## Health alerts
Settings -> Cache -> **Alerts**.
Every hour (and on an admin page when the last result is older than 3 hours, for sites where WP-Cron runs rarely) Speedlane re-runs the Overview checks and stores the problems: rules missing, page expiry late, folder not writable, a failed Cloudflare call, another cache plugin active, an optimization turned off automatically by the safety net, and a very large autoload size (over 1 MB; filter `slc_autoload_warn_bytes`).
- **Admin notice** (on by default): a short list on admin pages, with *Open the Overview* and *Hide for 7 days* (per user). It comes back sooner when a different problem appears, and it is not shown on the Speedlane screens themselves.
- **Tools -> Site Health**: a *Speedlane Cache* test with the same result (good, recommended or critical).
- **E-mail** (off by default): one message when a problem appears that was not there before. Never the same set twice, at most one a day. Goes to the address you enter, or to the site administrator address.
- `wp speedlane health` runs the checks now; `--send` also sends the e-mail now.

## Autoloaded options report
Settings -> Speedlane Cache -> **Database -> Autoloaded options**, or `wp speedlane autoload`.
WordPress loads every option whose *autoload* column is on, on every request, before it builds the page. The card shows how much that is and lists the 20 biggest options with a guess of who owns each (from the option's name, so only a hint). It is **read-only**: nothing is changed or deleted. Expired transients can be removed with the existing *Expired transients* cleanup.

## Debug tab
Settings -> Speedlane Cache -> **Debug**: environment/status report, a self-test (requests the home page twice and checks for a HIT), an optional event log
(on for 24 h, then switches itself off), **Check this URL** (is a page cached, served by Apache or PHP, and if not, why) and a **Download report** button (JSON or text, with an option to hide the domain and server paths).

## Per-page exclude and per-page switches
Edit a page/post -> side box **Speedlane Cache** -> *Don't cache this page* (admins only). In Elementor: Page Settings -> Speedlane Cache. The cached copy is deleted on save and the page is never cached again (so Apache has nothing to serve). The post list shows a **Cache** column ("Not cached"), and Debug -> Check this URL reports the setting.

The same box (and the same Elementor section) has **Turn off for this page**, for when one page breaks with an option that works everywhere else: *Lazy load* (images, iframes, backgrounds, video preload), *Minify and combine CSS / JS*, *Defer and delay JavaScript*, *Critical CSS*, *Remove unused CSS*, *YouTube / Vimeo facade*. A switch only matters when that option is on in Settings. Saving the page deletes its cached copy and caches it again without the option. The Cache column shows "2 off" (hover for the names). Works on posts, pages, the posts page and the WooCommerce shop page. Developers: the `slc_page_skip` filter receives the list of keys (`lazy`, `minify`, `js`, `critical`, `unusedcss`, `facade`) and the post ID.

## Optimizer safety (one-click page switch, automatic fallback)
**One click.** On the front end, the admin bar menu *Speedlane > This page: turn off an optimization* lists every optimization that is on (Lazy loading, Minify and combine, Defer and delay JavaScript, Critical CSS, Video facade, CDN) plus *Turn off all optimizations*. A click turns that one off for this page only and builds the page again; clicking the same item again turns it back on. Pages with a post use the same switch as the page meta box; archives, the home page and other pages without a post are kept in a URL list. An Elementor Page Settings switch cannot be undone from the menu (you get a message). Pages with a switch are listed on the Overview (*Safety net*) with a *Turn back on* button, and `wp speedlane guard [--reset=/path/] [--reset-all]`.

**Automatic fallback.** Settings -> File optimization -> *Safety net*: *Watch optimized pages* (on by default), *Turn off automatically* (off by default, because anyone can send reports) and *Visitors needed* (default 5). Pages that use minify, combine, defer or delay get a script of under 1 KB at the top of `<head>`. It sends a short report to `/wp-json/speedlane/v1/guard` on your own site (one request per page view, only when something failed) when a merged or minified file did not load, a Speedlane file threw a JavaScript error, or one of this site's own scripts threw an error. Errors from other hosts (ads, extensions) and `ResizeObserver` notices are ignored.
- A report only counts when it comes from a page that is cached right now, from a copy built in the same state as the current one (old copies in browsers or at a CDN are ignored), once per visitor, and a visitor can send 10 reports per 10 minutes (300 for the whole site).
- A merged file that is missing from disk is fixed first by deleting and rebuilding the page (once an hour per page).
- When *Visitors needed* different visitors report the same kind of problem within an hour, one optimization is turned off for that page only: *Minify and combine* first when the problem points at a Speedlane file, *Defer and delay JavaScript* first when it is another script error. Only optimizations that are on in Settings are used. The page is cached again and a new count starts.
- If the problem continues with both off, it does not come from Speedlane: everything is switched back on and that page's script errors are ignored for 7 days (file failures still count).
- Every step is listed on the Overview with the reason and a *Turn back on* button. With *Turn off automatically* off, problems are only listed. If one optimization was turned off automatically on 3 or more pages, the Overview suggests turning it off for the whole site.
- Needs the WordPress REST API to be reachable for visitors; if a security plugin blocks it, nothing is reported and nothing is turned off. Low-traffic pages need that many visitors with the same error before anything happens.
- Not detected: pages that look wrong without any error (layout, CSS order). Use the admin-bar switch or safe mode for those.

## ?noslc (debug bypass)
Add `?noslc` to any URL (`https://example.com/page/?noslc`) to see the page the way WordPress and the theme render it, without Speedlane: not served from the cache, not written to it, nothing minified, combined, deferred, delayed or lazy loaded, and the Extras and WooCommerce trim options are off. The response has `X-Speedlane-Cache: BYPASS (noslc)` and no-cache headers. If the problem is still there with `?noslc`, it is not the plugin (images served as WebP by Apache `.htaccess` rules are the one thing it does not turn off; use *Delete all converted images* or a different browser for that).

## WooCommerce tab
Clears the product, shop, category and home pages when a price/sale/stock status changes (also via import, REST API and scheduled sales), optionally on every stock change, and when WooCommerce settings are saved. Optional: trim WooCommerce CSS/JS and cart fragments on blog pages.

## Minify JavaScript
`includes/class-slc-jsmin.php` is a real tokenizer (pure PHP, no libraries). It understands strings, template literals (including nested `${ }`),
regular expression literals and comments, so it can remove whitespace and comments anywhere without touching code inside them.
`/*! ... */` and `@license` / `@preserve` comments are kept. A line break is only removed when the code parses the same without it
(automatic semicolon insertion), so a few newlines remain, mostly after `}`. If a file cannot be tokenized with confidence
(unterminated string, unbalanced brackets) it is left unchanged. Files named `*.min.js` are skipped.

## Combine CSS / JS
Both are OFF by default. Only files that sit next to each other in the HTML are merged, and the merged file replaces the first one, so the order the
browser sees never changes. The merged file is cached as `wp-content/cache/speedlane/min/c-<hash>.min.css|js` and gets a new name whenever one of its
source files changes.

**CSS** - merged when the stylesheets are local, have the same `media`, and only plain attributes (`rel href id type media class crossorigin`).
Relative `url()` paths are rewritten. An inline `<style>`, an external stylesheet, a file that contains `@import`, or a tag with `integrity`/`onload`/`disabled`/`title`/`data-*`
ends the group and is left as it is.

**JS** - merged when the scripts are local, classic (not `module`/`async`), have only the attributes `src id type defer charset class`, are all deferred or all not deferred
(this follows your Defer setting and its exclude list), and nothing but whitespace sits between them. Never merged (and they end a group): inline scripts, files that start with
`"use strict"` (it would make every later file strict), files that use `document.currentScript` / `document.scripts` / look up their own `<script>` tag, scripts matching a Delay keyword, and
anything in "Exclude from combine". Files are joined with a `;` line so a file without a final semicolon cannot swallow the next one.

Things to know:
- The merged tag loses the original `id` attributes (for example `jquery-core-js`). A script that looks itself up by id will need the exclude list.
- One uncaught error in a merged JS file stops the code after it, which would not happen with separate files. Test sliders, menus, popups, forms and checkout.
- A syntax error or a duplicate top-level `let`/`const`/`class` in one file stops the whole merged file from running.
- With HTTP/2 or HTTP/3 (most hosts today) many small files are cheap, so combining often gains little. Turn it on, measure, and keep it only if it helps.
- "Exclude from combine" and "Exclude from minify" are separate lists. A file in the minify list is still merged, just not minified.

## Shrink big uploads
Settings -> Speedlane Cache -> **Images** -> *Shrink new uploads*. Both switches are OFF by default and only **new uploads** are touched.

A new JPEG/PNG whose longest side is above the limit (default 2560 px, minimum 640) is scaled down in place, before WordPress makes its sizes, so the huge original is not kept on disk and the WebP/AVIF conversion has less to process. Optionally each new JPEG is saved again at a set quality (default 82). It works with GD alone; Imagick is used first when present.
Rules: a result replaces the upload only when it is smaller; JPEGs rotated by the camera are turned upright (EXIF is removed from changed files, the colour profile stays with Imagick); mirrored and CMYK JPEGs, animated PNGs, images over 100 megapixels, images without enough free PHP memory and anything in the skip list are left alone. If only resizing is on, JPEGs are saved at quality 90. If the limit is above WordPress's own 2560 px threshold, Speedlane raises that threshold so a photo is not scaled twice. Runs for every upload path that uses `wp_handle_upload` (Media Library, drag and drop, imports and sideloads). Never makes an upload fail.

## WebP / AVIF images
Settings -> Speedlane Cache -> **Images**. Both switches are OFF by default.

**How it works.** For every JPEG/PNG in the media library (the original, every generated size and the pre-scaling original) a copy is written next to it: `photo.jpg.webp` and/or `photo.jpg.avif`.
A copy is kept only when it is smaller than the original. The `.htaccess` block then answers a request for `photo.jpg` with the AVIF (or WebP) copy when the browser's `Accept` header allows it, and adds `Vary: Accept`.
Page HTML and image URLs never change, so it works for `<img>`, `srcset` and CSS backgrounds (Elementor), and the single cached copy of each page stays valid for every browser.

**Use it.** 1. Switch on WebP and/or AVIF, save. 2. Click **Convert images** and keep the tab open until it ends (or run `wp speedlane images`). 3. Click **Test serving**.
New uploads are converted in the background by WP-Cron a few seconds after upload. **Convert all again** applies new quality settings; **Delete converted files** removes every `.webp`/`.avif` copy next to a JPEG/PNG.
Needs Imagick (WebP, and AVIF if ImageMagick supports it) or GD with WebP / AVIF (AVIF in GD needs PHP 8.1+). The tab shows what your server can do. AVIF takes several seconds per large image.

**Notes.** JPEGs with an EXIF rotation are rotated correctly; mirrored ones and CMYK JPEGs (in GD) are left as the original. Images over 40 megapixels are skipped. Files with a keyword from the exclude list are skipped.
If you replace an image file with the same name, run a new conversion for it (re-saving it in the media library does that). Served by Apache and LiteSpeed through `.htaccess`, and on Nginx through the optional part of the Nginx rules.
A CDN in front of the site must honour `Vary: Accept` (or have its own WebP option); otherwise it may cache one version for everybody. Images that are not in the uploads folder (theme images) are not converted.

## Font display (text visible while fonts load)
Settings -> Media & fonts -> **Show text while fonts load**. OFF by default.
- Google Fonts `<link>` tags without `display=` get `display=swap` (Host Google Fonts locally already does this).
- `@font-face` rules in inline `<style>` blocks and in local stylesheets get `font-display:swap`; `block` and `auto` are changed to `swap`. A local stylesheet that needs the change is copied to `cache/speedlane/min/` (relative `url()` paths are rewritten) and the page links to the copy. Stylesheets with an `integrity` attribute are left alone.
- **Icon fonts are skipped** (font-family containing awesome, icon, glyph, fontello, material or symbol): with `swap` the wrong characters flash until the icons load.
- Fonts that are not in a local stylesheet or inline style (loaded by `@import` or by JavaScript) are not changed.

## Missing image width and height
Settings -> Media & fonts -> **Add missing image width and height**. OFF by default.
Local JPEG/PNG/GIF/WebP/AVIF images that have neither `width` nor `height` get the real pixel size of the file in the `src`, so the browser reserves the space (less layout shift) and the main-image preload can recognise large images. Left alone: images with any width/height attribute or inline size, `data-src` / `data-lazy` placeholders, SVGs, external images and anything inside `<noscript>`, scripts or templates. If a theme stretches an image after this is on, its CSS needs `height:auto` (WordPress core already adds sizes to content images, so most themes have it).

## Preload links on hover
Settings -> Media & fonts -> **Preload links on hover**. OFF by default.
A small script (about 1 KB, added before `</body>` of cached pages) fetches the next page with `<link rel="prefetch">` when the pointer rests on a link for 65 ms, or at once on touch. Only plain internal links are used: no query string, no file extension, not the current page, not target="_blank" or `download`, nothing on the *Never cache these URLs* list, and never wp-admin, wp-login, wp-json, feeds or logout. Slow (2G) and data-saver connections are skipped; so is Safari, which has no prefetch support. Add `data-slc-noprefetch` to a link to exclude it.

## Instant navigation (Speculation Rules)
Settings -> Media & fonts -> **Instant navigation**. OFF by default. Adds one `<script type="speculationrules">` to the page. Chrome, Edge and other Chromium browsers then fetch (mode *Prefetch*, the default) or fully build (*Prerender*) the next page when the visitor hovers a link (*Moderate*) or presses it (*Conservative*). Not added for logged-in visitors. Skipped links: anything with a query string, `wp-admin`, `wp-login.php`, `wp-json`, feeds, logout, files in `wp-content`, the WooCommerce cart, checkout and account pages (found by their real URLs), the *Never cache these URLs* list, the *Exclude* box (paths starting with `/`, trailing `*` = wildcard), links with `rel="nofollow"` and links (or parents) carrying `data-slc-noprefetch`. Prerender runs the scripts of the next page early, so analytics can count a view that never happens; use Prefetch unless you have checked that. When this is on, *Preload links on hover* skips browsers that support Speculation Rules and still serves the others. Developers can change the rules with the `slc_speculation_rules` filter.

## Lazy rendering of sections (content-visibility)
Settings -> Media & fonts -> Lazy loading -> **Lazy rendering of sections**. OFF by default. Elements with one of the listed classes (default `elementor-top-section` and `e-parent`) get the class `slc-cv` after the first N (default 3); one CSS rule gives it `content-visibility:auto` and `contain-intrinsic-size:auto 600px` (height adjustable). The browser then skips layout and painting of the section until it is near the viewport and remembers its real height after the first view. Pure CSS: no JavaScript, and browsers without support ignore it. Such sections get layout and paint containment, so anything that sticks out of a section (a menu that opens downwards, a tooltip, an overlapping shape or shadow) is clipped: test those pages. The *Exclude* box is matched against the whole opening tag; the default keywords `no-lazy-render`, `sticky` and `elementor-hidden` skip those sections. Switched off for a page by the per-page *Lazy load* switch.

## More Extras toggles (1.20.0)
Settings -> Extras. All OFF by default.
- **Disable XML-RPC**: turns off `xmlrpc.php` and removes the `X-Pingback` header and RSD link. Keep it off if you use the WordPress mobile app, Jetpack or another tool that connects through XML-RPC.
- **Disable self-pingbacks**: links from one of your posts to another no longer send a pingback to yourself.
- **Limit post revisions**: keeps at most N revisions per post (0 = WordPress default). A lower limit from `WP_POST_REVISIONS` in `wp-config.php` wins. Existing revisions are removed with Database -> Post revisions.
- **WooCommerce -> Turn off cart fragments outside the shop**: removes only `wc-cart-fragments` on pages that are not shop, product, cart, checkout or account pages; a header mini-cart will not refresh there. Filter `slc_woo_trim_fragments` (return false to keep it on a page).
- **Last purge** now shows in the admin bar menu (exact time on hover) and, with the exact time, on the Overview.

## Lazy load CSS background images
Settings -> Media & fonts -> **Lazy load CSS background images**. OFF by default.
Backgrounds are set in CSS, so `loading="lazy"` cannot help. Instead, the sections you choose get the class `slc-lazybg`. While JavaScript is on and the section has not yet come near the screen (400 px margin), a small CSS rule sets `background-image: none` on it and on everything inside it, so the browser does not request the file. An IntersectionObserver then adds `slc-bg-on` and the normal CSS takes over. Without JavaScript nothing is hidden.
- **Lazy background classes**: exact class names, one per line (no dot). Default `elementor-top-section` and `e-parent` (top-level Elementor sections and containers; everything inside them is covered too).
- **Skip the first N sections** (default 3): header and hero keep their background so the first screen and the LCP image are never delayed.
- The *Exclude from lazy load* keywords also apply (matched against the section's opening tag).
- Sections that are `display:none` (popups, device-specific sections) load their background when they become visible.
- Test: hero areas, sliders, parallax, `position: fixed` elements inside a lazy section (they are hidden until the section is near the screen: add the section's class to the exclude list), and popups. Elementor's own "Lazy Load Background Images" feature does the same for containers; use one or the other.

## Don't preload videos and audio
Settings -> Media & fonts -> **Don't preload videos and audio**. OFF by default.
Self-hosted `<video>` and `<audio>` tags without a `preload` attribute get one: `preload="none"` for a video that has a `poster` image (nothing is downloaded until play), `preload="metadata"` otherwise (duration and first frame only). Left alone: anything with `autoplay`, anything that already has `preload`, anything inside `<noscript>`, scripts or templates, and tags matching the *Exclude from lazy load* keywords. YouTube/Vimeo embeds are covered by the facade below.

## Delay JavaScript: quick-add packs
Under *Delay keywords* three buttons add ready-made keyword lists: **Chat widgets** (Tawk.to, Crisp, Tidio, LiveChat, Intercom, Drift, Zendesk, Smartsupp), **Ad and tracking pixels** (Microsoft Ads, X/Twitter, Pinterest, LinkedIn, Google Ads, Segment) and **Social widgets** (Twitter/X, Instagram, Pinterest). They only add what is missing and only fill the box: press *Save changes* afterwards. Delay JavaScript only delays scripts that match a keyword, so Elementor, sliders, menus and forms are never delayed by these packs.

## YouTube / Vimeo facade
Settings -> Media & fonts -> **YouTube / Vimeo facade**. OFF by default.
Every YouTube or Vimeo embed is replaced by its thumbnail and a play button. The real player loads only when the visitor clicks (then it starts playing at once), so the page no longer pulls in the player's scripts and requests up front: better LCP, less blocking time, lighter page. The small script (about 1.5 KB) is added before `</body>` of cached pages that have at least one video.
- Works for the Elementor Video widget, the WordPress/Gutenberg embed block and pasted `<iframe>` code: `youtube.com`, `youtube-nocookie.com` (Elementor's privacy mode) and `player.vimeo.com` embeds. Classes, size and the start/end/mute/loop options of the original iframe are kept.
- Thumbnails: YouTube uses the highest quality image the video has (`i.ytimg.com`); Vimeo's comes from its oEmbed service. These lookups happen once, while the page is being cached (max 5 per page, remembered for 30 days), never for a visitor. If a Vimeo thumbnail is not available (private video, Vimeo did not answer, or the page has more than 5 new videos), the facade shows a black box with the play button; clearing that page's cache later fills it in.
- Left alone: embeds that autoplay (`autoplay=1`) or run as a background (`background=1`), playlist embeds (`videoseries`), iframes matching the *Exclude from lazy load* keywords, iframes with the attribute `data-slc-nofacade`, and iframes without a `src` (Elementor's own lazy-load video / image overlay).
- Without JavaScript the original iframe is shown (`<noscript>`). Keyboard users can reach the play button with Tab.
- The thumbnail follows the normal image lazy-load rules (with *Lazy load images* on, the first N images, see *Skip the first N images*, are not lazy; with it off, the thumbnail is not lazy either).
- Privacy note: the page itself now contacts YouTube/Vimeo only for the thumbnail until the visitor clicks play.
- Test: video widgets with an image overlay, videos inside popups, tabs and accordions, sliders/carousels, and any custom JavaScript that talks to the player (YouTube/Vimeo player APIs are not available until the click). Add `data-slc-nofacade` to an iframe or its class to the exclude list to keep a normal embed.
- Search engines: because the page has no iframe until the click, Google may find fewer videos on the page for its video index. If video rich results matter for a page, exclude that video.

## Preconnect and DNS-prefetch hints
Settings -> Media & fonts. Lists of hosts, one per line (`https://cdn.example.com`, `//host`, or `host`; add `crossorigin` after a font host). Preconnect opens the connection early (use up to 4 hosts that the first screen needs);
DNS-prefetch only resolves the name (analytics, chat, ads). **Automatic connection hints** (off by default) adds preconnect for Google Fonts while the page still uses it and dns-prefetch for up to 5 other third-party script/stylesheet hosts it finds in the final page.
Your own domain and hosts the theme already hints are skipped. The tags are added at the top of `<head>` of cached pages.

## Critical CSS
Settings -> Speedlane Cache -> **Critical CSS**. OFF by default.

**How it works.** There is no server-side browser, so the CSS is generated in *your* browser: the tab loads each page in a hidden frame (as a logged-out visitor, at 1440x900 and 390x844),
keeps every rule that matches something visible without scrolling (plus 100 px of margin), merges both sizes in the original rule order and saves one file per URL in
`wp-content/cache/speedlane/critical/`. When that page is cached, the CSS is inlined in `<head>` and every local stylesheet (and Google Fonts CSS) is loaded without blocking:
`media="print" onload="this.media='all'"` plus a `<noscript>` copy. `@font-face` and `@keyframes` are kept only when the kept rules use them.

**Use it.**
1. Turn the option on and save. 2. Click **Generate missing** and keep the tab open and in front until it finishes (about 5-10 s per page). 3. Check the pages in a private window.
Generate a single page again with its own button, or paste any URL of the site. Open the admin on the same address as the site (same `www` / `https`), otherwise the browser blocks access to the frame.

**Rules.** A page without a generated file is not changed at all (unless you set the optional *Fallback critical CSS*). Pages are never cached with critical CSS from another page.
The files survive "Clear pages" / "Clear minified files"; generate again after changing the design, theme or Elementor global styles. Saving a file clears and re-warms that page's cache.
Add a stylesheet keyword to *Keep these stylesheets render-blocking* if it flashes unstyled; add selector keywords to *Always keep these selectors* for classes that JavaScript adds above the fold (sticky headers...).

**Limits.** Stylesheets from other domains cannot be read by the browser, so they are not analysed and stay render-blocking (except Google Fonts CSS). Tablet sizes are covered by the union of the desktop and phone results.
Scripts that measure layout at load (sliders, masonry, sticky) may run before the late CSS arrives: test them, and use the keep-blocking list if one misbehaves.
Generation uses a `?slc_cc=` request, which is rendered logged-out and never cached.

## Database tab
Manual cleanup with counts (revisions, auto-drafts, trashed posts, spam/trashed comments, orphaned meta, expired transients, oEmbed cache, Action Scheduler logs older than 30 days), optional OPTIMIZE TABLE, and a daily/weekly/monthly scheduled cleanup. Back up first: deletions are permanent.

## Settings import/export
Tools tab: download the settings as one .json file (`speedlane-settings-<site>-<date>.json`), import it on another site by file upload or pasted JSON, or reset to defaults. Made for agencies that set up many sites the same way.

- **Export** holds every setting except credentials (Cloudflare token / key). The settings that only fit one site (`SLC_Transfer::site_keys()`: `cdn_enabled`, `cdn_url`, `proxy_purge`, `proxy_purge_url`, `cf_enabled`, `cf_zone`, `cf_email`, `api_enabled`, `api_url_token`, `preload_sitemaps`, `cache_extra_hosts`, `purge_always_urls`, `preload_fonts`, `health_email_to`, `report_email_to`) are left out unless *Also include this site's own addresses and accounts* is ticked. Filter: `slc_transfer_site_keys`.
- **Import is two steps.** *Check the file* reads it and keeps it for 15 minutes (transient `slc_import_<id>`, only for the user who uploaded it); the next screen lists every setting that differs (here now / in the file), grouped by tab, each with a tick box. Site-specific settings are listed but not ticked. *Import the ticked settings* saves only those, after a snapshot (`SLC_Snapshots`), then reschedules cleanup / third-party refresh, rewrites `.htaccess`, clears the pages and restarts preload (`SLC_Quick::after_change()`).
- File format: `{ "_speedlane": { "format": 2, "version", "exported", "site", "includes_site_settings" }, "settings": { ... } }`. Older files (no `format`, or a flat list of settings) are accepted. Unknown keys are skipped and counted; a file over 256 KB, or one with no known setting, is refused.
- Per-page *Don't cache* switches live on the pages and are not part of the file.
- WP-CLI: `wp speedlane settings-export [--with-site] > client.json`; `wp speedlane settings-import <file|-> [--dry-run] [--with-site]`.

## Quick setup and Simple / Advanced view
**Overview -> Quick setup.** Three ready-made groups of settings. Each click applies the group, clears the cache, rewrites the `.htaccess` block and restarts preload, exactly like saving a settings tab.
- **Basic**: page cache, preload (also from the sitemap), compression, browser cache, lazy loading of images and iframes, main image preload and the optimizer safety net. No CSS, JavaScript or HTML changes.
- **Recommended**: Basic plus minify CSS, JavaScript and HTML, missing image width and height, *Font display* and removing the emoji script.
- **Advanced**: Recommended plus defer JavaScript, lazy CSS backgrounds and lazy rendering of sections, YouTube / Vimeo facade, WebP copies, local Google Fonts with automatic font preload, and instant navigation (prefetch). Check the main pages after applying it.
- Quick setup sets only the settings above. It never changes Critical CSS, Unused CSS, Merge files, Delay JavaScript, Cloudflare, the CDN, the never-cache lists, exclusions or credentials.
- The card shows the level your settings match, or "custom" when they match none. *Undo last Quick setup* puts back the settings from before the last application (one step; the copy is kept in the `slc_quick_backup` option and removed on uninstall).

**Simple / Advanced view (top of the menu).** Simple hides CDN, Cloudflare, Critical & unused CSS and Debug, and the Critical CSS and Unused CSS tiles while those features are off. The choice is saved per administrator (user meta `slc_ui_mode`). Until someone chooses, new installs use Simple and sites updated from an older version use Advanced (option `slc_ui_default`). A hidden section still opens from a direct link, and then shows in the menu while you are on it.

## Safe mode
Cache tab -> Safe mode (also in the top bar of the settings screen and the "Speedlane" admin bar menu). One switch that turns off every optimization: minify, combine, defer/delay JavaScript, critical CSS, lazy load, video facade, font and connection hints, link prefetch, the Extras tab and the WooCommerce blog trim. The page cache, preload, browser caching and GZIP keep working, and none of your other settings are changed. Turning it on or off clears the cached pages (minified files are kept) and restarts preload. WebP/AVIF images are not affected (Apache serves them; switch them off in the Images tab if needed). Use it to find out whether a problem comes from an optimization, then turn it off again and enable the options one at a time.

## Always clear these pages
Cache tab -> Always clear. A list of paths (`/blog/`) or full URLs of this site, one per line. Each time a post, page or term is published, updated, unpublished or deleted, these pages are cleared (including their /page/N/ copies) and warmed again, on top of the pages Speedlane already clears for that change. For pages that show content from other posts: a home page with a latest-posts or ACF block, a landing page listing products. Drafts and scheduled posts do not trigger it. URLs from other hosts and URLs with a query string are ignored.

## Cloudflare purge
Settings -> Speedlane Cache -> **Cloudflare**. Whenever Speedlane clears cached pages, the same pages are purged from Cloudflare.
- Create an API token in Cloudflare (My Profile -> API Tokens -> Custom token) with **Zone > Cache Purge > Purge** and **Zone > Zone > Read**, limited to your site. Paste it, turn the switch on, press Save. The Zone ID is found from the token automatically (or paste it).
- **Smart** mode (default) purges only the changed URLs (plus the first 5 pages of their archives); **Purge everything** mode empties the zone every time. When Speedlane clears *all* pages (menus, theme, settings, "Clear pages" button) Cloudflare is always purged completely.
- Purges run after the response is sent, so saving a post is not slowed down. The last result is shown on the Cloudflare screen and in the Debug log. "Test connection" and "Purge everything now" buttons are on the same screen; the admin bar has "Purge Cloudflare".
- Optional in `wp-config.php` (overrides the saved values): `define( 'SLC_CF_API_TOKEN', '...' );` or `SLC_CF_EMAIL` + `SLC_CF_API_KEY`, and `define( 'SLC_CF_ZONE_ID', '...' );`
- The token / key are never included in exports or the debug report. Import ignores them.
- WP-CLI: `wp speedlane cloudflare` (everything) or `wp speedlane cloudflare --page=https://example.com/page/`.
- Filters: `slc_cf_pagination_depth` (default 5), `slc_cf_batch_size` (default 30).
- Purging alone does not make Cloudflare cache HTML: that needs a "Cache Everything" rule. The **Cache rule** card can create it (next section). Speedlane never touches any other Cloudflare rule.

## CDN URL rewrite
Settings -> Speedlane Cache -> **CDN**. Replaces your site address with the CDN address for files in `wp-content` and `wp-includes`: jpg, png, gif, webp, avif, svg, ico, css, js, fonts (woff, woff2, ttf, otf, eot), mp4, webm, mp3. Pages, `wp-admin`, admin-ajax and the REST API are never rewritten.
1. At your CDN provider create a **pull zone** with this site as the origin, and copy its address (for example `https://yoursite.b-cdn.net`).
2. Turn the switch on, paste the address, Save. Pages are rebuilt with the new URLs.
- Rewritten: `src`, `href`, `srcset`, `data-*` lazy attributes, inline `style` and `<script>` URLs, JSON with escaped slashes (Elementor settings), and `url()` inside the CSS files Speedlane minifies or combines.
- Add a `<link rel="preconnect">` for the CDN host automatically.
- **Exclude from the CDN**: keywords matched against the file URL.
- Per page: the "Turn off for this page" list has a CDN switch (the HTML is skipped; shared minified CSS files keep the CDN URLs).
- **Fonts need CORS.** Browsers only load fonts from another host if the CDN sends `Access-Control-Allow-Origin` (set it to `*` or your domain in the CDN's settings). Without it, icons and fonts will not show.
- **WebP/AVIF:** Apache serves them by the browser's `Accept` header at the same URL, so the CDN must respect `Vary: Accept` (or cache by Accept). If it does not, leave the images folder out with an exclude like `/uploads/`.
- If the CDN address is the same as the site address, or empty, nothing is rewritten (the Overview shows a warning).
- Filter: `slc_cdn_extensions` (the `|`-separated list of file extensions).

## Minify HTML
Settings -> Speedlane Cache -> File optimization -> Minify -> **Minify HTML** (off by default). Removes HTML comments (IE conditional comments stay) and turns runs of spaces and line breaks in the text between tags into one space. Tags, attribute values and the contents of `<script>`, `<style>`, `<pre>` and `<textarea>` are never changed. The saving is small (a few percent), so test the site, then keep it if you like it. "Turn off for this page" -> *Minify and combine CSS / JS* also skips it for one page.

## "Clear cache" in the post and page lists
Posts -> All Posts, Pages -> All Pages (and other public post types) show a **Clear cache** link under each published item. It deletes that one page's cached copy (and its Cloudflare copy, when Cloudflare is on) and warms it again if preload is on. Anyone who can edit the post can use it; a notice confirms it. Hidden for drafts and for templates / popups / headers (filter `slc_row_action_skip_types`).

## Remove unused CSS
**Critical & unused CSS tab -> Unused CSS.** Off by default. Reuses the browser-based generator of the Critical CSS panel in a second mode: the same hidden frames (logged out, 1440x900 and 390x844), but the whole page counts and the frame is scrolled to the bottom once (rules are collected before and after, so scroll-driven classes such as sticky effects and entrance animations are seen). Every stylesheet that is in the page's own HTML (not one added later by a script) is reduced to the rules that match something in the page, and the browser posts one part per stylesheet to `wp-content/cache/speedlane/unused/<md5>.json`.

**Serving.** When the page is cached, `SLC_Unused::apply()` runs first in the optimizer and replaces each stylesheet `<link>` with a `<style>` (same `id`, same position) holding its part, so the cascade is unchanged. Inline `<style>`, `<noscript>`, scripts and links with `media` other than all/screen, `onload`, `disabled` or `title` are never touched. Because the result is inline CSS, the later steps (font-display, minify HTML) treat it like any other inline style. A page with a result does not also get critical CSS.

**What is kept.** Any rule whose selector matches an element of the page (hidden elements count, so popups, mobile menus and tabs are covered); hover, focus and other state pseudo-classes and pseudo-elements are ignored when matching; rules that only match after a script adds a class (names like `is-open`, `-active`, `-sticky`, `-error`, and `aria-*` / `open` / `hidden` attributes are ignored on a second try); every rule whose classes and IDs all appear somewhere in the page text (markup, inline scripts, widget settings); all `@font-face`; `@keyframes` named in a kept rule, in an inline style or in the page; `@media print`, `@supports`, `@layer`, `@page`, `@property`. Built-in always-keep list (popups, lightbox, dialogs, sliders, sticky and motion effects, cookie banners, form messages, WooCommerce notices; filter `slc_unused_builtin_safelist`) plus the setting *Always keep these styles (unused CSS)*.

**Safety.**
- A page without a result is not changed at all.
- Each part is matched to its stylesheet by the full address including `?ver=`. If any stylesheet of the stored result is missing or has a new version (plugin, theme or Elementor update, page re-saved in Elementor), nothing is replaced and the page keeps its full stylesheets (reason in the debug log) until you generate again.
- Saving the post, or switching theme, saving the Customizer, editing menus, activating or deactivating a plugin, deletes the stored result(s).
- Per page: *Remove unused CSS* in **Turn off for this page** (meta box, Elementor Page Settings, admin bar, safety-net list). Feature key for `slc_page_skip`: `unusedcss`. Safe mode pauses it.
- Results over 1.5 MB are refused (most of the CSS is in use, so there is nothing to gain).
- Generation needs the admin on the same address as the site, and external stylesheets the browser cannot read stay as they are.

## Changelog
Releases after 1.52.4 are listed in `readme.txt` only.

- **1.52.4** - Fix: `?slc_msg[]=` on the settings page no longer fatals (`SLC_Admin::notices()` now checks the value is a string). Fix: settings import skips values that do not fit the setting's type (`SLC_Transfer::fits()`), counted as ignored, instead of coercing them to 0 or the default.
- **1.52.0** - Simple view Overview: *Actions* shows only the server-rules fix when the fast path is off (top bar carries clear and preload). With the cache on and a setup in use, *Quick setup* and *Site type* collapse into one *Using X · Change* line. Dependent rows (`includes/data/depends.php`) are hidden instead of dimmed, along with sections left empty; search links still reveal them.
- **1.51.0** - *Media & fonts* has an *Advanced settings* fold (15 settings). Simple view shows only the main switches on Cache, File optimization and Media & fonts (list in `includes/data/simple.php`), plus any off-by-default switch that is on; other rows are hidden with CSS so saving keeps their values, and search or *Show me where* links reveal them. *Clear pages* renamed to *Clear cache*.
- **1.50.1** - Cache tab: *Disk space*, *Object cache*, *Always clear*, *Phones* and the eight preload options (new *Preload fine-tuning* section) also moved into the *Advanced settings* fold. *Automatic preload* stays on the main screen. 23 settings are now folded.
- **1.50.0** - Cache tab: *Never cache*, *URLs and hostnames* and *Logged-in visitors* (10 settings) moved into a closed *Advanced settings* fold. The fold shows how many of them differ from the default, and search or *Show me where* links open it. A section joins the fold with a fourth element `true` in `includes/data/layout.php`.
- **1.49.0** - Extras tab: 9 of its 19 settings are gone because they were micro-optimizations that WordPress or a theme already handles: *Remove version numbers from CSS and JS links* (and its keep-list), *Remove the admin icon font for visitors*, *Remove jQuery Migrate*, *Tidy up hidden page header code*, *Hide REST API links*, *Remove the comment reply script*, *Remove global styles and SVG filters* and *Heartbeat: post and page editor* (the editor is now never changed, so autosave and the edit lock always work). Kept because dropping them would quietly bring back a security or database problem: *Turn off XML-RPC*, *Stop self-pingbacks* and *Limit saved versions of each post*. The old saved values are deleted on update by `SLC_Plugin::drop_removed_features()`.
- **1.48.0** - One *Alerts* card with one e-mail switch: `health_email` now covers both the daily new-problem e-mail and the at-once e-mail for a broken page after an update or settings change (`postcheck_email` is gone; `SLC_Health::alert_address()` is the shared recipient). On update a site keeps getting e-mail if either switch was on. Default for new installs: on. Quick setup now adapts to the site (`SLC_Quick::levels()`, `::site()`): on an Elementor site Recommended also sets `el_assets` and `captcha_delay` (Advanced adds `map_facade`); on a WooCommerce shop every level sets a 6-hour page lifespan and the product / stock-status / shop-settings purges, Recommended adds `woo_trim_blog`, and Advanced keeps `defer_js`, `lazy_render` and `speculation_rules` off. `SLC_Presets` builds on `levels( false )`, the plain groups. The *Adjusted for this site* line shows what was detected.
- **1.47.0** - Cleaner plugin: removed the features that most sites never used. Gone: the e-mail report (`SLC_Report`), the deploy-hook REST API with its token (`/purge`, `/refresh`, `/preload`, `/status`, `wp speedlane api-token`; `SLC_API` now only holds the shared purge helpers used by WP-CLI and the Cloudflare purge-by form), the last good copy shown on server errors and its `db-error.php` drop-in (`SLC_Stale`), hosted Google Analytics / Meta Pixel scripts (`SLC_Thirdparty`), hosted profile pictures (`SLC_Avatars`), the Varnish/proxy purge (`SLC_Proxy`), the back/forward cache check (`SLC_Bfcache`), the compatibility presets (`SLC_Compat`) and the font *Detect* tool (`SLC_Fontscan` keeps the automatic early font loading). The Deploy hooks and E-mail report tabs are gone. Kept on purpose: Cache-Tag headers and purge by tag, the safety net, the check after an update / settings change and settings snapshots. On the first admin load after the update `SLC_Plugin::drop_removed_features()` deletes the options, scheduled jobs, folders (`cache/speedlane/stale`, `3p`, `avatars`), Speedlane's own `db-error.php` and the old settings, then clears the saved pages.
- **1.46.1** - The PageSpeed Insights feature was removed: `SLC_Pagespeed` and `SLC_Crux` (and their script `assets/slc-psi.js`), the PageSpeed tab, the settings `psi_key`, `psi_urls` and `psi_schedule`, the Dashboard card *Real visitors: month by month*, the `pagespeed` field of the status address and the PageSpeed section of the e-mail report. `SLC_Report` keeps the cache, *Caught in this period* and *Needs attention* parts; its settings (`report_schedule`, `report_email_to`, now in the `report` settings tab) and the *Send a report now* button have their own *E-mail report* tab (`SLC_Report::render_page()`, `handle_save()`). On the first load after the update `SLC_Plugin::drop_pagespeed()` removes the options `slc_psi_runs`, `slc_psi_queue` and `slc_crux_history`, the two cron hooks `slc_psi_start` / `slc_psi_cron` and the three old settings; uninstall removes them too.
- **1.46.0** - Check after a settings change, "Pages to check", and the two biggest classes split. (1) `SLC_Settings::store()` is the one place settings are written (`update_tab()`, `update_all()`, Reset); it calls `SLC_Postcheck::settings_saved( $before, $after )`. When a *watched* setting changed (`SLC_Postcheck::watches()`: everything except Alerts, preload speed, purge options, size and lifetime of saved pages and the Cloudflare, PageSpeed, database and deploy tabs; filter `slc_postcheck_watch_setting`), the settings from before are kept in the `slc_postcheck` option (`change`) and one WP-Cron event `slc_postcheck_change` runs 15 s later (`run_change()`, up to 3 tries 20 s and 40 s apart, same `probe()` and `judge()` as the check after an update). Nothing starts while a check after an update is open (`pending`) or the site is already known to be broken (`problem()`). Several quick saves are merged and keep the oldest untested settings. With `postcheck_revert` on (default) a failed check puts the old settings back (`SLC_Snapshots::put_back()`, which is also what Restore uses; the settings as they were are first saved as a snapshot) and probes again: if the pages work the change is blamed (`reverted` record shown 7 days on the Dashboard and in the Health list, event list, e-mail, `/status` field `update_check.settings_undone`); if they are still broken the new settings are put back and the failure is reported as usual, so nothing is undone on a guess. A flag (`SLC_Postcheck::$reverting`) stops these own saves from being checked again. Credentials are never touched. (2) Setting `postcheck_urls` (Cache > Alerts > *Pages to check*, up to `MAX_EXTRA` = 5 paths or own-host addresses, cleaned by `SLC_Postcheck::clean_urls()` when saved) is added to the home page and the `slc_postcheck_urls` filter in `probe()`; `judge( $res, $label )` names the page in its messages. (3) `class-slc-cache.php` (2,166 lines) and `class-slc-optimizer.php` (2,142 lines) are now thin classes that `use` traits in `includes/cache/` (`SLC_Cache_Net`, `_Keys`, `_Roles`, `_Freshness`, `_Files`, `_Maintenance`) and `includes/optimizer/` (`SLC_Optimizer_Assets`, `_Media`, `_Hints`, `_Embeds`). The methods were moved without any change (same names, visibility and code); constants and static properties stay in the class, because traits cannot hold constants before PHP 8.2.
- **1.40.1** - Safety net hardening (`SLC_Guard`). `client_id()` hashes the network address only (`network()`: IPv4 as is, IPv6 as its /64 block), no User-Agent. `handle_report()`: an `asset` report counts only when `SLC_MIN_DIR/<file>` is really missing. Automatic steps expire: hourly `expire_due()` (hooked to `slc_expire`, priority 40) clears `auto` entries whose `at` is older than `AUTO_DAYS` (7; filter `slc_guard_auto_days`), rebuilds the page (max 20 per run) and logs an `expired` event. Site-wide budget of `MAX_AUTO_PER_HOUR` (3; filter `slc_guard_max_auto_per_hour`, transient `slc_guard_budget`): beyond it `act()` only sets an alert. Unchanged limit: `error` reports cannot be verified on the server.
- **1.40.0** - Member copies (`SLC_Cache`): `request_role_key()` now returns `role` or `role~<10-hex fingerprint>` when settings `cache_member_split` (user meta keys, one per line) or the `slc_member_key_parts( array(), WP_User )` filter give a level; unreadable level -> `false` (no cached copy). `member_page_problem()` also checks `first_name`, `last_name`, `nickname`, `user_nicename` (whole words, >= 3 characters), HTML-escaped forms, values of user meta keys in `cache_member_block` (>= 3 characters, plus `number_format` forms), then filter `slc_member_page_problem( '', $html, WP_User )` (return a reason string to skip). Saving settings already clears the pages, so old role copies are dropped. Unchanged limit: values that are neither on the page text nor in a user field are not found.
- **1.37.0** - Old copy when the site has an error (`SLC_Stale`, new `includes/class-slc-stale.php` and `includes/dropin/db-error.php`; settings `stale_on_error`, `stale_max_days`, `stale_db_dropin`; constant `SLC_STALE_DIR`; see the section above). Hooks: `SLC_Cache::store()` -> `keep()`, `maybe_serve()` -> `arm()`, `housekeeping()` -> `prune()`, `SLC_Page_Exclude::save_box()` -> `forget_url()`; `sync()` runs on settings save, activation and update; `teardown()` on deactivation; `uninstall.php` removes Speedlane's own `db-error.php`. Debug report line *Old copy on errors*.
- **1.36.0** - Cache size cap (`SLC_Cache::enforce_size_cap()`, `cap_bytes()`, `cap_used()`, `cap_reached()`; setting `cache_max_mb`, Cache tab > Disk space, `0` = no limit, off by default). The limit counts the pages folder: `index*.html` pages plus their `.gz`/`.br` copies (minified files, fonts and hosted scripts are not counted). Over the limit, pages are deleted oldest first by modified time (a page with its copies together; copies without a page first) until the folder is at 80% of the limit. Run by the hourly `slc_expire` job after `expire()`, and by the single event `slc_enforce_cap`, which `store()` schedules 30 s after a page is saved (at most one check per 5 minutes, transient `slc_cap_check`) and the settings save schedules 20 s after the limit is switched on or lowered (also on import). `SLC_Preload::run_batch()` returns 0 and keeps its queue while `cap_reached()` (90% of the limit). The result is remembered in option `slc_cap_last` (time, pages, bytes) for the Dashboard, which shows a new *Cache size* box (pages + compressed copies + minified files, file count, percent of the limit). `wp speedlane stats` prints the limit. CDN, Cloudflare and proxy copies are not purged by this cleanup. `slc_enforce_cap` is cleared on deactivation and uninstall.
- **1.35.0** - Unload unused Elementor assets (`SLC_ElAssets`, new `includes/class-slc-elassets.php`; settings `el_assets` off by default and `el_assets_keep`, File optimization tab; per-page feature key `elassets`). `SLC_Optimizer::process()` calls `SLC_ElAssets::apply( $html )` first, before unused CSS. It removes whole `<link rel=stylesheet>` / `<script src>` tags whose address is in the `elementor` / `elementor-pro` plugin folder, `assets/lib/font-awesome/`, `assets/lib/eicons/`, `assets/lib/swiper/` (and `assets/css/conditionals/e-swiper*`) or is `assets/lib/animations/animations(.min).css|js`, when `SLC_ElAssets::needed( $markup )` finds no sign of use in the page markup (tags, attributes, `<template>`, `<textarea>` and non-JavaScript script blocks; inline CSS and inline scripts are ignored because Elementor's config prints "swiper" and "animation" on every page). Font Awesome: a `fa-x` name. eicons: `eicon-` or a dialog marker. Swiper: `swiper`, `carousel`, Slides or Reviews widgets, or a dialog marker. Animations: `elementor-invisible`, an `animated` class, or a non-empty animation value in `data-settings`, or a dialog marker. Dialog markers (lightbox, popup, form, search form, nav menu, menu cart, WooCommerce, login) keep eicons, Swiper and animations; load-more / loop grid / loop carousel markers keep everything. Not an Elementor page, or no candidate file: the HTML is returned unchanged. The keep list takes a kind name or part of a file address. If unused CSS results were made before this was switched on, they must be generated again (a result whose style file is gone is not used).
- **1.34.0** - Back/forward cache (bfcache) check (`SLC_Bfcache`, new `includes/class-slc-bfcache.php`). Read-only: `analyze( $html, $headers, $scripts )` returns the findings for one page: `Cache-Control: no-store`, an `unload` listener in inline code or `onunload=` attributes, and in this site's own script files (those under wp-content and wp-includes, also behind the CDN host and `data-slc-src` of delayed scripts; at most `MAX_FILES` files of `MAX_BYTES` each, hosts elsewhere skipped, `..` refused). `has_unload()` matches `addEventListener('unload')`, `onunload =` (not `= null`), jQuery `.on/.bind/.one('unload')` and `.unload(function`; `beforeunload` and `pagehide` are fine. `status()` reads the saved home page copy and keeps the result in the `slc_bfcache` transient (6 h, dropped when the copy's mtime or size changes; removed on uninstall). `check()` is a Dashboard row in the `SLC_Admin::checks()` format whose fifth value `true` means advice only: `SLC_Health::compute()` and `SLC_Admin::health()` skip it (no notice, e-mail or header pill). `SLC_Debug::check_url()` adds a *Back/forward cache* row from the second request (`probe( $url, $n, $bf )` returns `_bfcache`).\n- **1.33.0** - Separate phone cache (`cache_mobile`, `cache_mobile_agents`; Cache tab > Phones; off by default). Phone visitors get `index<-https><.q-..><.r-role>.mobile.html` (`SLC_Cache::MOBILE_SUFFIX`, `is_mobile_request()`, `mobile_patterns()`, `is_mobile_file()`); the same word list drives PHP and the web server (`SLC_Htaccess::mobile_patterns()` sets `SLC_DEV` in .htaccess and `$slc_dev` in the Nginx block; the file name only gains the device part while the option is on, so with it off the rules are byte-for-byte the old ones). The words are plain text (letters, digits, `_ - . / space`); the internal names `SpeedlanePreload-Mobile` and `SpeedlaneRefresh-Mobile` always count, which is how preload, `refresh_file()` and gentle clearing build the phone copy. `Vary: User-Agent` is sent while the option is on. Critical CSS: `<key>.css` stays the merged result; with the option on the generator also posts `css_desktop` and `css_mobile`, saved as `<key>.desktop.css` and `<key>.mobile.css` (both or neither; index entry gets `split`, `dbytes`, `mbytes`), read by `SLC_Critical::request_file()` with the merged file as fallback. The phone frame loads `?slc_cc=..&slc_dev=mobile`, which sets a phone user agent for that one request. Cloudflare: `cache_key_by_device()` adds `cache_key.custom_key.user.device_type` to the cache rule, `check_cache_rule()` compares it, and `purge_urls()` sends each URL once per device type with the `CF-Device-Type` header (batches a third as large). `file_for_url( $url, $with_query, $mobile )`. Unused-CSS removal stays merged (a rule used on either size is kept).
- **1.32.0** - Settings export / import for moving a setup between sites (class `SLC_Transfer`, replaces `SLC_Admin::handle_import/handle_export/parse_import`): export file with a `_speedlane` header (format 2, version, site, date) named after the site; site-specific settings left out of the export by default and not ticked on import; import in two steps (check, then apply the ticked settings, with a snapshot first and `SLC_Quick::after_change()` after); `SLC_Settings::normalize()`; WP-CLI `settings-export` / `settings-import` (`--dry-run`, `--with-site`); uninstall removes leftover `slc_import_*` transients. Actions `slc_export`, `slc_import` (step 1), `slc_import_apply`, `slc_import_cancel`.
- **1.31.0** - Reverse-proxy purge (`SLC_Proxy`, CDN tab): on `slc_url_deleted`, `slc_prefix_deleted` and `slc_pages_cleared` send `PURGE` to the proxy (setting `proxy_purge_url`, or the site address when empty) with the site's Host header. One page: `PURGE /path/`; archive pages, a path, or everything (also above 50 pages in one request): `PURGE /.*` style patterns with `X-Purge-Method: regex` (Proxy Cache Purge / Varnish VCL convention). Sent after the response (`shutdown`, after `fastcgi_finish_request`). Filters: `slc_proxy_purge_request` (change url/args or return false), `slc_proxy_timeout`. Newest result in option `slc_proxy_last`, shown under the settings and as a health error when it failed within 6 hours.
- **1.30.2** - Settings snapshots (Tools): automatic copy of the settings after each plugin update (taken first in `SLC_Plugin::maybe_upgrade()`), before Import and Reset, and before a restore; manual *Save a snapshot now*; restore with a list of differing settings. Option `slc_snapshots` (newest 5, filter `slc_snapshot_max`, identical consecutive snapshots are skipped, credentials excluded). Class `SLC_Snapshots`.
- **1.30.1** - Failed file operations on cache files (delete, rename, write, create folder) are no longer silent: written to the debug log (event `file`) and shown as a health error "Cache files" (option `slc_file_errors`, written at most once a minute, expires after 6 hours without a failure). Methods: `SLC_Cache::fs_unlink()`, `fs_rename()`, `fs_fail()`, `fs_errors()`.
- **1.30.0** - Admin bar: new *This page* lines (saved copy and its age, last and average build time, your own first-byte time). New setting *Server-Timing* (off by default): adds `Server-Timing: slc;desc="HIT (php)|MISS|NOT CACHED";dur=<ms>` to pages served or built by PHP; visible in browser dev tools under Network > Timing. Copies sent directly by Apache/Nginx have no PHP, so they only carry `X-Speedlane-Cache: HIT`.
- **1.29.2** - Admin screens split into templates (`includes/views`, `includes/data`); no inline colours any more. Output is identical apart from `style=""` attributes becoming CSS classes.
- **1.29.1** - Contrast fix: text that vanished (or turned dark) on hover, focus or click on the dark admin screens is readable again.
- **1.29.0** - Quick setup card (Basic / Recommended / Advanced, with undo) and a Simple / Advanced view switch (see above).
- **1.28.3** - Tools tab: the *Command line* card now has a step-by-step guide, the full command list, examples and a cron line.
- **1.28.2** - Admin: Overview stat tiles are roomier (style only).
- **1.28.1** - Admin: setting descriptions and "More detail" text use the full card width (style only).
- **1.28.0** - Different lifespan for some pages (see above): rules like `home = 1h` and `/blog/* = 7d` set a page's own lifespan; other pages keep the general one.
- **1.25.0** - *Remove unused CSS*: second mode of the browser-based generator, per-stylesheet parts put back in place at cache time, automatic invalidation, per-page *Turn off*, built-in and custom safelist. Critical CSS tab renamed *Critical & unused CSS*.
- **1.24.1** - *Clear cache for this page* button in the editor's Speedlane Cache box (AJAX, no reload, unsaved edits are kept). The admin-bar item *Clear this page* and the *Clear cache* row action in the Posts/Pages lists already existed.
- **1.24.0** - *Shrink very large uploads*: new JPEG/PNG uploads above a maximum size (default 2560 px) are scaled down in place (GD or Imagick), optional JPEG re-save at a set quality; a result is only kept when smaller. Saved space shown on the Images tab. Both options off by default.
- **1.23.0** - *Object cache* tile on the Dashboard and *Clear all* now flushes a running object cache (option, on by default); *Clear all* added to the Dashboard actions and the admin bar. *Hosted analytics and pixel scripts* (Google Analytics, Meta Pixel) with scheduled refresh and *Refresh now*. Plain-English hints under each address in the per-URL statistics. New settings, new tests.
- **1.20.2** - WebP/AVIF: when a closer `.htaccess` hides the main rules, *Test serving* adds the image rules to `wp-content/uploads/.htaccess` (marked block, removed again if it does not help or on deactivation). Plain-language setting descriptions.
- **1.20.1** - fixes: regex after if/for/while in the JS minifier, WP-CLI `--url` renamed to `--page` (WP-CLI swallowed `--url`), comments from WP-CLI/imports/REST now purge the post.
- **1.20.0** - six new Extras toggles (XML-RPC, self-pingbacks, REST links, comment reply script, global styles, revision limit), WooCommerce cart fragments toggle, and a "Last purge" line in the admin bar. New tests.
- **1.19.0** - *Optimizer safety* (see above): one-click "turn this optimization off for this page" in the admin bar, and an automatic fallback that turns off Minify and combine or Defer and delay JavaScript for one page when a merged file fails or visitors hit script errors, then puts everything back if the errors do not come from Speedlane. New settings, Dashboard card, `wp speedlane guard`, new tests.
- **1.18.0** - *Instant navigation* (Speculation Rules, see above), *Lazy rendering of sections* (`content-visibility:auto`) and *Remove version numbers from CSS and JS links*; all three off by default. Fix: purge by prefix `/` now clears all pages. New tests.
- **1.17.0** - *Staggered purge* (Cache tab > Purge, off by default; see *Staggered purge*) and stampede-protection fixes: a refresh request is never answered with the old copy, visitors of a page that cannot be saved do not queue behind each other, and the lock folder cleanup leaves locks that are in use alone. New tests (some run real concurrent PHP processes).
- **1.16.0** - Deploy tooling (see *Deploy hooks*): REST endpoints with a secret token to purge, refresh, preload and read the status; `wp speedlane refresh`, `preload --status`, `clear --prefix/--tag`, `cloudflare-rule`, `api-token`. Cloudflare: a managed *Cache Everything* rule, purge by prefix and by tag. New tests.
- **1.15.0** - Web servers: LiteSpeed is recognised (the `.htaccess` rules are used, with an extra header match) and Nginx gets generated rules with a copy button and a test (Settings -> Nginx rules). Nothing is written to `.htaccess` on Nginx. New tests.
- **1.14.0** - Smarter preload (see *Preload order and server load*): most-visited-first ordering from the per-URL statistics, a load-average check with growing waits, a pause between pages and a setting for the batch size. New settings, new tests.
- **1.13.0** - Per-URL statistics (see above): PHP hits, misses, hit rate and build times per cached page on the Dashboard and in `wp speedlane url-stats`. New setting, new tests.
- **1.12.0** - Pre-compressed copies: a `.html.gz` (and `.html.br` with the PHP Brotli extension) is saved beside each cached page and sent as is with `Content-Encoding` by Apache and by the PHP fallback (see above). New setting, Overview figure, status check, CLI and debug-report lines. The `.htaccess` block changes and is rewritten on update. New tests.
- **1.11.0** - Admin bar: **Refresh this page** deletes the cached copy of the page you are looking at and builds it again right away (see above). Admin-bar actions on the front end (Clear this page, Refresh this page) now show a short message on the page. New tests for rebuilding a page.
- **1.10.1** - Security and maintenance release. `X-Forwarded-Proto` is only believed from private addresses or when you trust the proxy (new setting *Trust the proxy HTTPS header*; the Apache rule follows the same rule), so a visitor can no longer make an http page be stored as the https copy. Requests to your own site (preload, refresh, `.htaccess` check, debug tests) now check the SSL certificate and only fall back to unchecked for 24 hours after a certificate failure; `SLC_SSL_VERIFY` constant and `slc_ssl_verify` / `slc_ssl_fallback` filters. Translation support: text domain loaded, `languages/speedlane-cache.pot`, settings screens, notices, admin bar and page meta box wrapped for translation. The Overview no longer counts every cached file on each load (figures kept 5 to 30 minutes, cleared by every purge). WordPress-format `readme.txt`, cleaner release zip (`.distignore`). New tests (proxy header, certificate fallback, stats).
- **1.10.0** - Serve expired pages while refreshing (stale-while-revalidate): an expired page keeps being served while a fresh copy is built in the background. Cached copies for logged-in roles (e.g. `subscriber`, `customer`), one copy per role. Compatibility presets (WooCommerce, Easy Digital Downloads, WPML, Polylang, marketing parameters). Automated tests (`tests/`, run with `phpunit`). The `.htaccess` block changes (new refresh condition) and is rewritten automatically on update.
- **1.9.0** - New setting *Cache these URL parameters* (Settings -> Cache): pages whose query string holds a listed parameter, such as `?lang=fr`, get their own cached copy per value. Optional value allow-list (`lang=en,fr,de`).
- **1.8.0** - Minify HTML option; "Clear cache" link under each post and page in the admin lists.
- **1.7.0** - CDN URL rewrite (HTML, srcset, inline CSS/JSON and minified CSS), CDN exclude list, preconnect hint, per-page CDN switch.
- **1.6.0** - Cloudflare purge: automatic purge of changed URLs / everything, test connection, manual purge, wp-config constants, WP-CLI command.
- **1.5.2** - "Always clear these pages": a list of extra URLs cleared and re-warmed whenever content changes.
- **1.5.1** - Safe mode (one switch turns every optimization off, page cache stays on). Admin bar menu now also has "Start preload" and the safe mode switch. Settings screen is full width, and its CSS file is versioned by modification time so browsers load the new one after an update.
- **1.5.0** - Redesigned admin screens (no changes to caching behaviour or settings). Sidebar navigation grouped by purpose, a status header, an Overview that shows how visitors are being served and lists only the checks that need attention, toggle switches, short help text with a "More detail" toggle, dependent options dimmed while their parent is off, a "Test after enabling" tag on risky options, a save bar that warns about unsaved changes, and a responsive layout. Files: `assets/slc-admin.css`, `assets/slc-admin.js`.
- **1.4.5** - Per-page "Turn off for this page" switches (lazy load, minify/combine, defer/delay JS, critical CSS, YouTube/Vimeo facade) in the meta box and Elementor Page Settings; `?noslc` debug bypass (also turns off Extras and the WooCommerce trim, adds an `X-Speedlane-Cache: BYPASS` header); more automatic purges: Elementor templates and global kit, ACF options pages, WPCode snippets, block-theme templates (new filter `slc_purge_all_post_types`); the per-page "Don't cache" switch now also works on the WooCommerce shop page. New option: don't preload videos and audio. Quick-add keyword packs for Delay JavaScript.
- **1.4.4** - New option (off by default): YouTube / Vimeo facade. Videos show a thumbnail and play button and load the real player on click. Thumbnail lookups are cached in transients (`slc_vt_*`, removed on uninstall).
- **1.4.3** - New options (all off by default): font-display swap for Google Fonts and @font-face rules (icon fonts excluded), add missing image width/height, preload links on hover.
- **1.4.2** - Browser caching: images, fonts and video now really get 1 year and CSS/JS 1 month (a single 30-day `Cache-Control` rule used to override the `Expires` values for everything); files in `cache/speedlane/min` and the font files in `cache/speedlane/fonts` get `immutable`. After a post is saved, the archives that list it (posts page, post type archive, terms, author) are re-warmed too, not just the post and the home page; saving a term warms its archive and the home page. Preload queue only accepts cacheable URLs of this site. New option: lazy load CSS background images.
- **1.4.1** - Page expiry safety net (overdue-job detection, self-healing schedule, expiry run from a normal request when WP-Cron is late, Dashboard/Debug "Page expiry" status, README guide for a system cron). Pages are only cached for this site's own hostnames (new *Extra hostnames* setting, `slc_allowed_hosts` filter), so the cache folder can no longer be filled with made-up hostnames. Tracking parameters (`utm_*`, `fbclid`, ...) are now served by Apache instead of PHP. Debug report redaction also hides the www twin and extra hostnames.
- **1.4.0** - WebP / AVIF image conversion (media library, background conversion of new uploads, bulk converter, WP-CLI `wp speedlane images`), served by Apache through `.htaccess`. New "Images" tab.
- **1.3.1** - Preconnect and DNS-prefetch hints (manual lists + automatic detection).
- **1.3.0** - Critical CSS: per-page generation from the admin (desktop + phone), inlined in the cached page, other CSS loaded without blocking. New "Critical CSS" tab.
- **1.2.0** - Real JavaScript minifier (tokenizer based, template literals supported). New "Combine CSS" and "Combine JavaScript" options with an exclude list. Merged files are stored in the `min` folder.
- **1.1.0** - Per-page "Don't cache" (meta box + Elementor switch + list column), WooCommerce tab, Database cleanup tab, settings export as file / import from file / reset.
- **1.0.3** - Separate "Clear pages" / "Clear minified files" (automatic purges now keep minified files), stampede lock, sitemap preload, "Check this URL" in the Debug tab.
- **1.0.2** - New Debug tab: report, self-test, debug log and export.
- **1.0.1** - Removed the "Separate mobile cache" option (all devices now share one cached copy). On update the .htaccess block is rewritten and the cache cleared automatically.

## Working on the admin screens

The admin UI is dark, so colours must come from the variables at the top of `assets/slc-admin.css`.

- Screens live in `includes/views/*.php` and the settings lists in `includes/data/*.php`. `SLC_Admin::view( 'name', $vars )` loads a view; views run inside `SLC_Admin`, so private helpers such as `self::card_open()` work.
- Do not write `style="..."` colours, hex values or `element.style.color` in PHP or JS. Add a class to the stylesheet (utility classes such as `slc-w-260`, `slc-mt-12`, `slc-ico is-ok` already exist) and toggle it.
- Check before a release: `php tools/check-admin-styles.php` (exit code 1 if a colour slipped in).
