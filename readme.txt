=== Transleti Translator – Multilingual & Automatic Translation ===
Contributors: transleti, grupobouso
Tags: translation, multilingual, translatepress, polylang, wpml
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.9.54
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Translate WordPress into 49 languages — free manual mode, or unlimited automatic translation with a flat-rate API and a 14-day money-back guarantee.

== Description ==

**The plugin is 100% free and GPL.** You can run a fully multilingual WordPress site with manual translations, hreflang sitemap, language switcher and slug translation without ever paying anything or connecting to an external service.

If you also want automatic translation across every language at once, connect the optional Transleti API — flat-rate, unlimited words and languages, backed by a **14-day money-back guarantee**. **The API is optional**: the manual workflow keeps working forever, even if you never subscribe.

Transleti Translator handles posts, pages, custom post types, WooCommerce products, menus, slugs, SEO meta, and theme strings. A built-in visual editor lets you click on any text in the rendered page and refine its translation in a side-by-side panel — useful both for polishing automatic translations and for translating everything by hand.

= Two ways to use it =

* **Manual mode (free, forever)** — edit each translation directly in the WordPress post editor or via the visual front-end editor. No API key, no subscription, no external connection required. Includes the language switcher, hreflang sitemap, slug translation and 49+ pre-defined language slots.
* **Automatic mode (optional Transleti API)** — connect an API key and the plugin fans out translations to every target language in parallel. Flat-rate, unlimited words, with a 14-day money-back guarantee. If you decide to stop, the plugin keeps working in manual mode. Manual edits on top of automatic translations are preserved on re-translation.

= Features =

* **Free GPL plugin** — fully functional in manual mode without any external connection or paid service.
* **Visual translation editor** — open any front-end page in an editor frame, click on any string (titles, paragraphs, menu items, buttons, image alts) and edit its translation in a side panel with live preview.
* **Nothing goes live half-translated** — a page only becomes available in a new language once its content, title and SEO description are ready. Until then visitors and search engines get a "translation in progress" response instead of a page that is still half in the source language, so nothing broken ever gets indexed.
* **Keeps your site translated on its own** — publish a post and it gets translated in the background, in every language. Edit it later and the translations follow. No queue to launch, no per-post action, nothing to remember.
* **Manual translation editor** — review and refine translations directly in the WordPress post editor for every language.
* **Optional unlimited automatic translation** — flat-rate Transleti API subscription with a 14-day money-back guarantee. If you do not keep the subscription, the API stops and the plugin keeps working in manual mode.
* **Parallel translation** (API mode) — requests fan out to every target language simultaneously. A site with 10 languages translates in roughly the same time as a site with 1.
* **Built on open source** — the plugin itself is GPL, fully auditable, no proprietary lock-in.
* **Theme &amp; builder-agnostic** — works out of the box with Elementor, Divi, Gutenberg, classic editor, GeneratePress and any standards-compliant theme.
* **WooCommerce ready** — translates product titles, descriptions, attributes and variations. Also supported in Connector Mode (with WooCommerce Multilingual & Multicurrency when running behind WPML).
* **Connector Mode for WPML, Polylang and TranslatePress** — already using one of them? Keep it in charge of your languages, URLs, switcher and stored translations, and let Transleti act purely as the automatic translation engine behind it. Detected and enabled automatically; no double language switching or duplicate URLs.
* **Works with caching plugins** — no setup needed. Each language is cached as its own page, a page is cleared from the cache as soon as its translation is ready, and pages still being translated are never stored. Tested with LiteSpeed Cache; also signals WP Rocket and W3 Total Cache. The plugin does not add caching of its own — it stays out of the way of the one you use.

= Key features =

