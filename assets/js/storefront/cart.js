import { el, button, link } from "./dom.js";
export class CartView {
  constructor(api, config, announce) {
    this.api = api;
    this.cfg = config;
    this.t = config.i18n;
    this.announce = announce;
    this.busy = false;
  }
  async mutate(path, body, verify) {
    if (this.busy) throw new Error(this.t.loading);
    this.busy = true;
    try {
      const cart = await this.api.cart(path, body);
      if (!verify(cart)) throw new Error(this.t.cartError);
      return cart;
    } finally {
      this.busy = false;
    }
  }
  async add(product, quantity = 1) {
    return this.mutate(
      "cart/add-item",
      { id: product.id, quantity, variation: product.variation || [] },
      (cart) =>
        cart.items.some(
          (p) =>
            Number(p.id) === product.id ||
            Number(p.variation_id) === product.id,
        ),
    );
  }
  async render(host) {
    host.replaceChildren(el("p", {}, this.t.loading));
    try {
      const cart = await this.api.cart();
      this.draw(host, cart);
    } catch (e) {
      host.replaceChildren(
        el("p", { role: "alert" }, e.message),
        button(this.t.retry, () => this.render(host)),
      );
    }
  }
  draw(host, cart) {
    host.replaceChildren(el("h3", {}, this.t.cart));
    if (!cart.items.length) host.append(el("p", {}, this.t.emptyCart));
    for (const item of cart.items) {
      const quantity = el("input", {
        type: "number",
        min: item.quantity_limits?.minimum || 1,
        ...(item.quantity_limits?.maximum
          ? { max: item.quantity_limits.maximum }
          : {}),
        step: item.quantity_limits?.multiple_of || 1,
        value: item.quantity,
        "aria-label": this.t.quantity + ": " + item.name,
      });
      quantity.disabled = item.quantity_limits?.editable === false;
      const error = el("p", { class: "vf-inline-error", role: "alert" });
      const act = async (action, control) => {
        control.disabled = true;
        error.textContent = "";
        try {
          if (!quantity.checkValidity()) {
            quantity.reportValidity();
            return;
          }
          const count = Number(quantity.value);
          const updated = await this.mutate(
            "cart/" + action,
            {
              key: item.key,
              ...(action === "update-item" ? { quantity: count } : {}),
            },
            (data) =>
              action === "remove-item"
                ? !data.items.some((p) => p.key === item.key)
                : data.items.some(
                    (p) => p.key === item.key && p.quantity === count,
                  ),
          );
          this.draw(host, updated);
          this.announce(this.t.updated);
        } catch (e) {
          error.textContent = e.message;
        } finally {
          control.disabled = false;
        }
      };
      const update = button(
        this.t.update,
        () => act("update-item", update),
        "vf-button vf-secondary",
      );
      const remove = button(
        this.t.remove,
        () => act("remove-item", remove),
        "vf-text-button",
      );
      host.append(
        el(
          "div",
          { class: "vf-cart-item" },
          link(item.name, item.permalink),
          el("div", { class: "vf-cart-actions" }, quantity, update, remove),
          error,
        ),
      );
    }
    host.append(
      link(
        this.t.viewCart,
        this.cfg.cartUrl,
        "vf-button vf-primary vf-cart-link",
      ),
    );
  }
}
