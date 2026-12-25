=== Speedlane Cache ===
Contributors: imagint
Tags: cache, page cache, performance, speed, elementor
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.80.39
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Makes your site load faster: saves ready-made copies of your pages, shrinks files and loads images only when needed. Works with Elementor.

== Description ==

Speedlane Cache makes your website faster for your visitors. Normally WordPress builds every page from scratch each time someone opens it. Speedlane saves a ready-made copy of each page and hands that out instead, so pages open in a fraction of the time. It also trims the files that make your site heavy. You do not need to know any code: the defaults are safe, and every setting is explained on its own screen.

**Do not use it together with WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache or similar plugins.** They do the same job and will get in each other’s way.

**What it does for you**

* **Saves your pages** so visitors get them instantly, and clears them automatically when you edit something.
* **Prepares pages in advance** (including the pages in your sitemap), so the first visitor does not have to wait.
* **Keeps showing the old page while a new one is made**, so nobody waits when a page expires.
* **Sends smaller files** to visitors: compressed pages, smaller CSS, JavaScript and HTML.
* **Loads things only when needed**: images, videos, backgrounds and sections further down the page wait until the visitor scrolls close.
* **Puts scripts last**: analytics and chat widgets wait until the visitor does something, so the page appears first.
* **Shows the top of the page first** with critical CSS, and avoids pages jumping around while they load.
* **Makes your images lighter** by creating smaller WebP and AVIF copies.
* **Hosts Google Fonts on your own site**, and lets you use a CDN or Cloudflare (with automatic clearing).
* **Opens the next page almost instantly** in Chrome and Edge by loading it just before the visitor clicks.
* **Works with shops and member sites**: presets for WooCommerce, Easy Digital Downloads, WPML and Polylang, an option to save pages for logged-in members, and separate copies for options such as ?lang=fr.
* **Protects you from mistakes**: Safe mode pauses every speed-up in one click, and a safety net warns you when an optimization breaks a page (it can also switch it off for that page, if you turn that on).
* **Tidies up**: cleans old data out of your database and removes WordPress extras that most sites never use.
* **For developers**: WP-CLI commands and a debug report you can send to support.

Short version for the technical: saves pages as static HTML that Apache serves without loading PHP (a PHP fallback covers servers where the `.htaccess` rules cannot be used), with pre-compressed gzip and Brotli copies, stale-while-revalidate, per-role caching, minify and combine, delay and defer JavaScript, critical CSS, lazy loading, WebP and AVIF, Cloudflare purge and CDN URL rewrite.

== Installation ==

1. Deactivate and delete any other cache plugin.
2. Upload the plugin and activate it. Try it on a staging site first.
3. Open Settings -> Speedlane Cache and check the Status table on the Overview tab.
4. Make sure Settings -> Permalinks is not "Plain".
5. Check it works: `curl -sI https://your-site/ | grep -i x-speedlane` (run twice: first MISS, then HIT).

== Frequently Asked Questions ==

= Does it work on Nginx or LiteSpeed? =

Yes. LiteSpeed reads `.htaccess`, so the same rules are used (not yet tested on a real LiteSpeed server). On Nginx, open Settings -> Speedlane Cache -> Nginx rules: it shows the rules for your site with a copy button and a test. Until they are added, the PHP fallback serves the saved pages.

= Is multisite supported? =

Not yet. The plugin stays inactive on multisite.

= My site is behind Cloudflare or a load balancer and https pages are not served from cache =

Turn on Settings -> Cache -> Trust the proxy HTTPS header.

= Something broke after turning on an optimization =

Use Safe mode (one click, all optimizations off), or add `?noslc` to a URL to see the page without Speedlane.

== Changelog ==

= 1.80.39 =
* Fixed: the first screen is called Overview everywhere. Some notices, e-mails and help texts still said Dashboard.
* Test > How it works: the reading time of the script is now right (about an hour and a half), its note matches the 21 parts, and "Your first 10 minutes" is its own section at the top of the Simple view.

= 1.80.38 =
* Test > How it works: each part of the script ends with a "Where to change it" table (screen, section, exact name, starting value), and part 2 explains how to find a setting.

= 1.80.37 =
* Test > How it works: the map of the screens is now part 2 of the script.

= 1.80.36 =
* Test > How it works: the parts of the script are in a new order so the story flows. The content is unchanged.

= 1.80.35 =
* Test > How it works: easier for beginners, with a café table in part 1, a "Your first 10 minutes" list and "In plain words" notes in the harder parts.

= 1.80.34 =
* Test > How it works redesigned: full-width text, fold-out parts with a contents grid, numbered steps, tables with header rows and highlighted "Why" boxes.

