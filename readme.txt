=== Jinx Translate ===
Contributors: lugat
Tags: translation, multilingual, language switcher, woocommerce, xliff
Requires at least: 6.5
Tested up to: 7.1
Stable Tag: 1.3.0
Requires PHP: 8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Multilingual WordPress sites with a comfortable translation editor, AI support, a language switcher and support for WooCommerce and SEO plugins.

== Description ==

Jinx Translate turns a WordPress site into a multilingual site. Pages, posts, products and custom post types are translated in a clear editor – the original on the left, the translation on the right. If you like, an AI creates the first draft of the translation, which you then only need to review.

Every language gets its own address, for example `/en/` for English. Visitors switch the language with a language switcher, and search engines recognise the language versions automatically.

= How the plugin works =

**Translations are regular WordPress content.** Jinx Translate does not create its own tables for content. The English translation of a page is a page itself – with title, content, address and status (draft, published). It is simply linked to its original. As a result, translations work with themes, blocks and other plugins like any other content, and they are kept even if the plugin is deactivated.

**Only texts from themes and plugins** (e.g. "Read more" or button labels) are stored in two small tables of their own.

**Categories, tags and product categories** are not duplicated. Their translated name, address and description are stored on the term itself – assignments and filters therefore stay identical in all languages.

**The original language stays the source.** When the original changes, the editor shows exactly the parts that need to be translated again. Categories, featured image and fields that are not translated (e.g. prices or phone numbers) are taken over from the original automatically.

**WordPress itself speaks the selected language.** On English pages WordPress loads the official English language packs – for WordPress, the theme and plugins such as WooCommerce. Missing language packs are installed automatically.

== Features ==

= Translating =

* Translation editor with original and translation side by side, organised into General (title, address, excerpt), Content and further fields
* Content is split block by block into individual text segments – the layout stays untouched, only the text is translated
* Formatted text (bold, italic, links) is edited in a small text editor; the formatting of the original can be applied with one click
* Hints about missing formatting or placeholders
* Translatable addresses (slugs), e.g. `/de/datenschutz/` and `/en/privacy-policy/`
* Status per segment: untranslated, translated, original changed
* Save single rows; unsaved changes are kept in the browser
* Keyboard shortcuts for fast work

= AI and translation services =

* AI translation via the WordPress AI Client (the AI providers are managed centrally under Settings → Connectors), alternatively DeepL or Google Translate
* Translate single rows, selected rows, all empty rows or a whole text domain at once
* Custom instructions for the AI, e.g. tone of voice or terms that must not be translated
* Links, formatting and placeholders are protected during AI translation

= What can be translated =

* Pages, posts, products and custom post types
* Further fields (metadata) – configurable per post type: not translatable (always from the original), always copy or always translate
* Categories, tags, product categories and other taxonomies
* Texts from themes and plugins (string translation with scanner)
* Site title and tagline

= XLIFF =

* Export and import in the standard format used by translation agencies and translation tools
* Export content, texts from themes/plugins and categories – optionally only untranslated items
* The import detects content and language automatically

= Language switcher =

* As a block (also in widget areas), classic widget, shortcode `[jinx_language_switcher]` or PHP function `jinx_language_switcher()`
* Automatically appended to menus – classic menus and navigation blocks
* List or dropdown, with or without flag, name, native name or code
* Hide the current language or languages without a translation
* Custom flag images or emoji flags

= Website and search engines =

* Language addresses with prefix (`/en/`) or parameter (`?lang=en`)
* The same address is possible in several languages (e.g. `/de/kontakt/` and `/en/kontakt/`)
* Blog, archives, search and feeds only show content of the current language
* Links automatically point to the version in the current language
* `hreflang` tags and the correct language attribute of the page
* Optional automatic language detection based on the browser language

= Administration =

* "Languages" column in the post lists showing the state of every translation
* Language filter in the admin bar: show content of one language or all
* "Translate content" overview and a "Translations" box in the block editor
* Settings in clear sections: General, Metadata, Translation & AI, Language switcher

== Compatibility ==

= WooCommerce =

Products, product categories and shop pages can be translated. Cart and orders always work with the original product – stock, variations and sales figures are therefore maintained in one place only, while customers see names and links in their language. Variations and prices apply to all languages automatically. Cart, checkout and "My account" work in every language, the order remembers the customer's language and emails to customers are sent in that language.

= Rank Math and Yoast SEO =

SEO title, meta description, social media texts and focus keyword are translated by default. Custom canonical URLs only apply to the respective language version. Sitemaps contain all language versions with their addresses, and structured data carries the correct language.

= Cache plugins =

Every language has its own address and is therefore cached separately. When a translation is saved, all language versions of the page are refreshed in the cache; when texts, categories or settings change, the whole cache is refreshed. Supported are Jinx Fast-Cache, WP Rocket, W3 Total Cache, LiteSpeed Cache, WP Super Cache, WP Fastest Cache, Cache Enabler and SiteGround Optimizer. Redirects of the automatic language detection are never cached.

= Multisite =

Jinx Translate can be activated for single sites or network-wide. Every site has its own languages, settings and translations. New sites in the network are set up automatically, and when a site is deleted its translation data is removed as well.

= Themes and editor =

Works with block themes and classic themes. Content from the block editor is translated block by block, content from the classic editor as well.

