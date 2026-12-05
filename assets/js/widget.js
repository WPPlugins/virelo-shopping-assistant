/* Lightweight launcher. The conversation modules load only on interaction. */
(function () {
  "use strict";
  const cfg = window.vireloWidget;
  if (!cfg) return;
  let loading;
  let floating = false;
  const load = () => {
    if (!loading)
      loading = Promise.all([
        import(cfg.moduleUrl),
        new Promise((resolve, reject) => {
          const link = document.createElement("link");
          link.rel = "stylesheet";
          link.href = cfg.cssUrl;
          link.onload = resolve;
          link.onerror = reject;
          document.head.append(link);
        }),
      ])
        .then(([module]) => module.controller(cfg))
        .catch((error) => {
          loading = null;
          throw error;
        });
    return loading;
  };
  const mount = (root) => {
    if (root.dataset.vireloMounted) return;
    root.dataset.vireloMounted = "true";
    const mode = root.dataset.vireloMode || "panel";
    if (mode === "floating" && floating) return;
    if (mode === "floating") floating = true;
    const button = document.createElement("button");
    button.type = "button";
    button.className = mode === "floating" ? "vf-launcher" : "vf-open";
    button.textContent = root.dataset.vireloLabel || cfg.i18n.open;
    if (mode === "floating") button.textContent = "✦ " + button.textContent;
    button.setAttribute("aria-haspopup", "dialog");
    button.setAttribute("aria-expanded", "false");
    const start = async (query = "", embedded = false) => {
      button.disabled = true;
      try {
        const app = await load();
        app.open(button, embedded ? root : null);
        if (query) app.send(query);
      } catch {
        const error = document.createElement("p");
        error.setAttribute("role", "alert");
        error.textContent = cfg.i18n.error;
        root.append(error);
      } finally {
        button.disabled = false;
      }
    };
    if (mode === "search") {
      const form = document.createElement("form");
      form.className = "vf-search-entry";
      const input = document.createElement("input");
      input.type = "search";
      input.maxLength = 500;
      input.placeholder = cfg.i18n.placeholder;
      input.setAttribute("aria-label", cfg.i18n.placeholder);
      button.type = "submit";
      button.textContent = cfg.i18n.search;
      form.append(input, button);
      root.append(form);
      form.addEventListener("submit", (e) => {
        e.preventDefault();
        start(input.value.trim());
        input.value = "";
      });
    } else {
      root.append(button);
      button.addEventListener("click", () => start("", mode === "panel"));
      if (mode === "panel" && "IntersectionObserver" in window) {
        const observer = new IntersectionObserver((items) => {
          if (items.some((i) => i.isIntersecting)) {
            observer.disconnect();
            if (!document.querySelector(".vf-panel")) start("", true);
          }
        });
        observer.observe(root);
      }
    }
  };
  document.querySelectorAll("[data-virelo-mode]").forEach(mount);
  new MutationObserver((records) =>
    records.forEach((record) =>
      record.addedNodes.forEach((node) => {
        if (node.nodeType === 1) {
          if (node.matches("[data-virelo-mode]")) mount(node);
          node.querySelectorAll("[data-virelo-mode]").forEach(mount);
        }
      }),
    ),
  ).observe(document.body, { childList: true, subtree: true });
})();
