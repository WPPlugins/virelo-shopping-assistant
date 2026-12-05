=== Virelo – Shopping Assistant for WooCommerce ===
Contributors: aamir099
Tags: woocommerce, shopping assistant, product search, chatbot, agency
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Install, brand, test, and hand over a WooCommerce shopping assistant. Local search or your own AI connection; no Virelo subscription.

== Description ==

Virelo helps agencies deliver a shopping assistant on each client's WooCommerce site. Configure the store, index its catalog, select policy sources, test representative questions, and export a handover report.

Virelo is free. Local product search works without an AI account. Optional AI uses credentials supplied by the store owner, who pays any provider charges. There is no hosted agency account, author telemetry, commercial feature lock, or remote executable code.

This is an independent plugin, not affiliated with or endorsed by Automattic or WooCommerce.

**For shoppers**

* Product discovery with SKU matching, merchant synonyms, budgets, color exclusions, sizes, explicit category/global-attribute filters, and follow-up preferences.
* Live WooCommerce prices, availability, product attributes, and links.
* Simple products and published variations; comparisons of up to three products.
* Explicit cart add, quantity update, and removal through the WooCommerce Store API.
* Answers from selected published policy pages and merchant FAQs, with source evidence. Unsupported policies are declined.
* Floating, search, button, embedded-panel, shortcode, and block placements sharing one conversation.
* Keyboard-accessible drawer/mobile sheet, removable preferences, retry, cancellation, and session deletion.
* Optional browser voice input, disabled by default.

**For agencies and store owners**

* Overview, Assistant, Knowledge, Catalog, Test Lab, Reports, and Settings workspace inside WooCommerce.
* Separate chat and embedding connections, explicit model selection, and local-search fallback.
* Resumable catalog replacement, progress diagnostics, exclusions, retries, and cancellation.
* Versioned JSON presets with reviewed differences and destination page mapping. Presets exclude credentials, customer data, conversations, and product/page IDs.
* Repeatable questions with expected products and constraints, citations, and latency.
* Aggregate usage and successful cart-action counts; optional conversation analytics.
* Printable HTML/CSV handover reports and local WP-CLI commands.
* Administrator-only credentials, external destinations, privacy settings, and imports. Shop managers receive operational access.

Search parsing is strongest for English shopping phrases. Product text and Unicode are supported; merchants can add synonyms. Performance depends on catalog structure, vector dimensions, database, and hosting. Test your own catalog before enabling the assistant.

== Installation ==

1. Install and activate WooCommerce, then install and activate Virelo.
2. Open **WooCommerce → Virelo → Overview** and check the environment.
3. Keep local search, or choose a connection mode, explicitly enable AI, enter that provider's credentials, select a supported model, and test the connection.
4. Open **Catalog**, build the index, and resolve failures.
5. Select published policy pages/FAQs under **Knowledge**. Set branding, placement, starter questions, and contact link under **Assistant**.
6. Run representative questions in **Test Lab**, review product matches and policy sources, and save a handover report.
7. Explicitly enable the storefront assistant. Fresh installs start disabled; upgrades preserve the prior enabled state.

== Frequently Asked Questions ==

= Is an AI key required? =

No. Local lexical product search, selected policy excerpts, comparisons, and cart controls work without an AI key. Semantic ranking and AI product selection require an explicitly enabled connection. Provider failures and budget exhaustion fall back to local search.

= Which AI providers are supported? =

OpenAI, Anthropic, Google Gemini's OpenAI-compatible endpoint, LongCat, OpenRouter, a merchant-selected HTTPS OpenAI-compatible endpoint, or an explicit WordPress AI connector when the installed WordPress version and connector support it. Chat and embeddings have independent settings and credentials. Anthropic and LongCat use local search unless a separate embedding provider is configured. Models must support the selected text/JSON or embedding protocol; not every model offered by a provider does.

= Can Virelo place orders or look up orders? =

