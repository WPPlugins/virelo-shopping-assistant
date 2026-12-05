export class StoreConnection {
  constructor(config) {
    this.cfg = config;
    this.session = null;
    this.starting = null;
    this.cartToken = "";
    this.cartNonce = "";
  }
  async bootstrap() {
    if (!this.starting)
      this.starting = fetch(this.cfg.bootstrapUrl, {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store",
        headers: { "X-Virelo-Client": "storefront" },
      })
        .then(async (r) => {
          const data = await r.json();
          if (!r.ok || !data.csrf)
            throw new Error(data.message || this.cfg.i18n.error);
          this.session = data;
          return data;
        })
        .finally(() => {
          this.starting = null;
        });
    return this.starting;
  }
  async request(path, body, signal) {
    if (!this.session) await this.bootstrap();
    const r = await fetch(this.cfg.url + path, {
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      signal,
      keepalive: path === "click",
      headers: {
        "Content-Type": "application/json",
        "X-Virelo-Client": "storefront",
        "X-Virelo-CSRF": this.session.csrf,
        "X-WP-Nonce": this.session.rest_nonce,
      },
      body: JSON.stringify(body || {}),
    });
    const data = await r.json().catch(() => null);
    if (!r.ok || !data) {
      if (r.status === 401) this.session = null;
      throw new Error(data?.message || this.cfg.i18n.error);
    }
    return data;
  }
  async reset() {
    this.session = await this.request("session/reset", {});
    return this.session;
  }
  async cart(path = "cart", body) {
    if (body && !this.cartNonce && !this.cartToken) await this.cart();
    const headers = {
      "Content-Type": "application/json",
      "X-Virelo-Action": "explicit",
      ...(this.session ? { "X-WP-Nonce": this.session.rest_nonce } : {}),
    };
    if (body) {
      if (this.cartNonce) headers.Nonce = this.cartNonce;
      else headers["Cart-Token"] = this.cartToken;
    }
    const r = await fetch(this.cfg.storeApi + path, {
      method: body ? "POST" : "GET",
      credentials: "same-origin",
      cache: "no-store",
      headers,
      ...(body ? { body: JSON.stringify(body) } : {}),
    });
    const data = await r.json().catch(() => null);
    if (r.headers.get("Nonce")) this.cartNonce = r.headers.get("Nonce");
    if (r.headers.get("Cart-Token"))
      this.cartToken = r.headers.get("Cart-Token");
    if (
      !r.ok ||
      !data ||
      !Array.isArray(data.items) ||
      !data.totals ||
      data.errors?.length
    ) {
      if (r.status === 401 || r.status === 403) {
        this.cartNonce = "";
        this.cartToken = "";
      }
      throw new Error(data?.message || this.cfg.i18n.cartError);
    }
    if (body) {
      document.body.dispatchEvent(
        new CustomEvent("wc-blocks_added_to_cart", {
          bubbles: true,
          detail: { preserveCartData: false },
        }),
      );
      document.body.dispatchEvent(
        new CustomEvent("virelo:cart-updated", { detail: data }),
      );
      if (window.jQuery)
        window.jQuery(document.body).trigger("wc_fragment_refresh");
      if (window.wp?.data?.dispatch) {
        try {
          window.wp.data
            .dispatch("wc/store/cart")
            .invalidateResolutionForStore();
        } catch {
          /* Block store may not be registered on this page. */
        }
      }
    }
    return data;
  }
}