* **Multilingual sitemap with hreflang** — separate `<url>` entries per language (the format Google explicitly documents) with self-referential hreflang and `x-default`. Compatible with Yoast SEO, RankMath, SEOPress, AIOSEO and the WordPress core sitemap.
* **SEO meta translation** — titles and descriptions for SEOPress, Yoast, AIOSEO and RankMath.
* **Visual translation editor** — open any front-end page in an editor frame, click on any string (titles, paragraphs, menu items, buttons, image alts) and edit its translation in a side panel with live preview.
* **Manual translation editor** — review and refine translations directly in the WordPress post editor for every language.
* **Manual edit protection** — your manual fixes survive re-translation cycles.
* **Slug translation** — translated URLs (e.g. `/es/contacto/`) for clean per-language SEO.
* **Menu translation** — duplicates and translates navigation menus per language.
* **HTML entity and shortcode protection** — prevents corruption of `&copy;`, `[shortcode]`, and similar in translated output.
* **Custom "do not translate" word list** — keep brand names, product codes and acronyms intact across all languages.
* **Language switcher** — widget, block and shortcode in flag, dropdown or text styles.

= Supported languages =

49+ languages including English, Spanish, French, German, Italian, Portuguese (PT/BR), Dutch, Polish, Romanian, Bulgarian, Hungarian, Finnish, Russian, Ukrainian, Arabic, Hindi, Japanese, Korean, Chinese, Thai, Turkish, and more.

= How it works =

**Manual mode (free):**

1. Install and activate the plugin.
2. Choose your default language and the target languages you want to publish.
3. For each post / page, open the translation editor (in the post editor sidebar or via the visual front-end editor) and type the translation by hand.
4. The language switcher, hreflang sitemap and per-language slugs work out of the box.

**Automatic mode (optional API):**

1. Install and activate the plugin.
2. Sign up at https://transleti.com to get your API key (flat-rate subscription with a 14-day money-back guarantee).
3. Enter your Transleti API key in the plugin settings.
4. Choose your default language and the languages you want to publish.
5. The plugin runs a background job that translates posts, menus, slugs and SEO meta automatically.
6. Optionally refine any translation manually from the WordPress post editor — your edits are preserved on re-translation.

== Installation ==

1. Upload the `transleti-translator` folder to `/wp-content/plugins/`, or install through the WordPress plugin installer.
2. Activate the plugin via the *Plugins* menu in WordPress.
3. Go to *Settings → Transleti Translator*.
4. Select your default language and target languages.
5. (Optional) Enter a Transleti API key to enable automatic translation. Without a key, you can still translate every string manually from the post editor or the visual editor.
6. Save settings.

== Frequently Asked Questions ==

= Do I need to pay anything to use this plugin? =

No. The plugin is free GPL software and works fully in manual mode without any external connection or paid subscription. Automatic translation is an optional add-on that uses the Transleti API.

= Can I use the plugin without an API key? =

Yes. Without an API key the plugin runs in manual mode: language switcher, per-language slugs, hreflang sitemap and the manual / visual translation editors all work normally. You simply type translations by hand instead of having the plugin generate them.

= How does billing work, and is there a guarantee? =

The automatic translation API is a flat-rate subscription (unlimited words and languages) that you can start at https://transleti.com. It comes with a **14-day money-back guarantee**: if it isn't for you, ask for a refund within 14 days. The manual workflow always keeps working for free, whether or not you subscribe.

= Who owns the translations, and what happens if I stop subscribing? =

Your translations are always yours. Your translated content is stored in your own site's database and keeps working in manual mode for free even if you later cancel your subscription — you never lose it. Your original content (your posts and pages in the site's main language) is never touched by the plugin.

= Is the plugin really fast even with many languages? =

Yes. Translation requests for every target language are fanned out in parallel, so adding more languages does not multiply the wait time. A 10-language site translates in roughly the same time window as a 2-language site.

= Does it work with WooCommerce? =

Yes. Product titles, descriptions, short descriptions, attributes and variations are all translated automatically. When you run in WPML Connector Mode, install the free **WooCommerce Multilingual & Multicurrency (WCML)** add-on so WPML registers products, categories and tags as translatable — the plugin then feeds those translations automatically, and each shop only shows the products for the language being viewed.

= I already use WPML, Polylang or TranslatePress. Can I use Transleti just as the translation engine? =