No. Shoppers explicitly operate cart controls. Normal simple/variable products are supported; other product types link to their product pages. Checkout, order tracking, support inboxes, image search, and a hosted agency dashboard are outside this release.

= Does AI invent prices or store policies? =

Model output can select only allowlisted product IDs. Prices, stock, attributes, and cart actions come from WooCommerce. Policy answers are extracts from selected, currently published pages or approved FAQs. Missing information is shown as missing. Review the store's content and test results before handover.

= Can I remove attribution? =

Attribution is off by default and appears only when explicitly enabled. The published 1.0.1 show_branding preference is preserved on upgrade.

= Which shortcodes and block are available? =

`[virelo type="search"]`, `[virelo type="button" label="Ask Virelo"]`, `[virelo type="panel"]`, and `[virelo type="floating"]`. The block name remains `virelo/assistant`.

= How do budgets work? =

Configurable session/IP/site request limits, concurrency limits, daily AI request limits, and conservative token reservations protect usage. Reported tokens replace reservations when available. These are operational controls, not a provider invoice or guaranteed monetary spending cap. No paid upgrade is required to change limits.

= How do I build the plugin? =

The ZIP contains readable PHP, JavaScript modules, and CSS. No minification or compilation is required for runtime. Development uses locked npm/Composer dependencies; run `npm ci`, `composer install`, `npm run check`, and `python3 scripts/package.py` from the source workspace. WordPress supplies React/components/i18n. Development dependencies are excluded from the release ZIP.

== Screenshots ==

1. Agency overview with setup readiness, catalog state, and environment checks.
2. Assistant branding and desktop/mobile preview.
3. Selected store knowledge and merchant FAQs.
4. Catalog diagnostics and reindex controls.
5. Repeatable Test Lab questions and evidence.
6. Aggregate usage and handover reports.
7. Mobile shopping assistant with live product facts and unobstructed cart controls.

== Changelog ==

= 2.0.0 =
* Redesigned agency workspace and shared accessible storefront assistant.
* Added portable presets, source mapping, repeatable tests, reports, and WP-CLI operations.
* Added local search without credentials, explicit independent AI connections, and bounded model-output validation.
* Corrected FULLTEXT bindings, simple/variation retrieval, incompatible vectors, stale eligibility, and follow-up constraints.
* Added additive upgrades, provider-bound secrets, session ownership, atomic limits, retention, and complete paginated privacy tools.
* Rebuilt indexing with resumable replacement generations and truthful failure status.
* Added verified Store API cart actions, comparison, failure recovery, and per-result attribution.
* Preserved opt-in branding, existing placements/block/routes, and the HTTP timeout filter.

= 1.0.1 =
* Published maintenance release with opt-in attribution and configurable HTTP timeout.

= 1.0.0 =
* Initial Virelo release.

== Upgrade Notice ==

= 2.0.0 =
Back up first. Settings, keys, attribution, and enabled state are preserved. Review connections, rebuild the catalog, and run Test Lab. Browser integrations now require session bootstrap/proof. See the source upgrade guide for details.

== External services ==

**Explicit enablement and data flow**

Fresh installs use local search and make no AI requests. Saving credentials alone does not enable AI. An administrator must enable AI and choose the connection. Connection tests, Test Lab, shopper queries, and catalog indexing can then call the configured services. No request is silently redirected to a different provider by Virelo.

For chat, Virelo transmits the shopper's message (up to 500 characters), normalized preferences, bounded recent conversation when history is enabled, and candidate product IDs/titles/attributes. It requests product selection, not prose policies or prices. For embeddings, it transmits catalog titles, descriptions, SKUs, categories, tags, and attributes when indexing changed products, and normalized search text during retrieval. Embeddings are stored in the site's database. Policy excerpts are answered locally. Connection tests send a small test prompt/text. API authentication credentials are sent server-side to the selected endpoint. Virelo does not intentionally send customer names, email addresses, orders, or cart contents to AI; shopper-entered text can contain personal information.

