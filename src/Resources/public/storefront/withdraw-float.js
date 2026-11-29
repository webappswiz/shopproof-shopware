/* Shopproof floating withdrawal button. Built from packages/widgets; do not edit by hand. GPL-2.0-or-later. */
(() => {
  // src/withdraw-float.mjs
  var ROOT = ".shopproof-float";
  var FORMS = "shopproof-withdrawal-form, .shopproof-withdrawal-form, form.woocommerce-order-withdrawal, [data-shopproof-withdrawal-page]";
  var GAP = 16;
  var GAP_SMALL = 12;
  function parseColour(value) {
    const m = /^rgba?\(\s*([\d.]+)[ ,]+([\d.]+)[ ,]+([\d.]+)(?:\s*[,/]\s*([\d.]+%?))?\s*\)$/.exec(
      String(value || "").trim()
    );
    if (!m) return null;
    let a = m[4] === void 0 ? 1 : parseFloat(m[4]);
    if (m[4] && m[4].endsWith("%")) a /= 100;
    return { r: +m[1], g: +m[2], b: +m[3], a };
  }
  function luminance({ r, g, b }) {
    const f = (c) => {
      const s = c / 255;
      return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    };
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
  }
  function contrast(a, b) {
    const [x, y] = [luminance(a), luminance(b)].sort((p, q) => q - p);
    return (x + 0.05) / (y + 0.05);
  }
  function backgroundOf(el, win) {
    for (let n = el; n && n.nodeType === 1; n = n.parentElement) {
      const c = parseColour(win.getComputedStyle(n).backgroundColor);
      if (c && c.a >= 0.99) return c;
    }
    return { r: 255, g: 255, b: 255, a: 1 };
  }
  var css = (c) => `rgb(${c.r}, ${c.g}, ${c.b})`;
  function fallbackColours(text, page) {
    if (text && page && contrast(text, page) >= 4.5)
      return { background: css(text), color: css(page) };
    return { background: "rgb(17, 17, 17)", color: "rgb(255, 255, 255)" };
  }
  function readableOn(bg) {
    const dark = { r: 17, g: 17, b: 17 };
    const light = { r: 255, g: 255, b: 255 };
    const [best] = [dark, light].sort((x, y) => contrast(bg, y) - contrast(bg, x));
    return contrast(bg, best) >= 4.5 ? css(best) : null;
  }
  function isWithdrawalPage(doc, root) {
    if (doc.querySelector(FORMS)) return true;
    const link = root.querySelector("a[href]");
    if (!link) return true;
    const here = doc.location ? doc.location.pathname.replace(/\/+$/, "") : "";
    try {
      const target = new URL(link.getAttribute("href"), doc.baseURI).pathname.replace(/\/+$/, "");
      return target !== "" && target === here;
    } catch {
      return false;
    }
  }
  function otherLinks(doc, root) {
    const own = root.querySelector("a[href]");
    let path = "";
    try {
      path = new URL(own.getAttribute("href"), doc.baseURI).pathname.replace(/\/+$/, "");
    } catch {
      path = "";
    }
    return [...doc.querySelectorAll("a[href]")].filter((a) => {
      if (root.contains(a)) return false;
      if (a.classList.contains("shopproof-withdraw-link")) return true;
      if (!path) return false;
      try {
        return new URL(a.getAttribute("href"), doc.baseURI).pathname.replace(/\/+$/, "") === path;
      } catch {
        return false;
      }
    });
  }
  function floatButton(doc, win) {
    const root = doc.querySelector(ROOT);
    if (!root) return null;
    if (isWithdrawalPage(doc, root)) {
      root.remove();
      return null;
    }
    const link = root.querySelector("a[href]");
    if (doc.body.lastElementChild !== root) doc.body.appendChild(root);
    const small = win.innerWidth < 600;
    const gap = small ? GAP_SMALL : GAP;
    const side = root.dataset.side === "left" ? "left" : "right";
    Object.assign(root.style, {
      position: "fixed",
      bottom: `max(${gap}px, env(safe-area-inset-bottom))`,
      [side]: `${gap}px`,
      zIndex: "50",
      margin: "0",
      maxWidth: `calc(100vw - ${gap * 2}px)`
    });
    root.hidden = false;
    const classes = (root.dataset.buttonClass || "").split(/\s+/).filter(Boolean);
    if (classes.length) link.classList.add(...classes);
    const s = win.getComputedStyle(link);
    const bg = parseColour(s.backgroundColor);
    const fg = parseColour(s.color);
    if (bg && bg.a >= 0.5 && fg && contrast(bg, fg) < 4.5) {
      const text = readableOn(bg);
      if (text) link.style.setProperty("color", text, "important");
    }
    if (!bg || bg.a < 0.5 || fg && contrast(bg, fg) < 4.5 && !readableOn(bg)) {
      const page = backgroundOf(doc.body, win);
      const text = parseColour(win.getComputedStyle(doc.body).color);
      const c = fallbackColours(text, page);
      link.style.setProperty("background", c.background, "important");
      link.style.setProperty("color", c.color, "important");
      Object.assign(link.style, {
        padding: "0.75em 1.25em",
        borderRadius: "6px",
        textDecoration: "none",
        fontWeight: "600"
      });
    }
    if (small) {
      Object.assign(link.style, {
        minWidth: "0",
        padding: "0.5em 1em",
        fontSize: "0.875rem",
        lineHeight: "1.3"
      });
    }
    Object.assign(link.style, {
      display: "inline-flex",
      alignItems: "center",
      minHeight: "44px",
      boxSizing: "border-box",
      whiteSpace: "normal",
      textAlign: "center",
      boxShadow: "0 2px 8px rgba(0, 0, 0, 0.25)"
    });
    const room = () => Math.ceil(root.getBoundingClientRect().height) + gap * 2;
    const html = doc.documentElement;
    const before = parseFloat(win.getComputedStyle(doc.body).paddingBottom) || 0;
    const reserve = () => {
      const r = room();
      doc.body.style.paddingBottom = `${before + r}px`;
      html.style.scrollPaddingBottom = `${r}px`;
    };
    reserve();
    if (win.ResizeObserver) new win.ResizeObserver(reserve).observe(root);
    const others = otherLinks(doc, root);
    const seen = /* @__PURE__ */ new Set();
    const show = (on) => {
      root.style.visibility = on ? "visible" : "hidden";
    };
    if (others.length && win.IntersectionObserver) {
      const io = new win.IntersectionObserver((entries) => {
        for (const e of entries) {
          if (e.isIntersecting) seen.add(e.target);
          else seen.delete(e.target);
        }
        show(seen.size === 0);
      });
      others.forEach((a) => io.observe(a));
    }
    return { root, link, others, show, seen };
  }

  // src/entries/withdraw-float.mjs
  var start = () => floatButton(document, window);
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start);
  else start();
})();
