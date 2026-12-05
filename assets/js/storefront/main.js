import { el, button, link, accentInk } from "./dom.js";
import { StoreConnection } from "./api.js";
import { CartView } from "./cart.js";
import { ProductsView } from "./products.js";
let instance;
export function controller(config) {
  if (!instance) instance = new Conversation(config);
  return instance;
}
class Conversation {
  constructor(config) {
    this.cfg = config;
    this.t = config.i18n;
    this.api = new StoreConnection(config);
    this.active = null;
    this.trigger = null;
    this.embedded = null;
    this.constraints = {};
    this.turns = 0;
    this.status = el("div", {
      class: "vf-status",
      role: "status",
      "aria-live": "polite",
      "aria-atomic": "true",
    });
    this.cart = new CartView(this.api, config, (text) => this.announce(text));
    this.products = new ProductsView(
      this.api,
      config,
      this.cart,
      (text) => this.announce(text),
      () => this.selection(),
    );
    this.build();
  }
  build() {
    const t = this.t;
    this.panel = el("section", {
      class: "vf-panel",
      "aria-label": this.cfg.title,
    });
    this.panel.style.setProperty("--vf-accent", this.cfg.accent);
    this.panel.style.setProperty("--vf-accent-ink", accentInk(this.cfg.accent));
    const name = el(
      "div",
      { class: "vf-identity" },
      el("strong", {}, this.cfg.title),
      el("span", {}, t.open),
    );
    const reset = button("↺", () => this.reset(), "vf-icon-button");
    reset.setAttribute("aria-label", t.reset);
    reset.title = t.reset;
    const close = button("×", () => this.close(), "vf-icon-button");
    close.setAttribute("aria-label", t.close);
    this.resetButton = reset;
    this.panel.append(
      el(
        "header",
        { class: "vf-header" },
        el("span", { class: "vf-mark", "aria-hidden": "true" }, "V"),
        name,
        reset,
        close,
      ),
    );
    this.log = el("div", {
      class: "vf-log",
      role: "log",
      "aria-live": "polite",
      "aria-relevant": "additions",
      tabindex: "0",
      "aria-label": t.open,
    });
    this.welcome();
    this.preferences = el("div", {
      class: "vf-preferences",
      "aria-label": t.preferences,
    });
    this.compareBar = el("div", { class: "vf-compare-bar", hidden: true });
    this.input = el("textarea", {
      rows: "1",
      maxlength: "500",
      placeholder: t.placeholder,
      "aria-label": t.placeholder,
      required: true,
    });
    this.submit = button("↑", () => {}, "vf-send");
    this.submit.type = "submit";
    this.submit.setAttribute("aria-label", t.send);
    this.cancel = button(t.cancel, () => this.cancelRequest(), "vf-cancel");
    this.cancel.hidden = true;
    this.form = el(
      "form",
      {
        class: "vf-composer",
        onsubmit: (event) => {
          event.preventDefault();
          const query = this.input.value.trim();
          if (query) {
            this.input.value = "";
            this.send(query);
          }
        },
      },
      this.input,
    );
    this.input.addEventListener("keydown", (event) => {
      if (event.key === "Enter" && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        this.form.requestSubmit();
      }
    });
    if (
      this.cfg.voice &&
      (window.SpeechRecognition || window.webkitSpeechRecognition)
    ) {
      const voice = button("◉", () => this.voice(), "vf-icon-button");
      voice.setAttribute("aria-label", t.voice);
      this.form.append(voice);
    }
    this.form.append(this.submit);
    const footer = el(
      "footer",
      { class: "vf-footer" },
      el("span", {}, this.cfg.ai ? t.ai : t.local),
    );
    if (this.cfg.privacyUrl)
      footer.append(link(t.privacy, this.cfg.privacyUrl));
    if (this.cfg.contactUrl)
      footer.append(link(t.contact, this.cfg.contactUrl));
    footer.append(button(t.cart, () => this.showCart(), "vf-footer-button"));
    if (this.cfg.showBranding) footer.append(el("span", {}, t.powered));
    this.panel.append(
      this.log,
      this.compareBar,
      this.preferences,
      this.status,
      this.cancel,
      this.form,
      footer,
    );
    this.dialog = el("dialog", {
      class: "vf-dialog",
      "aria-label": this.cfg.title,
    });
    this.dialog.append(this.panel);
    document.body.append(this.dialog);
    this.dialog.addEventListener("click", (e) => {
      if (e.target === this.dialog) this.close();
    });
    this.dialog.addEventListener("close", () => this.restore());
    this.dialog.addEventListener("cancel", () => this.recognition?.stop());
    this.resize = () => {
      if (window.visualViewport) {
        this.dialog.style.setProperty(
          "--vf-vh",
          window.visualViewport.height + "px",
        );
        this.dialog.style.setProperty(
          "--vf-top",
          window.visualViewport.offsetTop + "px",
        );
      }
    };
    window.visualViewport?.addEventListener("resize", this.resize);
    window.visualViewport?.addEventListener("scroll", this.resize);
    this.resize();
  }
  welcome() {
    const t = this.t;
    this.log.replaceChildren(
      el(
        "div",
        { class: "vf-welcome" },
        el("span", { class: "vf-eyebrow" }, t.eyebrow),
        el("h2", {}, t.hello),
        el("p", {}, t.intro),
        el(
          "div",
          { class: "vf-starters" },
          ...this.cfg.suggestions.map((q) =>
            button(q + " ↗", () => this.send(q), "vf-starter"),
          ),
        ),
        this.cfg.ai ? el("small", {}, t.disclosure) : null,
      ),
    );
  }
  open(trigger, embedded = null) {
    this.trigger?.setAttribute("aria-expanded", "false");
    this.trigger = trigger;
    if (embedded) {
      if (this.dialog.open) this.dialog.close();
      if (this.embedded && this.embedded !== embedded)
        this.embedded.querySelector(".vf-open").hidden = false;
      this.embedded = embedded;
      embedded.classList.add("vf-embedded");
      embedded.append(this.panel);
      embedded.querySelector(".vf-open").hidden = true;
    } else {
      if (this.embedded) this.embedded.querySelector(".vf-open").hidden = false;
      this.dialog.append(this.panel);
      if (!this.dialog.open) this.dialog.showModal();
      document.querySelectorAll(".vf-launcher").forEach((node) => {
        node.hidden = true;
      });
      this.input.focus();
    }
    trigger?.setAttribute("aria-expanded", "true");
    this.api
      .bootstrap()
      .then((s) => {
        this.constraints = s.constraints || {};
        this.renderPreferences();
      })
      .catch((e) => this.announce(e.message));
  }
  close() {
    this.recognition?.stop();
    if (this.dialog.open) this.dialog.close();
    else {
      this.dialog.append(this.panel);
      if (this.embedded) this.embedded.querySelector(".vf-open").hidden = false;
      this.restore();
    }
  }
  restore() {
    document.querySelectorAll(".vf-launcher").forEach((node) => {
      node.hidden = false;
    });
    this.trigger?.setAttribute("aria-expanded", "false");
    this.trigger?.focus();
  }
  announce(text) {
    this.status.textContent = text;
  }
  scroll() {
    requestAnimationFrame(() => {
      this.log.scrollTop = this.log.scrollHeight;
    });
  }
  busy(value) {
    this.submit.disabled = value;
    this.resetButton.disabled = value;
    this.cancel.hidden = !value;
    this.form.setAttribute("aria-busy", String(value));
  }
  async send(query, removed = []) {
    if (this.active || !query || query.length > 500) return;
    if (!this.turns) this.log.replaceChildren();
    ++this.turns;
    this.log.append(el("div", { class: "vf-message vf-message-user" }, query));
    const pending = el(
      "div",
      { class: "vf-message vf-pending" },
      this.t.loading,
    );
    this.log.append(pending);
    this.scroll();
    const request = new AbortController();
    this.active = request;
    this.busy(true);
    this.announce("");
    const timer = setTimeout(() => request.abort(), 125000);
    try {
      const id = crypto.randomUUID
        ? crypto.randomUUID()
        : Date.now().toString(16) + Math.random().toString(16).slice(2);
      const data = await this.api.request(
        "query",
        { query, request_id: id, remove_constraints: removed },
        request.signal,
      );
      pending.remove();
      const turn = el(
        "div",
        { class: "vf-turn" },
        el(
          "div",
          { class: "vf-message vf-message-assistant" },
          data.reply_text,
        ),
      );
      if (data.fallback)
        turn.append(el("p", { class: "vf-fallback" }, this.t.fallback));
      for (const source of data.sources || [])
        turn.append(
          el(
            "blockquote",
            { class: "vf-source" },
            el("p", {}, source.excerpt),
            source.url
              ? link(source.title, source.url)
              : el("cite", {}, source.title),
            el("small", {}, this.t.source),
          ),
        );
      for (const p of data.products || [])
        turn.append(this.products.card(p, data.query_id));
      this.log.append(turn);
      this.constraints = data.constraints || {};
      this.renderPreferences();
    } catch (e) {
      pending.classList.remove("vf-pending");
      pending.classList.add("vf-message-error");
      pending.replaceChildren(
        el(
          "p",
          { role: "alert" },
          e.name === "AbortError" ? this.t.cancelled : e.message,
        ),
        button(
          this.t.retry,
          () => {
            pending.remove();
            this.send(query, removed);
          },
          "vf-text-button",
        ),
      );
    } finally {
      clearTimeout(timer);
      this.active = null;
      this.busy(false);
      this.scroll();
    }
  }
  cancelRequest() {
    this.active?.abort();
  }
  renderPreferences() {
    this.preferences.replaceChildren();
    for (const [key, value] of Object.entries(this.constraints)) {
      if (
        key === "topic" ||
        value === "" ||
        (Array.isArray(value) && !value.length)
      )
        continue;
      const label =
        (key === "budget" ? "≤ " : key === "exclude_color" ? "− " : "") +
        (Array.isArray(value)
          ? value.join(", ")
          : typeof value === "object"
            ? (value.excluded ? "− " : "") + value.label + ": " + value.name
            : value);
      const chip = button(
        label + " ×",
        () => this.send("show me", [key]),
        "vf-preference",
      );
      chip.setAttribute("aria-label", this.t.removePreference + ": " + label);
      this.preferences.append(chip);
    }
    this.preferences.hidden = !this.preferences.childElementCount;
  }
  selection() {
    const count = this.products.selected.size;
    this.compareBar.hidden = !count;
    this.compareBar.replaceChildren(
      el("span", {}, count + " / 3"),
      button(
        this.t.compare,
        () => {
          const host = el("section", {
            class: "vf-comparison",
            "aria-label": this.t.comparison,
          });
          this.log.append(host);
          this.products.comparison(host).then(() => this.scroll());
        },
        "vf-button vf-primary",
      ),
      button(this.t.clear, () => this.products.clear(), "vf-text-button"),
    );
  }
  showCart() {
    const host = el("section", { class: "vf-cart", "aria-label": this.t.cart });
    this.log.append(host);
    this.cart.render(host).then(() => this.scroll());
  }
  async reset() {
    if (!window.confirm(this.t.resetConfirm)) return;
    try {
      await this.api.reset();
      this.turns = 0;
      this.constraints = {};
      this.products.clear();
      this.welcome();
      this.renderPreferences();
      this.announce(this.t.deleted);
      this.input.focus();
    } catch (e) {
      this.announce(e.message);
    }
  }
  voice() {
    if (!window.confirm(this.t.voiceDisclosure)) return;
    this.recognition?.stop();
    const Recognition =
      window.SpeechRecognition || window.webkitSpeechRecognition;
    const recognition = new Recognition();
    this.recognition = recognition;
    recognition.lang = document.documentElement.lang || navigator.language;
    recognition.interimResults = false;
    recognition.onresult = (event) => {
      this.input.value = event.results[0][0].transcript.slice(0, 500);
      this.input.focus();
    };
    recognition.onerror = () => this.announce(this.t.error);
    recognition.onend = () => this.announce("");
    recognition.start();
    this.announce(this.t.listening);
  }
}