* **OpenAI:** `https://api.openai.com/v1/chat/completions` and `/embeddings`. Used for optional selection/embeddings. [Terms](https://openai.com/policies/services-agreement/) and [Privacy](https://openai.com/policies/privacy-policy/).
* **Anthropic:** `https://api.anthropic.com/v1/messages`. Used for optional product selection. [Terms](https://www.anthropic.com/legal/commercial-terms) and [Privacy](https://www.anthropic.com/legal/privacy).
* **Google Gemini:** `https://generativelanguage.googleapis.com/v1beta/openai/chat/completions` and `/embeddings`. Used for optional selection/embeddings. [Terms](https://ai.google.dev/gemini-api/terms) and [Privacy](https://policies.google.com/privacy).
* **LongCat:** `https://api.longcat.chat/openai/v1/chat/completions`. Used for optional product selection. [API terms](https://longcat.chat/platform/private/) and [API privacy](https://longcat.ai/platform/private/policy).
* **OpenRouter:** `https://openrouter.ai/api/v1/chat/completions` and `/embeddings`, when the selected model supports them. OpenRouter may route data to its upstream model providers under its policies. [Terms](https://openrouter.ai/terms) and [Privacy](https://openrouter.ai/privacy).
* **Custom OpenAI-compatible service:** the public HTTPS base URL explicitly entered by the administrator, with `/chat/completions` or `/embeddings` appended. The destination and its terms/privacy policy depend on the merchant's service. Obtain and disclose those policies before enabling it. Private-network addresses and authenticated redirects are blocked.
* **WordPress AI connectors:** only in explicit WordPress-connector mode, using the administrator-selected connector and model. The installed connector determines its endpoint, credentials, transport, terms, and privacy policy. The same bounded chat data is supplied to that connector. Review and disclose that connector's service policies; Virelo does not silently switch connectors.

**Optional merchant webhook**

An administrator must save a public HTTPS URL and explicitly enable the webhook. After a shopper query completes, Virelo sends `virelo.query_completed`, returned product IDs/count, and a UTC timestamp to that URL. No prompt, conversation, session identifier, or credential is included. Its purpose is the merchant's own integration; destination terms and privacy depend on the configured service. Requests do not follow redirects. Disclose the destination before enabling it.

**Optional browser speech recognition**

Voice is off by default. If the merchant enables it and a shopper accepts the disclosure and uses the microphone, the browser's speech-recognition implementation may transmit audio to its vendor. Virelo does not receive or store the audio; the transcript becomes a normal shopper message. Availability, endpoint, terms, and retention depend on the browser/vendor. For Chrome see [Google terms](https://policies.google.com/terms) and [Privacy](https://policies.google.com/privacy). There is no bundled speech service or remote font.

== Privacy ==

* A random HttpOnly SameSite session cookie protects the shopper's conversation. Only its hash is stored in the database. It expires after 24 hours; sessions are not authenticated by public WordPress nonces alone.
* Bounded operational history is retained for up to 24 hours by default and can be disabled. Query/click attribution is retained for up to 24 hours by default without raw query text. Scheduled deletion depends on WordPress cron running; expired sessions cannot be reused.
* Aggregate daily counts contain no conversation text. Optional conversation analytics are off by default; if enabled, query text is retained for 30 days by default (configurable 1–90 days). No author telemetry is collected.
* Logged-in records are associated with the WordPress account and included in paginated Tools → Export/Erase Personal Data. Guest users can delete their current owned session and its query/click records from the assistant. Guests are not associated with an email address.
* Deactivation stops plugin jobs and retains data. Uninstall removes only Virelo-owned tables/options unless the administrator has explicitly selected retention in Settings.
* Add the configured AI services, optional integrations, retention choices, and contact details to the store's privacy policy before enabling the storefront assistant.
