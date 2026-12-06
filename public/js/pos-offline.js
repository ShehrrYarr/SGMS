/**
 * SGMS POS offline toolkit (window.SGMSPos), used by pos.js.
 *
 *  - db:       IndexedDB per shop: what the till downloaded (catalogue,
 *              customers, recent sales, its till number) and the queue of
 *              sales, returns and customers waiting to be sent.
 *  - api:      JSON calls to /app/pos/* that tell "offline" apart from
 *              "signed out" and from a real error.
 *  - deals:    the same maths as App\Services\DealEngine (percent / amount
 *              off pieces, and deal sets), so the till prices bills alone.
 *  - returns:  the same maths as SaleReturnService (what a return is worth).
 *  - receipt:  a receipt the till prints by itself when it is offline.
 *  - worker:   registers pos-sw.js, which keeps the POS page, its files and
 *              product photos so the POS opens with no internet.
 */
(function () {
  'use strict';

  // Same rounding as PHP round($x, 2), see pos.js.
  const round = (n) => {
    const x = Number(n) || 0;
    const cents = parseFloat((Math.abs(x) * 100).toPrecision(15));
    return (x < 0 ? -1 : 1) * Math.round(cents) / 100;
  };

  const uuid = () => (crypto.randomUUID ? crypto.randomUUID()
    : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
      const r = Math.random() * 16 | 0;
      return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
    }));

  /* ------------------------------------------------------------------ */
  /* IndexedDB                                                           */
  /* ------------------------------------------------------------------ */

  const req = (r) => new Promise((resolve, reject) => {
    r.onsuccess = () => resolve(r.result);
    r.onerror = () => reject(r.error);
  });

  async function open(tenantId) {
    const request = indexedDB.open('sgms-pos-' + tenantId, 1);
    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains('kv')) db.createObjectStore('kv');
      if (!db.objectStoreNames.contains('queue')) db.createObjectStore('queue', { keyPath: 'ref' });
    };
    const db = await req(request);

    const store = (name, mode) => db.transaction(name, mode).objectStore(name);

    return {
      get: (key) => req(store('kv', 'readonly').get(key)).then((v) => v ?? null),
      set: (key, value) => req(store('kv', 'readwrite').put(value, key)),
      queue: () => req(store('queue', 'readonly').getAll()).then((all) => all.sort((a, b) => a.n - b.n)),
      put: (entry) => req(store('queue', 'readwrite').put(entry)),
      drop: (ref) => req(store('queue', 'readwrite').delete(ref)),
    };
  }

  /* ------------------------------------------------------------------ */
  /* Server calls                                                        */
  /* ------------------------------------------------------------------ */

  class ApiError extends Error {
    constructor(kind, message, status = 0) {
      super(message || kind);
      this.kind = kind; // offline | auth | server | invalid
      this.status = status;
    }
  }

  const cookie = (name) => {
    const hit = document.cookie.split('; ').find((c) => c.startsWith(name + '='));
    return hit ? decodeURIComponent(hit.slice(name.length + 1)) : '';
  };

  async function call(method, url, body = null, { timeout = 20000, retried = false, refresh = null } = {}) {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), timeout);
    let res;

    try {
      res = await fetch(url, {
        method,
        credentials: 'same-origin',
        cache: 'no-store',
        signal: ctrl.signal,
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'X-XSRF-TOKEN': cookie('XSRF-TOKEN'),
        },
        body: body ? JSON.stringify(body) : undefined,
      });
    } catch (e) {
      throw new ApiError('offline', 'No connection');
    } finally {
      clearTimeout(timer);
    }

    // The page was open a long time: get a fresh security token once, then retry.
    if (res.status === 419 && !retried && refresh) {
      await fetch(refresh, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } }).catch(() => null);
      return call(method, url, body, { timeout, retried: true, refresh });
    }

    const type = res.headers.get('content-type') || '';
    if (res.status === 401 || res.status === 419 || res.redirected || (res.ok && !type.includes('json'))) {
      throw new ApiError('auth', 'Signed out', res.status);
    }

    let json = null;
    try { json = await res.json(); } catch (e) { /* not JSON */ }

    if (res.status === 422) throw new ApiError('invalid', json?.message || 'Check the details and try again.', 422);
    if (res.status === 403 || res.status === 404) throw new ApiError('invalid', json?.message || 'Not allowed.', res.status);
    if (!res.ok) throw new ApiError('server', json?.message || 'The server had a problem.', res.status);

    return json;
  }

  const query = (url, params) => {
    const u = new URL(url, location.href);
    Object.entries(params || {}).forEach(([k, v]) => { if (v !== null && v !== undefined && v !== '') u.searchParams.set(k, v); });
    return u.toString();
  };

  /* ------------------------------------------------------------------ */
  /* Deal maths (App\Services\DealEngine)                                */
  /* ------------------------------------------------------------------ */

  /** Most expensive first; ties keep their order. units: [[id, unit], ...] */
  const sorted = (units) => units.slice().sort((a, b) => (b[1].price - a[1].price) || (a[0] - b[0]));

  /** Share a group's saving over its pieces by price; the last piece takes the rounding. */
  function spread(units, saving) {
    saving = round(saving);
    const total = units.reduce((s, [, u]) => s + u.price, 0);
    const shares = new Map();
    let given = 0;
    units.forEach(([id, u], i) => {
      const share = i === units.length - 1
        ? round(saving - given)
        : (total > 0 ? round(saving * u.price / total) : 0);
      const value = Math.max(0, Math.min(u.price, share));
      shares.set(id, value);
      given = round(given + value);
    });
    return shares;
  }

  /** Is a deal still running today on this device's clock? */
  const running = (deal) => !deal.ends || deal.ends >= new Date().toLocaleDateString('en-CA');

  /**
   * Percent / amount off deals on loose lines: DealEngine::apply() with
   * discount deals only. lines: [{key, variant_id, quantity, unit_price, discount, eligible}],
   * productOf(variantId) -> product id.
   */
  function autoApply(lines, deals, productOf) {
    const units = [];
    lines.forEach((line, index) => {
      if (line.eligible === false) return;
      const product = productOf(line.variant_id);
      if (!product) return;
      for (let i = 0; i < line.quantity; i++) units.push([units.length, { line: index, price: round(line.unit_price), product }]);
    });

    const candidates = deals.filter(running).slice().sort((a, b) => a.id - b.id);
    const taken = new Map(); // unit id -> [deal id, discount]
    const applied = [];

    while (candidates.length && taken.size < units.length) {
      const free = units.filter(([id]) => !taken.has(id));
      let best = null;

      for (const deal of candidates) {
        const plan = planDiscount(deal, free);
        if (plan.saving > 0.009 && (!best || plan.saving > best.plan.saving + 0.009)) best = { deal, plan };
      }
      if (!best) break;

      for (const group of best.plan.groups) {
        for (const [unitId, off] of group) taken.set(unitId, [best.deal.id, off]);
      }
      applied.push({ deal_id: best.deal.id, name: best.deal.name, offer: best.deal.offer, times: best.plan.groups.length, saving: round(best.plan.saving) });
      candidates.splice(candidates.indexOf(best.deal), 1);
    }

    const byId = Object.fromEntries(deals.map((d) => [d.id, d]));
    const out = [];

    lines.forEach((line, index) => {
      const buckets = new Map();
      for (const [unitId, unit] of units) {
        if (unit.line !== index || !taken.has(unitId)) continue;
        const [dealId, off] = taken.get(unitId);
        const b = buckets.get(dealId) || { deal_id: dealId, quantity: 0, discount: 0 };
        b.quantity++;
        b.discount = round(b.discount + off);
        buckets.set(dealId, b);
      }
      const inDeals = [...buckets.values()].reduce((s, b) => s + b.quantity, 0);
      const base = { key: line.key ?? index, variant_id: line.variant_id, unit_price: round(line.unit_price) };

      if (line.quantity - inDeals > 0) {
        out.push({ ...base, quantity: line.quantity - inDeals, discount: round(line.discount || 0), deal_id: null, deal_group: null, deal_name: null });
      }
      for (const b of buckets.values()) {
        out.push({ ...base, quantity: b.quantity, discount: b.discount, deal_id: b.deal_id, deal_group: null, deal_name: byId[b.deal_id]?.name || null });
      }
    });

    return { lines: out, applied, saving: round(applied.reduce((s, a) => s + a.saving, 0)) };
  }

  function planDiscount(deal, free) {
    const products = new Set(deal.products || []);
    const max = deal.max || Infinity;
    const groups = [];

    for (const [unitId, unit] of sorted(free.filter(([, u]) => products.has(u.product)))) {
      if (groups.length >= max) break;
      const off = deal.percent
        ? round(unit.price * Math.min(100, deal.value) / 100)
        : Math.min(unit.price, round(deal.value));
      if (off > 0) groups.push([[unitId, off]]);
    }

    return { groups, saving: round(groups.reduce((s, g) => s + g.reduce((t, [, off]) => t + off, 0), 0)) };
  }

  /** The cart's price cuts in the shape pos.js shows (deal tags per line). */
  function preview(lines, deals, productOf) {
    const priced = autoApply(lines, deals, productOf);
    const tags = {};
    for (const line of priced.lines) {
      if (!line.deal_id) continue;
      const tag = tags[line.key] || { name: line.deal_name, discount: 0 };
      tag.discount = round(tag.discount + line.discount);
      tags[line.key] = tag;
    }
    return { ok: true, saving: priced.saving, applied: priced.applied, lines: tags, priced: priced.lines };
  }

  /**
   * Sale lines for one deal set: DealEngine::set(). pieces: [{id, price}]
   * in step order, each at its retail price.
   */
  function setLines(deal, pieces, group) {
    const units = pieces.map((p, i) => [i, { variant: p.id, price: round(p.price) }]);
    let discounts;

    if (deal.type === 'bxgy') {
      discounts = new Map(units.map(([i]) => [i, 0]));
      sorted(units).slice(-deal.free).forEach(([i, u]) => discounts.set(i, u.price));
    } else {
      const saving = Math.max(0, units.reduce((s, [, u]) => s + u.price, 0) - Number(deal.price));
      discounts = spread(units, saving);
    }

    const lines = new Map();
    for (const [i, u] of units) {
      const line = lines.get(u.variant) || { variant_id: u.variant, quantity: 0, unit_price: u.price, discount: 0, deal_id: deal.id, deal_group: group, deal_name: deal.name };
      line.quantity++;
      line.discount = round(line.discount + discounts.get(i));
      lines.set(u.variant, line);
    }
    return [...lines.values()];
  }

  /** SaleService::calculate(): totals of the lines as the server works them out. */
  function totals(lines, discount, taxRate) {
    let subtotal = 0;
    for (const l of lines) {
      const gross = round(l.quantity * l.unit_price);
      subtotal += round(gross - Math.min(gross, Math.max(0, round(l.discount || 0))));
    }
    subtotal = round(subtotal);
    const disc = Math.min(subtotal, Math.max(0, round(discount)));
    const rate = Math.max(0, Math.min(100, taxRate || 0));
    const tax = round((subtotal - disc) * rate / 100);
    return { subtotal, discount: disc, tax, total: round(subtotal - disc + tax) };
  }

  /* ------------------------------------------------------------------ */
  /* Return maths (SaleReturnService / Sale::returnFactors)              */
  /* ------------------------------------------------------------------ */

  /** Each line's share of the bill discount, coupon and tax. sale: PosCatalog::salePayload shape. */
  function factors(sale) {
    const subtotal = sale.sub;
    const discount = sale.disc;
    const coupon = Math.min(sale.coupon || 0, discount);
    const manual = discount - coupon;
    const eligible = sale.items.filter((i) => !i.deal).reduce((s, i) => s + i.tp, 0);
    const base = subtotal - discount;
    const withTax = base > 0 ? 1 + sale.tax / base : 0;

    return sale.items.map((item) => {
      const line = item.tp;
      if (line <= 0) return 0;
      const less = (subtotal > 0 ? manual * line / subtotal : 0) + (!item.deal && eligible > 0 ? coupon * line / eligible : 0);
      return Math.max(0, (line - less) / line) * withTax;
    });
  }

  /**
   * What returning these pieces is worth. qty: {itemIndex: quantity}.
   * Mirrors SaleReturnService::create (incl. the exact last return and the
   * part that clears the invoice's unpaid due first).
   */
  function returnValue(sale, qty) {
    const f = factors(sale);
    const lines = [];
    let total = 0;

    sale.items.forEach((item, i) => {
      const q = qty[i] || 0;
      if (q <= 0) return;
      const net = item.q > 0 ? round(item.tp / item.q) : 0;
      const unit = round(net * (f[i] || 0));
      const lineTotal = round(unit * q);
      lines.push({ index: i, unit, lineTotal, quantity: q });
      total += lineTotal;
    });
    total = round(total);

    const stillReturnable = sale.items.reduce((s, item) => s + Math.max(0, item.q - item.rq), 0);
    const returning = Object.values(qty).reduce((s, q) => s + (q || 0), 0);
    if (returning >= stillReturnable && lines.length) {
      const exact = round(sale.total - (sale.ship || 0) - sale.ret);
      const difference = round(exact - total);
      if (difference !== 0 && Math.abs(difference) < 1) {
        lines[lines.length - 1].lineTotal = round(lines[lines.length - 1].lineTotal + difference);
        total = exact;
      }
    }

    const adjusted = round(Math.min(sale.due, total));
    return { lines, total, adjusted, remaining: round(total - adjusted) };
  }

  /* ------------------------------------------------------------------ */
  /* Receipt printed by the till                                         */
  /* ------------------------------------------------------------------ */

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const num = (n) => Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  /**
   * doc: {title, number, at, cashier, customer, phone, lines:[{name, variant, qty, price, discount, label}],
   *       rows:[[label, amount, bold]], payments:[[label, amount]], note}
   */
  function receiptHtml(doc, shop) {
    const paper = shop.width === '58' ? 58 : 80;
    const content = paper === 58 ? 48 : 72;
    const date = new Date(doc.at).toLocaleString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true });
    const row = (a, b, cls = '') => `<tr class="${cls}"><td>${a}</td><td class="right">${b}</td></tr>`;

    return `<!DOCTYPE html><html><head><meta charset="utf-8"><title>${esc(doc.title)} ${esc(doc.number)}</title><style>
      @page { size: ${paper}mm auto; margin: 0; } * { box-sizing: border-box; }
      html, body { margin: 0; padding: 0; background: #fff; color: #000; }
      body { font-family: "Courier New", ui-monospace, monospace; font-size: ${paper === 58 ? '10.5px' : '12px'}; line-height: 1.35; }
      .receipt { width: ${content}mm; margin: 0 auto; padding: 3mm 0 6mm; } .center { text-align: center; } .right { text-align: right; }
      .bold { font-weight: 700; } .shop { font-size: ${paper === 58 ? '14px' : '17px'}; font-weight: 700; } .muted { color: #333; }
      hr { border: 0; border-top: 1px dashed #000; margin: 2mm 0; } table { width: 100%; border-collapse: collapse; } td { vertical-align: top; padding: .4mm 0; }
      .grand td { font-size: ${paper === 58 ? '13px' : '15px'}; font-weight: 700; padding-top: 1mm; } .tag { border: 1px solid #000; padding: 0 1mm; }
    </style></head><body><div class="receipt">
      <div class="center"><div class="shop">${esc(shop.shop)}</div><div>${esc(shop.branch)}</div>
        ${shop.address ? `<div class="muted">${esc(shop.address)}</div>` : ''}${shop.phone ? `<div class="muted">Tel: ${esc(shop.phone)}</div>` : ''}</div>
      <hr><table>
        ${row(esc(doc.title), `<b>${esc(doc.number)}</b>`)}${row('Date', esc(date))}${row('Cashier', esc(doc.cashier || '-'))}
        ${row('Customer', esc(doc.customer || 'Walk-in Customer'))}${doc.phone ? row('Phone', esc(doc.phone)) : ''}
      </table><hr><table>
        ${doc.lines.map((l) => `<tr><td colspan="2" class="bold">${esc(l.name)}</td></tr>
          ${row(`${esc(l.variant)} &nbsp; ${l.qty} x ${num(l.price)}`, num(l.qty * l.price))}
          ${l.discount > 0 ? row(`&nbsp; ${esc(l.label || 'Discount')}`, '-' + num(l.discount), 'muted') : ''}`).join('')}
      </table><hr><table>
        ${doc.rows.map(([label, amount, cls]) => row(esc(label), amount, cls || '')).join('')}
      </table>
      ${doc.payments.length ? `<hr><table>${doc.payments.map(([label, amount, cls]) => row(esc(label), num(amount), cls || '')).join('')}</table>` : ''}
      <hr><div class="center"><div>${esc(shop.footer)}</div><div class="muted" style="margin-top:2mm">${esc(doc.number)}</div>
        ${doc.note ? `<div style="margin-top:2mm"><span class="tag">${esc(doc.note)}</span></div>` : ''}</div>
    </div><script>window.addEventListener('load', function () { setTimeout(function () { window.focus(); window.print(); }, 250); });<\/script></body></html>`;
  }

  function printHtml(html) {
    let frame = document.getElementById('sgms-print-frame');
    if (frame) frame.remove();
    frame = document.createElement('iframe');
    frame.id = 'sgms-print-frame';
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;';
    frame.srcdoc = html;
    document.body.appendChild(frame);
  }

  /* ------------------------------------------------------------------ */
  /* Service worker + saved copies                                       */
  /* ------------------------------------------------------------------ */

  const PAGE_CACHE = 'sgms-pos-pages';
  const ASSET_CACHE = 'sgms-pos-assets';
  const IMAGE_CACHE = 'sgms-pos-images';

  /** The key the worker saves the POS page under: path + ?branch only. */
  function pageKey(href) {
    const u = new URL(href, location.href);
    const branch = u.searchParams.get('branch');
    return u.origin + u.pathname + (branch ? '?branch=' + branch : '');
  }

  async function registerWorker(swUrl, scope) {
    if (!('serviceWorker' in navigator) || !window.caches) return false;
    try {
      await navigator.serviceWorker.register(swUrl, { scope });
    } catch (e) {
      return false;
    }
    // The first visit is not served by the worker yet: save this page and its files now.
    await saveShell().catch(() => null);
    return true;
  }

  async function saveShell() {
    const pages = await caches.open(PAGE_CACHE);
    const key = pageKey(location.href);
    if (!(await pages.match(key)) && !new URL(location.href).searchParams.has('exchange')) {
      const res = await fetch(key, { credentials: 'same-origin' });
      if (res.ok && !res.redirected) await pages.put(key, res);
    }

    const urls = new Set();
    document.querySelectorAll('link[rel="stylesheet"][href], link[rel="shortcut icon"][href], script[src]').forEach((el) => urls.add(el.href || el.src));
    performance.getEntriesByType('resource').forEach((e) => {
      if (['link', 'script', 'css', 'other'].includes(e.initiatorType) || /\.(woff2?|ttf|css|js)(\?|$)/.test(e.name)) urls.add(e.name);
    });

    const assets = await caches.open(ASSET_CACHE);
    for (const url of urls) {
      const u = new URL(url, location.href);
      if (u.origin !== location.origin || u.pathname.includes('/app/pos/')) continue;
      if (await caches.match(u.href)) continue;
      await assets.add(u.href).catch(() => null);
    }
  }

  /** Keep product photos on the device (a few at a time, in the background). */
  async function saveImages(urls) {
    if (!window.caches) return;
    const cache = await caches.open(IMAGE_CACHE);
    const todo = [];
    for (const url of new Set(urls.filter(Boolean))) {
      if (!(await cache.match(url))) todo.push(url);
    }
    const worker = async () => {
      while (todo.length) {
        const url = todo.shift();
        const own = new URL(url, location.href).origin === location.origin;
        // Photos on another host without CORS are kept as opaque copies (they still show in <img>).
        const response = await fetch(url, own ? {} : { mode: 'no-cors' }).catch(() => null);
        if (response && (response.ok || response.type === 'opaque')) await cache.put(url, response).catch(() => null);
      }
    };
    await Promise.all([worker(), worker(), worker(), worker()]);
  }

  window.SGMSPos = {
    round, uuid, open, call, query, ApiError,
    deals: { autoApply, preview, setLines, totals, running },
    returns: { factors, returnValue },
    receipt: { html: receiptHtml, print: printHtml },
    worker: { register: registerWorker, saveImages, pageKey },
  };
})();