Yes. When WPML, Polylang or TranslatePress is active, Transleti automatically switches to **Connector Mode**: your multilingual plugin stays in charge of languages, URLs, the language switcher and the stored translations, and Transleti works purely as the machine-translation engine behind it — no duplicate switchers or URLs. You can force plain Standalone mode from the Connector tab if you prefer Transleti to manage languages itself.

**With WPML** it translates your posts, pages, custom post types, WooCommerce products (with WooCommerce Multilingual & Multicurrency), taxonomy terms, menus, slugs, SEO meta and interface strings into every language you have set up.

**With TranslatePress** Transleti is added to its list of automatic translation engines, and it also translates your pages in the background instead of waiting for someone to visit each one in each language — so the site translates itself, including WooCommerce shops.

= Does it support Elementor, Divi, Gutenberg and the classic editor? =

Yes. Elementor pages translate the underlying `_elementor_data` JSON; Divi pages translate the `et_pb_*` shortcode content and text attributes (headings, buttons, CTAs, blurbs, tabs and more); Gutenberg parses blocks and translates innerHTML and block attributes; classic posts translate `post_content` directly.

= Will Google index the translated pages correctly? =

Yes. The plugin emits a separate `<url>` element per language in the sitemap (the format Google explicitly documents), with bidirectional hreflang and `x-default`. It also outputs `<link rel="alternate" hreflang="...">` tags in the HTML head.

It also protects you from the opposite problem: a page that is only partly translated. Until the content, the title and the meta description are ready in that language, the page returns a temporary "translation in progress" response instead of a half-English page — so Google never indexes a broken version and has nothing to de-index later.

= Does it cost more if I publish a lot of content? =

No. The subscription is flat-rate: the same price whether you publish one post a month or twenty a day, in one language or in all 49. There is no per-word, per-character or per-API-call billing, and no credits to top up. Sites with continuous publishing are exactly what it is built for.

= Can I edit translations manually? =

Yes. There are two ways: (1) the visual editor, which lets you click on any string in the rendered page and edit its translation in a side panel — useful for menus, buttons, widgets and theme strings that don't live in the post editor; and (2) each translated post is a standard WordPress post you can edit from the admin like any other content. Manual edits are detected and preserved during re-translation.

= What happens if I update the source post? =

The plugin detects content changes via MD5 hashing and queues a re-translation. Manual edits to translations are detected and preserved (unless the source change is structural).

== External Services ==

This plugin can optionally connect to the Transleti translation API (`api.transleti.com`) to translate site content automatically into the languages you select. **This connection is optional** — the plugin works in manual mode (typing translations by hand from the WordPress editor or the visual front-end editor) without contacting any external service. No external request is made unless you enter an API key in the plugin settings.

**What data is sent (only in automatic mode):** the text strings to translate (post content, titles, excerpts, menu labels, slugs, SEO meta, theme strings) along with the source and target language codes and your API key.

**When it is sent:** when the background translation cron runs, when you save a post that needs re-translation, or when you trigger a manual translation from the settings page.

**Service provider:** Transleti — `https://transleti.com`

* Terms of Service: https://transleti.com/terms
* Privacy Policy: https://transleti.com/privacy

No personal data of site visitors is sent to the service. Only the text content you choose to translate.

== Screenshots ==

1. General settings — configure default language, URL structure, hreflang, slug translation and the external cron service.
2. Languages — add up to 49 target languages with custom slugs and per-language publish toggles.
3. Machine Translation — connect to the Transleti / LibreTranslate API and define words or phrases that must stay untranslated.
4. Language Switcher — floating selector, [transleti-switcher] shortcode and automatic navigation menu integration with flags, dropdowns or text styles.
5. Translation Process — per-language progress bars showing machine and human-reviewed translation counts.
6. Translations — review and edit every translated string per language; "Human reviewed" edits are never overwritten by auto-translation.
7. Images — replace logos, infographics or any image with a localized version per language.
8. Support — send a diagnostic report to Transleti with environment info, plugin settings and recent debug log lines.
9. Visual Editor — click any text on the front-end and translate it from a live side panel.
10. Connector Mode — when WPML, Polylang or TranslatePress is active, Transleti works as its automatic translation engine, with a per-language progress panel and no duplicate switcher or URLs.

