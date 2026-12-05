/* Virelo merchant workspace. Uses WordPress's React and components. */
(function () {
  "use strict";
  const { createElement: h, useState, useEffect, useRef } = wp.element;
  const { Button, Spinner } = wp.components;
  const { __ } = wp.i18n;
  const cfg = window.vireloAdmin;
  if (!cfg || !document.getElementById("virelo-admin-app")) return;
  const tabs = [
    ["overview", __("Overview", "virelo-shopping-assistant")],
    ["assistant", __("Assistant", "virelo-shopping-assistant")],
    ["knowledge", __("Knowledge", "virelo-shopping-assistant")],
    ["catalog", __("Catalog", "virelo-shopping-assistant")],
    ["tests", __("Test Lab", "virelo-shopping-assistant")],
    ["reports", __("Reports", "virelo-shopping-assistant")],
    ["settings", __("Settings", "virelo-shopping-assistant")],
  ];
  const api = async (path, body) => {
    const r = await fetch(cfg.url + path, {
      method: body === undefined ? "GET" : "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/json", "X-WP-Nonce": cfg.nonce },
      ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });
    const data = await r.json().catch(() => null);
    if (!r.ok || !data)
      throw new Error(
        data?.message ||
          __(
            "The request failed. Please try again.",
            "virelo-shopping-assistant",
          ),
      );
    return data;
  };
  const download = (name, text, type = "application/json") => {
    const url = URL.createObjectURL(new Blob([text], { type }));
    const a = document.createElement("a");
    a.href = url;
    a.download = name;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  };
  const csv = (rows) =>
    rows
      .map((row) =>
        row
          .map(
            (v) =>
              '"' +
              String(v ?? "")
                .replace(/^[\s\u0000-\u001f]*[=+@\-]/, "'$&")
                .replaceAll('"', '""') +
              '"',
          )
          .join(","),
      )
      .join("\r\n");
  const card = (title, description, ...children) =>
    h(
      "section",
      { className: "va-section" },
      h(
        "div",
        { className: "va-section-head" },
        h("h2", null, title),
        description && h("p", null, description),
      ),
      ...children,
    );
  const badge = (label, good = true) =>
    h(
      "span",
      { className: "va-badge" + (good ? "" : " va-badge-warn") },
      label,
    );
  const btn = (text, click, variant = "secondary", disabled = false) =>
    h(Button, { variant, onClick: click, disabled }, text);
  const small = (text) => h("p", { className: "va-help" }, text);
  function App() {
    const [tab, setTab] = useState(
      tabs.some(([id]) => id === cfg.tab) ? cfg.tab : "overview",
    );
    const [s, setS] = useState(cfg.settings);
    const saved = useRef(cfg.settings);
    const [dirty, setDirty] = useState({});
    const [diag, setDiag] = useState(cfg.diagnostics);
    const [message, setMessage] = useState(null);
    const [busy, setBusy] = useState(false);
    const [mobile, setMobile] = useState(true);
    const [pageSearch, setPageSearch] = useState("");
    const [catalog, setCatalog] = useState({ rows: [], page: 1 });
    const [catalogSearch, setCatalogSearch] = useState("");
    const [tests, setTests] = useState(cfg.tests);
    const [results, setResults] = useState(cfg.diagnostics.tests || {});
    const [running, setRunning] = useState(false);
    const stop = useRef(false);
    const [reports, setReports] = useState(null);
    const [preset, setPreset] = useState(null);
    const [mapping, setMapping] = useState({});
    const [diff, setDiff] = useState(null);
    const [publicKey, setPublicKey] = useState("");
    const run = async (fn) => {
      setBusy(true);
      setMessage(null);
      try {
        return await fn();
      } catch (e) {
        setMessage({ error: true, text: e.message });
      } finally {
        setBusy(false);
      }
    };
    const change = (key, value) => {
      setS((v) => ({ ...v, [key]: value }));
      setDirty((v) => ({ ...v, [key]: value }));
    };
    const save = () =>
      run(async () => {
        const r = await api("settings", dirty);
        setS(r.settings);
        saved.current = r.settings;
        setDirty({});
        if (r.generated_public_key) setPublicKey(r.generated_public_key);
        setMessage({
          text: r.reindex_required
            ? __(
                "Settings saved. Rebuild the catalog to use the new search configuration.",
                "virelo-shopping-assistant",
              )
            : __("Settings saved.", "virelo-shopping-assistant"),
        });
        setDiag(await api("diagnostics"));
      });
    const navigate = (id) => {
      setTab(id);
      const url = new URL(location.href);
      url.searchParams.set("tab", id);
      history.replaceState({}, "", url);
    };
    const control = (key, label, type = "text", help = "", options = null) =>
      h(
        "label",
        { className: "va-field", key },
        h("span", null, label),
        options
          ? h(
              "select",
              {
                value: s[key] ?? "",
                onChange: (e) => change(key, e.target.value),
              },
              ...options.map(([v, text]) =>
                h("option", { key: v, value: v }, text),
              ),
            )
          : type === "textarea"
            ? h("textarea", {
                rows: 3,
                value: s[key] ?? "",
                onChange: (e) => change(key, e.target.value),
              })
            : h("input", {
                type,
                value: s[key] ?? "",
                autoComplete: type === "password" ? "new-password" : undefined,
                onChange: (e) =>
                  change(
                    key,
                    type === "number" ? Number(e.target.value) : e.target.value,
                  ),
              }),
        help && h("small", null, help),
      );
    const toggle = (key, label, help = "") =>
      h(
        "label",
        { className: "va-toggle", key },
        h("input", {
          type: "checkbox",
          checked: s[key] === "1",
          onChange: (e) => change(key, e.target.checked ? "1" : "0"),
        }),
        h("span", null, label, help && h("small", null, help)),
      );
    const reloadCatalog = (p = 1) =>
      run(async () =>
        setCatalog(
          await api(
            "catalog?page=" +
              p +
              "&search=" +
              encodeURIComponent(catalogSearch),
          ),
        ),
      );
    useEffect(() => {
      if (tab === "catalog") reloadCatalog();
      if (tab === "reports") run(async () => setReports(await api("reports")));
    }, [tab]);
    useEffect(() => {
      if (diag.index?.status !== "running") return;
      const timer = setInterval(
        () =>
          api("diagnostics")
            .then(setDiag)
            .catch(() => {}),
        5000,
      );
      return () => clearInterval(timer);
    }, [diag.index?.status]);
    const indexAction = (action) =>
      run(async () => {
        await api("reindex", { action });
        setDiag(await api("diagnostics"));
      });
    const testAction = async () => {
      stop.current = false;
      setRunning(true);
      try {
        const saved = await api("tests", { tests });
        setTests(saved.tests);
        for (let i = 0; i < saved.tests.length && !stop.current; i++) {
          const r = await api("tests/run", { index: i });
          setResults((v) => ({ ...v, [i]: r }));
        }
      } catch (e) {
        setMessage({ error: true, text: e.message });
      } finally {
        setRunning(false);
      }
    };
    const exportHandover = () =>
      run(async () => {
        const data = await api("handover");
        const esc = (v) =>
          String(v).replace(
            /[&<>"']/g,
            (c) =>
              ({
                "&": "&amp;",
                "<": "&lt;",
                ">": "&gt;",
                '"': "&quot;",
                "'": "&#39;",
              })[c],
          );
        const d = data.diagnostics;
        const rows = [
          [__("Site", "virelo-shopping-assistant"), data.site],
          [__("Generated", "virelo-shopping-assistant"), d.generated_at],
          [__("Plugin", "virelo-shopping-assistant"), d.version],
          ["WordPress", d.wordpress],
          ["WooCommerce", d.woocommerce],
          ["PHP", d.php],
          [__("Indexed rows", "virelo-shopping-assistant"), d.indexed],
          [__("Selected sources", "virelo-shopping-assistant"), d.sources],
          [__("Operating mode", "virelo-shopping-assistant"), d.mode],
          [
            __("Raw conversation analytics", "virelo-shopping-assistant"),
            String(d.raw_analytics),
          ],
        ];
        const html =
          '<!doctype html><html lang="en"><meta charset="utf-8"><title>' +
          esc(data.site) +
          " — Virelo handover</title><style>body{font:16px system-ui;max-width:900px;margin:60px auto;padding:24px;color:#172a28}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:12px;border-bottom:1px solid #ddd}h1{font-size:32px}pre{white-space:pre-wrap}@media print{body{margin:0}}</style><h1>" +
          esc(data.site) +
          "</h1><p>Virelo 2.0 · " +
          esc(__("Agency handover", "virelo-shopping-assistant")) +
          "</p><table>" +
          rows
            .map(
              ([a, b]) =>
                "<tr><th>" + esc(a) + "</th><td>" + esc(b) + "</td></tr>",
            )
            .join("") +
          "</table><h2>" +
          esc(__("Verification questions", "virelo-shopping-assistant")) +
          "</h2>" +
          Object.values(d.tests)
            .map(
              (test) =>
                "<p><strong>" +
                esc(
                  test.passed && !test.review_required
                    ? __("Passed", "virelo-shopping-assistant")
                    : __("Review needed", "virelo-shopping-assistant"),
                ) +
                "</strong> · " +
                esc(test.query) +
                " · " +
                test.latency_ms +
                " ms</p>",
            )
            .join("") +
          "<h2>" +
          esc(__("Before handover", "virelo-shopping-assistant")) +
          "</h2><p>" +
          esc(data.guide) +
          "</p></html>";
        download("virelo-handover.html", html, "text/html");
        download("virelo-handover.csv", csv(rows), "text/csv");
      });
    const overview = () =>
      h(
        "div",
        null,
        h(
          "div",
          { className: "va-intro" },
          h(
            "div",
            null,
            h(
              "span",
              { className: "va-eyebrow" },
              __("STORE READINESS", "virelo-shopping-assistant"),
            ),
            h(
              "h1",
              null,
              __("Ready for your next shopper.", "virelo-shopping-assistant"),
            ),
            h(
              "p",
              null,
              __(
                "Set up, verify, and hand over a shopping assistant that knows this store.",
                "virelo-shopping-assistant",
              ),
            ),
          ),
          h(
            "a",
            {
              className: "va-store-link",
              href: cfg.storeUrl,
              target: "_blank",
              rel: "noopener noreferrer",
            },
            __("Open storefront", "virelo-shopping-assistant"),
            " ↗",
          ),
        ),
        h(
          "div",
          { className: "va-metrics" },
          ...[
            [
              __("Assistant", "virelo-shopping-assistant"),
              diag.enabled
                ? __("Live", "virelo-shopping-assistant")
                : __("Paused", "virelo-shopping-assistant"),
              diag.mode === "local"
                ? __("Local catalog search", "virelo-shopping-assistant")
                : __("AI with local fallback", "virelo-shopping-assistant"),
            ],
            [
              __("Catalog", "virelo-shopping-assistant"),
              Number(diag.indexed).toLocaleString(),
              __("Searchable product rows", "virelo-shopping-assistant"),
            ],
            [
              __("Knowledge", "virelo-shopping-assistant"),
              diag.sources,
              __("Published sources and FAQs", "virelo-shopping-assistant"),
            ],
            [
              __("Test Lab", "virelo-shopping-assistant"),
              diag.test_count,
              __("Saved verification questions", "virelo-shopping-assistant"),
            ],
          ].map(([label, value, note]) =>
            h(
              "div",
              { className: "va-metric", key: label },
              h("span", null, label),
              h("strong", null, value),
              h("small", null, note),
            ),
          ),
        ),
        h(
          "div",
          { className: "va-two-col" },
          card(
            __("Your setup checklist", "virelo-shopping-assistant"),
            __(
              "A repeatable path from installation to client handover.",
              "virelo-shopping-assistant",
            ),
            h(
              "ol",
              { className: "va-checklist" },
              ...[
                [
                  diag.scheduler,
                  __(
                    "Check the store environment",
                    "virelo-shopping-assistant",
                  ),
                  __(
                    "WooCommerce and background indexing are available.",
                    "virelo-shopping-assistant",
                  ),
                  "settings",
                ],
                [
                  true,
                  __(
                    "Choose how the assistant searches",
                    "virelo-shopping-assistant",
                  ),
                  diag.mode === "local"
                    ? __(
                        "Local search is active. No provider credentials required.",
                        "virelo-shopping-assistant",
                      )
                    : __(
                        "Verify both the chat and embedding connections.",
                        "virelo-shopping-assistant",
                      ),
                  "settings",
                ],
                [
                  diag.indexed > 0,
                  __("Prepare the catalog", "virelo-shopping-assistant"),
                  __(
                    "Build the index and review missing product attributes.",
                    "virelo-shopping-assistant",
                  ),
                  "catalog",
                ],
                [
                  diag.sources > 0,
                  __("Add the store’s policies", "virelo-shopping-assistant"),
                  __(
                    "Choose published pages and add approved FAQ answers.",
                    "virelo-shopping-assistant",
                  ),
                  "knowledge",
                ],
                [
                  Object.values(results).some(
                    (r) => r.passed && !r.review_required,
                  ),
                  __(
                    "Verify real shopping questions",
                    "virelo-shopping-assistant",
                  ),
                  __(
                    "Save expected products and run the Test Lab.",
                    "virelo-shopping-assistant",
                  ),
                  "tests",
                ],
                [
                  diag.enabled,
                  __("Enable the storefront", "virelo-shopping-assistant"),
                  __(
                    "Check a full conversation and cart action before handover.",
                    "virelo-shopping-assistant",
                  ),
                  "assistant",
                ],
              ].map(([done, label, note, target], i) =>
                h(
                  "li",
                  { key: label },
                  h(
                    "span",
                    { className: "va-step" + (done ? " va-step-done" : "") },
                    done ? "✓" : i + 1,
                  ),
                  h(
                    "div",
                    null,
                    h(
                      "button",
                      {
                        className: "va-text-button",
                        onClick: () => navigate(target),
                      },
                      label,
                    ),
                    h("p", null, note),
                  ),
                ),
              ),
            ),
            btn(
              __("Download handover report", "virelo-shopping-assistant"),
              exportHandover,
            ),
          ),
          card(
            __("Environment", "virelo-shopping-assistant"),
            __(
              "Local diagnostics. No data is sent to Virelo.",
              "virelo-shopping-assistant",
            ),
            h(
              "dl",
              { className: "va-facts" },
              ...[
                ["WordPress", diag.wordpress],
                ["WooCommerce", diag.woocommerce],
                ["PHP", diag.php],
                [
                  __("Catalog index", "virelo-shopping-assistant"),
                  diag.index?.status || __("Idle", "virelo-shopping-assistant"),
                ],
                [
                  __("Search engine", "virelo-shopping-assistant"),
                  diag.fulltext
                    ? __(
                        "FULLTEXT + semantic options",
                        "virelo-shopping-assistant",
                      )
                    : __("Lexical scan fallback", "virelo-shopping-assistant"),
                ],
                [
                  __("Conversation analytics", "virelo-shopping-assistant"),
                  diag.raw_analytics
                    ? __("Enabled", "virelo-shopping-assistant")
                    : __("Off", "virelo-shopping-assistant"),
                ],
              ].flatMap(([k, v]) => [
                h("dt", { key: k }, k),
                h("dd", { key: k + "v" }, v),
              ]),
            ),
            small(
              __(
                "The 10,000-row capacity target must be verified on your hosting environment.",
                "virelo-shopping-assistant",
              ),
            ),
          ),
        ),
      );
    const assistant = () =>
      h(
        "div",
        { className: "va-two-col va-assistant-layout" },
        h(
          "div",
          null,
          card(
            __("Assistant identity", "virelo-shopping-assistant"),
            __(
              "Use the client’s store name and a readable accent.",
              "virelo-shopping-assistant",
            ),
            control(
              "widget_title",
              __("Assistant name", "virelo-shopping-assistant"),
            ),
            control(
              "accent_color",
              __("Accent color", "virelo-shopping-assistant"),
              "color",
            ),
            toggle(
              "widget_enabled",
              __(
                "Enable the storefront assistant",
                "virelo-shopping-assistant",
              ),
              __(
                "This also controls access to shopping queries.",
                "virelo-shopping-assistant",
              ),
            ),
            toggle(
              "show_floating",
              __("Show the floating launcher", "virelo-shopping-assistant"),
            ),
            control(
              "auto_search_location",
              __("Automatic search placement", "virelo-shopping-assistant"),
              "text",
              "",
              [
                [
                  "none",
                  __("No automatic search bar", "virelo-shopping-assistant"),
                ],
                [
                  "body_open",
                  __("At the start of the page", "virelo-shopping-assistant"),
                ],
              ],
            ),
            control(
              "placement_mode",
              __("Placement mode", "virelo-shopping-assistant"),
              "text",
              "",
              [
                [
                  "both",
                  __("Floating and embedded", "virelo-shopping-assistant"),
                ],
                ["floating", __("Floating", "virelo-shopping-assistant")],
                ["embedded", __("Embedded", "virelo-shopping-assistant")],
              ],
            ),
          ),
          card(
            __("Conversation starters", "virelo-shopping-assistant"),
            __(
              "Leave empty to use categories from the catalog.",
              "virelo-shopping-assistant",
            ),
            h(
              "label",
              { className: "va-field" },
              h(
                "span",
                null,
                __(
                  "One question per line, up to six",
                  "virelo-shopping-assistant",
                ),
              ),
              h("textarea", {
                rows: 5,
                value: (s.starter_questions || []).join("\n"),
                onChange: (e) =>
                  change("starter_questions", e.target.value.split("\n")),
              }),
            ),
          ),
          cfg.admin &&
            card(
              __("Disclosure and contact", "virelo-shopping-assistant"),
              __(
                "Help shoppers understand the assistant and reach a person.",
                "virelo-shopping-assistant",
              ),
              control(
                "contact_url",
                __("Store contact page", "virelo-shopping-assistant"),
                "url",
              ),
              toggle(
                "show_branding",
                __("Show “Powered by Virelo”", "virelo-shopping-assistant"),
              ),
              toggle(
                "voice_enabled",
                __("Allow optional voice input", "virelo-shopping-assistant"),
                __(
                  "Browser speech recognition may use the browser vendor’s external service. Shoppers must choose to start it.",
                  "virelo-shopping-assistant",
                ),
              ),
            ),
          card(
            __("Embed in the store", "virelo-shopping-assistant"),
            __(
              "Use the block editor or a shortcode.",
              "virelo-shopping-assistant",
            ),
            ...[
              '[virelo type="panel"]',
              '[virelo type="search"]',
              '[virelo type="button"]',
            ].map((code) =>
              h("code", { className: "va-code", key: code }, code),
            ),
          ),
        ),
        h(
          "aside",
          { className: "va-preview-area" },
          h(
            "div",
            { className: "va-preview-toolbar" },
            h(
              "strong",
              null,
              __("Live appearance preview", "virelo-shopping-assistant"),
            ),
            btn(
              mobile
                ? __("Desktop", "virelo-shopping-assistant")
                : __("Mobile", "virelo-shopping-assistant"),
              () => setMobile(!mobile),
              "tertiary",
            ),
          ),
          h(
            "div",
            {
              className: "va-preview" + (mobile ? " va-preview-mobile" : ""),
              style: { "--va-preview-accent": s.accent_color },
            },
            h(
              "div",
              { className: "va-preview-head" },
              h("span", { className: "va-preview-mark" }, "V"),
              h(
                "div",
                null,
                h("strong", null, s.widget_title || cfg.site),
                h(
                  "small",
                  null,
                  __("Shopping assistant", "virelo-shopping-assistant"),
                ),
              ),
              h("span", { "aria-hidden": true }, "×"),
            ),
            h(
              "div",
              { className: "va-preview-body" },
              h(
                "span",
                { className: "va-eyebrow" },
                __("A LITTLE HELP FINDING IT", "virelo-shopping-assistant"),
              ),
              h(
                "h3",
                null,
                __("What are you looking for?", "virelo-shopping-assistant"),
              ),
              h(
                "p",
                null,
                __(
                  "Tell me what matters: a budget, a size, or a good place to start.",
                  "virelo-shopping-assistant",
                ),
              ),
              ...cfg.preview.map((p) =>
                h(
                  "div",
                  { className: "va-preview-product", key: p.id },
                  h("img", { src: p.image, alt: "", width: 64, height: 76 }),
                  h(
                    "div",
                    null,
                    h("strong", null, p.title),
                    h("p", null, p.price_text),
                    h(
                      "small",
                      null,
                      p.reason ||
                        __(
                          "From this store’s catalog",
                          "virelo-shopping-assistant",
                        ),
                    ),
                  ),
                ),
              ),
            ),
            h(
              "div",
              { className: "va-preview-compose" },
              h(
                "span",
                null,
                __("Describe what you need…", "virelo-shopping-assistant"),
              ),
              h("span", null, "↑"),
            ),
            h(
              "p",
              { className: "va-preview-disclosure" },
              s.connection_mode === "local"
                ? __("Local catalog search", "virelo-shopping-assistant")
                : __(
                    "AI assisted · Live store facts",
                    "virelo-shopping-assistant",
                  ),
            ),
          ),
          small(
            __(
              "Preview uses actual catalog items. Run shopping questions in the Test Lab.",
              "virelo-shopping-assistant",
            ),
          ),
        ),
      );
    const knowledge = () =>
      !cfg.admin
        ? card(
            __("Store knowledge", "virelo-shopping-assistant"),
            __(
              "An administrator manages policy sources and approved answers.",
              "virelo-shopping-assistant",
            ),
            h(
              "p",
              null,
              diag.sources +
                " " +
                __("sources configured.", "virelo-shopping-assistant"),
            ),
          )
        : h(
            "div",
            { className: "va-two-col" },
            card(
              __("Published policy pages", "virelo-shopping-assistant"),
              __(
                "Only selected, currently public pages can be quoted. Private or removed pages stop being used.",
                "virelo-shopping-assistant",
              ),
              h("input", {
                type: "search",
                className: "va-search",
                placeholder: __("Filter pages…", "virelo-shopping-assistant"),
                "aria-label": __("Filter pages", "virelo-shopping-assistant"),
                value: pageSearch,
                onChange: (e) => setPageSearch(e.target.value),
              }),
              h(
                "div",
                { className: "va-page-list" },
                ...cfg.pages
                  .filter((p) =>
                    p.title.toLowerCase().includes(pageSearch.toLowerCase()),
                  )
                  .map((p) =>
                    h(
                      "label",
                      { className: "va-page-option", key: p.id },
                      h("input", {
                        type: "checkbox",
                        checked: (s.knowledge_pages || []).includes(p.id),
                        onChange: (e) =>
                          change(
                            "knowledge_pages",
                            e.target.checked
                              ? [...(s.knowledge_pages || []), p.id]
                              : (s.knowledge_pages || []).filter(
                                  (id) => id !== p.id,
                                ),
                          ),
                      }),
                      h(
                        "span",
                        null,
                        p.title,
                        h(
                          "small",
                          null,
                          __("Updated", "virelo-shopping-assistant") +
                            " " +
                            p.modified,
                        ),
                      ),
                    ),
                  ),
              ),
              small(
                __(
                  "Up to 200 published pages are shown. Review the date and contents before selecting a page.",
                  "virelo-shopping-assistant",
                ),
              ),
            ),
            card(
              __("Approved answers", "virelo-shopping-assistant"),
              __(
                "Write store-specific answers. They are quoted as store FAQs.",
                "virelo-shopping-assistant",
              ),
              ...(s.faqs || []).map((faq, i) =>
                h(
                  "div",
                  { className: "va-faq", key: i },
                  h(
                    "label",
                    { className: "va-field" },
                    __("Question", "virelo-shopping-assistant"),
                    h("input", {
                      value: faq.question,
                      onChange: (e) =>
                        change(
                          "faqs",
                          s.faqs.map((f, j) =>
                            j === i ? { ...f, question: e.target.value } : f,
                          ),
                        ),
                    }),
                  ),
                  h(
                    "label",
                    { className: "va-field" },
                    __("Answer", "virelo-shopping-assistant"),
                    h("textarea", {
                      rows: 4,
                      value: faq.answer,
                      onChange: (e) =>
                        change(
                          "faqs",
                          s.faqs.map((f, j) =>
                            j === i ? { ...f, answer: e.target.value } : f,
                          ),
                        ),
                    }),
                  ),
                  btn(
                    __("Remove answer", "virelo-shopping-assistant"),
                    () =>
                      change(
                        "faqs",
                        s.faqs.filter((_, j) => j !== i),
                      ),
                    "tertiary",
                  ),
                ),
              ),
              btn(__("Add an answer", "virelo-shopping-assistant"), () =>
                change("faqs", [
                  ...(s.faqs || []),
                  { question: "", answer: "" },
                ]),
              ),
            ),
          );
    const catalogView = () =>
      h(
        "div",
        null,
        card(
          __("Catalog health", "virelo-shopping-assistant"),
          __(
            "A replacement index becomes active only after every product has been processed successfully.",
            "virelo-shopping-assistant",
          ),
          h(
            "div",
            { className: "va-actions" },
            badge(
              diag.index?.status || __("Idle", "virelo-shopping-assistant"),
              !["failed", "configuration_changed"].includes(diag.index?.status),
            ),
            btn(
              __("Rebuild catalog", "virelo-shopping-assistant"),
              () => indexAction("start"),
              "primary",
              busy || diag.index?.status === "running",
            ),
            btn(
              __("Resume / retry", "virelo-shopping-assistant"),
              () => indexAction("resume"),
              "secondary",
              busy,
            ),
            btn(
              __("Cancel indexing", "virelo-shopping-assistant"),
              () => indexAction("cancel"),
              "tertiary",
              diag.index?.status !== "running",
            ),
          ),
          h(
            "div",
            { className: "va-index-counts" },
            ...[
              ["done", __("Successful", "virelo-shopping-assistant")],
              ["failed", __("Failed", "virelo-shopping-assistant")],
              ["skipped", __("Skipped", "virelo-shopping-assistant")],
              ["total", __("Source products", "virelo-shopping-assistant")],
            ].map(([key, label]) =>
              h(
                "span",
                { key },
                h("strong", null, diag.index?.[key] || 0),
                " ",
                label,
              ),
            ),
          ),
          h("progress", {
            max: Math.max(1, diag.index?.total || 1),
            value:
              (diag.index?.done || 0) +
              (diag.index?.failed || 0) +
              (diag.index?.skipped || 0),
            "aria-label": __("Catalog progress", "virelo-shopping-assistant"),
          }),
          diag.index?.last_error &&
            small(
              __("Last failure:", "virelo-shopping-assistant") +
                " " +
                diag.index.last_error,
            ),
        ),
        cfg.admin &&
          card(
            __("Search configuration", "virelo-shopping-assistant"),
            __(
              "Variation mode includes simple products and individual available variations.",
              "virelo-shopping-assistant",
            ),
            control(
              "index_mode",
              __("Index mode", "virelo-shopping-assistant"),
              "text",
              "",
              [
                [
                  "variation",
                  __(
                    "Simple products and variations",
                    "virelo-shopping-assistant",
                  ),
                ],
                ["parent", __("Parent products", "virelo-shopping-assistant")],
              ],
            ),
            control(
              "synonyms",
              __("Synonyms", "virelo-shopping-assistant"),
              "textarea",
              __(
                "One group per line, for example: sneakers = trainers, shoes",
                "virelo-shopping-assistant",
              ),
            ),
            h(
              "label",
              { className: "va-field" },
              __("Exclude product IDs", "virelo-shopping-assistant"),
              h("input", {
                value: (s.excluded_products || []).join(", "),
                onChange: (e) =>
                  change(
                    "excluded_products",
                    e.target.value.split(",").map(Number).filter(Boolean),
                  ),
              }),
            ),
          ),
        (diag.sync_failures || []).length > 0 &&
          card(
            __("Recent catalog update failures", "virelo-shopping-assistant"),
            __(
              "These updates failed and are also recorded in WooCommerce Scheduled Actions. Resolve the connection issue and rebuild the catalog to retry.",
              "virelo-shopping-assistant",
            ),
            ...(diag.sync_failures || []).map((failure) =>
              h(
                "p",
                { key: failure.id },
                "#" + failure.id + " · " + failure.code + " · " + failure.at,
              ),
            ),
          ),
        card(
          __("Indexed products", "virelo-shopping-assistant"),
          __(
            "Missing attributes limit comparisons and preference matching.",
            "virelo-shopping-assistant",
          ),
          h(
            "form",
            {
              className: "va-actions",
              onSubmit: (e) => {
                e.preventDefault();
                reloadCatalog();
              },
            },
            h("input", {
              type: "search",
              value: catalogSearch,
              onChange: (e) => setCatalogSearch(e.target.value),
              placeholder: __(
                "Search title or SKU",
                "virelo-shopping-assistant",
              ),
              "aria-label": __(
                "Search indexed products",
                "virelo-shopping-assistant",
              ),
            }),
            h(
              Button,
              { variant: "secondary", type: "submit" },
              __("Search", "virelo-shopping-assistant"),
            ),
          ),
          h(
            "div",
            { className: "va-table-scroll" },
            h(
              "table",
              { className: "va-table" },
              h(
                "thead",
                null,
                h(
                  "tr",
                  null,
                  ...[
                    __("Product", "virelo-shopping-assistant"),
                    __("SKU", "virelo-shopping-assistant"),
                    __("Availability", "virelo-shopping-assistant"),
                    __("Attributes", "virelo-shopping-assistant"),
                    __("Indexed", "virelo-shopping-assistant"),
                  ].map((l) => h("th", { key: l, scope: "col" }, l)),
                ),
              ),
              h(
                "tbody",
                null,
                ...catalog.rows.map((r) =>
                  h(
                    "tr",
                    { key: r.product_id + ":" + r.variation_id },
                    h(
                      "td",
                      null,
                      h("strong", null, r.title),
                      h(
                        "small",
                        null,
                        r.variation_id
                          ? __("Variation", "virelo-shopping-assistant") +
                              " #" +
                              r.variation_id
                          : "#" + r.product_id,
                      ),
                    ),
                    h("td", null, r.sku || "—"),
                    h("td", null, r.stock_status),
                    h(
                      "td",
                      null,
                      Object.keys(JSON.parse(r.attributes_json || "{}"))
                        .length ||
                        badge(
                          __("Missing", "virelo-shopping-assistant"),
                          false,
                        ),
                    ),
                    h("td", null, r.last_indexed_at),
                  ),
                ),
                !catalog.rows.length &&
                  h(
                    "tr",
                    null,
                    h(
                      "td",
                      { colSpan: 5 },
                      __(
                        "No indexed products yet. Build the catalog to begin.",
                        "virelo-shopping-assistant",
                      ),
                    ),
                  ),
              ),
            ),
          ),
          h(
            "div",
            { className: "va-actions" },
            btn(
              __("Previous", "virelo-shopping-assistant"),
              () => reloadCatalog(catalog.page - 1),
              "secondary",
              catalog.page <= 1,
            ),
            h(
              "span",
              null,
              __("Page", "virelo-shopping-assistant") + " " + catalog.page,
            ),
            btn(
              __("Next", "virelo-shopping-assistant"),
              () => reloadCatalog(catalog.page + 1),
              "secondary",
              !catalog.has_more,
            ),
          ),
        ),
      );
    const testView = () =>
      h(
        "div",
        null,
        card(
          __(
            "Verify the assistant before handover",
            "virelo-shopping-assistant",
          ),
          __(
            "Save real client questions and expected products. A response without expectations still needs human review.",
            "virelo-shopping-assistant",
          ),
          h(
            "div",
            { className: "va-actions" },
            btn(
              running
                ? __("Stop after this question", "virelo-shopping-assistant")
                : __("Run saved questions", "virelo-shopping-assistant"),
              () => (running ? (stop.current = true) : testAction()),
              "primary",
              !tests.length,
            ),
            btn(
              __("Save questions", "virelo-shopping-assistant"),
              () =>
                run(async () => {
                  const r = await api("tests", { tests });
                  setTests(r.tests);
                  setMessage({
                    text: __("Questions saved.", "virelo-shopping-assistant"),
                  });
                }),
              "secondary",
              running,
            ),
            btn(
              __("Add a question", "virelo-shopping-assistant"),
              () =>
                setTests([
                  ...tests,
                  {
                    query: "",
                    expectation: "",
                    expected_ids: [],
                    expect_source: false,
                  },
                ]),
              "secondary",
              running,
            ),
            btn(
              __("Export results", "virelo-shopping-assistant"),
              () =>
                download(
                  "virelo-tests.csv",
                  csv([
                    [
                      __("Question", "virelo-shopping-assistant"),
                      __("Passed", "virelo-shopping-assistant"),
                      __("Needs review", "virelo-shopping-assistant"),
                      __("Latency ms", "virelo-shopping-assistant"),
                    ],
                    ...Object.values(results).map((r) => [
                      r.query,
                      r.passed,
                      r.review_required,
                      r.latency_ms,
                    ]),
                  ]),
                  "text/csv",
                ),
              "tertiary",
            ),
          ),
        ),
        ...tests.map((test, i) =>
          card(
            __("Question", "virelo-shopping-assistant") + " " + (i + 1),
            "",
            h(
              "label",
              { className: "va-field" },
              __("Shopping question", "virelo-shopping-assistant"),
              h("input", {
                value: test.query,
                onChange: (e) =>
                  setTests(
                    tests.map((v, j) =>
                      i === j ? { ...v, query: e.target.value } : v,
                    ),
                  ),
              }),
            ),
            h(
              "div",
              { className: "va-two-col" },
              h(
                "label",
                { className: "va-field" },
                __(
                  "Expected product / variation IDs in top three",
                  "virelo-shopping-assistant",
                ),
                h("input", {
                  value: (test.expected_ids || []).join(", "),
                  onChange: (e) =>
                    setTests(
                      tests.map((v, j) =>
                        i === j
                          ? {
                              ...v,
                              expected_ids: e.target.value
                                .split(",")
                                .map(Number)
                                .filter(Boolean),
                            }
                          : v,
                      ),
                    ),
                }),
              ),
              h(
                "label",
                { className: "va-field" },
                __(
                  "Expected preferences, e.g. blue under €80",
                  "virelo-shopping-assistant",
                ),
                h("input", {
                  value: test.expectation || "",
                  onChange: (e) =>
                    setTests(
                      tests.map((v, j) =>
                        i === j ? { ...v, expectation: e.target.value } : v,
                      ),
                    ),
                }),
              ),
            ),
            h(
              "label",
              { className: "va-toggle" },
              h("input", {
                type: "checkbox",
                checked: !!test.expect_source,
                onChange: (e) =>
                  setTests(
                    tests.map((v, j) =>
                      i === j ? { ...v, expect_source: e.target.checked } : v,
                    ),
                  ),
              }),
              __("Require a published source", "virelo-shopping-assistant"),
            ),
            btn(
              __("Remove question", "virelo-shopping-assistant"),
              () => setTests(tests.filter((_, j) => i !== j)),
              "tertiary",
              running,
            ),
            results[i] &&
              h(
                "div",
                { className: "va-test-result" },
                badge(
                  results[i].review_required
                    ? __("Review needed", "virelo-shopping-assistant")
                    : results[i].passed
                      ? __("Passed", "virelo-shopping-assistant")
                      : __("Failed", "virelo-shopping-assistant"),
                  results[i].passed && !results[i].review_required,
                ),
                h("span", null, results[i].latency_ms + " ms"),
                h(
                  "p",
                  null,
                  results[i].result.reply_text || results[i].result.error,
                ),
                h(
                  "ul",
                  null,
                  ...(results[i].result.products || []).map((p) =>
                    h(
                      "li",
                      { key: p.id },
                      p.title + " · " + p.price_text + " · #" + p.id,
                    ),
                  ),
                ),
                h(
                  "details",
                  null,
                  h(
                    "summary",
                    null,
                    __("Evidence and checks", "virelo-shopping-assistant"),
                  ),
                  h(
                    "pre",
                    null,
                    JSON.stringify(
                      {
                        checks: results[i].checks,
                        sources: results[i].result.sources,
                        diagnostic: results[i].result.diagnostic_code,
                      },
                      null,
                      2,
                    ),
                  ),
                ),
              ),
          ),
        ),
      );
    const reportsView = () =>
      !reports
        ? h(Spinner)
        : h(
            "div",
            null,
            card(
              __("Store activity", "virelo-shopping-assistant"),
              __(
                "Aggregate counts for the last 30 days. No raw conversation text is included in these metrics.",
                "virelo-shopping-assistant",
              ),
              h(
                "div",
                { className: "va-metrics" },
                ...[
                  [
                    __("Searches", "virelo-shopping-assistant"),
                    reports.totals.queries,
                  ],
                  [
                    __("With matches", "virelo-shopping-assistant"),
                    reports.totals.matched,
                  ],
                  [
                    __("Product clicks", "virelo-shopping-assistant"),
                    reports.totals.clicks,
                  ],
                  [
                    __("Verified cart actions", "virelo-shopping-assistant"),
                    reports.totals.cart_actions,
                  ],
                ].map(([l, v]) =>
                  h(
                    "div",
                    { className: "va-metric", key: l },
                    h("span", null, l),
                    h("strong", null, v),
                  ),
                ),
              ),
              h(
                "div",
                {
                  className: "va-chart",
                  role: "img",
                  "aria-label": __(
                    "Daily searches over the last 30 days",
                    "virelo-shopping-assistant",
                  ),
                },
                ...reports.days
                  .slice()
                  .reverse()
                  .map((d) =>
                    h(
                      "div",
                      { key: d.day, title: d.day + ": " + d.queries },
                      h("span", {
                        style: {
                          height:
                            Math.max(
                              3,
                              (100 * Number(d.queries)) /
                                Math.max(
                                  1,
                                  ...reports.days.map((v) => Number(v.queries)),
                                ),
                            ) + "%",
                        },
                      }),
                      h("small", null, d.day.slice(5)),
                    ),
                  ),
              ),
              !reports.days.length &&
                small(
                  __(
                    "Activity will appear here after shoppers use the assistant.",
                    "virelo-shopping-assistant",
                  ),
                ),
            ),
            card(
              __("Unmatched demand", "virelo-shopping-assistant"),
              reports.demand_enabled
                ? __(
                    "Opt-in retained searches with no matches. Review for catalog gaps; these messages may contain personal data.",
                    "virelo-shopping-assistant",
                  )
                : __(
                    "Conversation analytics are off. An administrator can enable them in Privacy settings.",
                    "virelo-shopping-assistant",
                  ),
              reports.demand_enabled &&
                h(
                  "div",
                  { className: "va-table-scroll" },
                  h(
                    "table",
                    { className: "va-table" },
                    h(
                      "thead",
                      null,
                      h(
                        "tr",
                        null,
                        h(
                          "th",
                          { scope: "col" },
                          __("Search", "virelo-shopping-assistant"),
                        ),
                        h(
                          "th",
                          { scope: "col" },
                          __("Count", "virelo-shopping-assistant"),
                        ),
                      ),
                    ),
                    h(
                      "tbody",
                      null,
                      ...(reports.demand || []).map((row) =>
                        h(
                          "tr",
                          { key: row.query_text },
                          h("td", null, row.query_text),
                          h("td", null, row.count),
                        ),
                      ),
                    ),
                  ),
                ),
            ),
            card(
              __("AI usage", "virelo-shopping-assistant"),
              reports.tokens_note,
              h(
                "dl",
                { className: "va-facts" },
                h(
                  "dt",
                  null,
                  __("Provider requests", "virelo-shopping-assistant"),
                ),
                h("dd", null, reports.totals.requests),
                h(
                  "dt",
                  null,
                  __("Tokens / reservations", "virelo-shopping-assistant"),
                ),
                h("dd", null, reports.totals.tokens),
                h(
                  "dt",
                  null,
                  __("Provider errors", "virelo-shopping-assistant"),
                ),
                h("dd", null, reports.totals.errors),
              ),
              btn(__("Export usage CSV", "virelo-shopping-assistant"), () =>
                download(
                  "virelo-usage.csv",
                  csv([
                    [
                      "day",
                      "queries",
                      "matched",
                      "clicks",
                      "cart_actions",
                      "requests",
                      "tokens",
                      "errors",
                    ],
                    ...reports.days.map((d) => [
                      d.day,
                      d.queries,
                      d.matched,
                      d.clicks,
                      d.cart_actions,
                      d.requests,
                      d.tokens,
                      d.errors,
                    ]),
                  ]),
                  "text/csv",
                ),
              ),
            ),
          );
    const settings = () =>
      !cfg.admin
        ? card(
            __("Administrator settings", "virelo-shopping-assistant"),
            __(
              "Provider credentials, privacy, budgets, integrations and preset imports are managed by an administrator.",
              "virelo-shopping-assistant",
            ),
          )
        : h(
            "div",
            null,
            card(
              __("Connection mode", "virelo-shopping-assistant"),
              __(
                "Local search works without an AI account. External requests require explicit enablement.",
                "virelo-shopping-assistant",
              ),
              control(
                "connection_mode",
                __("How answers are selected", "virelo-shopping-assistant"),
                "text",
                "",
                [
                  [
                    "local",
                    __("Local search only", "virelo-shopping-assistant"),
                  ],
                  [
                    "provider",
                    __(
                      "Client-owned provider connection",
                      "virelo-shopping-assistant",
                    ),
                  ],
                  [
                    "core",
                    __("WordPress AI connector", "virelo-shopping-assistant"),
                  ],
                ],
              ),
              toggle(
                "ai_enabled",
                __("Allow external AI requests", "virelo-shopping-assistant"),
                __(
                  "Messages, recent context, selected product details and catalog text may be sent to the selected service. Confirm its terms and privacy policy with the client.",
                  "virelo-shopping-assistant",
                ),
              ),
            ),
            s.connection_mode !== "local" &&
              card(
                __("Chat connection", "virelo-shopping-assistant"),
                __(
                  "Choose a current model supported by the client’s account. Virelo never silently switches providers.",
                  "virelo-shopping-assistant",
                ),
                s.connection_mode === "core"
                  ? control(
                      "core_provider",
                      __(
                        "WordPress connector provider ID",
                        "virelo-shopping-assistant",
                      ),
                    )
                  : control(
                      "provider",
                      __("Provider", "virelo-shopping-assistant"),
                      "text",
                      "",
                      Object.entries(cfg.providers).map(([id, p]) => [
                        id,
                        p.label,
                      ]),
                    ),
                control(
                  "chat_model",
                  __("Chat model ID", "virelo-shopping-assistant"),
                ),
                s.connection_mode !== "core" &&
                  control(
                    "api_base",
                    __("API base URL", "virelo-shopping-assistant"),
                    "url",
                    __(
                      "Preset providers use their official endpoint. Select Custom for another service.",
                      "virelo-shopping-assistant",
                    ),
                  ),
                s.connection_mode !== "core" &&
                  control(
                    "chat_key",
                    __("Replace chat API key", "virelo-shopping-assistant"),
                    "password",
                    s.has_chat_key
                      ? __(
                          "A key is saved for this connection. Leave blank to keep it.",
                          "virelo-shopping-assistant",
                        )
                      : __(
                          "No saved key for this connection.",
                          "virelo-shopping-assistant",
                        ),
                  ),
                s.connection_mode !== "core" &&
                  btn(
                    __("Delete saved chat key", "virelo-shopping-assistant"),
                    () => change("delete_chat_key", true),
                    "tertiary",
                  ),
                toggle(
                  "structured_output",
                  __("Request JSON output format", "virelo-shopping-assistant"),
                  __(
                    "Disable only when the selected compatible service does not support response_format. Answers are still validated.",
                    "virelo-shopping-assistant",
                  ),
                ),
                btn(
                  __("Test saved chat connection", "virelo-shopping-assistant"),
                  () =>
                    run(async () => {
                      await api("test-connection", { purpose: "chat" });
                      setMessage({
                        text: __(
                          "Chat connection and JSON response verified.",
                          "virelo-shopping-assistant",
                        ),
                      });
                    }),
                ),
              ),
            card(
              __("Catalog embeddings", "virelo-shopping-assistant"),
              __(
                "Configure independently from chat. Rebuild the catalog after changing the model.",
                "virelo-shopping-assistant",
              ),
              control(
                "embedding_mode",
                __("Retrieval mode", "virelo-shopping-assistant"),
                "text",
                "",
                [
                  [
                    "local",
                    __("Local lexical search", "virelo-shopping-assistant"),
                  ],
                  [
                    "api",
                    __("Lexical + API embeddings", "virelo-shopping-assistant"),
                  ],
                ],
              ),
              s.embedding_mode === "api" &&
                h(
                  "div",
                  null,
                  control(
                    "embedding_provider",
                    __("Embedding provider", "virelo-shopping-assistant"),
                    "text",
                    "",
                    Object.entries(cfg.providers)
                      .filter(([, p]) => p.embeddings)
                      .map(([id, p]) => [id, p.label]),
                  ),
                  control(
                    "embedding_api_base",
                    __("Embedding API base URL", "virelo-shopping-assistant"),
                    "url",
                  ),
                  control(
                    "embedding_model",
                    __("Embedding model ID", "virelo-shopping-assistant"),
                  ),
                  control(
                    "embedding_key",
                    __(
                      "Replace embedding API key",
                      "virelo-shopping-assistant",
                    ),
                    "password",
                    s.has_embedding_key
                      ? __(
                          "A key is saved for this connection.",
                          "virelo-shopping-assistant",
                        )
                      : __(
                          "Save a separate embedding credential.",
                          "virelo-shopping-assistant",
                        ),
                  ),
                  btn(
                    __(
                      "Delete saved embedding key",
                      "virelo-shopping-assistant",
                    ),
                    () => change("delete_embedding_key", true),
                    "tertiary",
                  ),
                  btn(
                    __("Test saved embeddings", "virelo-shopping-assistant"),
                    () =>
                      run(async () => {
                        const r = await api("test-connection", {
                          purpose: "embedding",
                        });
                        setMessage({
                          text:
                            __(
                              "Embedding dimensions:",
                              "virelo-shopping-assistant",
                            ) +
                            " " +
                            r.dimensions,
                        });
                      }),
                  ),
                ),
            ),
            card(
              __("Usage protection", "virelo-shopping-assistant"),
              __(
                "Limits apply to external AI calls, including indexing. Search remains local when AI capacity is exhausted.",
                "virelo-shopping-assistant",
              ),
              h(
                "div",
                { className: "va-field-grid" },
                control(
                  "daily_requests",
                  __("Daily AI request limit", "virelo-shopping-assistant"),
                  "number",
                ),
                control(
                  "daily_tokens",
                  __("Daily token limit", "virelo-shopping-assistant"),
                  "number",
                ),
                control(
                  "concurrency",
                  __("Concurrent AI requests", "virelo-shopping-assistant"),
                  "number",
                ),
                control(
                  "rate_limit_anon",
                  __("Guest requests per minute", "virelo-shopping-assistant"),
                  "number",
                ),
                control(
                  "rate_limit_user",
                  __(
                    "Account requests per minute",
                    "virelo-shopping-assistant",
                  ),
                  "number",
                ),
                control(
                  "rate_limit_site",
                  __("Site requests per minute", "virelo-shopping-assistant"),
                  "number",
                ),
              ),
            ),
            card(
              __("Privacy and removal", "virelo-shopping-assistant"),
              __(
                "Session history expires within 24 hours. Aggregate reports retain 90 days of counts.",
                "virelo-shopping-assistant",
              ),
              toggle(
                "history_enabled",
                __(
                  "Keep short-lived conversation context",
                  "virelo-shopping-assistant",
                ),
                __(
                  "Turn off to avoid storing raw messages in session history. Preferences remain available.",
                  "virelo-shopping-assistant",
                ),
              ),
              toggle(
                "conversation_analytics",
                __(
                  "Opt in to raw conversation analytics",
                  "virelo-shopping-assistant",
                ),
                __(
                  "Messages are stored locally for demand analysis. Update the store’s privacy policy before enabling.",
                  "virelo-shopping-assistant",
                ),
              ),
              control(
                "analytics_retention",
                __(
                  "Conversation analytics retention in days",
                  "virelo-shopping-assistant",
                ),
                "number",
              ),
              toggle(
                "retain_on_uninstall",
                __(
                  "Retain Virelo data on uninstall",
                  "virelo-shopping-assistant",
                ),
                __(
                  "By default, uninstall removes only Virelo-owned data. Deactivation retains data.",
                  "virelo-shopping-assistant",
                ),
              ),
            ),
            card(
              __("Agency presets", "virelo-shopping-assistant"),
              __(
                "Export reusable configuration without credentials, conversations or product/page IDs.",
                "virelo-shopping-assistant",
              ),
              h(
                "div",
                { className: "va-actions" },
                btn(__("Export preset", "virelo-shopping-assistant"), () =>
                  run(async () =>
                    download(
                      "virelo-preset.json",
                      JSON.stringify(await api("presets/export"), null, 2),
                    ),
                  ),
                ),
                h(
                  "label",
                  { className: "va-field" },
                  __("Import a preset JSON file", "virelo-shopping-assistant"),
                  h("input", {
                    type: "file",
                    accept: ".json,application/json",
                    onChange: (e) =>
                      run(async () => {
                        const file = e.target.files[0];
                        if (!file) return;
                        if (file.size > 65536)
                          throw new Error(
                            __(
                              "Preset must be smaller than 64 KB.",
                              "virelo-shopping-assistant",
                            ),
                          );
                        setPreset(JSON.parse(await file.text()));
                        setDiff(null);
                        setMapping({});
                      }),
                  }),
                ),
                preset &&
                  h(
                    "div",
                    null,
                    ...(preset.source_labels || []).map((label) =>
                      h(
                        "label",
                        { className: "va-field", key: label },
                        __("Map source:", "virelo-shopping-assistant") +
                          " " +
                          label,
                        h(
                          "select",
                          {
                            value: mapping[label] || "",
                            onChange: (e) => {
                              setMapping({
                                ...mapping,
                                [label]: Number(e.target.value),
                              });
                              setDiff(null);
                            },
                          },
                          h(
                            "option",
                            { value: "" },
                            __(
                              "Select a published page",
                              "virelo-shopping-assistant",
                            ),
                          ),
                          ...cfg.pages.map((p) =>
                            h("option", { key: p.id, value: p.id }, p.title),
                          ),
                        ),
                      ),
                    ),
                    btn(
                      __(
                        "Preview configuration changes",
                        "virelo-shopping-assistant",
                      ),
                      () =>
                        run(async () =>
                          setDiff(
                            await api("presets/preview", { preset, mapping }),
                          ),
                        ),
                    ),
                    diff &&
                      h(
                        "div",
                        null,
                        h(
                          "pre",
                          { className: "va-diff" },
                          JSON.stringify(diff.diff, null, 2),
                        ),
                        diff.unmapped.length > 0 &&
                          small(
                            __(
                              "Map all source pages before applying.",
                              "virelo-shopping-assistant",
                            ),
                          ),
                        btn(
                          __(
                            "Apply reviewed preset",
                            "virelo-shopping-assistant",
                          ),
                          () =>
                            run(async () => {
                              const r = await api("presets/apply", {
                                preset,
                                mapping,
                                fingerprint: diff.fingerprint,
                              });
                              setS(r.settings);
                              saved.current = r.settings;
                              setDirty({});
                              setDiff(null);
                              setPreset(null);
                              setMessage({
                                text: __(
                                  "Preset applied. Verify this store before enabling it.",
                                  "virelo-shopping-assistant",
                                ),
                              });
                            }),
                          "primary",
                          diff.unmapped.length > 0,
                        ),
                      ),
                  ),
              ),
            ),
            card(
              __("Integrations", "virelo-shopping-assistant"),
              __(
                "Enable only destinations approved by the store administrator.",
                "virelo-shopping-assistant",
              ),
              toggle(
                "public_api_enabled",
                __(
                  "Enable the authenticated search API",
                  "virelo-shopping-assistant",
                ),
              ),
              btn(
                __(
                  "Generate / rotate API access key",
                  "virelo-shopping-assistant",
                ),
                () => change("rotate_public_key", true),
                "secondary",
              ),
              btn(
                __("Delete API access key", "virelo-shopping-assistant"),
                () => change("delete_public_key", true),
                "tertiary",
              ),
              publicKey &&
                h(
                  "div",
                  null,
                  small(
                    __(
                      "Copy this key into the server-side integration. It is shown only after rotation.",
                      "virelo-shopping-assistant",
                    ),
                  ),
                  h("code", { className: "va-code" }, publicKey),
                ),
              toggle(
                "webhook_enabled",
                __(
                  "Send query-completion webhooks",
                  "virelo-shopping-assistant",
                ),
              ),
              control(
                "webhook_url",
                __("Approved HTTPS webhook URL", "virelo-shopping-assistant"),
                "url",
                __(
                  "Receives product IDs, count and timestamp. No shopper message or session identifier.",
                  "virelo-shopping-assistant",
                ),
              ),
            ),
          );
    const body = {
      overview,
      assistant,
      knowledge,
      catalog: catalogView,
      tests: testView,
      reports: reportsView,
      settings,
    }[tab];
    return h(
      "div",
      { className: "va-shell" },
      h(
        "aside",
        { className: "va-sidebar" },
        h(
          "div",
          { className: "va-brand" },
          h("span", null, "V"),
          h("strong", null, "Virelo"),
          h("small", null, "2.0"),
        ),
        h("p", { className: "va-site" }, cfg.site),
        h(
          "nav",
          { "aria-label": __("Virelo workspace", "virelo-shopping-assistant") },
          ...tabs.map(([id, label]) =>
            h(
              "button",
              {
                key: id,
                className: tab === id ? "is-active" : "",
                "aria-current": tab === id ? "page" : undefined,
                onClick: () => navigate(id),
              },
              label,
              id === "overview" && h("span", { className: "va-nav-dot" }),
            ),
          ),
        ),
        h(
          "div",
          { className: "va-sidebar-bottom" },
          badge(
            diag.enabled
              ? __("Storefront live", "virelo-shopping-assistant")
              : __("Storefront paused", "virelo-shopping-assistant"),
            diag.enabled,
          ),
          h(
            "small",
            null,
            __("Built for this store.", "virelo-shopping-assistant"),
          ),
        ),
      ),
      h(
        "main",
        { className: "va-main" },
        h(
          "header",
          { className: "va-topbar" },
          h(
            "span",
            null,
            __("WooCommerce", "virelo-shopping-assistant"),
            " / ",
            tabs.find(([id]) => id === tab)[1],
          ),
          h(
            "span",
            null,
            busy && h(Spinner),
            Object.keys(dirty).length > 0
              ? h(
                  "span",
                  { className: "va-unsaved" },
                  __("Unsaved changes", "virelo-shopping-assistant"),
                )
              : __("Local workspace", "virelo-shopping-assistant"),
          ),
        ),
        message &&
          h(
            "div",
            {
              className:
                "va-notice" + (message.error ? " va-notice-error" : ""),
              role: message.error ? "alert" : "status",
            },
            message.text,
            btn(
              __("Dismiss", "virelo-shopping-assistant"),
              () => setMessage(null),
              "tertiary",
            ),
          ),
        tab !== "overview" &&
          h(
            "div",
            { className: "va-page-title" },
            h("h1", null, tabs.find(([id]) => id === tab)[1]),
          ),
        body(),
        Object.keys(dirty).length > 0 &&
          h(
            "div",
            { className: "va-savebar" },
            h(
              "span",
              null,
              __(
                "Review your changes before saving.",
                "virelo-shopping-assistant",
              ),
            ),
            btn(
              __("Discard changes", "virelo-shopping-assistant"),
              () => {
                setS(saved.current);
                setDirty({});
              },
              "tertiary",
              busy,
            ),
            btn(
              __("Save changes", "virelo-shopping-assistant"),
              save,
              "primary",
              busy,
            ),
          ),
      ),
    );
  }
  wp.element
    .createRoot(document.getElementById("virelo-admin-app"))
    .render(h(App));
})();