== External services ==

Jinx Translate works without any external service. Texts are only sent to a translation service when you have configured one under **Jinx Translate → Settings → Translation & AI** and start an automatic translation in the translation editor yourself (single rows, selected rows or a whole text domain). Nothing is sent on activation, in the background or when visitors view the site.

= DeepL API =

Used for automatic translation when "DeepL" is selected as the translation service.

* Data sent: the texts to be translated (may contain HTML formatting), the source and target language code and your DeepL API key.
* Sent to: `https://api.deepl.com/v2/translate` (or `https://api-free.deepl.com/v2/translate` for DeepL API Free keys).
* When: only when you start an automatic translation in the editor.
* Provided by DeepL SE: [Terms and Conditions](https://www.deepl.com/pro-license), [Privacy Policy](https://www.deepl.com/privacy).

= Google Cloud Translation API =

Used for automatic translation when "Google Translate" is selected as the translation service.

* Data sent: the texts to be translated (may contain HTML formatting), the source and target language code and your Google Cloud API key.
* Sent to: `https://translation.googleapis.com/language/translate/v2`.
* When: only when you start an automatic translation in the editor.
* Provided by Google LLC: [Google Cloud Terms of Service](https://cloud.google.com/terms), [Privacy Policy](https://policies.google.com/privacy).

= WordPress AI Client =

Used for automatic translation when "KI (WordPress AI Client)" is selected as the translation service. Jinx Translate does not contact an AI provider itself: it hands the request to the AI Client built into WordPress, which sends it to the provider you configured under **Settings → Connectors** (e.g. OpenAI, Anthropic or Google).

* Data sent: the texts to be translated, the source and target language, the title of the page or the name of the text domain being translated, your custom AI instructions and short context hints (e.g. the block or field a text comes from).
* When: only when you start an automatic translation in the editor.
* The terms of use and privacy policy of the provider you configured in the Connectors apply.

= WordPress.org language packs =

When you create a language or open the Jinx Translate admin pages (as a user allowed to install languages), missing official language packs for WordPress, your theme and plugins are installed through the regular WordPress update mechanism from wordpress.org ([Privacy Policy](https://wordpress.org/about/privacy/)).

== Installation ==

1. Upload and activate the plugin.
2. Under **Jinx Translate → Languages**, create the languages and mark one of them as the base language (the language of the originals).
3. Under **Jinx Translate → Settings**, choose the address format and the translatable post types. For AI translation, select a service under "Translation & AI".
4. Add the language switcher as a block, widget or to the menu.
5. Translate content via **Translate content**, the "Languages" column in the post lists or the box in the block editor.

== Frequently Asked Questions ==

= What happens to my translations if I delete the plugin? =

Translated pages and posts are kept as regular content. Only the settings and the translations of theme and plugin texts are deleted.

= Do I have to translate every text myself? =

No. With an AI service configured, whole pages or text domains can be translated automatically. Texts from WordPress, themes and well-known plugins also come from the official language packs.

= Can I send translations to a translation agency? =

Yes, via the XLIFF export. The translated file is then simply imported again.

== Notes ==

* The automatic language detection redirects visitors based on their browser language. Page caches deliver already cached pages without this redirect – for the best cache performance it is recommended to keep the detection switched off and rely on the language switcher.
* Texts that plugins store in their own settings (e.g. email subject lines or the organisation name in Rank Math) cannot be translated per language.

== Screenshots ==

1. Translation editor: the original on the left, the translation on the right – organised into General, Content and further fields.
2. Formatted text is translated in a small text editor, the formatting of the original can be applied with one click.
3. String translation for texts from themes and plugins with domain selection, search and AI.
4. The "Languages" column shows the state of every translation in the post lists.
5. Define per post type which further fields are translated, copied or taken from the original.
6. XLIFF export and import for translation agencies and translation tools.
7. Translated product page with language switcher in the menu.

== Changelog ==

= 1.3.0 =
* Improved: admin scripts and styles are loaded as files and only on the screens that need them
* Improved: stricter nonce checks and input sanitization; translations of users without the unfiltered_html capability are filtered
* Improved: without configured languages the site language of WordPress is used instead of German, and lists are no longer filtered
* Improved: external services (DeepL, Google Cloud Translation, WordPress AI Client) are documented with terms and privacy links
* Fixed: filtering by content type in "Translate content" failed to load the page
* Removed: bundled translation files, translations come from translate.wordpress.org

= 1.2.0 =
* New: XLIFF export and import for content, texts and categories
* New: Translation of categories, tags and product categories including their own addresses
* New: WordPress, theme and plugins speak the language of the page (automatic language packs)
* New: hreflang tags, language filter for blog, archives, search and feeds
* New: Compatibility with WooCommerce, Rank Math, Yoast SEO, cache plugins and multisite
* New: Metadata per post type (not translatable, copy, translate)
* New: "Languages" column in the post lists, language filter in the admin bar
* New: Site title and tagline translatable
* Improved: significantly fewer database queries in the frontend
* Fixed: categories were lost in translations, search found nothing in the base language

= 1.1.0 =
* New: Translation editor with AI support for content and strings
* New: Language switcher as block, widget, shortcode and in the menu
* New: Translatable addresses and metadata

= 1.0.0 =
* Initial release