== Changelog ==
= 1.9.54 =
* Fix: **page addresses of new content stopped being translated on sites running TranslatePress.** TranslatePress renamed the tables where translated addresses live, and the plugin still looked for the old name. Not finding it, it concluded that address translation was switched off and skipped every new page, listing and category, so their addresses stayed in the original language in every other language. Addresses are translated again, and categories beyond the first 200 of each kind are now picked up too.
* Fix: **system addresses could be translated.** Pieces such as `wp-admin`, `post.php` or `sitemap.xml` are recorded alongside page addresses, and translating them pointed links to files that only exist under their real name. They are now always left as they are.
* Fix: **on sites behind a proxy, a CDN or a front server, new pages could stay untranslated.** The plugin visits every page in every language to collect its text, and the "translation in progress" page let those visits through only when they came from the server's own address. Behind a proxy they arrive from a public one, so they were held at that page and the text was never collected. Visits now identify themselves with a private key created for each site, and what they see is never kept by a page cache.
* Fix: **a page could be shown, and cached, with its description in the original language** before the plugin had visited it in that language. Pages now wait for that first visit.
* Improvement: **much less work on large sites.** Pages were revisited every week whether they had changed or not; on a site with thousands of pages in many languages that never stopped. A page is now revisited as soon as it changes, with a check every 60 days for everything else, and records of deleted pages and removed languages are cleaned up.
* Improvement: **no extra background requests on every visit.** When the licence had expired, or the site already runs its scheduled tasks from the server, each page view could start another background request that had nothing to do. These requests now only happen when they can do work, and never more than once every five minutes.
* Improvement: **steadier translation on busy moments.** Requests to the translation service went out all at once, and beyond a few at a time the service answers "busy". They now go out a few at a time, and busy answers are retried.
* Fix: **codes inside a sentence or an address are protected.** A reference such as a road or licence number inside an address could stop the whole address from being retried, or be altered when it was. The code is now shielded and the rest of the text is translated normally. Names in capital letters with an apostrophe are no longer mistaken for codes.

= 1.9.53 =
* Fix: **a translation could break the name placeholder and change the capital letters.** When the translation service returned a sentence unchanged, the plugin tried again and then treated the sentence as a title: every word got a capital, and the placeholder that inserts a name (`%1$s`) became `%1$S`, which WordPress no longer replaces — so page descriptions showed "%1$S" instead of the name. Title capitals are now kept for real titles only, placeholders stay exactly as written, sentences keep their normal capitals and proper names keep theirs.
* Fix: **licence and registration numbers could be altered.** A code such as a tourist licence number comes back from the translation service unchanged — which is correct — but the plugin took that as a failure and retried it, and the retry dropped digits and added spaces. Codes are now recognised and left as they are.
* Fix: **sites without an active API key kept calling the translation service on every scheduled run.** The language check that runs before translating did not look at the licence, so a site with no key — or an expired one — asked the service to identify the language of its text on every run, was refused each time and started over on the next run. It now follows the same licence check as translation.
* Improvement: **translated pages load faster on sites running TranslatePress.** Before serving a page in another language, the plugin looked up each piece of its text in that language's dictionary to describe the page in the debug log — even with the log switched off, and with searches that read the whole dictionary every time. On a catalogue with 60,000 strings per language that added about 0.3 seconds to every uncached page. The description is now only worked out when the log is really written, and the remaining lookups use the dictionary index first. Pages are served or held exactly as before.
= 1.9.52 =
* Improvement: **new pages are translated first.** The crawler that collects the text of each page walked one long queue in a fixed order, mixing pages that had never been translated with the weekly refresh of pages that were already live. On a large site a page published today — or the home page of a language just added — could wait behind thousands of refreshes, showing the "translation in progress" page for days. Each run now spends its time on pages never translated first, and only what is left on refreshes. The home page and regular pages go first, so a newly added language is usable within minutes.
* Improvement: **no time wasted on pages that only redirect.** WooCommerce products attached to another item — for example the checkout product a listing plugin creates for each listing — redirect to that item, so crawling them only rendered the same page again. On a listings site this was half of all crawling. They are now skipped; the `transleti_skip_crawl_post` filter lets you skip other content.
= 1.9.51 =
* Improvement: **search engines are only told about pages that are already translated.** The XML sitemap and the hreflang tags listed every page in every language, including the ones still waiting for their translation, which answer with the temporary "translation in progress" page. On a large catalogue that was most of the sitemap, and a search engine that meets that many temporary errors slows down crawling of the whole site — translated pages included. Each page now joins the sitemap and the hreflang tags of a language as soon as it is served translated in that language, using the same rule as the "translation in progress" page. For sites running TranslatePress.
* Improvement: **pages no longer wait for the translation service while a visitor is loading them.** Text that had not been translated yet was sent for translation during the page load, so the visitor waited for the translation service. It is now translated in the background; until the next pass, a few minutes later, it shows in the original language. Sites that prefer the old behaviour can raise the limit with the `transleti_max_render_translations` filter.
* Fix: **on slow servers, pages could stay on the "translation in progress" page for good.** The crawler that collects the text of each page gave up after 5 seconds. Where an uncached page takes longer than that to build, every visit counted as a failure, the queue stopped moving and the page never came out of the waiting page. It now waits up to 30 seconds, adjustable with the `transleti_crawl_timeout` filter.

