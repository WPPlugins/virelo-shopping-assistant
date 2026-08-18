=== Virelo – Shopping Assistant for WooCommerce ===
Contributors: aamir099, amiriqbalkhan
Tags: woocommerce, shopping assistant, product search, natural language, catalog
Requires at least: 6.7
Tested up to: 7.0
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Natural-language product finder for WooCommerce. Grounded recommendations from your live catalog.

== Description ==

Virelo – Shopping Assistant for WooCommerce lets shoppers describe what they want in plain language and receive product recommendations from your **live catalog**, with match reasons and working product links.

This plugin is an independent product and is not affiliated with or endorsed by Automattic or WooCommerce.

**Shopper experience**

* Natural-language search and multi-turn chat
* Clarifying questions when intent is unclear
* Grounded answers — only products from your indexed catalog
* Live price and stock at render time
* Floating bubble, search bar, Ask Virelo button, and embedded panel
* Optional voice input (Web Speech API)
* Add to cart for simple in-stock products

**Store owner tools**

* Multi-provider AI via your API key, or WordPress AI Client connectors when available (WordPress 7.0+)
* Hybrid in-database retrieval (no external vector database required)
* Analytics and unmatched-demand insights
* Customizable widget title and accent color
* Optional “Powered by Virelo” attribution (off by default; enable only if you want it)
* Abuse-protection rate limits (configurable)

This plugin sends data to an external AI provider **only after** you configure credentials and when a feature is used (reindex or shopper query). It does not phone home to the plugin author.

== Installation ==

1. Upload the plugin ZIP via **Plugins → Add New → Upload Plugin**, or install from WordPress.org.
2. Activate the plugin (WooCommerce must be active).
3. Go to **WooCommerce → Virelo**.
4. Choose your AI provider, enter your API key, and save — or configure a WordPress AI connector on WordPress 7.0+.
5. Click **Reindex Catalog** and wait until indexing finishes.
6. Visit the storefront — the floating assistant appears when enabled, or place shortcodes / the block.

== Frequently Asked Questions ==

= Does this plugin phone home? =

No. Outbound requests go only to the AI provider (or custom API base) you configure, optionally to WordPress AI connectors on WordPress 7.0+, and optionally to a webhook URL you set. Nothing is sent to the plugin author’s servers.

= What data is sent to the AI provider? =

Product titles, descriptions, and related catalog text may be sent when indexing/embeddings run. Shopper search prompts and short catalog snippets may be sent when Virelo answers a query. This happens only after you save credentials and use those features.

= Who pays for AI API usage? =

You do. Queries use your provider API key or site AI connectors. Configure abuse-protection rate limits under **WooCommerce → Virelo** to reduce runaway traffic.

= Is “Powered by Virelo” shown on the storefront? =

No, not by default. Attribution is optional and off until you enable **Show “Powered by Virelo” attribution** under **WooCommerce → Virelo → Settings**.

= Which shortcodes are available? =

`[virelo type="search"]`, `[virelo type="button"]`, `[virelo type="panel"]`, and `[virelo type="floating"]`.

== Screenshots ==

1. Storefront shopping assistant chat with a grounded product recommendation card.

== Changelog ==

= 1.0.0 =
* Initial WordPress.org submission as Virelo – Shopping Assistant for WooCommerce
* Unique virelo_ prefix for classes, options, tables, REST, shortcodes, and assets
* Prefer WordPress AI Client for chat when available; embeddings via configured providers
* Abuse-protection rate limits only (no commercial query caps or license locks)
* REST nonce required for chat query and click endpoints
* Optional “Powered by Virelo” attribution is opt-in and off by default

== Upgrade Notice ==

= 1.0.0 =
Fresh identity and storage keys. Re-enter your API key and reindex the catalog after updating.

== External services ==

This plugin connects to external services that **you** choose and configure. It does **not** send data until credentials (or a webhook URL) are saved and a feature is used (catalog reindex or shopper chat/search). No requests are made to the plugin author’s servers.

**OpenAI**

