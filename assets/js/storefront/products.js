import { el, button, link, safeUrl } from "./dom.js";
export class ProductsView {
  constructor(api, config, cart, announce, onCompare) {
    this.api = api;
    this.cfg = config;
    this.t = config.i18n;
    this.cart = cart;
    this.announce = announce;
    this.onCompare = onCompare;
    this.selected = new Map();
    this.toggles = new Map();
  }
  card(product, queryId) {
    const t = this.t;
    let current = product;
    const root = el("article", { class: "vf-product" });
    const imageLink = link("", product.url, "vf-product-image");
    imageLink.setAttribute("aria-label", product.title);
    if (product.image)
      imageLink.append(
        el("img", {
          src: safeUrl(product.image),
          alt: "",
          width: 88,
          height: 108,
          loading: "lazy",
        }),
      );
    const title = link(product.title, product.url, "vf-product-title");
    const price = el("strong", { class: "vf-price" }, product.price_text);
    const facts = el("p", { class: "vf-facts" }, product.reason);
    const stock = el(
      "span",
      { class: "vf-stock" },
      t[product.stock_status] || product.stock_status,
    );
    const error = el("p", { class: "vf-inline-error", role: "alert" });
    const add = button(
      product.add_to_cart ? t.add : t.viewProduct,
      async () => {
        if (!current.add_to_cart) {
          location.assign(safeUrl(current.url));
          return;
        }
        add.disabled = true;
        add.textContent = t.adding;
        error.textContent = "";
        try {
          await this.cart.add(current, current.quantity_min || 1);
          this.announce(t.added + ": " + current.title);
        } catch (e) {
          error.textContent = e.message;
        } finally {
          add.disabled = false;
          add.textContent = current.add_to_cart ? t.add : t.viewProduct;
        }
      },
      "vf-button vf-primary",
    );
    const compare = button(
      t.compare,
      () => {
        if (this.selected.has(product.id)) this.selected.delete(product.id);
        else if (this.selected.size < 3) this.selected.set(product.id, product);
        else {
          this.announce(t.compareLimit);
          return;
        }
        this.refreshSelection();
        this.onCompare(this.selected);
      },
      "vf-button vf-secondary",
    );
    compare.setAttribute("aria-pressed", "false");
    compare.setAttribute("aria-label", t.compare + ": " + product.title);
    if (!this.toggles.has(product.id)) this.toggles.set(product.id, []);
    this.toggles.get(product.id).push(compare);
    const info = el(
      "div",
      { class: "vf-product-info" },
      title,
      price,
      stock,
      facts,
    );
    root.append(el("div", { class: "vf-product-main" }, imageLink, info));
    if (product.type === "variable") {
      const variants = el("div", { class: "vf-variants" });
      const choose = button(
        t.options,
        async () => {
          choose.disabled = true;
          try {
            const data = await this.api.request("variants", { id: product.id });
            const select = el(
              "select",
              { "aria-label": t.options + ": " + product.title },
              el("option", { value: "" }, t.choose),
            );
            for (const p of data.products)
              select.append(
                el(
                  "option",
                  { value: p.id },
                  (p.reason || p.title) + " · " + p.price_text,
                ),
              );
            select.addEventListener("change", () => {
              current =
                data.products.find((p) => p.id === Number(select.value)) ||
                product;
              price.textContent = current.price_text;
              facts.textContent = current.reason;
              stock.textContent =
                t[current.stock_status] || current.stock_status;
              add.textContent = current.add_to_cart ? t.add : t.viewProduct;
            });
            variants.replaceChildren(select, el("small", {}, t.variantsLimit));
            select.focus();
          } catch (e) {
            error.textContent = e.message;
            choose.disabled = false;
          }
        },
        "vf-text-button",
      );
      variants.append(choose);
      root.append(variants);
    }
    root.append(
      el("div", { class: "vf-product-actions" }, add, compare),
      error,
    );
    for (const anchor of [title, imageLink])
      anchor.addEventListener("click", () => {
        if (queryId)
          this.api
            .request("click", { query_id: queryId, product_id: product.id })
            .catch(() => {});
      });
    this.refreshSelection();
    return root;
  }
  refreshSelection() {
    for (const [id, controls] of this.toggles)
      for (const control of controls)
        control.setAttribute("aria-pressed", String(this.selected.has(id)));
  }
  clear() {
    this.selected.clear();
    this.refreshSelection();
    this.onCompare(this.selected);
  }
  async comparison(host) {
    host.replaceChildren(el("p", {}, this.t.loading));
    try {
      const data = await this.api.request("compare", {
        ids: [...this.selected.keys()],
      });
      const table = el("table", { class: "vf-comparison-table" });
      const heading = el(
        "tr",
        {},
        el("th", { scope: "col" }, this.t.comparison),
        ...data.products.map((p) =>
          el("th", { scope: "col" }, link(p.title, p.url)),
        ),
      );
      table.append(el("thead", {}, heading));
      const body = el("tbody");
      const rows = [
        [this.t.price, ...data.products.map((p) => p.price_text)],
        [
          this.t.stock,
          ...data.products.map((p) => this.t[p.stock_status] || p.stock_status),
        ],
        ...data.attributes.map((key) => [
          key,
          ...data.products.map((p) => p.attributes[key] || this.t.missing),
        ]),
      ];
      for (const [key, ...values] of rows)
        body.append(
          el(
            "tr",
            {},
            el("th", { scope: "row" }, key),
            ...values.map((v) => el("td", {}, v)),
          ),
        );
      table.append(body);
      host.replaceChildren(
        el(
          "div",
          {
            class: "vf-table-scroll",
            tabindex: "0",
            role: "region",
            "aria-label": this.t.comparison,
          },
          table,
        ),
      );
    } catch (e) {
      host.replaceChildren(el("p", { role: "alert" }, e.message));
    }
  }
}