= 1.9.50 =
* Fix: **text you marked as untranslatable was translated anyway.** The standard way to protect an identifier — a licence number, a product code, a catalogue reference — is to mark it with `translate="no"`, and it did nothing at all. Two things were wrong at once: the plugin did not look at the mark, and WordPress removed the mark when you saved the page, so there was no sign anything had gone wrong until a wrong number appeared on the published page. A tourist licence number came back from the translation service with six digits missing. Marks are now kept when you save and respected everywhere — in the text, in image descriptions, and in the page description that search engines read, where the identifier used to travel inside a sentence that did need translating. `class="notranslate"` works as well.
* Fix: **paid translations were invisible on sites running TranslatePress.** Translations produced by the premium engine were stored with a marker TranslatePress does not recognise, so it never showed them: the page kept the original English and marked that text as "do not translate", which then stopped this plugin from touching it either. The wording stayed in the original language permanently, with the finished translation sitting in the database right beside it. On one site this affected 29,101 strings across 12 languages. New translations are stored in a form TranslatePress reads, and the ones already stored are converted on upgrade — gradually, a few seconds at a time from the admin, so a large site is not slowed down. Nothing is deleted and nothing is translated again.
* Fix: **dates were sent for translation, and came back as other dates.** A date has nothing to translate — your site already writes it in the right language — but it was collected like any other text, and a different one arrives every day, so each day added a new entry that had never been seen before. Some came back mangled: a Japanese date turned into a different day, an Italian one had its digits shuffled, and a Chinese one arrived with a city name inserted into it. Dates are now left alone, which also stops the stored text growing by a few entries a day for no reason.

= 1.9.49 =
* Fix: **text could stay in your original language for good, on sites running TranslatePress.** When the translation service was busy or a request failed, it sometimes returned the text exactly as it was sent. That was stored as the finished translation, so the phrase stayed in the original language and nothing ever tried it again — a momentary hiccup became permanent. Wording that repeats unchanged is now retried a few times before being accepted, while single words that genuinely stay the same in every language, such as product names or units, are still accepted straight away.

= 1.9.48 =
* New: **remove interface text that only administrators ever see.** Some plugins add their own toolbar entries and settings labels, which only appear when an editor is logged in. Earlier versions collected that text along with the rest of your site, so it counted towards the strings still to translate and made the remaining work look far larger than it was. Under *Settings → Transleti Translator* you can now check how many stored strings have never appeared on a public page, see examples of them, and remove them in one go. Translations you edited by hand are never touched, and nothing is removed until you ask for it.
* Fix: **translation could stop for good on sites running TranslatePress.** The addresses used to visit your pages and collect their text were built from a value that TranslatePress rewrites, so they came out malformed — every visit failed, and because only successful visits were recorded, the same pages were retried forever while the rest of the site waited behind them. Progress simply froze, with no error anywhere and the plugin still reporting itself as running. Addresses are now built from the page's own address, and any language already in it is handled correctly.
* Fix: **one unreachable page no longer blocks all the others.** A page that cannot be fetched — a redirect loop, a deleted page, an error from another plugin — is now set aside after a few attempts and retried on the next scheduled pass, instead of holding up the queue indefinitely.
* Fix: **languages now take turns even when a pass finds nothing to do.** The rotation only advanced after a successful pass, so a language whose pages were all failing kept its place at the front and the languages behind it never got their turn.


