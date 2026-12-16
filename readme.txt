=== TranslateWP ===
Contributors: codesnippetspro, 0aksmith, ver3, johnpixle, carolinaop, tallblokeuk, lightbulbman, alberttarress, joanrodas
Donate link: https://translatewp.ai/
Tags: translation, multilingual, language switcher, localization, ai translation
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.2.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Translate WordPress with AI, guide its wording with your Lexicon, and add a language switcher. Translations follow changes to your content.

== Description ==

**TranslateWP** helps you make your WordPress site available in more languages. Connect your site, choose your translation languages and add a language switcher. AI translates your page content using your site's context and writing preferences.

Prepare translations ahead of visits or translate content when it is requested. Finished translations are reused, and changes to your source content are picked up for translation again. You keep editing your original posts and pages. TranslateWP does not create a separate copy for each language.

**Need to edit translations or use your own AI provider?** Orbital (Pro) adds the translation editor, advanced SEO tools, the Side tab switcher and your own AI providers through the separate TranslateWP Pro addon.

Built by the team behind [Code Snippets](https://wordpress.org/plugins/code-snippets/).

= Included in the free plugin =

* **AI translation with site context.** Read your site during setup and guide translations with your writing preferences.
* **Your own Lexicon.** Set preferred translations for product names, specialist terms and recurring phrases in each language.
* **Tone and style controls.** Adjust tone, formality and creativity to suit your content.
* **Six switcher placements.** Use a floating switcher, menu item, classic widget, the `[twp-languages]` shortcode, the Language Switcher block or a Button block configured as a switcher.
* **A translation dashboard.** See indexed pages, translation progress, language coverage and work that needs attention.
* **Updates that follow your content.** Source changes are picked up so translations can be refreshed.
* **Language addresses and hreflang.** Give translated versions their own language addresses and identify them for search engines.
* **Roles and multisite.** Choose who may edit translations, retranslate, manage settings or manage the Lexicon. Editing translated text requires the Pro translation editor. Network administrators can set defaults for sites in a network.

TranslateWP requires a connected TranslateWP account and its online translation service, including on the free plan. Setup guides you through connecting your site. You do not need to change DNS or move your site.

= TranslateWP Pro =

Orbital (Pro) extends the free plugin with the separate TranslateWP Pro addon:

* **Translation editor.** Review and correct translated text on your site.
* **Advanced SEO tools.** Manage translated metadata, image alt text and additional search-engine options.
* **Side tab switcher.** Offer a language tab along the edge of the page.
* **Additional writing controls.** Refine translations for your audience, length and cultural adaptation.
* **Your own AI providers.** Connect supported providers and choose a fallback order for each language. Your provider bills for that usage.

The addon requires an eligible TranslateWP account. Once eligibility is confirmed, the free plugin offers to install it. Installing the addon by itself does not unlock Pro features.

= Plans and fair use =

Every plan includes AI translation with a fair-use allowance per 30 days. When your account reaches its allowance, translated pages keep working for visitors and new translation pauses until the window moves on. On Orbital, add your own AI key to keep going.

* **Terrestrial (Free):** Fair-use allowance per 30 days.
* **Orbital (Pro):** A higher fair-use allowance. Add your own AI key for more volume, billed by your provider.
* **Universal (Agency):** Agreed with you, above the Orbital allowance.

Visit [TranslateWP](https://translatewp.ai/) for plan information.

= About TranslateWP =

TranslateWP is made by Code Snippets B.V., Teteringen, the Netherlands, the company behind the Code Snippets plugin.

* Website: [translatewp.ai](https://translatewp.ai/)
* Documentation: [translatewp.ai/docs](https://translatewp.ai/docs/)
* Contact: [translatewp.ai/contact-us](https://translatewp.ai/contact-us/) or team@translatewp.ai
* Ideas for the plugin: [Request a feature](https://translatewp.ai/request-a-feature/)

= Support and contributions =

* [WordPress.org support forum](https://wordpress.org/support/plugin/translate/)
* [Source code and bug reports](https://github.com/codesnippetspro/translatewp)
* [Translate the plugin interface](https://translate.wordpress.org/projects/wp-plugins/translate/)

Find TranslateWP useful? [Leave a review on WordPress.org](https://wordpress.org/support/plugin/translate/reviews/) to help others decide whether it suits their site.

== Installation ==

= Automatic Installation =

1. Open **Plugins > Add New** and search for **TranslateWP**.
2. Click **Install Now**, then **Activate**.
3. Open **TranslateWP** in the admin menu and follow setup to connect your account, read your site, choose your writing preferences and select your languages.
4. Configure your language switcher and check a translated page.

= Manual Installation =

1. Download the plugin ZIP and upload it through **Plugins > Add New > Upload Plugin**, or unzip it and upload the `translate` directory to `wp-content/plugins/`.
2. Activate **TranslateWP** and complete setup from its admin menu.

= Multisite Installation =

Network activate TranslateWP from Network Admin to use the network settings and defaults. Check each site's connection, languages and settings before offering translations to visitors.

== Frequently Asked Questions ==

= Who makes TranslateWP? =

TranslateWP is made by Code Snippets B.V., the team behind the Code Snippets plugin, based in Teteringen, the Netherlands. You can reach the team at team@translatewp.ai or through [translatewp.ai/contact-us](https://translatewp.ai/contact-us/).

= Do I need a TranslateWP account? =

Yes. The plugin connects to the TranslateWP service to generate and serve translations. The setup wizard guides you through connecting your account and site. A paid plan is not required to use the free features.

= Does it translate every page into every language at once? =

TranslateWP can prepare translations in the background and request translations when content is needed. You can follow progress in the Dashboard. A page that is still being translated may take longer than one whose translation is already ready.

= What happens when I edit my original content? =

TranslateWP detects source changes and queues updated content for translation. Check the Dashboard for progress; a source edit does not mean every language is ready immediately.

= Can I control product names and specialist terms? =

Yes. Add them to your Lexicon and set the wording you want in each language. You can also adjust the writing settings. The Pro translation editor lets you correct translated text directly.

= Does it work with my theme or page builder? =

TranslateWP works with rendered page text rather than requiring a separate translated copy of each post. Test your theme, builder and interactive elements on a staging site. Compatibility can depend on how a theme or plugin renders and updates its content.

= Can search engines find translated pages? =

Translated versions have language addresses and hreflang links. Search visibility also depends on your site's indexing settings and translation readiness. Pro adds advanced SEO controls, including translated metadata. No plugin can guarantee indexing or rankings.

= Will my page cache need configuration? =

Your cache must keep different language addresses separate. If your site still uses `?lang=` addresses, do not strip the language parameter or serve the default-language page for it. Check translated pages with your cache enabled, especially after changing cache rules.

= Are translations stored as duplicate WordPress pages? =

No. Your original posts and pages remain the content you edit.

= Can I use my own AI provider? =

Yes, with Orbital (Pro) and the Pro addon. Connect a supported provider in the AI models settings and choose the providers for each language. Your provider's own charges and terms apply.

= Does installing the Pro addon activate a paid plan? =

No. Pro features require an eligible TranslateWP account as well as the addon. The free plugin offers installation after checking eligibility.

= Where can I get help? =

Use the plugin's Support screen or the [WordPress.org support forum](https://wordpress.org/support/plugin/translate/). Report reproducible bugs on [GitHub](https://github.com/codesnippetspro/translatewp/issues).

== Screenshots ==

1. The first step of the setup wizard connects your site to your TranslateWP account.
2. The last step of the setup wizard shows your first pages translated and lets you finish.
3. The dashboard shows how many page translations are ready in each language and what needs your attention.
4. Set how the language switcher looks and where it sits, and see each change in the preview.
5. Describe your site and choose the writing style and tone of the translations.
6. The Lexicon keeps names and terms translated the same way on every page.

== External services and privacy ==

The TranslateWP service is operated by Code Snippets B.V., the Netherlands.

TranslateWP connects to `api.translatewp.ai` to register your connected site, generate and retrieve translations, report translation progress and check which features your account may use.

The plugin also uses `app.translatewp.ai`, the TranslateWP account portal, to sign in and connect your site, view account information and access plans and upgrades.

After account eligibility is confirmed, the free plugin can download, install and update the Pro addon package from the TranslateWP service.

Translation and site-reading features send the page content selected for processing, along with information such as the site host, home URL, selected languages and translation instructions. The service processes that content to provide translations. This includes content supplied in the site's context and Lexicon when it is needed for a translation.

The plugin also sends sampled translation timing, completion and count measurements to help diagnose delivery performance. These performance reports do not contain page text or full page URLs.

When you connect your site or use these features, the TranslateWP service is involved. Review what you make available for translation and exclude private or sensitive content that should not be processed before scanning or translating your site.

Using your own AI provider on Pro also makes the provider's terms and privacy policy relevant to the content it processes.

* [TranslateWP service terms](https://translatewp.ai/terms-and-conditions/)
* [TranslateWP privacy policy](https://translatewp.ai/privacy-policy/)

== Upgrade Notice ==

= 1.2.0 =

Pages are now translated in the background and your first translation at setup is free. If you use your own AI provider, background fill stays off on it until you switch it on under Settings, AI models. If you use TranslateWP Pro, update it to 1.2.0 at the same time.

= 1.1.2 =

Keeps the language list on screen on phones, gives search engines translated sharing titles, and tells you when a security header blocks translations.

= 1.1.1 =

Fixed: on translated pages, prices with a decimal comma could be shown with the wrong value (for example 14,50 shown as 1.450). Prices and other number-only text are no longer sent for translation, and earlier wrong results are no longer shown.

= 1.1.0 =

Refreshed settings, adjustable switcher text size and smoother language changes. Includes clearer connection errors, progress notices that follow visible text, and improved first visits to translated shop and checkout pages.

= 1.0.3 =

Lexicon entries are no longer reachable from public pages or WordPress's public routes. Clear any external CDN or edge page cache after updating; TranslateWP clears recognized WordPress page caches once.

= 1.0.2 =

Keeps saved language switchers attached to the correct page element when the WordPress admin bar is visible.

= 1.0.1 =

Fixes sign-in from WordPress Playground and other framed WordPress admin screens.

= 1.0.0 =

AI translation, Lexicon, language switchers and role controls for WordPress. Back up your site and test translated pages, caching and any Pro features before updating a live site.

== Changelog ==

= 1.2.0 (2026-12-16) =

* New: pages are translated in the background, in the order visitors and search engines ask for them, without an admin screen open.
* New: after setup, the front page and main pages are translated first.
* New: the first translation at setup does not count toward your plan's allowance.
* New: a Lexicon change no longer retranslates anything on save. The Lexicon page shows how many texts on how many pages and languages it affects, and one button refreshes exactly those. Texts you corrected by hand are kept.
* New: changes to tone, style, site context or date and number formats work the same way.
* New: support for translated page addresses such as /de/uber-uns/. Pro users can enable and manage them through WP-CLI or the REST API.
* New: an Elementor widget to place the language switcher.
* New: the language switcher can show language codes only (for example EN, DE).
* New: background fill translates the pages nobody has opened yet, so every page can reach search engines.
* New: while background fill is on, a page's language links list only the languages search engines are shown the translation in.
* New: the Dashboard says when a language waits for your own AI provider, and when a provider that limited its requests lets translation continue.
* New: on account, cart and checkout pages, WordPress and WooCommerce phrases such as buttons, labels and messages show in the visitor's language, also in languages WordPress.org has no WooCommerce translation for.
* New: the support report says why background fill is off.
* Improved: large sites. The Indexing tab, "Read my site" and visitor page recording stay fast on lists of tens of thousands of entries.
* Improved: search engines get category, tag and shop pages with language links and a correct canonical, and a page with only a few texts still missing is sent translated.
* Improved: an edited page is translated again by itself within minutes, even when nobody visits it, and the blog's posts page follows.
* Improved: the blog's posts page is translated even when no menu links to it.
* Improved: setup ends with the time you saved.
* Improved: links on a translated page lead to pages in the same language.
* Improved: the language switcher shows while you edit in Elementor.
* Improved: every kind of page gets its canonical and language links, including pages another plugin draws; search and not-found pages get none.
* Improved: pages that failed under an earlier version get one fresh try after the update.
* Improved: "Retry failed" finishes without the Dashboard open.
* Improved: the export of your site's TranslateWP data names the AI provider and model behind each translation.
* Fixed: on account, cart, checkout and order pages, and for signed-in visitors, the plugin only shows translations the site already has and sends no page text for translation.
* Fixed: translations keep the spaces before and after the original text.
* Fixed: the classic language switcher widget shows in Elementor, and switchers keep the width of their content.
* Compatibility: tested with WordPress 7.2.

= 1.1.2 (2026-11-20) =

* New: a notice in the TranslateWP admin when a security header on your site (Content-Security-Policy) blocks the translation service, with what to change. Visitors no longer see a "Translating…" state that never ends in that case.
* New: search engines also get translated sharing titles (Open Graph and Twitter tags), including titles set by SEO plugins. With TranslateWP Pro, page descriptions are included.
* New: during setup, Install Pro or Activate Pro is offered right after the site is connected to an account with the Orbital plan, and the last step has a Finish button.
* Fixed: on phones, the language list of a switcher placed near the edge of the screen could run off the screen.
* Fixed: the browser tab title of pages whose title includes the site name (for example product pages) could stay in the original language.
* Fixed: the TranslateWP Pro update now shows the TranslateWP logo on the Updates and Plugins screens.
* Fixed: text in the Query Monitor 4 panel is no longer picked up for translation.
* Fixed: the TranslateWP controls and notices that a logged-in manager sees on the front end keep their own look when a theme or page builder styles buttons and text. The language switcher your visitors see is unchanged.
* Fixed: in the setup wizard, the Style and tone step fits its card, so both sliders are visible without scrolling. Buttons across the admin screens now share the same corners.
* New: the Dashboard opens with a translation overview: how many page translations are ready, per language, what needs attention, and how much translated text was reused over the last 14 days.
* Improved: accessibility of the setup wizard and the Translations screens. The languages table shows each language's status, and Support has its own page.
* A dismissable notice about the current Black Friday offer is shown to administrators on TranslateWP screens.

= 1.1.1 (2026-11-16) =

* Fixed: on translated pages, prices with a decimal comma could be shown with the wrong value (for example 14,50 shown as 1.450). Prices and other number-only text are no longer sent for translation, and earlier wrong results are no longer shown.

= 1.1.0 (2026-11-16) =

* Refresh settings navigation with a sidebar, clearer page headings and improved screen reader labels.
* Make more admin text available for translation and add Settings, Docs and Support links on the Plugins page.
* Add a switcher text size setting from 10 to 32 px, with the existing 14 px default.
* Keep original text readable with a subtle fade while translations load, including over images.
* Make translation progress notices follow pending text in view and clear when that text finishes.
* Keep a selected language across pages during the same visit, including when Remember language is off.
* Start the newest language choice while earlier translations are still loading, and clear loading states after cancelled, refused or timed-out requests.
* Fix language selection on pages with multiple switchers and prevent an empty Fancybox lightbox when opening a language list.
* Respect the Show flag icon setting, scale flags with the switcher icon size setting and correct the South Ndebele language name.
* Hide the floating switcher in supported page-builder editing canvases while keeping it available in normal page previews and the Customizer.
* Show connection errors inside setup and the connection settings, with links to resolve account conflicts, contact support or try again.
* Clarify setup labels, singular and plural language counts, usage wording and content option descriptions.
* Use consistent, quieter Pro tags and group related writing settings without overlapping their descriptions.
* Explain access for AI answer services such as ChatGPT and Perplexity in plain language.
* Reuse saved term suggestions after activating Pro without repeating the original scan or overwriting edited site context. After activating Pro, terms from pages the earlier scan did not read are suggested in the background.
* Exclude Query Monitor and Debug Bar panels from translation requests and usage.
* Improve first visits to shop, cart and checkout pages, retain accepted translations when some requests must wait, and retry the remaining work within the available time.
* Prices and numbers that only need reformatting no longer count toward the limit for new texts per visitor.
* Keep the chosen language when WooCommerce refreshes a page for geolocation.
* Start page retranslation reliably and show an error if it cannot start.
* Review suggested terms in one list, choose which to add, and dismiss individual suggestions.
* Show when another term scan is available and filter diagnostic text and ordinary interface labels from suggestions.
* Stop translating printed PHP errors and remove completed job references so the Dashboard loads promptly.
* Use consistent number controls with minus and plus buttons, keyboard steps and drag adjustment.
* Keep Lexicon terms, language names and edit/delete actions readable on phones.

= 1.0.3 (2026-10-27) =

* Keep Lexicon terms and categories out of public pages and WordPress's public routes; preserve access for authorized editors.
* Fill the page translation store when a visitor and the background indexer request the same text at the same time.
* Preserve crawler settings when saving languages.
* Add full right-to-left layout support and improve admin accessibility.

= 1.0.2 (2026-10-23) =

* Keep saved switcher anchors stable when the WordPress admin bar or page layout wrappers change.
* Preserve the correct heading when moving a switcher beside repeated headings.

= 1.0.1 (2026-10-22) =

* Open framed WordPress sign-in in a new tab and resume setup when the connection completes.
* Offer a sign-in link when the browser blocks or refuses the new tab.
* Size language dropdowns to the available screen space and show scroll hints when more languages remain.
* Matte switchers now use the selected border color (light gray by default) and preserve background transparency.
* Show matching TranslateWP and Code Snippets attribution in the Plugins screen.

= 1.0.0 (2026-10-20) =

* AI translation with site context, writing controls and a Lexicon for preferred terminology.
* Six switcher placements in the free plugin, with language addresses and hreflang.
* Background translation, on-demand requests, progress reporting and refreshes after source changes.
* Role permissions and multisite settings.
* The optional Pro addon adds the translation editor, advanced SEO tools, the Side tab switcher, additional writing controls and your own AI providers.