* Why: optional AI chat and embeddings provider.
* When: only after an administrator selects OpenAI, saves an API key, and reindexes or a shopper uses Virelo.
* Data transmitted: product titles, descriptions, and related catalog fields for embeddings; shopper prompts (up to 500 characters) and short catalog candidate snippets for chat.
* Endpoint: `https://api.openai.com/v1`
* Terms of Service: https://openai.com/policies/terms-of-use
* Privacy Policy: https://openai.com/policies/privacy-policy

**Anthropic Claude**

* Why: optional AI chat provider (embeddings may use local hashing or another configured embedding mode).
* When: only after an administrator selects Claude, saves an API key, and a shopper uses Virelo (or related configured features).
* Data transmitted: shopper conversation messages and product/catalog snippets required for grounded recommendations.
* Endpoint: `https://api.anthropic.com/v1`
* Terms of Service: https://www.anthropic.com/legal/consumer-terms
* Privacy Policy: https://www.anthropic.com/legal/privacy

**Google Gemini**

* Why: optional AI chat and embeddings via Gemini’s OpenAI-compatible endpoint.
* When: only after an administrator selects Gemini, saves credentials, and reindexes or a shopper uses Virelo.
* Data transmitted: catalog text for embeddings; shopper prompts and candidate product snippets for chat.
* Endpoint: `https://generativelanguage.googleapis.com/v1beta/openai`
* Terms of Service: https://ai.google.dev/gemini-api/terms
* Privacy Policy: https://policies.google.com/privacy

**LongCat**

* Why: optional AI chat provider (`https://api.longcat.chat/openai/v1`).
* When: only after an administrator selects LongCat, saves an API key (and any required configuration), and a shopper uses Virelo or another feature that calls the chat API. No LongCat requests occur until then.
* Data transmitted: conversation messages; product information and catalog candidate snippets required to generate grounded AI responses; model and request parameters needed for the API call.
* Terms of Service: https://longcat.chat/platform/private/
* Privacy Policy: https://longcat.chat/platform/private/POLICY.html

**OpenRouter**

* Why: optional AI chat and embeddings gateway to models you choose in settings.
* When: only after an administrator selects OpenRouter, saves an API key, and reindexes or a shopper uses Virelo.
* Data transmitted: catalog text for embeddings; shopper prompts and product snippets for chat.
* Endpoint: `https://openrouter.ai/api/v1`
* Terms of Service: https://openrouter.ai/terms
* Privacy Policy: https://openrouter.ai/privacy

**Custom OpenAI-compatible API base**

* Why: optional merchant-entered HTTPS base URL compatible with OpenAI-style chat/embeddings APIs.
* When: only after an administrator enters the base URL and credentials and uses reindex or chat.
* Data transmitted: same categories as above (catalog text and/or shopper prompts and product snippets), sent to the host you configure.
* Terms / Privacy: governed by the service behind the URL you enter; review that provider’s policies before use.

**WordPress AI Client connectors (WordPress 7.0+)**

* Why: optional site-level AI connectors configured in WordPress instead of (or alongside) a direct provider API key.
* When: only when connectors are available/configured on the site and Virelo uses them for a chat request.
* Data transmitted: shopper prompts and catalog candidate snippets required for grounded answers, via the connectors you enable in WordPress.
* Terms / Privacy: follow the policies of each connector/provider configured on your WordPress site.

**Optional merchant webhook**

* Why: notify your own systems about search-related events.
* When: only after an administrator saves a webhook HTTPS URL and a configured feature fires the webhook.
* Data transmitted: anonymized search-related payload for your own integrations.
* Terms / Privacy: your destination URL; you control that endpoint.

Fonts (Outfit) are bundled locally under the SIL Open Font License. No remote font CDN is used.

== Privacy ==

* Shopper search text and session tokens may be stored in your WordPress database for analytics for up to 90 days.
* Search text may be sent to your configured AI provider as described under External services.
* Use **Tools → Export Personal Data** / **Erase Personal Data** for users who have an associated Virelo session token.
* Suggested privacy policy text is registered with WordPress via the Privacy Policy guide.
* Store owners should also review their AI provider’s privacy policy and disclose Virelo on their storefront privacy page.