Earlier releases are listed in changelog.txt, included with the plugin.

== Upgrade Notice ==

= 1.9.54 =
Recommended for TranslatePress sites: translated page addresses for new content had stopped, and sites behind a proxy or CDN could leave new pages untranslated. Also much less background work on large sites.

= 1.9.53 =
Recommended for everyone: fixes translations that showed "%1$S" instead of a name and licence numbers altered by translation; translated pages load faster on TranslatePress sites.

= 1.9.52 =
Recommended for large TranslatePress sites and for anyone adding a language: never-translated pages are now crawled before the weekly refresh, so new pages and new languages appear in hours instead of days.

= 1.9.51 =
Recommended for large TranslatePress sites: the sitemap and hreflang tags now list only pages that are already translated, so search engines stop running into pages that are still being translated. Pages also load faster, because they no longer wait for the translation service.

= 1.9.50 =
Important for TranslatePress users on the premium engine: paid translations were stored in a form TranslatePress cannot read, so they were never shown. Also fixes text marked `translate="no"` being translated anyway, and dates coming back as a different date.

= 1.9.49 =
Recommended for TranslatePress users: a busy moment on the translation service could leave wording stuck in your original language permanently, because the unchanged text was stored as the finished translation. It is now retried instead.

= 1.9.48 =
Important for TranslatePress users: translation could freeze permanently, because the pages used to collect text were requested with malformed addresses and one unreachable page blocked every other. Also removes admin-only interface text collected by mistake.

= 1.9.47 =
Important if your translation appears stuck. On common hosting plans the translator could stop before doing any work, or be cut short every run without saving its progress, leaving the bar at 0%. Both are fixed, and admin-only toolbar text no longer counts towards the strings still to translate.

= 1.9.46 =
Adds support for caching plugins. The "translation in progress" page and the entry page are no longer stored by a cache, and finished translations clear the cached copy of the page.

= 1.9.31 =
Stops untranslatable SEO titles/descriptions from retrying forever and cleans up the "blocked over an hour" notice (no more internal post types or title-less entries). Recommended for all sites.

= 1.9.30 =
Keeps the translated home page on the "pending" page instead of showing it at lower quality when the higher-quality home/SEO translation is briefly unavailable. Recommended for all sites.

= 1.9.29 =
Improved translation quality and SEO on the home page (title, meta description and menus) and fixes secondary languages getting stuck below 100%. Recommended for all sites.

= 1.9.23 =
Fixes WooCommerce Blocks cart / checkout: product short descriptions now translate correctly and are no longer clipped after ~15 characters on locales that mistranslate the "Word count type" hint. Also clarifies that the 7-day API trial requires no card.

= 1.9.22 =
Fixes per-language progress getting stuck around 95-96% on mixed-script content (Arabic, Hebrew, Russian, Greek, Czech). Recommended for all sites with non-Latin target languages.

= 1.9.21 =
Fixes a visual-editor regression where clicks on theme menu items (GeneratePress, Astra, Divi, Elementor Pro) didn't open the translation panel. Recommended for all users editing menus visually.

= 1.9.20 =
Adds visual-editor support for Hebrew, Greek, Hindi, Thai, Georgian and Armenian menus, plus a fix for clicking duplicated strings. Recommended.

= 1.0.6 =
Maintenance release with security hardening and Plugin Directory packaging fixes. Recommended for all users.

= 1.0.5 =
Important multilingual sitemap fix. After upgrading, purge any sitemap cache from your SEO plugin and resubmit the sitemap to Google Search Console.