= 1.80.33 =
* Test > How it works: new part 20 in "Explain Speedlane out loud", "What it cannot do, and being careful with other plugins". It lists the limits (one site only, only visitors who are browsing, no view inside other pages, only changes WordPress reports, normal pages only, Nginx by hand, server-dependent features, small minifier, CSS needs an administrator's browser, WP-Cron, partial statistics, no object cache included, some screens English only) and a table of 13 kinds of plugin to be careful with (other caches, security plugins and .htaccess, membership, forms and security codes, WooCommerce, language plugins, popups and sliders, analytics and chat, script order, image plugins, other page builders, imports, proxies), each with what can go wrong and what to do, plus a careful step-by-step way to switch features on. The closing sentence is now part 21.

= 1.80.32 =
* Test > How it works: the thin and medium parts of "Explain Speedlane out loud" now have the missing detail. Part 2 lists the settings on every screen with their starting values. Part 6 has a table of which edit clears which pages, with a worked example for a new post. Part 7 has the preload numbers (200 pages, 5 per batch, 500 ms pause, 80 percent busy, 300 sitemap pages). Part 8 names every optimizer setting and exclude list per screen. Part 9 says what each picture, font and hint setting changes. Part 10 shows what the .htaccess block looks like and how to read it. Part 11 has step-by-step Cloudflare setup. Part 12 walks through the safety net with an example. Part 13 lists the checks the Test tab runs, by group. Part 14 explains each database clean-up item and the Extras switches. Part 15 explains every wp speedlane command and its options. Fix: part 6 said that feeds are cleared with a post; feeds are never cached, so the word is removed.

= 1.80.31 =
* Test > How it works: the full script now answers the practical questions too. Part 5 ("How and where it is stored") has a real folder tree, an explanation of every file name, a table of when each file is created and removed, how to look at the folder yourself, how big it can grow, and what is safe to delete by hand. New part 17 is a step-by-step method for finding the cause of any problem, part 18 lists about 40 problems with their cause and what to do (pages and content, storage and disk, a speed-up that broke something, logged-in users and shops, servers, Cloudflare and other plugins, updates and settings changes), and part 19 answers common questions. Part 16 now says exactly what activating, updating, deactivating and deleting do.

= 1.80.30 =
* Test > How it works: "Explain Speedlane out loud" is now the full script, about twenty minutes to read aloud, in 18 parts: the idea, a map of the screens, a visit step by step (every HIT / MISS / STALE result), which pages are saved and which never are, how and where things are stored, how pages are kept correct (edits, expiry, stale-while-refreshing, size limit, buttons, updates), preload and fresh security codes, how the optimizer works, pictures and fonts, the server rules, Cloudflare and CDN, safety, the Test tab, extras and clean-up, the command line, install and removal, common questions and a one-sentence summary. Most parts end with a "Why" line. Also corrected: the script no longer mentions a secret purge web address, which this version does not have.

= 1.80.29 =
* Test > How it works: the "Explain Speedlane out loud (a script)" section is shorter and fuller. The ten parts are combined into seven. Most parts now end with a "Why" line, and a new part, "How and where it is stored", says that saved pages are plain files (not database rows), which folders hold what, that the settings are the only important thing in the database, and why files were chosen.

= 1.80.28 =
* Test > How it works: a new plain-words section, "Explain Speedlane out loud (a script)". Ten short parts you can read aloud in about five minutes (why sites are slow, what Speedlane does, HIT and MISS, who gets a saved page, how it stays correct, the optional extras, other services, safety, the Test tab and a one-sentence closing), plus a fold with extra lines for technical listeners. It is searchable and shows in the Simple view too.

= 1.80.27 =
* Test > How it works: the search box now shows live results in a dropdown, like the settings search. Each result shows its title, where it is (section and heading) and the matching line; arrow keys and Enter work, Esc clears. Picking a result opens any folded code around it, scrolls to it and flashes it, so the guide is no longer cut down while you type.
* Fixed: the settings search showed the text "\u{203A}" instead of an arrow in results from the Advanced settings folds.

= 1.80.26 =
* Test > How it works: a search box at the top. Type a word or a question (for example "logged-in", "mobile", "cookie" or "is a saved page for one user") and the guide shrinks to the matching rows, steps and paragraphs, opening folded code when it matches. It ignores little words, treats a plural like its singular, and if no section has all your words it shows the sections that have some of them. Also new: "Is a saved page for everyone, or just one person?" in the 60-second section, and "Shared copy", "Variant" and "Member role" in the glossary.

= 1.80.25 =
* Test > How it works: a plain-words layer on top of the technical guide. New "Speedlane in 60 seconds" (an everyday example, a five-step picture of what happens on a visit, what keeps saved pages correct, and what to do if something goes wrong), "What to turn on first, and how risky each feature is" (20 features with a Low / Medium / Higher mark and what to do if one misbehaves) and a plain glossary ("Words you will see"). The Start here card now explains what Speedlane does before it explains the tests. The Simple view shows only the plain sections and the symptom table; the Advanced view shows them first and then every technical section.

= 1.80.24 =
* Test tab redesign: a summary on top (status, one mark per test, filters and the main buttons), three tabs (Feature tests, Other checks, How it works), the single-result checks as a tidy grid of small boxes with their "How it is tested" folded away, and the long explanations moved out of the way into the How it works tab. The tab you were on is remembered after pressing a button.

= 1.80.23 =
* Test tab, “Speedlane in detail”: more explanation. How each part works inside (pages and cache, CSS and JavaScript and Elementor, media and images and fonts), what you see and what to do (13 common problems), a safe step-by-step setup order, and what your hosting needs.

= 1.80.22 =
* Test tab: new “Speedlane in detail” box answering who, what, when, where, how and why, one question at a time (who gets saved pages and who does the work, what is saved and never saved, when pages are built, cleared, refreshed and checked, where every file and setting lives, how a page is judged and served, how the site is protected, and what each part is for).

= 1.80.21 =
* More plain-English explanation: longer help for 7 short settings (sitemap limit, defer exclude, skip drawing, WebP/AVIF quality, convert new uploads, emojis), a description on the Cloudflare Status, Database Clean now, Dashboard Checks and Actions and Test Page cache boxes, help for the database schedule switch, and a legend on the Test tab that says what Passed, Check, Failed, Skipped, Not run and Unsure mean.

= 1.80.20 =
* Test tab: added how it works under each question in the simple guide.

= 1.80.19 =
* Test tab: added the step-by-step logic to the simple guide.

= 1.80.18 =
* Test tab: added questions about how long pages are saved.

= 1.80.17 =
* Test tab: added more questions and answers to the simple guide.

= 1.80.16 =
* Test tab: added "The whole plugin in simple words".

= 1.80.15 =
* Test tab: added how Speedlane tells pages and visitors apart.

= 1.80.14 =
* Test tab: added what happens for logged-in users and administrators, with the reasons.

= 1.80.13 =
* "When is the cache refreshed?" now explains which pages count as related.

= 1.80.12 =
* Test tab: redesigned the top of the "How Speedlane works" card.

= 1.80.11 =
* Test tab: added "What Speedlane does not cache" and "When is the cache refreshed?".

= 1.80.10 =
* Test tab: "Separate copies" is explained with examples.

= 1.80.9 =
* Test tab: added a folded "For technical users" section.

= 1.80.8 =
* Test tab: tidier layout for the "How Speedlane works" card.

= 1.80.7 =
* Test tab: added folded "More detail" sections (page flow, the six steps, where files are).

= 1.80.6 =
* Test tab: added five common questions, folded until clicked.

= 1.80.5 =
* Test tab: added a simple explanation of Cloudflare.

= 1.80.4 =
* Test tab: the "How Speedlane works" card now explains where things are saved and how to check a page yourself.

= 1.80.3 =
* Security: saved pages for logged-in roles can no longer be downloaded by visitors who are not logged in. Updating clears the cache. Nginx sites: copy the rules from "Nginx rules" again.

= 1.80.2 =
* Fix: the main image check no longer mistakes the hero background preload for the main image.

= 1.80.1 =
* Test tab: checks for the hero background preload, fresh security codes and the page asset manager.

= 1.80.0 =
* New (off by default): preload the background picture of the first Elementor section, per screen size.
* New (off by default): security codes (nonces) on saved pages older than 6 hours are replaced with fresh ones.
* New: "Page assets" in the admin bar stops chosen CSS and JavaScript files from loading on a page or a section.

= 1.79.1 =
* Fix: ticked checkboxes are now filled with the accent colour, so they are easy to tell apart from empty ones.

= 1.79.0 =
* New (off by default): "Generate CSS automatically". Critical and unused CSS are redone after changes, and every few days, while an administrator has wp-admin open.
* The hidden frame used to generate CSS is now sandboxed.

= 1.78.0 =
* Test tab: new "Clear, rebuild, then test" button. It deletes all saved pages and minified files at once (even with gentle clearing on), rebuilds the home page and your "Pages to check", then runs all tests, so no test reads a stale copy.

= 1.77.0 =
* Fewer settings shown by default. The Simple view (the start view on new installs) now also trims the Images, Extras and WooCommerce pages to their main switches, and hides settings that do nothing on your site, such as the Elementor ones on a site without Elementor. All settings are kept and still saved; choose Advanced to see everything. A setting you changed from its default always stays visible.
* The WooCommerce page is no longer in the menu on a site without WooCommerce (in both views). It returns when WooCommerce is active or when one of its settings was changed before.
* New unit test checks that the Simple view lists only real settings that are on that page.

= 1.76.7 =
* Images: when WebP or AVIF is switched on but the server cannot write it, the Images tab and the Test tab now say why: Imagick missing, Imagick without the format, Imagick that can read it but not write it, GD without WebP or AVIF, or a PHP older than 8.1 for AVIF. Before they only said "not supported".

= 1.76.6 =
* Images: AVIF is only offered when the server can really write it. Some ImageMagick builds list AVIF but can only read it, so every conversion failed while the settings said it was supported.
* Uninstall: also removes the saved self-test result of the fast path, and the temporary guard-budget, trial and image-capability entries.

= 1.76.5 =
* **Unused CSS: one update no longer throws away a page's whole result.** When a stylesheet gets a new version, only that one loads in full; the others keep using the saved result, in the same order. A file edited without a new version is now noticed too. All @keyframes rules are kept. Generate your pages again once: results made before this change cannot detect such edits and may lack some animations. Developers can turn partial use off with the `slc_unused_partial` filter.
* Dashboard: shows how many pages have an out-of-date unused CSS result, and how many of each page's stylesheets still use it.
* Test tab: the Unused CSS check lists those pages; new Test stand-ins check for developers.
* More automated tests: which pages a change clears, what is sent to Cloudflare, the WooCommerce extras and unusual HTML.

= 1.76.4 =
* Dashboard: warns when an unused CSS result is out of date and needs generating again.
* Test tab: new Script order check for scripts that run before something they need.

= 1.76.3 =
* Defer JavaScript: a script that another immediately loading script depends on is no longer deferred (fixes "wp is not defined" errors).

= 1.76.2 =
* The check after updates and settings changes now notices an uncaught PHP error printed in a page, even with a long stack trace.

= 1.76.1 =
* Test tab: fixed wrong failures in the proxy header, social widgets and automatic switch-off tests.

= 1.76.0 =
* **Safer .htaccess updates.** The file is now replaced in one step (a temporary file is written, checked and renamed over the real one), so the web server can never read a half-written .htaccess. Only one request at a time may change it, the permissions of the existing file are kept, a symbolic link stays a link, and a file that cannot be read is left alone instead of being treated as empty (which would have wiped your own rules). If the safety check rolls the change back and the old file cannot be restored, the message now says so and points to .htaccess.slc-backup. The uploads-folder .htaccess works the same way.
* **Safer cache writes.** A failed write (full disk, quota) no longer leaves an unfinished temporary file behind. Minified, combined, font and local-font files are now written the same all-or-nothing way (they are reused and cached by browsers for a year, so a half-written one would have stayed). An empty page is never saved. When two visitors build the same page at once, a compressed copy of the older page can no longer end up next to the newer one. If the optimizer throws, or returns something that is not a whole page, the untouched page is saved instead; an error while saving no longer loses the page.
* **Leftover temporary files** older than an hour are deleted by the hourly job (they were only ever removed when pages expired, and never when the lifespan was 0).
* **Automated tests.** The tests/ folder now exists (190 tests: cache keys and query variants, purge, .htaccess generation and writing, stale files, cache-write safety including a simulated full disk, optimizer exceptions). Run `composer install` then `composer test`. They need no WordPress.

= 1.75.0 =
* Test tab: 23 new tests for features that were only half tested or not tested at all. **Caching:** excluded browsers and bots, pages really expiring (general lifespan and each lifespan rule, run with the real hourly expiry job on made-up pages), cache lock (five visitors at once on a cold page), preload after a purge (queue, prepare, first visitor gets a HIT; own button), trusted proxy header and extra host names. **Images and page extras:** AVIF creation, automatic conversion of new uploads (own button), JPEG recompress, the Social widgets delay pack, self-pingback removal, the mixed-content skip list. **WooCommerce:** purge on price, stock number and stock status changes (own button), cart-refresh and blog trimming. **Cloudflare and server:** cache tags, edge TTL and rule (compared with the zone, read only), object cache flush (own button). **Safety and tools:** Guard automatic switch-off, Post-check judging and revert wiring, the wp-admin health notice, URL statistics, settings export and import, snapshots, presets, database optimize (own button). Tests that touch content or the database run only from their own button and each has its own confirm text. Nothing changes your settings, and every temporary item is removed again.

= 1.74.0 =
* Test tab: three new tests for the Purge settings. **Always-purge URLs** visits the listed pages, publishes a temporary post and checks that their saved copies were cleared (runs from its own button, like the purge test). **Detect changes made outside WordPress** checks that a changed version, an added plugin and a removed plugin are all reported, that the hourly and admin checks are registered, and that the saved fingerprint matches the site, without clearing the cache. **Staggered purge** checks the rebuild job, looks for a run that stopped moving, rebuilds the home page in place and checks the next visit is a HIT. A new "Purge and refresh" group holds them with the purge test and the sitemap test.

= 1.73.1 =
* Test tab: the All features list is now grouped (Core caching, Page speed, Images and media and so on) and each test is one line. Click a line to see the proof. Filter by Failed, To check, Passed or Skipped, and expand or collapse all groups. Run all tests moved to the top.

= 1.73.0 =
* Test tab: **Try it anyway**. A feature that is switched off can now be tried without turning it on. The home page is requested once with a secret one-time token, the feature is treated as on for that one request only, and the same test reads the answer. The page is never read from or saved to the cache, no setting is saved and visitors never see it. Each row that is off gets a button, and there is one button to try them all. The result is shown as a separate *Trial run* block under the row (the normal Skipped result stays), is included in *Copy results*, and disappears when the feature is switched on for real. Works for the features that only change the page HTML: Minify HTML, Delay and Defer JavaScript, lazy load iframes, video and audio, sections and backgrounds, YouTube / Vimeo and Maps facades, link prefetch, DNS prefetch and Speculation Rules.

= 1.72.0 =
* Test tab: six new page-optimization checks, each on the live home page. **Minify HTML** (no comments or extra whitespace left, page still complete), **Lazy load iframes**, **Lazy load video and audio** (preload set, autoplay and skip words left alone), **Lazy render page sections** (the right sections marked, the first ones and excluded ones not, the style present), **Link prefetch** (the hover script is in the page, its left-out pages match your settings, it steps aside correctly for Speculation Rules) and **DNS prefetch** (every listed service has a dns-prefetch or preconnect link). Each has a Run this test button, a Fix it link and its evidence. No setting is changed and the cache is not cleared.

= 1.71.0 =
* Test tab: new **Cache variations** check. It asks for the home page the way each kind of visitor does and confirms each one gets the right saved copy: a phone and a computer get separate copies (when the phone copy is on, each answer is compared with its own file), a signed-in member gets the role copy while a visitor never does (one real member of a listed role is signed in for one hour and the session is removed again), an ignored parameter such as ?utm_source uses the ordinary copy, a listed parameter such as ?lang=fr gets a file of its own, and a parameter on no list is never saved. Parts whose feature is off are left out and say so. No setting is changed and the cache is not cleared; files made for made-up parameter values are deleted again.

= 1.70.0 =
* Test tab: three new checks (safety net, check after updates, alert e-mails). They send no e-mail and change no setting.

= 1.69.0 =
* Test tab: seven new cleanup checks (database cleanup, revision limit, Heartbeat, emojis, embeds, XML-RPC, block CSS). They change nothing.

= 1.68.0 =
* Test tab: two new checks, Cache size limit and Image resizing. Both work only on temporary files.

= 1.67.4 =
* Test tab: tidier result column with a compact "Last runs" line, rows aligned at the top.

= 1.67.3 =
* Fix: the All / Converted / Not converted yet filters on the Images tab sit in one row.

= 1.67.2 =
* Fix: the Test tab explanations use the full width.

= 1.67.1 =
* Fix: "Good to know" notes use the full width of the card instead of a narrow column.

= 1.67.0 =
* Test tab: new **Safe mode** check. With Safe mode on, it looks in the saved home page for every mark Speedlane leaves (delayed scripts, min and fonts folder files, critical and reduced CSS, lazy background and render styles, facades, the delay loader, the safety-net script, speculation rules, non-blocking stylesheets, CDN addresses) and compares the page with the same page with ?noslc: tag counts, defer / async, lazy images, preload hints, Elementor files, comments and line breaks. Skipped while Safe mode is off. Nothing is changed.

= 1.66.0 =
* Test tab: two new checks. **Critical CSS** confirms the inline `slc-critical-css` style is in the home page, is not empty, matches the saved file (or your fallback) and that stylesheets now load without blocking. **Unused CSS removal** confirms the reduced stylesheets (`data-slc-used`) are in the page, are not empty, match the saved result, and that no full copy is still linked. Each fails with the likely reason (a copy saved before the CSS was generated, or a stylesheet that got a new version number). Nothing is changed.
* New: read-only `SLC_Critical::stored_css()` and `SLC_Unused::stored()`.

= 1.65.0 =
* Test tab: new check **Elementor asset unloading**. It reads the home page with and without Speedlane (?noslc) and confirms that the Elementor files the feature unloaded (Font Awesome, eicons, Swiper, entrance animations) are really not in the HTML. It fails when a file the page does not need is still there (usually a copy saved before the option was switched on), and warns when a file is missing although the page seems to need it or a preload of an unloaded file is left. Files on the keep list, stylesheets marked data-slc-skip and pages with the feature turned off are left out. Nothing is changed.
* New: `SLC_ElAssets::audit()` (read-only) and `SLC_ElAssets::kept()` are public so the test uses the same rules as the feature itself.

= 1.64.0 =
* Test tab: purge round-trip with a temporary post (own button only, not part of "Run all tests").

= 1.63.0 =
* Test tab: font checks (font-display swap, local Google Fonts files, preloaded fonts).

= 1.62.0 =
* Test tab: new checks for the Server-Timing header (against a real MISS and HIT) and for the Speculation Rules JSON.

= 1.61.0 =
* Test tab: five new image checks (width and height, lazy background images, YouTube / Vimeo facade, Google Maps facade, main image not lazy).

= 1.60.0 =
* New test on the Test tab: **Serve expired pages while refreshing**. It sets the saved home page back to just past its lifespan, asks for the page, and checks the expired copy is still handed out (STALE when PHP serves it, or a plain HIT when the web server does) and that it is then rebuilt and the next visit gets a fresh HIT. If the rebuild does not happen, the file time is put back. No setting is changed and nothing is deleted.
* New: `SLC_Cache::forget_refresh_lock()`, so the test can ask for a refresh again within the 2-minute lock.

= 1.59.0 =
* New test on the Test tab: **Defer JavaScript**. The Delay test only counts scripts marked `slc/delay`, so defer was never checked. The new test reads the home page and counts the script files that carry `defer`, `async` or `module` and the ones that still block, and says which of those are on the \"Exclude from defer\" list. It passes when at least one script file has `defer`. It also shows how many scripts Delay JavaScript took instead.

= 1.58.0 =
* New test on the Test tab: **Logged-in bypass**. It asks for the home page twice as a normal visitor (the 2nd answer must be a HIT, so a saved copy is known to exist), then twice with a fake `wordpress_logged_in_` cookie. It passes only when neither cookie request is served from the cache.
* New test on the Test tab: **Mixed-content fixer**. It reads the saved home page from the cache folder and lists every `http://` file address still in it (src, srcset, poster, link files, `url( )`, and this site's own addresses). Addresses the fixer should have changed fail the test; addresses it leaves alone on purpose (skip list, local or IP host, special port) are shown for you to look at.
* Both tests show their evidence, the 5-run history, "Run this test" and "Fix it" like the others, and are part of "Run all tests" and "Copy results". Neither changes a setting or clears the cache.

= 1.57.0 =
* New: every row on the Test tab has a "Run this test" button. It runs that one test, keeps the other results and comes back to the row.
* New: each test keeps its last 5 results. From the second run on, small dots show them (oldest first); hover a dot for the time and the message.
* New: "Copy results" puts every result, its evidence and the last runs on the clipboard as plain text (with the site address, plugin, WordPress and PHP versions) for support. A preview shows exactly what is copied.
* New: a failed test shows a "Fix it" link that jumps to the setting responsible, with a one-line hint. Where there is no setting (folder permissions, scheduled tasks, object cache) only the hint is shown.

= 1.56.1 =
* Changed: "How it was tested" on the Test tab now gives the full logic of every test: the steps in order, when each result (Passed, Check, Failed, Skipped) is given, and what the test does not prove.
* Changed: when the sitemap test finds nothing, it now lists the sitemap addresses it tried and the last error.

= 1.56.0 =
* New: a "Behind the scenes" card on the Test tab explains how the plugin is built (the files, the path of a visitor's request, how pages are saved and kept fresh, how to add a feature) and how the tests work (the steps of every test, what the four results mean, what no test can prove, and a curl command to check by hand).

= 1.55.1 =
* Fix: "Check this URL" now reads a path from the site address. On a site installed in a folder (for example https://example.com/demo), `/about/` checks `/demo/about/` instead of a page outside WordPress. A full address outside the folder gets a clear message. The box shows the real address as its example. Sites on their own domain or subdomain behave as before.

= 1.55.0 =
* New: every test on the Test tab now has a "How it was tested" section: what was asked, what counts as a pass, and the exact answer Speedlane saw on the last run (headers, status codes, timings, file names).
* New: a "How Speedlane works" card at the top of the Test tab explains the plugin in simple words.
* Changed: the other cards on the Test tab (e-mail, page cache, images, Nginx, Cloudflare, site check) say in one line how they are tested.

= 1.54.0 =
* New: "Run all tests" on the Test tab checks the features live and shows pass, check or fail for each.
* New: send a test alert e-mail from the Test tab.

= 1.53.0 =
* New: a Test tab (under Maintenance) that shows the results of all tests in one place, with a button to run each one again.
* Changed: self-test and URL check results are now kept for 30 days instead of 1 hour. The last image serving test is remembered too.

= 1.52.4 =
* Fix: opening the settings page with a list in the message address (for example `?slc_msg[]=x`) no longer causes a fatal error.
* Fix: importing settings now skips a value that does not fit its setting (text in a number field, or a choice the setting does not offer) and counts it as skipped, instead of quietly turning it into 0 or the default.

= 1.52.3 =
* Fix: deactivating the plugin now removes picture conversion jobs that were still waiting.
* Changed: removed repeated lines from the uninstall clean-up.

= 1.52.2 =
* Changed: the admin class was split into smaller files (`includes/admin/`). The code was moved as it was; nothing works differently.

= 1.52.1 =
* Fix: a script that has inline "after" code (added with `wp_add_inline_script`) is no longer deferred or merged, so that code can no longer run before the script it needs. Sliders, forms and add-ons that broke this way work again.
* Fix: rewriting `.htaccess` from the command line (WP-CLI, cron) no longer removes the rules that serve pages without PHP, and activating from the command line now adds them. The web root is remembered from web requests, worked out from the site folder when needed, and existing rules are kept if it is still unknown.

= 1.52.0 =
* Simple view: the Overview's Actions box only appears when something needs fixing, and the top bar says *Save pages ahead of time*.
* Once a setup is in use, Quick setup and Site type shrink to one line with *Change*.
* Settings that depend on a switch are hidden until it is on.

= 1.51.0 =
* Media & fonts: counts, class names, exclude lists and service addresses are now in an *Advanced settings* fold.
* Simple view: the Cache, File optimization and Media & fonts tabs show only the main switches, plus any you have turned on.
* The *Clear pages* button is now called *Clear cache*.

= 1.50.1 =
* Cache tab: Disk space, Preload fine-tuning, Object cache, Always clear and Phones are in the *Advanced settings* fold too. No setting changed.

= 1.50.0 =
* Cache tab: URLs and hostnames, Never cache and Logged-in visitors are now in an *Advanced settings* fold at the bottom. No setting changed.

= 1.49.0 =
* Removed from the Extras tab (rarely useful): version numbers on CSS/JS links, the admin icon font for visitors, jQuery Migrate, hidden header code, REST API links, the comment reply script, global styles and SVG filters, and the editor Heartbeat setting. The post editor now always keeps WordPress's own Heartbeat, so autosave keeps working.
* Kept: Turn off XML-RPC, Stop self-pingbacks and Limit post revisions.

= 1.48.0 =
* Changed: one *Alerts* card and one e-mail switch. *E-mail me when something needs attention* now covers both the new-problem e-mail and the at-once e-mail for a broken page after an update. If you had either switch on, e-mail stays on.
* Changed: Quick setup adapts to your site. On an Elementor site, Recommended also handles Elementor's own files and the reCAPTCHA script. On a WooCommerce shop, every level keeps prices and stock fresh, and even Advanced leaves the settings that can disturb the cart and checkout off.
* Fixed: a help text still mentioned the removed *last saved page on a server error* feature.

= 1.47.0 =
* Removed (rarely used): the e-mail report, the deploy-hook API and token, the last saved copy shown on server errors (and its db-error.php drop-in), hosted Google Analytics / Meta Pixel scripts, hosted profile pictures, the Varnish purge, the back/forward cache check, the compatibility presets and the font Detect tool. Their saved files, options and settings are deleted when the plugin updates. Automatic early font loading stays.
* Kept: Cache-Tag headers, the safety net, the check after an update and settings snapshots.

= 1.46.1 =
* Removed: the PageSpeed Insights report (the PageSpeed tab, the Google API key, scheduled measuring, the printable client report) and the *Real visitors: month by month* card on the Dashboard, which was built on it. Speedlane no longer contacts Google PageSpeed. Saved results are deleted when the plugin updates.
* Changed: the e-mail report keeps working, without its PageSpeed section. Its two settings and the *Send a report now* button moved to the new *E-mail report* tab (Maintenance). The `pagespeed` field of the status address is gone.

= 1.46.0 =
* New: *Undo a settings change that breaks the page* (Cache > Alerts, on by default). About 15 seconds after you save Speedlane settings that can change what visitors get (also Import, Restore, Reset and Quick setup), Speedlane asks for your pages. If they are broken after 3 tries, it puts the settings from before your change back and asks again. Only when the page works again is the change blamed; your own settings are kept under Tools > Snapshots, and you are told on the Dashboard, in the Health list and by e-mail. If the page is still broken with the old settings, your new settings are put back and the problem is reported as usual. Nothing is undone while a check after an update is still open or when the page was already broken before your change.
* New: *Pages to check* box (Cache > Alerts). The home page is always checked; list other pages, such as your shop, one per line (up to 5). The `slc_postcheck_urls` filter still works.
* Changed: the two largest files were split into smaller ones (`includes/cache/` and `includes/optimizer/`). The code was moved as it was; nothing works differently.

= 1.45.0 =
* New: *Caught in this period* in the e-mail report. It says how many updates were followed by a home page check and how many of them found the page broken, how often the safety net turned an optimization off on a page, how often it rebuilt a missing merged file, and how often it only listed a problem, with the newest few events (date and what happened). With no update and no event it says so. The safety net now remembers its last 100 events (it was 30), so a monthly report is not cut short on a busy site.
* New: the deploy-hooks status address (`GET /wp-json/speedlane/v1/status`, same token) is now a reading of the whole site for a monitor. It adds `ok` (false when a health check is in error or the home page was found broken after an update), `health` (the problems, with level and text), `update_check` (on or off, pending, broken, the last result and the last 10 checks), `safety_net` (pages with an automatic step, pages with an alert, the last 10 events) and `pagespeed` (latest score, LCP and the score without Speedlane for each followed page and device). Each part is read on its own: if one fails it is `null` and the rest still arrive. Nothing secret is included.

= 1.44.0 =
* New: *Check the home page after an update* (Cache > Alerts, on by default). The safety net only reacts to visitors' browsers, so after a plugin, theme or WordPress update nothing looked at the home page itself. Now, about a minute after an update or install (also after a change found outside WordPress), your server asks for the home page and checks the answer: no answer, an error status (500 and up, or 404), an empty page, a page cut off before its end, a PHP fatal or parse error printed into the page, or WordPress's \"critical error\" page. The request uses an address that saved pages never answer, so the page is really built, and the last-saved-page-on-error feature does not cover for it. A broken answer is tried again after 1 and 2 more minutes before it is reported, because the site may still be in WordPress's maintenance mode. Answers of 401, 403, 429, or 503 with Retry-After (maintenance mode on purpose) are not reported.
* When the page is broken, Speedlane also asks with Speedlane switched off and tells you whether the optimizations may be the cause. The problem appears in the Safety net card and event list on the Dashboard, in the Alerts notice and Site Health, and in an e-mail sent at once (\"E-mail me at once when the home page is broken after an update\", on by default, at most one an hour, to the alert address). The page is checked again every hour until it works, and the warning then goes away by itself.
* New: \"Check the home page now\" button in the Safety net card, and `wp speedlane postcheck` (exit code 1 when broken). Only the home page is checked; the `slc_postcheck_urls` filter adds more addresses, for example the shop page.

= 1.43.3 =
* New: *Site type* card on the Overview, under Quick setup. Choose the closest kind of site and Speedlane starts from the Recommended setup, then sets what that kind of site needs. *Elementor site*: unloads Elementor icon, slider and animation files on pages that do not use them, loads section backgrounds later, shows Google Maps and videos as a button or picture until clicked, loads reCAPTCHA only when a form is used, removes the block-editor styles and the embed script, hosts Google Fonts, makes WebP copies, speculation rules. *WooCommerce shop*: saved pages renewed every 6 hours, purge on product, stock-status and shop-settings changes, WooCommerce files off non-shop pages, no script deferring, no speculation rules, no lazy rendering, WebP copies, and the cart, checkout, account, wishlist and compare pages plus the woocommerce_cart_hash cookie added to the never-cache lists (Elementor asset unloading is added when Elementor is active). *Blog or news site*: pages kept for a day, defer JavaScript, lazy backgrounds, no embed script, hosted fonts, WebP, speculation rules.
* Never-cache lists are only added to, never replaced. Delay JavaScript, Merge files, Critical and Unused CSS, Cloudflare, the CDN and your own lists are not touched. The card shows which type your settings match, marks the type found on the site, and has "Undo last site type" that puts back exactly the settings it replaced.

= 1.43.2 =
* New: *Real visitors: month by month* card on the Dashboard. The Chrome field figures that Google returns with every PageSpeed measurement (main-content time LCP, reaction to clicks INP, layout jumping CLS) are now kept, one per page, device and day, for up to a year. The card compares the latest figures with those from about a month earlier (14 to 75 days back), with the change in plain colours and one sentence. It starts from the measurements you already have, grows with manual and scheduled measurements, and requests nothing extra from Google. If Google has too few visits for an exact page, the card says the figures cover the whole site. "Delete all results" under PageSpeed also clears this history. Shown in the Simple view only when there are figures.

= 1.43.1 =
* New: *Fix "Not secure" warnings (mixed content)* (Extras > Security and clean-up, off by default). On a page opened over https, leftover http:// addresses of files are changed to https:// when the page is saved: pictures (src, srcset, poster and the lazy-load copies), videos, scripts, style files, and url() in styles. This site's own addresses are changed everywhere on the page, including inside scripts and JSON. Other sites' addresses are changed only where a file is loaded; ordinary links, text and scripts are not touched. Hosts you list, local and test hosts, IP addresses and special ports are skipped. Your content in the database is not changed. Pages are rebuilt when you turn it on.

= 1.43.0 =
* New: *Google Maps: show a button first* (Media & fonts > Lazy loading, off by default). An embedded Google map is replaced by a plain box with a "Click to load the map" button. The map, with its several hundred KB of scripts and pictures from Google, loads only when the visitor clicks, and nothing is sent to Google before that. It works with the Elementor Google Maps widget and the embed code from Google Maps. The map keeps its own attributes, so the size and styling set in Elementor or your theme still apply. Visitors without JavaScript get the normal map. Maps that a plugin draws with the Google Maps JavaScript API are not changed.
* New: *reCAPTCHA and Turnstile: load only when a form is used* (same place, off by default). Many form plugins load the Google reCAPTCHA or Cloudflare Turnstile script on every page. With this on, the script loads only when a form is near the screen or the visitor starts using one, so a page without a form never loads it. Calls that plugins make early (grecaptcha.ready, grecaptcha.execute, grecaptcha.enterprise, turnstile.ready) are held and handed to the real script once it has loaded. Search boxes do not count as forms. A script is left alone if its tag contains an "Exclude from lazy load" word or data-slc-skip.
* New: both can be turned off for one page ("Google Maps button and reCAPTCHA / Turnstile loading" in the page switches and Elementor Page Settings).
* Not covered: scripts that a plugin adds with JavaScript after the page has loaded, and hCaptcha.

= 1.42.0 =
* New: scheduled performance report. Under PageSpeed > Settings choose "E-mail me a report": every week or every month Speedlane sends a short e-mail with the cache hit rate for that period (compared with the last report), the number of page loads and the average build time, the number of saved pages and the space they use, the PageSpeed score of each followed page on phone and desktop with the change since the period began, the main-content time (LCP) and the last scores, and the list of anything that needs attention. The problem alerts under Cache > Alerts are unchanged: they still write only when a new problem appears.
* New: "Send the report to" takes up to five addresses. Empty = the alert address, then the site administrator address.
* New: "Send a report now" button (PageSpeed tab) and `wp speedlane report [--send]` for a copy with the figures so far. They do not move the schedule.
* The figures cover one period, not the time since the statistics began: the totals are stored when a report is sent and subtracted next time. If the statistics were reset in between, the report says so. The report only uses PageSpeed measurements that already exist; it never calls Google. For a weekly trend, switch on "Measure automatically" (needs a free Google API key).
* The report is sent by the hourly job (and by an admin page load when WP-Cron runs rarely). Turning it on starts the counting; the first report arrives one period later. A failed send is tried again after 6 hours, and the PageSpeed tab shows when it fails.

= 1.41.0 =
* New: Cache-Tag headers. Switch on "Send Cache-Tag headers" on the Cloudflare tab and every saved page is sent with tags such as post:12, term:3, type:page, author:1, home and site. Cloudflare can then purge exactly the pages that show a post, category or author, including copies it stored under other addresses.
* New: when a post or term changes (and when you purge a tag through the API, WP-CLI or the purge form), Speedlane also purges that tag at Cloudflare, in addition to the page addresses. It is skipped in the "purge everything" mode.
* New: optional tag prefix, so several sites on one Cloudflare zone never purge each other.
* Changed: while the setting is on, requests that carry a CF-Ray header (they come through Cloudflare) are answered by PHP from the saved page, because Apache and Nginx cannot add a different header per page. The tags are kept as an HTML comment at the end of each saved page. Visitors that do not come through Cloudflare are still served straight from disk.
* New: filters slc_cache_tags and slc_cache_tags_max.

= 1.40.1 =
* Security: the safety net can no longer be tricked by fake visitors. Visitors were told apart by address plus browser name, and anyone can change the browser name on every request, so one person could pose as many visitors and make Speedlane switch off minify and combine on a page. Visitors are now told apart by network address only (for IPv6, the whole /64 block).
* Security: a report that a Speedlane file \"did not load\" now counts only when that file really is missing from the server. Reports about files that exist are ignored.
* Security: a step taken automatically by the safety net now ends by itself after 7 days: the page gets everything back and is built again. A page that is truly broken is switched off again within the hour by real visitors. Each step is listed as \"expired\" in the safety net list.
* New: at most 3 automatic steps per hour for the whole site. Beyond that the problem is only listed on the Overview, with a suggestion. Filters slc_guard_auto_days and slc_guard_max_auto_per_hour change the two numbers.
* Not covered: a script error cannot be checked on the server, so a large number of real, different addresses can still fake reports for one cached page. The effect is limited to slower pages, lasts at most 7 days and is listed on the Overview.

= 1.40.0 =
* Security: pages saved for logged-in members can now keep membership levels apart. New setting "Give each membership level its own saved copy": name a user field (for example membership_level) and members with different values get different copies, so a paid and a free level on the same role no longer see each other's pages. Developers can supply the level with the new slc_member_key_parts filter. If the level cannot be read, that member gets a fresh page.
* Security: a member's page is also kept out of the cache when it shows the member's first name, last name or nickname (whole words only), and names written with HTML escaping (such as O'Brien) are now found.
* New: setting "Never save a page that shows these personal values" for an account balance, points or wallet amount kept in a user field (also matched as money, for example 1,250.50). New slc_member_page_problem filter for custom rules.
* Not covered: a personal value that is not in the page text or in a user field (an order total, a remote balance) can still be saved. Put those pages on the "Never cache these URLs" list.

= 1.39.5 =
* Security: after a certificate error, Speedlane no longer stops checking certificates for every request for 24 hours. It now switches the check off only for this site's own address, only for one hour, and a request to any other address never triggers it.
* Security: the secret that goes with the background refresh of old pages is never sent over an HTTPS connection whose certificate is not being checked. The refresh of old pages is paused for that address until checking is back (visitors still get the page; it is rebuilt on a later visit or preload). Only define( 'SLC_SSL_VERIFY', false ) sends it unchecked, because that is a choice made by the site owner.
* New: a health warning "SSL certificate" appears (Overview and the health e-mail) while a certificate check is switched off, with the error and when it is checked again. The debug report lists the affected hosts.
* Changed: the proxy purge requests follow the same per-address rule. The 1.39.4 and older "unchecked for a day" setting is dropped when you update, so checking starts again at once. New filter slc_ssl_relax_seconds; the slc_ssl_verify and slc_ssl_fallback filters now also receive the address.

= 1.39.4 =
* Fixed: database cleanup no longer runs one huge delete. Revisions, trashed posts, auto-drafts, spam and trashed comments, orphaned meta, expired transients, oEmbed cache and Action Scheduler logs are removed in small groups with a short pause between them, so a large site is not locked or timed out.
* Changed: a cleanup stops after about 20 seconds (30 for scheduled runs). If rows are left, the Database screen says so and you press Clean selected again; scheduled cleanups continue by themselves five minutes later.
* Changed: the Removed numbers now count posts and comments (not their meta rows), matching the Found numbers.
* New: filters slc_dbclean_batch_size, slc_dbclean_pause, slc_dbclean_seconds.

= 1.39.3 =
* Fixed: the API's wrong-token limit now counts each caller separately behind Cloudflare. It reads the visitor address Cloudflare passes on, and only when the request really came from a Cloudflare address, so the header cannot be faked.
* Fixed: the .htaccess.slc-backup file is now deleted when the plugin is deleted (site folder and uploads folder), once the Speedlane rules are gone from the live file.
* Fixed: "Hide domain name, server paths and IP addresses" in the debug report now also hides your IP address and the server's.

= 1.39.2 =
* Changed: the help text of about 55 settings was rewritten in plain words, with the technical detail moved to the end. Nothing about how the plugin works has changed.
* Changed: a few status messages now use everyday words, and three new hover explanations were added (Varnish, REST API, PHP-FPM).

= 1.39.1 =
* Fixed: the logo at the top of the Speedlane screens is now a drawn lightning bolt instead of an emoji, so it looks the same on every computer and browser.
* Changed: the statistic tiles on the Overview show five per row (three on narrower screens, two on phones).

= 1.39.0 =
* New: a short welcome card on the Overview offers the Recommended settings with one click (or "Not now"). It shows once per person.
* Changed: Simple view of the Overview is now short: status, Quick setup, Clear cache and Save pages ahead of time. Statistics, route diagram, command-line check and other extras are in Advanced view.
* Changed: in Simple view the status line uses plain words instead of server terms.

= 1.38.2 =
* Security: the cache folder now blocks PHP and other scripts from running inside it (existing sites are upgraded automatically).
* Security: the safety check before deleting cache folders is stricter (exact folder match, no "..").
* Performance: pages served by the PHP fallback answer "304 Not Modified" to returning visitors, so no page body is sent again.
* Performance: Google Fonts downloads have a time and size limit.

= 1.38.1 =
* Changed: descriptions on the Speedlane screens now use the full width of the card instead of stopping part way across.

= 1.38.0 =
* New: *Calm Console* admin design. The Speedlane screens are now light by default, with a white sidebar, rounded cards and larger numbers on the Overview. The dark *Midnight* look is still there: add `add_filter( 'slc_admin_theme', function () { return 'midnight'; } );` to switch back.

= 1.37.0 =
* New: *Show the last saved page when the site has an error* (Cache > Page cache, on by default). If WordPress, a plugin or the database breaks and a page would show a 500, 502, 503 or 504 error or a PHP fatal error (“critical error”), a visitor who is not logged in gets the last good saved copy of that page, with a normal status 200, instead. It only applies to pages Speedlane has saved before, never to logged-in visitors, carts, checkout or addresses on the never-cache list, and it respects maintenance mode (a 503 with a Retry-After header, Elementor maintenance mode).
* The last good copy is the page file under a second name (a hard link, so no extra disk space) and survives *Clear all*, expiry and a purge. *How old a last saved page may be (days)* limits its use (default 7, 0 = no limit). A page that is unpublished, deleted or switched to *Don't cache* loses its old copy.
* *Also when the database is down* (on by default): WordPress cannot reach the database before any plugin loads, so Speedlane puts a small `db-error.php` in wp-content for that case. An existing `db-error.php` that is not Speedlane's is never replaced. Removed when the setting is turned off or the plugin is deactivated or deleted.
* The Debug report shows when an old copy last replaced an error. Not covered: the web server or PHP-FPM itself being down (use a CDN “always online” feature for that).

= 1.36.0 =
* New: *Largest size of saved pages (MB)* (Cache > Disk space, off by default). A site with very many pages, or many `?lang=` copies, can fill the disk with saved pages. Enter a limit and Speedlane deletes the oldest saved pages when the pages folder goes over it, down to about 80% of the limit. It is checked every hour and shortly after a page is saved (at most every 5 minutes), and a new or lower limit is applied within a minute. Preload pauses when the folder is 90% full, so it does not refill what was just cleared.
* New: the Dashboard has a *Cache size* box with the total size, the number of files and how full the limit is, and says what the last cleanup removed. `wp speedlane stats` shows the limit too.

= 1.35.0 =
* New: *Unload Elementor files a page does not use* (File optimization > Elementor assets, off by default). Elementor can load Font Awesome, its icon font (eicons), the Swiper slider code and the animation styles on pages that never show an icon, slider or animated element. Speedlane reads each page when it is saved and leaves those files out when the page gives no sign of needing them. Only Elementor's own files are touched, never files from your theme or other plugins.
* Anything that a script builds later (lightbox, popups, forms, search, menus, carousels, load-more grids) keeps the files it may need. When in doubt a file stays.
* *Turn off for this page* has a new switch for it (page editor, Elementor Page Settings, admin bar), and *Always keep these Elementor files* keeps a kind of file (fontawesome, eicons, swiper, animations) or one file on every page.

= 1.34.0 =
* New: *Back/forward cache* check on the Dashboard. When a visitor presses Back or Forward, browsers can bring the page back instantly, but only if nothing stops them. Speedlane reads the saved copy of your home page and the script files of your own site that it loads, and tells you if one of them listens for the old "unload" event (the usual cause), naming the plugin or theme. The "Cache-Control: no-store" header is reported by *Why is this URL (not) cached?* on the Debug tab, which now also shows a *Back/forward cache* line for any page you check.
* This is advice only: it never changes a page, never raises the warning notice or an e-mail, and does not turn the header status to "warning". Scripts hosted on other sites (analytics, chat) cannot be read and are not checked.

= 1.33.0 =
* New: *Keep a separate saved copy for phones* (Cache > Phones, off by default). For sites that send different page code to phones and to computers (Elementor's \"hide on mobile\" settings, a phone-only menu, a theme that checks the device on the server), one shared copy let the first visitor decide what everyone got. With this on, phones get their own saved copy and everyone else another. A visitor counts as a phone when the browser name contains a word from the *Browsers that count as phones* list (the same list is used by the web server rules, so Apache, Nginx and PHP always agree).
* New: Critical CSS is made for each device. With the phone copy on, *Generate* saves one file for the desktop size and one for the phone size, and a phone only gets the phone one. The phone frame asks the site to build the page as a phone would get it. Pages made before you turned the option on show *not split by device yet*; *Generate missing* redoes them, and until then they use the combined file.
* New: preload, background refresh, gentle clearing and the page check all know about the phone copy. Purging a page removes both copies.
* New: with the Cloudflare cache rule, Cloudflare now keeps its copies per device type too, and a purge by address names every device type. Press *Update rule* on the Cloudflare screen after turning the option on.
* The phone copy doubles the saved pages and the preload work. Leave it off when your pages are the same on every device and only the CSS changes the look.

= 1.32.0 =
* New: *Export / import settings* made for moving a setup from one site to the next. *Download settings (.json)* on the Tools screen saves everything on one file named after the site and the day. Importing it on another site is now two steps: *Check the file* shows a list of every setting that would change (here now, in the file), grouped by screen, with a tick box for each and *Tick all / none* per group, and only the ticked ones are saved. A snapshot of the current settings is saved first, and the cache is cleared afterwards.
* New: settings that only fit one site (CDN and proxy address, Cloudflare zone and email, deploy-hook switch, PageSpeed pages, sitemap addresses, extra domains, "always refresh" pages, early-loaded font files, alert email address) are left out of the file unless you tick *Also include this site's own addresses and accounts*, and are never ticked on import. Credentials are still never exported or imported.
* New: WP-CLI for the same thing: `wp speedlane settings-export > client.json` and `wp speedlane settings-import client.json` (add `--dry-run` to only list the changes, `--with-site` to also apply the site's own settings).
* Files exported by older versions can still be imported.

= 1.31.0 =
* New: purge a Varnish (or similar) cache in front of your site. Some hosts keep their own copy of your pages in front of WordPress, so a cleared page could still be served old. Turn on *Purge the proxy cache (Varnish)* in the CDN screen and Speedlane sends a PURGE request whenever it clears pages: one for each changed page, one for a whole path, and one for everything when the whole cache is cleared. A test button and a status line show whether the proxy accepted it, and a failure shows as a warning on the Dashboard.

= 1.30.2 =
* New: *Settings snapshots* on the Tools screen. Speedlane now saves a copy of your settings automatically every time the plugin is updated, and before an import or a reset, and you can put any of the last 5 back with one click (a restore saves your current settings first, so it can be undone). Each snapshot shows which settings differ from now. *Save a snapshot now* makes one by hand. Credentials such as a Cloudflare token are not part of a snapshot.

= 1.30.1 =
* Fixed: when Speedlane could not delete, rename or write a saved page (almost always a folder permission problem) it said nothing and the old page kept being served. It now shows an error on the Dashboard and in the admin notice ("Cache files"), saying what failed and why, and writes each failure to the Debug log while debug logging is on. The warning goes away by itself after 6 hours without a failure.

= 1.30.0 =
* New: see at a glance whether a page is cached and how fast it was. The Speedlane menu in the admin bar now has a "This page" section on every page of your site: whether a saved copy exists and how old it is, how long the last build took (and the average), and how fast your own visit was.
* New setting *Show cache status and speed in the browser (Server-Timing)*, off by default. It adds a "slc" note to pages that PHP builds or serves, with HIT or MISS and the milliseconds it took. Open the browser's developer tools, Network, click the page, Timing. Administrators also see why a page was not saved.

= 1.29.2 =
* Behind the scenes only, no change to how the pages look or work: the settings screens are now built from separate template files (includes/views and includes/data) instead of one 2,900-line file, and every colour is set in the stylesheet instead of inside the page code. This is what makes text vanish on the dark screens, so it should not come back.
* The "Delete" links and the red error messages in the Critical CSS, Unused CSS and Images tabs now use the theme's red from the stylesheet.

= 1.29.1 =
* Fixed text that was hard or impossible to read on the dark Speedlane screens: headings, "Not now" / "Show skipped tips" links, buttons, drop-down lists and links that turned dark blue when hovered or clicked, greyed-out buttons, and the dark red "Delete" links.

= 1.29.0 =
* New settings search at the top of every Speedlane page. It looks through all settings on every tab, understands everyday words (type "photos", "compress", "email" or "gdpr"), and takes you straight to the setting and highlights it. Press / to start typing from anywhere.
* New "Next step" card on the Overview. It looks at what is switched on and suggests the next safe thing to do (for example image compression), with a button that opens the right setting. "Not now" skips a tip, and skipped tips can be brought back.
* Friendlier for beginners: the Overview tiles have a small "?" that explains them in plain words, and the Critical CSS and Unused CSS tiles are greyed out ("Off") instead of showing a meaningless 0 while their feature is off. "PHP fallback" is now called "Slower but safe route" everywhere visitors of the admin see it, and technical words (minified, preload, purge, CDN, WebP, .htaccess and more) show a short explanation on hover or keyboard focus.
* New *Quick setup* card on the Overview: choose *Basic* (safest), *Recommended* or *Advanced* and one click sets a sensible group of settings and clears the cache. The card shows which level your settings match, and *Undo last Quick setup* brings your earlier settings back. It only changes the settings it lists; Critical CSS, Unused CSS, Merge files, Delay JavaScript, Cloudflare, the CDN and the never-cache lists are left alone.
* New *Simple / Advanced* switch at the top of the menu. Simple hides the technical sections (CDN, Cloudflare, Critical & unused CSS, Deploy hooks, Debug) and the two empty CSS tiles on the Overview; Advanced shows everything. It is chosen per administrator. New installs start in Simple; sites that already used the plugin start in Advanced, so nothing disappears for them. A hidden section still opens from a link or bookmark.

= 1.28.3 =
* Tools tab, *Command line*: now explains step by step where and how to run the WP-CLI commands (terminal, WordPress folder, checking WP-CLI, common errors), lists every command with its options, gives examples and a ready-to-paste cron job line with your own folder path.

= 1.28.2 =
* Admin: the Overview stat tiles have more room (wider tiles, more padding and spacing, so figures and notes no longer wrap in a cramped column). Style only (assets/slc-admin.css).

= 1.28.1 =
* Admin: the description text under each setting (and the "More detail" text) now uses the full width of the card instead of a narrow column. Style only (assets/slc-admin.css).

= 1.28.0 =
* New *Different lifespan for some pages* (Cache tab, next to the general lifespan): give pages their own lifespan with one rule per line, for example `home = 1h` (front page, 1 hour), `/blog/* = 7d` (everything under /blog/, 7 days) or `/about/$ = 0` (that one page never expires by age). The address matches the beginning like the never-cache list, `*` is a wildcard, a closing `$` means exactly that address, and `home` means the front page. The first matching line wins; pages that match no line keep the general lifespan. Works for pages handed out by the web server and by PHP, and with *Show the old page while a new one is prepared*. Old pages are checked once an hour. The URL test in the Debug tab shows which rule applies to a page.

= 1.27.0 =
* New *PageSpeed report* tab (Speed): measure your pages with Google PageSpeed Insights, phone and desktop, and keep every result. Measure once *without Speedlane* (the page is measured with `?noslc`) to get the “before”, then with it on. The tab shows before and now side by side (score, First Contentful Paint, Largest Contentful Paint, Total Blocking Time, layout shift, Speed Index, server response time, page weight), the change, and a trend chart per page and device.
* *Client report*: a clean, printable page (print or save as PDF) with the same figures, the trend and a plain-words list of what Speedlane is doing on the site.
* Optional automatic measuring every week or month for up to 10 pages, one measurement per minute through WP-Cron. A free Google API key is recommended (without one Google allows very few requests); it is stored like the Cloudflare token and never exported. Results can be deleted one by one or all at once.
* Only pages of your own site are measured, and Google only receives the page address.

= 1.26.0 =
* New *Cache size* card on the Overview: how much disk space Speedlane uses in total and for each kind of file (saved pages, minified files, critical and unused CSS, local fonts, hosted scripts, profile pictures), the free space on the disk, the hit rate and average build time (from the per-URL statistics), and the age of the oldest saved page. The same figures are on the WordPress Dashboard (widget with a *Clear pages* button) and as one line in the admin-bar menu.
* New *Pick the fonts to load early for me* (Media & fonts tab): the page's own style rules are read and the one or two web fonts used for body text and headings get a preload tag, next to the fonts you list yourself. Icon fonts and non-Latin slices are skipped. Off by default.
* New *Find the fonts* tool (Media & fonts tab): reads any page of your site, lists its fonts, and adds the ones you tick to *Load these fonts early*.
* New *Host profile pictures on your own site* (Media & fonts tab): Gravatar pictures (and other services you list) are saved in the cache folder and pages point at the copy. A picture that cannot be saved keeps its original address; copies are renewed weekly and removed when unused for a month. Only https pictures that really are JPEG, PNG, GIF or WebP are kept. Off by default.

= 1.25.0 =
* New *Remove unused CSS* (Critical & unused CSS tab): each page gets only the style rules it can use. It is made in your own browser, like critical CSS: every page is opened in a hidden frame (logged out, desktop and phone size, scrolled to the bottom) and each style file is cut down to what the page uses. Every style file stays exactly where it was, so the order of the styles never changes. Popups, sliders, lightboxes, cookie banners, form messages and WooCommerce notices are always kept, and so is any style whose class or ID appears anywhere in the page. Extra list: *Always keep these styles (unused CSS)*. Off by default.
* Safety: only pages you generated are changed; a result is not used when any style file of the page has a new version, and it is deleted when the page is saved or the theme, menus or plugins change. *Remove unused CSS* is also a *Turn off for this page* switch (page editor, Elementor Page Settings, admin bar). Pages that use it do not also use critical CSS.
* The Critical CSS tab is now called *Critical & unused CSS*. Safe mode pauses the new option too.

= 1.24.1 =
* New *Clear cache for this page* button in the editor (Speedlane Cache box, right-hand side) for published pages and posts. It works without reloading the page, so unsaved changes are kept.

= 1.24.0 =
* New *Shrink very large uploads* (Images tab): a new JPEG or PNG bigger than a maximum size (2560 px by default) is scaled down before WordPress makes its sizes, so the huge original is not kept. Works with GD alone. JPEGs can also be saved again at a set quality (*Save new JPEGs at a lower quality*, 82 by default). A changed file is only kept when it is smaller; mirrored and CMYK photos, animated PNGs and images in the skip list are left alone. The Images tab shows how much space was saved. Both switches are off by default.

= 1.23.0 =
* New Object cache tile on the Dashboard: shows whether Redis, Memcached, APCu or another object cache is running. The Clear all button (now on the Dashboard and in the admin bar) also flushes it. Setting: Cache tab > Object cache, on by default. Automatic clears never flush it.
* New Hosted analytics and pixel scripts (File optimization tab): load Google Analytics (gtag.js, analytics.js) and the Meta Pixel from your own site. Copies are downloaded again daily, weekly or monthly (or with Refresh now); a failed download keeps the old copy. Scripts held back by a cookie banner are left alone. Both switches are off by default.
* Per-URL statistics now show a plain-English line under each address, for example "Takes about 2.1 s to build. 12 visitors waited for it." and "No critical CSS generated for this page".

= 1.22.0 =
* Update detection: when a plugin, the theme or WordPress changes version outside the WordPress updater (FTP, cPanel, git, a host that updates for you), the cached pages are cleared once. New setting *Notice updates made outside WordPress* (on by default). Updates made from WordPress already cleared the cache; the Overview now says which plugin, theme or core update caused the last purge.
* Health alerts: the Dashboard checks are re-run every hour and shown as an admin notice (hide for 7 days), in Tools > Site Health, and optionally by e-mail when a new problem appears (off by default, at most one a day). The safety net and a very large autoload size are part of the checks. New settings in Cache > Alerts. WP-CLI: `wp speedlane health [--send]`.
* Database: new read-only *Autoloaded options* card with the total size and the 20 biggest options (and a guess of which plugin owns each). WP-CLI: `wp speedlane autoload`.

= 1.20.2 =
* Fixed: WebP/AVIF images were not served when another `.htaccess` file below the main one (WordPress in a subfolder, a security plugin) hid the Speedlane rules, because Apache does not merge rewrite rules between folders. *Test serving* (and the check that runs after *Convert images* finishes) now notices this, adds the same image rules to `wp-content/uploads/.htaccess`, tests again and takes them out if they did not help. Only Speedlane's own marked block is ever changed in that file, it follows the WebP/AVIF settings, and it is removed when the plugin is deactivated. The *Serving rules* row shows when the extra block is in place.
* Plain-language rewrite of every setting description, the settings tab intros and the readme.

= 1.20.1 =
* Fixed: the JavaScript minifier mistook a regular expression that follows the ")" of if/for/while/with for a division and stripped the spaces inside it. It now reads it as a regex.
* Fixed: "--url" on "wp speedlane clear", "refresh" and "cloudflare" never reached the plugin, because WP-CLI keeps --url for choosing the site, so "clear --url=..." cleared every page. The option is now --page (comma separated lists work as before).
* Fixed: comments added by WP-CLI, imports or the REST API now clear the post's cached page the same way front-end comments do.

= 1.20.0 =
* New Extras toggles (all off by default): Disable XML-RPC, Disable self-pingbacks, Remove REST API links from <head>, Remove the comment reply script, Remove global styles and SVG filters (classic themes only), and Limit post revisions (a number; 0 keeps the WordPress default).
* WooCommerce: new setting *Turn off cart fragments outside the shop* removes only the cart fragments script on pages that are not shop, product, cart, checkout or account pages. Filter `slc_woo_trim_fragments`.
* "Last purge" line in the admin bar menu (exact date and time on hover), and the exact time under *Last purge* on the Overview.

= 1.19.1 =
* Admin redesign: new dark look for all Speedlane screens. Flat sections, stat tiles on the Overview, clearer status and buttons. Style only (assets/slc-admin.css); no setting or behaviour changes.

= 1.19.0 =
* Optimizer safety: admin-bar "turn this optimization off for this page" (one click, per page) and an automatic fallback. Pages with minify, combine, defer or delay carry a tiny script that reports a failed merged file or script errors to your own site; when enough visitors report the same problem, Minify and combine or Defer and delay JavaScript is turned off for that page only, and everything is put back if the errors do not come from Speedlane. Dashboard card, new settings (File optimization > Safety net), `wp speedlane guard`.

= 1.18.0 =
* Instant navigation (Speculation Rules): new setting *Instant navigation* (Settings -> Media & fonts -> Connection hints, off by default). Chromium browsers prefetch (or prerender) the next page just before a visitor opens it. Never used for logged-in visitors; links with a query string, wp-admin, login and logout, the WooCommerce cart / checkout / account pages, the *Never cache these URLs* list and a new exclude list are skipped. When it is on, *Preload links on hover* only runs in browsers without Speculation Rules support. Filter `slc_speculation_rules`.
* Lazy rendering of sections: new setting *Lazy rendering of sections* (Media & fonts -> Lazy loading, off by default). Sections below the first screen get CSS `content-visibility: auto`, so the browser skips their layout and painting until they are near the viewport. Skip-first-N, placeholder height, section classes and an exclude list (sticky sections skipped by default). Included in the per-page *Lazy load* switch.
* Remove version numbers: new Extras setting *Remove version numbers from CSS and JS links* (off by default) removes `?ver=` from local stylesheet and script URLs. Admin, customizer and the Elementor editor are skipped; a keep list protects the uploads folder (Elementor page CSS) and Speedlane's own cache folder.
* Fix: a purge by prefix `/` (REST `prefix=/`, deploy hooks) now clears all pages instead of being ignored.
* Tests: new tests for all three features; the test stubs gained `delete_option()`, `is_admin()`, `site_url()`, `content_url()` and `remove_query_arg()`.

= 1.17.0 =
* New setting *Staggered purge* (Cache tab > Purge, off by default) for busy sites. A full clear (menu, widget, theme or Elementor template changes, and the *Clear cached pages* button) no longer deletes every saved page at once. Visitors keep getting the old copy while each page is rebuilt in place in the background, a few at a time, following the preload batch size, pause and server-load settings, busiest pages first when the preload order is *Most visited first*. A page that cannot be rebuilt is removed; Cloudflare is purged when the last page is done. *Clear all* and *Clear minified files* still delete at once, because pages point at the minified files.
* Stampede protection fixes. Speedlane's own refresh request (deploy hooks, `wp speedlane refresh`) was answered with the old copy while the page was still fresh, so refreshing a fresh page did nothing and counted as failed. Visitors of a page that cannot be saved (for example it sets a cookie) no longer queue behind each other: the first one marks the page, the others build at once instead of waiting up to 3 seconds. The lock folder is cleaned without removing a lock that is in use. New tests, including tests that run real concurrent requests.

= 1.16.0 =
* Deploy hooks: REST endpoints (purge, refresh, preload, status) protected by a secret token, switched off by default. Purge by URL, by path prefix or by tag; refresh rebuilds cached pages in place so nobody gets a cold page. New WP-CLI: `refresh`, `preload --status`, `clear --prefix --tag`, `cloudflare-rule`, `api-token`.
* Cloudflare: a managed Cache Everything rule (created, updated and removed from the plugin, other rules untouched), purge by prefix and by Cache-Tag. New tests.

= 1.15.0 =
* Nginx and LiteSpeed. The web server is detected. LiteSpeed uses the `.htaccess` rules (and the `HIT` header is matched under both variable names). Nginx gets generated rules: *Nginx rules* page with the server block to paste (serve saved pages, optional compression, browser caching and WebP/AVIF), a copy button and a test; nothing is written to `.htaccess` on Nginx. The Overview, Dashboard and Debug report name the server and show whether the fast path is confirmed. New tests.

= 1.14.0 =
* Smarter preload. New *Preload order*: recently modified pages first (as before) or the most visited pages first, ranked from the per-URL statistics. Preload now follows the server: before each page it compares the load average (`sys_getloadavg()`) with a share of the CPU cores and waits when the server is busy (30 s, then 60 s ... up to 5 minutes, the queue is kept), and it pauses between pages. New settings *Pages per batch*, *Pause between pages* and *Wait when the server is busy*. `wp speedlane preload` follows the same rules (`--ignore-load` skips the wait). The Debug report shows the preload order and the current load. New tests.

= 1.13.0 =
* Per-URL statistics on the Dashboard: for every cached page, how often PHP served it, how many visitors had to wait for it to be built (misses), the hit rate of PHP-handled requests and the average, slowest and last build time. New setting *Per-URL statistics* (on by default), WP-CLI command `wp speedlane url-stats`. Pages that Apache serves straight from disk never start PHP, so they are not counted. New tests.

= 1.12.0 =
* Pre-compressed copies: a `.html.gz` (and `.html.br` when PHP has the Brotli extension) is saved next to each cached page and sent unchanged with `Content-Encoding` by Apache and the PHP fallback. New setting *Pre-compressed copies* (on by default). The `.htaccess` block changes and is rewritten automatically on update.

= 1.11.0 =
* Admin bar: Refresh this page deletes the cached copy of the page you are looking at and builds it again right away. Admin-bar actions on the front end now show a short message on the page.

= 1.10.1 =
* Security and maintenance release. `X-Forwarded-Proto` is only believed from private addresses or when you trust the proxy (new setting *Trust the proxy HTTPS header*; the Apache rule follows the same rule), so a visitor can no longer make an http page be stored as the https copy. Requests to your own site (preload, refresh, `.htaccess` check, debug tests) now check the SSL certificate and only fall back to unchecked for 24 hours after a certificate failure; `SLC_SSL_VERIFY` constant and `slc_ssl_verify` / `slc_ssl_fallback` filters. Translation support: text domain loaded, `languages/speedlane-cache.pot`, settings screens, notices, admin bar and page meta box wrapped for translation. The Overview no longer counts every cached file on each load (figures kept 5 to 30 minutes, cleared by every purge). WordPress-format `readme.txt`, cleaner release zip (`.distignore`). New tests (proxy header, certificate fallback, stats).

= 1.10.0 =
* Serve expired pages while refreshing (stale-while-revalidate): an expired page keeps being served while a fresh copy is built in the background. Cached copies for logged-in roles (e.g. `subscriber`, `customer`), one copy per role. Compatibility presets (WooCommerce, Easy Digital Downloads, WPML, Polylang, marketing parameters). Automated tests (`tests/`, run with `phpunit`). The `.htaccess` block changes (new refresh condition) and is rewritten automatically on update.

= 1.9.0 =
* New setting *Cache these URL parameters* (Settings -> Cache): pages whose query string holds a listed parameter, such as `?lang=fr`, get their own cached copy per value. Optional value allow-list (`lang=en,fr,de`).

= 1.8.0 =
* Minify HTML option; "Clear cache" link under each post and page in the admin lists.

= 1.7.0 =
* CDN URL rewrite (HTML, srcset, inline CSS/JSON and minified CSS), CDN exclude list, preconnect hint, per-page CDN switch.

= 1.6.0 =
* Cloudflare purge: automatic purge of changed URLs / everything, test connection, manual purge, wp-config constants, WP-CLI command.

= 1.5.2 =
* "Always clear these pages": a list of extra URLs cleared and re-warmed whenever content changes.

= 1.5.1 =
* Safe mode (one switch turns every optimization off, page cache stays on). Admin bar menu now also has "Start preload" and the safe mode switch. Settings screen is full width, and its CSS file is versioned by modification time so browsers load the new one after an update.

