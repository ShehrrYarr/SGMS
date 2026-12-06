/**
 * SGMS POS terminal (Alpine component).
 *
 * The till sells from what it keeps on this device (window.SGMSPos, see
 * pos-offline.js): the branch catalogue with stock, deals, accounts,
 * customers and the last 30 days of sales. So it keeps working with no
 * internet: every sale or return made offline is numbered by the till
 * (MAIN-T2-00042), printed, and queued; the queue is sent as soon as the
 * connection is back. Online, a sale is sent straight away and checked by
 * the server like any checkout.
 *
 * Deals: set deals (bundle, buy X get Y, multi-buy) are cards in the grid.
 * Tapping one walks the cashier through a popup, one step per piece, and
 * adds the finished set to the cart as one block. Percent / amount off deals
 * apply to loose lines by themselves (worked out on the till, same maths as
 * the server's DealEngine).
 */
document.addEventListener('alpine:init', () => {
  // Money rounding that matches PHP's round($x, 2) (half away from zero, after
  // trimming float noise), so the till's totals always equal the server's.
  // Plain Math.round(x * 100) / 100 is off by a paisa on values like 4.725.
  const round = (n) => {
    const x = Number(n) || 0;
    const cents = parseFloat((Math.abs(x) * 100).toPrecision(15));
    return (x < 0 ? -1 : 1) * Math.round(cents) / 100;
  };
  const P = window.SGMSPos;
  const plain = (x) => JSON.parse(JSON.stringify(x ?? null));
  const DAY = 24 * 3600 * 1000;
  const pad = (n, len) => String(n).padStart(len, '0');

  Alpine.data('posTerminal', (config) => ({
    config,
    loading: true,
    base: [],        // catalogue as the server last sent it (stock incl. sales already sent)
    products: [],    // the same with this till's unsent sales and returns taken off / put back
    variantIndex: {},
    codeIndex: {},
    productIndex: {},
    colorMap: {},
    sizeMap: {},

    // Catalogue filters ('deals' is the Deals chip)
    query: '',
    category: null,
    colorId: null,
    sizeId: null,
    inStockOnly: false,
    showFilters: false,
    limit: 60,

    // Cart: loose lines + deal sets
    cart: [],
    dealSets: [],
    customer: null,
    priceMode: 'retail',
    discountValue: 0,
    discountType: 'amount',
    applyTax: false,
    notes: '',
    lastAdded: null,
    exchange: null, // credit from a return, used on this bill

    // UI state
    picker: null,
    dealPick: null,
    cartOpen: false,
    checkoutOpen: false,
    heldOpen: false,
    syncOpen: false,
    customerOpen: false,
    customerQuery: '',
    customerResults: [],
    newCustomer: { open: false, name: '', phone: '', saving: false },
    ret: null,

    // Checkout
    payments: [],
    tendered: null,
    submitting: false,
    result: null,
    held: [],

    // Price cuts that apply by themselves (worked out on the till)
    pricing: null,

    // Offline: what this device keeps, and the queue of what it has not sent yet
    db: null,
    deviceId: null,
    till: null,
    noTill: false,
    online: navigator.onLine,
    signedOut: false,
    refreshing: false,
    syncing: false,
    queue: [],
    customers: [],
    customersRaw: [],
    sales: [],
    salesSince: null,
    hashes: { products: null, customers: null },
    dataAt: null,
    lastSync: null,
    clock: Date.now(),
    // Can this device open the POS with no internet? (needs the service worker, so HTTPS or localhost)
    canReopen: !!(navigator.serviceWorker && navigator.serviceWorker.controller),

    async init() {
      this.applyLists();
      this.applyTax = config.taxRate > 0;
      this.restore();
      if (config.exchange) {
        this.exchange = config.exchange;
        if (config.exchange.customer) this.customer = config.exchange.customer;
      }
      this.held = this.readHeld();

      this._onKey = (e) => this.onKey(e);
      this._online = () => { this.online = true; this.refresh(); this.syncNow(); };
      this._offline = () => { this.online = false; };
      window.addEventListener('keydown', this._onKey);
      window.addEventListener('online', this._online);
      window.addEventListener('offline', this._offline);

      // Safety net while offline on a device that can't reopen the POS without internet:
      // ask before a refresh, closing the tab or following a link away from the till.
      this._unload = (e) => {
        if (this.online || this.canReopen) return;
        e.preventDefault();
        e.returnValue = '';
      };
      this._leave = (e) => {
        if (this.online || this.canReopen || e.defaultPrevented || e.button !== 0) return;
        const link = e.target.closest && e.target.closest('a[href]');
        if (!link || link.target === '_blank' || link.hasAttribute('download') || link.getAttribute('href').startsWith('#')) return;
        if (!window.confirm('You are offline. If you leave the POS now it cannot open again until the internet is back.\n\nSales already made are kept on this device. Leave anyway?')) {
          e.preventDefault();
          e.stopImmediatePropagation();
        }
      };
      window.addEventListener('beforeunload', this._unload);
      document.addEventListener('click', this._leave, true);
      this._timers = [
        setInterval(() => { this.clock = Date.now(); }, 30000),
        setInterval(() => this.refresh(), 3 * 60000),
        setInterval(() => this.syncNow(), 30000),
      ];

      try {
        this.db = await P.open(config.tenantId);
      } catch (e) {
        this.db = null; // private window: works online only
      }

      await this.loadLocal();

      if (navigator.onLine) {
        await this.refresh();
        this.syncNow();
      } else {
        this.online = false;
        if (!this.till) this.noTill = true;
      }

      if (!this.products.length && !navigator.onLine) this.loading = false;
      if (await P.worker.register(config.urls.worker, config.urls.scope)) this.canReopen = true;
      // Ask the browser to keep this till's data even when the disk runs low (HTTPS only).
      if (navigator.storage && navigator.storage.persist) navigator.storage.persist().catch(() => null);
    },

    destroy() {
      window.removeEventListener('keydown', this._onKey);
      window.removeEventListener('online', this._online);
      window.removeEventListener('offline', this._offline);
      window.removeEventListener('beforeunload', this._unload);
      document.removeEventListener('click', this._leave, true);
      (this._timers || []).forEach(clearInterval);
    },

    key(name) { return `${name}-${config.branchId}`; },

    applyLists() {
      this.colorMap = Object.fromEntries((this.config.colors || []).map((c) => [c.id, c]));
      this.sizeMap = Object.fromEntries((this.config.sizes || []).map((s, i) => [s.id, { ...s, sort: i }]));
    },

    /* ---------------- What this device keeps ---------------- */

    async loadLocal() {
      if (!this.db) return;
      try {
        let device = await this.db.get('device');
        if (!device) {
          device = P.uuid();
          await this.db.set('device', device);
        }
        this.deviceId = device;

        const [snap, sales, till, meta, queue] = await Promise.all([
          this.db.get(this.key('data')), this.db.get(this.key('sales')), this.db.get(this.key('till')), this.db.get(this.key('meta')), this.db.queue(),
        ]);

        this.till = till;
        this.queue = queue;
        this.lastSync = meta?.lastSync || null;
        if (sales) {
          this.sales = sales.list || [];
          this.salesSince = sales.since || null;
        }
        if (snap) {
          this.applySettings(snap.settings);
          this.base = snap.products || [];
          this.customersRaw = snap.customers || [];
          this.hashes = snap.hashes || this.hashes;
          this.dataAt = snap.fetchedAt || null;
          this.buildCustomers();
          this.derive();
          this.loading = false;
        }
        this.markPending();
      } catch (e) {
        console.error(e);
      }
    },

    applySettings(settings) {
      if (!settings) return;
      Object.assign(this.config, settings);
      this.applyLists();
      if (!this.config.cashAccountId && this.config.accounts?.length) this.config.cashAccountId = this.config.accounts[0].id;
      this.dealSets = this.liveSets(this.dealSets);
    },

    async saveSnapshot() {
      if (!this.db) return;
      await this.db.set(this.key('data'), plain({
        settings: {
          currency: this.config.currency, taxRate: this.config.taxRate, canEditPrice: this.config.canEditPrice, autoPrint: this.config.autoPrint,
          deals: this.config.deals, autoDeals: this.config.autoDeals, categories: this.config.categories, colors: this.config.colors, sizes: this.config.sizes,
          accounts: this.config.accounts, cashAccountId: this.config.cashAccountId, receipt: this.config.receipt,
        },
        products: this.base,
        customers: this.customersRaw,
        hashes: this.hashes,
        fetchedAt: this.dataAt,
      }));
    },

    async saveSales() {
      if (!this.db) return;
      const oldest = Date.now() - 31 * DAY;
      this.sales = this.sales.filter((s) => s.local || new Date(s.at).getTime() >= oldest);
      await this.db.set(this.key('sales'), plain({ since: this.salesSince, list: this.sales.filter((s) => !s.remote) }));
    },

    /** Download what changed (catalogue, stock, deals, customers, sales). */
    async refresh(manual = false) {
      if (this.refreshing) return;
      if (!navigator.onLine) {
        this.online = false;
        if (manual) SGMS.toast('warning', 'No internet. Selling from the copy saved on this device.');
        return;
      }

      this.refreshing = true;
      try {
        if (!this.till || this.till.retired || this.till.branch_id !== config.branchId) await this.registerTill();

        const fetchData = () => P.call('GET', P.query(config.urls.data, {
          till: this.till.id, products: this.hashes.products, customers: this.hashes.customers, sales_since: this.salesSince,
        }), null, { refresh: config.urls.page, timeout: 45000 });

        let res = await fetchData();
        if (res.till.retired) {
          this.till = null;
          await this.registerTill();
          res = await fetchData();
        }
        await this.adoptTill(res.till);

        this.applySettings(res.settings);
        if (res.products) this.base = res.products;
        if (res.customers) this.customersRaw = res.customers;
        this.hashes = { products: res.products_hash, customers: res.customers_hash };
        this.dataAt = Date.now();
        this.mergeSales(res.sales, res.sales_full);
        this.salesSince = res.sales_since;

        this.buildCustomers();
        this.derive();
        await this.saveSnapshot();
        await this.saveSales();

        this.online = true;
        this.signedOut = false;
        this.noTill = false;
        P.worker.saveImages(this.base.map((p) => p.img));
      } catch (e) {
        this.apiProblem(e, manual);
      } finally {
        this.refreshing = false;
        this.loading = false;
      }
    },

    async registerTill() {
      const res = await P.call('POST', config.urls.till, {
        branch_id: config.branchId, device_id: this.deviceId || P.uuid(), device_label: navigator.userAgent.slice(0, 120),
      }, { refresh: config.urls.page });
      await this.adoptTill(res.till);
    },

    /** Keep the till's numbering ahead of what the server has seen. */
    async adoptTill(t) {
      if (!t) return;
      const same = this.till && this.till.id === t.id;
      this.till = {
        ...t,
        saleSeq: Math.max(t.last_sale_no, same ? this.till.saleSeq || 0 : 0),
        returnSeq: Math.max(t.last_return_no, same ? this.till.returnSeq || 0 : 0),
      };
      this.noTill = false;
      if (this.db) await this.db.set(this.key('till'), plain(this.till));
    },

    async nextSeq(kind) {
      const field = kind === 'sale' ? 'saleSeq' : 'returnSeq';
      this.till[field] = (this.till[field] || 0) + 1;
      if (this.db) await this.db.set(this.key('till'), plain(this.till));
      return this.till[field];
    },

    async releaseSeq(kind, seq) {
      const field = kind === 'sale' ? 'saleSeq' : 'returnSeq';
      if (this.till[field] === seq) {
        this.till[field] = seq - 1;
        if (this.db) await this.db.set(this.key('till'), plain(this.till));
      }
    },

    tillNumber(kind, seq) {
      return this.till.prefix + (kind === 'sale' ? '-' : '-R') + pad(seq, 5);
    },

    apiProblem(e, loud = false) {
      if (e?.kind === 'offline') {
        this.online = false;
        if (loud) SGMS.toast('warning', 'No internet. Selling from the copy saved on this device.');
      } else if (e?.kind === 'auth') {
        this.signedOut = true;
        if (loud) SGMS.toast('warning', 'You are signed out. Sales are kept on this device until you sign in again.');
      } else {
        if (loud) SGMS.toast('error', e?.message || 'Something went wrong.');
        console.error(e);
      }
    },

    buildCustomers() {
      const list = this.customersRaw.map(([id, label, phone, balance]) => ({ id, ref: null, label, phone, balance }));
      // Customers added on this till that are not sent yet.
      for (const entry of this.queue) {
        if (entry.kind === 'customer') list.push({ id: null, ref: entry.ref, label: entry.op.name, phone: entry.op.phone, balance: 0, local: true });
      }
      this.customers = list;
    },

    mergeSales(list, full) {
      if (full) this.sales = this.sales.filter((s) => s.local);
      for (const sale of list || []) {
        this.sales = this.sales.filter((s) => s.id !== sale.id && !(sale.ref && s.ref === sale.ref));
        this.sales.push(sale);
      }
    },

    /** Stock the till sells against: the server's, minus sales (plus returns) not sent yet. */
    derive() {
      const products = plain(this.base);
      const delta = {};
      for (const entry of this.queue) {
        for (const [id, qty] of Object.entries(entry.stock || {})) delta[id] = (delta[id] || 0) + qty;
      }
      for (const p of products) {
        for (const v of p.v) if (delta[v.id]) v.q += delta[v.id];
      }
      this.products = products;
      this.buildIndex();
      this.syncCartStock();
      this.refreshPricing();
    },

    /** A sale or return the server has now: count it in the server copy too, until the next download. */
    moveStock(stock) {
      if (!stock) return;
      for (const p of this.base) {
        for (const v of p.v) if (stock[v.id]) v.q += stock[v.id];
      }
    },

    markPending() {
      try {
        const all = JSON.parse(localStorage.getItem('sgms-pos-pending') || '{}');
        all[config.tenantId] = this.queue.length;
        localStorage.setItem('sgms-pos-pending', JSON.stringify(all));
      } catch (e) { /* private mode */ }
    },

    buildIndex() {
      this.variantIndex = {};
      this.codeIndex = {};
      this.productIndex = {};
      for (const p of this.products) {
        this.productIndex[p.id] = p;
        for (const v of p.v) {
          this.variantIndex[v.id] = { v, p };
          if (v.bc) this.codeIndex[String(v.bc).toLowerCase()] = v.id;
          if (v.s) this.codeIndex[String(v.s).toLowerCase()] = v.id;
        }
      }
    },

    syncCartStock() {
      for (const line of this.cart) {
        const ref = this.variantIndex[line.id];
        line.stock = ref ? ref.v.q : 0;
      }
    },

    /* ---------------- Connection status ---------------- */

    /** Online and signed in: stock is fresh, so the till holds the cashier to it. */
    get strictStock() { return this.online && !this.signedOut; },

    get lastContact() { return Math.max(this.dataAt || 0, this.lastSync || 0) || null; },

    get stale() { return !this.online && this.lastContact && this.clock - this.lastContact > DAY; },

    get netLabel() {
      if (this.signedOut) return 'Signed out';
      if (!this.online) return 'Offline';
      if (this.syncing) return 'Syncing';
      return this.queue.length ? 'Waiting' : 'Online';
    },

    get netClass() {
      if (this.signedOut) return 'is-warn';
      if (!this.online) return 'is-off';
      return this.queue.length ? 'is-warn' : 'is-on';
    },

    ago(ts) {
      if (!ts) return 'never';
      const m = Math.round((this.clock - ts) / 60000);
      if (m < 1) return 'just now';
      if (m < 60) return `${m} min ago`;
      const h = Math.round(m / 60);
      return h < 48 ? `${h} h ago` : `${Math.round(h / 24)} days ago`;
    },

    /* ---------------- Catalogue ---------------- */

    get filtered() {
      if (this.category === 'deals') return [];

      const q = this.query.trim().toLowerCase();
      let list = this.products;

      if (this.category) list = list.filter((p) => p.c === this.category);

      if (this.colorId || this.sizeId || this.inStockOnly) {
        list = list.filter((p) => p.v.some((v) =>
          (!this.colorId || v.co === this.colorId) &&
          (!this.sizeId || v.sz === this.sizeId) &&
          (!this.inStockOnly || v.q > 0)));
      }

      if (q) {
        list = list.filter((p) => p.n.toLowerCase().includes(q)
          || (p.sku || '').toLowerCase().includes(q)
          || p.v.some((v) => String(v.bc).toLowerCase() === q || String(v.s).toLowerCase().includes(q)));
      }

      return list;
    },

    get visible() {
      return this.filtered.slice(0, this.limit);
    },

    get liveDeals() { return (this.config.deals || []).filter(P.deals.running); },

    /** Deal cards: all of them under the Deals chip, first on "All", matching ones when searching. */
    get visibleDeals() {
      const deals = this.liveDeals;
      const q = this.query.trim().toLowerCase();
      if (this.category === 'deals') return q ? deals.filter((d) => d.name.toLowerCase().includes(q)) : deals;
      if (this.category || this.activeFilterCount) return [];
      return q ? deals.filter((d) => d.name.toLowerCase().includes(q)) : deals;
    },

    get activeFilterCount() {
      return [this.colorId, this.sizeId, this.inStockOnly || null].filter(Boolean).length;
    },

    stockOf(p) {
      return p.v.reduce((sum, v) => sum + Math.max(0, v.q), 0);
    },

    priceLabel(p) {
      const prices = p.v.map((v) => v.p);
      const min = Math.min(...prices);
      const max = Math.max(...prices);
      return min === max ? this.money(min) : this.money(min) + ' +';
    },

    initials(name) {
      return name.split(' ').filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase();
    },

    colorHex(id) { return this.colorMap[id]?.hex_code || null; },
    colorName(id) { return this.colorMap[id]?.name || 'Standard'; },
    sizeCode(id) { return this.sizeMap[id]?.code || this.sizeMap[id]?.name || '—'; },

    variantLabel(v) {
      return [v.co ? this.colorName(v.co) : null, v.sz ? this.sizeCode(v.sz) : null].filter(Boolean).join(' / ') || 'Standard';
    },

    money(value) {
      return SGMS.money(value, this.config.currency);
    },

    /* ---------------- Scanning & search ---------------- */

    submitSearch() {
      const q = this.query.trim().toLowerCase();
      if (!q) return;

      const id = this.codeIndex[q];
      if (id) {
        this.addVariant(id);
        this.query = '';
        return;
      }

      const list = this.filtered;
      if (list.length === 1) {
        this.openProduct(list[0]);
        return;
      }

      if (list.length === 0 && this.visibleDeals.length === 1) {
        this.openDeal(this.visibleDeals[0]);
        return;
      }

      if (list.length === 0) this.lookupRemote(q);
    },

    async lookupRemote(code) {
      if (!this.online || !this.till) {
        SGMS.toast('warning', `No item found for "${code}"`);
        return;
      }
      let found = null;
      try {
        found = (await P.call('GET', P.query(config.urls.lookup, { till: this.till.id, code }))).found;
      } catch (e) {
        this.apiProblem(e);
      }
      if (!found) {
        SGMS.toast('warning', `No item found for "${code}"`);
        return;
      }
      if (!this.variantIndex[found.v.id]) {
        for (const list of [this.base, this.products]) {
          let product = list.find((p) => p.id === found.p.id);
          if (!product) {
            product = { ...found.p, v: [] };
            list.push(product);
          }
          product.v.push({ ...found.v });
        }
        this.buildIndex();
      }
      this.query = '';
      this.addVariant(found.v.id);
    },

    openProduct(p) {
      if (p.v.length === 1) {
        this.addVariant(p.v[0].id);
        return;
      }
      this.picker = p;
    },

    get pickerColors() {
      if (!this.picker) return [];
      return [...new Set(this.picker.v.map((v) => v.co))];
    },

    get pickerSizes() {
      if (!this.picker) return [];
      const ids = [...new Set(this.picker.v.map((v) => v.sz))];
      return ids.sort((a, b) => (this.sizeMap[a]?.sort ?? 999) - (this.sizeMap[b]?.sort ?? 999));
    },

    pickerCell(colorId, sizeId) {
      return this.picker?.v.find((v) => v.co === colorId && v.sz === sizeId) || null;
    },

    /* ---------------- Stock across loose lines and deal sets ---------------- */

    /** Pieces of a variant already on the bill (loose + every deal set). */
    usedQty(id) {
      const loose = this.cart.find((l) => l.id === id)?.qty || 0;
      return loose + this.setUsage(id);
    },

    setUsage(id, except = null) {
      return this.dealSets.reduce((sum, s) => s === except ? sum : sum + s.qty * s.pieces.filter((pc) => pc.id === id).length, 0);
    },

    /* ---------------- Cart ---------------- */

    get hasItems() { return this.cart.length > 0 || this.dealSets.length > 0; },

    addVariant(id, qty = 1) {
      const ref = this.variantIndex[id];
      if (!ref) return;
      const { v, p } = ref;
      const line = this.cart.find((l) => l.id === id);
      const used = this.usedQty(id);

      if (used + qty > v.q) {
        if (this.strictStock) {
          SGMS.toast('warning', `Only ${Math.max(0, v.q)} in stock — ${p.n} (${this.variantLabel(v)})`);
          if (v.q <= used) return;
          qty = v.q - used;
        } else {
          // Offline the till can't see other tills: warn, but let the sale go ahead.
          SGMS.toast('warning', `This till counts ${Math.max(0, v.q - used)} left of ${p.n} (${this.variantLabel(v)}). Added anyway.`);
        }
      }

      if (line) {
        line.qty += qty;
      } else {
        this.cart.unshift({
          id, pid: p.id, name: p.n, variant: this.variantLabel(v), sku: v.s,
          retail: v.p, wholesale: v.w,
          price: this.priceMode === 'wholesale' && v.w > 0 ? v.w : v.p,
          qty, discount: 0, stock: v.q, hex: this.colorHex(v.co),
        });
      }

      this.lastAdded = id;
      setTimeout(() => { if (this.lastAdded === id) this.lastAdded = null; }, 700);
      this.persist();
    },

    setQty(line, value) {
      let qty = parseInt(value, 10) || 0;
      if (qty <= 0) { this.remove(line); return; }
      const max = Math.max(0, line.stock - this.setUsage(line.id));
      if (qty > max) {
        if (this.strictStock) {
          SGMS.toast('warning', `Only ${max} more in stock for ${line.name}`);
          qty = max;
          if (qty <= 0) { this.remove(line); return; }
        } else if (qty > line.qty) {
          SGMS.toast('warning', `This till counts ${max} in stock for ${line.name}. Added anyway.`);
        }
      }
      line.qty = qty;
      this.persist();
    },

    inc(line) { this.setQty(line, line.qty + 1); },
    dec(line) { this.setQty(line, line.qty - 1); },

    remove(line) {
      this.cart = this.cart.filter((l) => l !== line);
      this.persist();
    },

    async clearCart(ask = true) {
      if (ask && this.hasItems && !(await SGMS.confirm({ title: 'Clear the cart?', confirmText: 'Clear' }))) return;
      this.cart = [];
      this.dealSets = [];
      this.pricing = null;
      this.customer = this.exchange?.customer || null;
      this.discountValue = 0;
      this.notes = '';
      this.persist();
    },

    setPriceMode(mode) {
      this.priceMode = mode;
      for (const line of this.cart) {
        line.price = mode === 'wholesale' && line.wholesale > 0 ? line.wholesale : line.retail;
      }
      this.persist();
    },

    lineTotal(line) {
      return Math.max(0, round(line.qty * line.price - (Number(line.discount) || 0)));
    },

    get itemCount() {
      return this.cart.reduce((s, l) => s + l.qty, 0) + this.dealSets.reduce((s, set) => s + set.qty * set.pieces.length, 0);
    },

    get subtotal() {
      return round(this.cart.reduce((s, l) => s + this.lineTotal(l), 0) + this.dealSets.reduce((s, set) => s + this.setTotal(set) * set.qty, 0));
    },

    /* Price cuts that apply by themselves on loose lines. */
    get liveAutoDeals() { return (this.config.autoDeals || []).filter(P.deals.running); },
    get appliedDeals() { return this.pricing?.applied || []; },
    get dealSaving() { return round(this.pricing?.saving || 0); },
    get afterDeals() { return round(this.subtotal - this.dealSaving); },

    autoTag(line) {
      return this.pricing?.lines?.[line.id] || null;
    },

    get discountAmount() {
      const d = Math.max(0, Number(this.discountValue) || 0);
      const base = Math.max(0, this.afterDeals);
      const amount = this.discountType === 'percent' ? base * Math.min(d, 100) / 100 : d;
      return round(Math.min(amount, base));
    },

    get taxAmount() {
      return this.applyTax ? round((this.afterDeals - this.discountAmount) * this.config.taxRate / 100) : 0;
    },

    get total() { return round(this.afterDeals - this.discountAmount + this.taxAmount); },
    get exchangeCredit() { return this.exchange ? Math.min(this.exchange.credit, this.total) : 0; },
    get payable() { return round(this.total - this.exchangeCredit); },

    lineItems() {
      return this.cart.map((l) => ({ variant_id: l.id, quantity: l.qty, unit_price: round(l.price), discount: round(l.discount) }));
    },

    /** Loose lines for the deal maths (lines with their own discount stay out of deals). */
    dealLineInput() {
      return this.lineItems().map((l) => ({ key: l.variant_id, ...l, eligible: l.discount <= 0 }));
    },

    productOf(variantId) {
      return this.variantIndex[variantId]?.p.id || null;
    },

    schedulePricing() {
      this.refreshPricing();
    },

    refreshPricing() {
      const deals = this.liveAutoDeals;
      if (!this.cart.length || !deals.length) {
        this.pricing = null;
        return;
      }
      this.pricing = P.deals.preview(this.dealLineInput(), deals, (id) => this.productOf(id));
    },

    /* ---------------- Deal cards ---------------- */

    dealDef(id) { return (this.config.deals || []).find((d) => d.id === id) || null; },

    /** Eligible products for a step, from the loaded catalogue, in-stock first. */
    stepProducts(deal, step) {
      const ids = deal.steps[step]?.products || [];
      return ids.map((id) => this.productIndex[id]).filter(Boolean)
        .sort((a, b) => (this.stockOf(b) > 0) - (this.stockOf(a) > 0) || a.n.localeCompare(b.n));
    },

    dealAvailable(deal) {
      return deal.steps.every((_, i) => this.stepProducts(deal, i).some((p) => p.v.some((v) => v.q - this.usedQty(v.id) > 0)));
    },

    dealImage(deal) {
      for (const step of deal.steps) {
        for (const id of step.products) {
          if (this.productIndex[id]?.img) return this.productIndex[id].img;
        }
      }
      return null;
    },

    dealPriceLabel(deal) {
      if (deal.type === 'bxgy') return `Buy ${deal.steps.length - deal.free}, get ${deal.free} free`;
      return this.money(deal.price).replace('.00', '');
    },

    setsOf(dealId) {
      return this.dealSets.filter((s) => s.deal === dealId).reduce((n, s) => n + s.qty, 0);
    },

    openDeal(deal) {
      if (deal.max && this.setsOf(deal.id) >= deal.max) {
        SGMS.toast('warning', `"${deal.name}" can be sold ${deal.max} ${deal.max === 1 ? 'time' : 'times'} per bill.`);
        return;
      }
      if (this.strictStock && !this.dealAvailable(deal)) {
        SGMS.toast('warning', `Not enough stock at this branch for "${deal.name}".`);
        return;
      }
      this.dealPick = { deal, step: 0, picks: [], phase: 'product', product: null, scan: '' };
      this.enterStep();
    },

    closeDeal() {
      this.dealPick = null;
      this.$nextTick(() => this.$refs.search?.focus());
    },

    enterStep() {
      const pick = this.dealPick;
      if (pick.step >= pick.deal.steps.length) {
        pick.phase = 'summary';
        pick.product = null;
        return;
      }
      const products = this.stepProducts(pick.deal, pick.step);
      if (products.length === 1) {
        pick.phase = 'variant';
        pick.product = products[0];
      } else {
        pick.phase = 'product';
        pick.product = null;
      }
      this.$nextTick(() => this.$refs.dealScan?.focus());
    },

    /** Pieces left for the deal being built (stock minus the bill minus this deal's picks). */
    pickRemaining(id) {
      const ref = this.variantIndex[id];
      if (!ref) return 0;
      return ref.v.q - this.usedQty(id) - (this.dealPick?.picks.filter((p) => p === id).length || 0);
    },

    /** Can this piece be picked? Offline the till only warns about stock. */
    pickable(id) {
      return !this.strictStock || this.pickRemaining(id) > 0;
    },

    productRemaining(p) {
      return p.v.reduce((sum, v) => sum + Math.max(0, this.pickRemaining(v.id)), 0);
    },

    get dealPickColors() {
      const p = this.dealPick?.product;
      return p ? [...new Set(p.v.map((v) => v.co))] : [];
    },

    get dealPickSizes() {
      const p = this.dealPick?.product;
      if (!p) return [];
      const ids = [...new Set(p.v.map((v) => v.sz))];
      return ids.sort((a, b) => (this.sizeMap[a]?.sort ?? 999) - (this.sizeMap[b]?.sort ?? 999));
    },

    dealCell(colorId, sizeId) {
      return this.dealPick?.product?.v.find((v) => v.co === colorId && v.sz === sizeId) || null;
    },

    pickDealProduct(p) {
      this.dealPick.product = p;
      this.dealPick.phase = 'variant';
      this.$nextTick(() => this.$refs.dealScan?.focus());
    },

    stepAccepts(id) {
      const pick = this.dealPick;
      const ref = this.variantIndex[id];
      return !!ref && (pick.deal.steps[pick.step]?.products || []).includes(ref.p.id);
    },

    pickDealVariant(id) {
      const pick = this.dealPick;
      if (!pick || pick.phase === 'summary') return;
      const ref = this.variantIndex[id];
      if (!ref) return;
      if (!this.stepAccepts(id)) {
        SGMS.toast('warning', `${ref.p.n} is not part of this step.`);
        return;
      }
      if (this.pickRemaining(id) <= 0) {
        if (this.strictStock) {
          SGMS.toast('warning', `No more ${ref.p.n} (${this.variantLabel(ref.v)}) in stock.`);
          return;
        }
        SGMS.toast('warning', `This till counts no more ${ref.p.n} (${this.variantLabel(ref.v)}). Added anyway.`);
      }
      pick.picks[pick.step] = id;
      pick.step++;
      this.enterStep();
    },

    /** The previous piece, when it can fill this step too. */
    get sameAsLast() {
      const pick = this.dealPick;
      if (!pick || pick.step === 0 || pick.phase === 'summary') return null;
      const id = pick.picks[pick.step - 1];
      return this.stepAccepts(id) && this.pickable(id) ? id : null;
    },

    dealBack() {
      const pick = this.dealPick;
      if (pick.phase === 'variant' && this.stepProducts(pick.deal, pick.step).length > 1) {
        pick.phase = 'product';
        pick.product = null;
        return;
      }
      if (pick.step === 0) { this.closeDeal(); return; }
      pick.step--;
      pick.picks.length = pick.step;
      this.enterStep();
    },

    scanDealPiece() {
      const code = this.dealPick.scan.trim().toLowerCase();
      this.dealPick.scan = '';
      if (!code) return;
      const id = this.codeIndex[code];
      if (!id) { SGMS.toast('warning', `No item found for "${code}"`); return; }
      this.pickDealVariant(id);
    },

    pieceOf(id) {
      const { v, p } = this.variantIndex[id];
      return { id, pid: p.id, name: p.n, variant: this.variantLabel(v), sku: v.s, price: v.p, hex: this.colorHex(v.co) };
    },

    /** The set being built, priced like a cart block. */
    get dealDraft() {
      const pick = this.dealPick;
      if (!pick) return null;
      return { deal: pick.deal.id, name: pick.deal.name, pieces: pick.picks.map((id) => this.pieceOf(id)), qty: 1 };
    },

    addDealSet() {
      const draft = this.dealDraft;
      if (!draft || draft.pieces.length !== this.dealPick.deal.steps.length) return;
      const same = this.dealSets.find((s) => s.deal === draft.deal && s.pieces.map((p) => p.id).join() === draft.pieces.map((p) => p.id).join());
      if (same) {
        same.qty++;
      } else {
        this.dealSets.unshift({ ...draft, key: Date.now() + '-' + Math.random().toString(36).slice(2, 7) });
      }
      SGMS.toast('success', `${draft.name} added`);
      this.dealPick = null;
      this.persist();
      this.$nextTick(() => this.$refs.search?.focus());
    },

    /* Deal set pricing, the same as DealEngine::set(): every piece at its
       retail price; bundle and multi-buy cost the deal price (never more
       than the pieces), and in buy X get Y the cheapest pieces are free. */
    setNormal(set) {
      return round(set.pieces.reduce((s, p) => s + p.price, 0));
    },

    freeIndexes(set) {
      const def = this.dealDef(set.deal);
      if (!def || def.type !== 'bxgy') return [];
      const order = set.pieces.map((p, i) => i).sort((a, b) => (set.pieces[b].price - set.pieces[a].price) || (a - b));
      return order.slice(-def.free);
    },

    setTotal(set) {
      const def = this.dealDef(set.deal);
      const normal = this.setNormal(set);
      if (!def) return normal;
      if (def.type === 'bxgy') return round(normal - this.freeIndexes(set).reduce((s, i) => s + set.pieces[i].price, 0));
      return round(Math.min(normal, def.price));
    },

    changeSetQty(set, qty) {
      if (qty <= 0) { this.removeSet(set); return; }
      const def = this.dealDef(set.deal);
      if (def?.max && this.setsOf(set.deal) - set.qty + qty > def.max) {
        SGMS.toast('warning', `"${set.name}" can be sold ${def.max} ${def.max === 1 ? 'time' : 'times'} per bill.`);
        return;
      }
      for (const piece of set.pieces) {
        const ref = this.variantIndex[piece.id];
        const need = qty * set.pieces.filter((p) => p.id === piece.id).length;
        const other = (this.cart.find((l) => l.id === piece.id)?.qty || 0) + this.setUsage(piece.id, set);
        if (!ref || need + other > ref.v.q) {
          if (this.strictStock || !ref) {
            SGMS.toast('warning', `Not enough ${piece.name} (${piece.variant}) in stock for another set.`);
            return;
          }
          SGMS.toast('warning', `This till counts too few ${piece.name} (${piece.variant}). Added anyway.`);
          break;
        }
      }
      set.qty = qty;
      this.persist();
    },

    incSet(set) { this.changeSetQty(set, set.qty + 1); },
    decSet(set) { this.changeSetQty(set, set.qty - 1); },

    removeSet(set) {
      this.dealSets = this.dealSets.filter((s) => s !== set);
      this.persist();
    },

    /* ---------------- Customer ---------------- */

    customerSub(c) {
      const b = Number(c.balance) || 0;
      return (c.phone || '') + (c.local ? ' · Added on this till' : b > 0 ? ' · Due ' + this.money(b) : b < 0 ? ' · Advance ' + this.money(Math.abs(b)) : '');
    },

    searchCustomers() {
      const q = this.customerQuery.trim().toLowerCase();
      const digits = q.replace(/[^0-9]/g, '');
      const list = q
        ? this.customers.filter((c) => c.label.toLowerCase().includes(q) || (digits.length >= 3 && (c.phone || '').replace(/[^0-9]/g, '').includes(digits)))
        : this.customers;
      this.customerResults = list.slice(0, 20).map((c) => ({ ...c, sub: this.customerSub(c) }));
    },

    openCustomerSearch() {
      if (this.exchange?.customer) return;
      this.customerOpen = true;
      this.customerQuery = '';
      this.searchCustomers();
      this.$nextTick(() => this.$refs.customerSearch?.focus());
    },

    chooseCustomer(c) {
      this.customer = { id: c.id, ref: c.ref || null, label: c.label, phone: c.phone, balance: c.balance, local: !!c.local, sub: this.customerSub(c) };
      this.customerOpen = false;
      this.persist();
    },

    walkIn() {
      if (this.exchange?.customer) return;
      this.customer = null;
      this.persist();
    },

    async saveNewCustomer() {
      const name = this.newCustomer.name.trim();
      const phone = this.newCustomer.phone.replace(/[^0-9+]/g, '');
      if (!name) { SGMS.toast('error', 'Enter the customer\'s name.'); return; }
      if (phone.length < 7) { SGMS.toast('error', 'Enter a valid phone number.'); return; }

      const existing = this.customers.find((c) => (c.phone || '').replace(/[^0-9+]/g, '') === phone);
      if (existing) {
        this.chooseCustomer(existing);
        this.newCustomer = { open: false, name: '', phone: '', saving: false };
        SGMS.toast('info', `${existing.label} already has this number. Selected.`);
        return;
      }

      this.newCustomer.saving = true;
      const op = { kind: 'customer', ref: P.uuid(), name, phone };

      try {
        if (this.online && !this.signedOut && this.till) {
          try {
            const r = await this.sendLive(op);
            if (!r.ok) { SGMS.toast('error', r.message); return; }
            const c = { id: r.id, ref: null, label: r.customer.label, phone: r.customer.phone, balance: r.customer.balance };
            this.customersRaw.push([c.id, c.label, c.phone, c.balance]);
            this.buildCustomers();
            this.chooseCustomer(c);
            this.newCustomer = { open: false, name: '', phone: '', saving: false };
            SGMS.toast(r.merged ? 'info' : 'success', r.merged ? `${c.label} already has this number. Selected.` : 'Customer added');
            return;
          } catch (e) {
            if (e.kind === 'invalid') { SGMS.toast('error', e.message); return; }
            this.apiProblem(e);
          }
        }

        await this.enqueue('customer', op, { label: `New customer ${name}` });
        this.buildCustomers();
        this.chooseCustomer(this.customers.find((c) => c.ref === op.ref));
        this.newCustomer = { open: false, name: '', phone: '', saving: false };
        SGMS.toast('success', 'Customer added on this till. It will be saved when the till syncs.');
      } finally {
        this.newCustomer.saving = false;
      }
    },

    /* ---------------- Checkout ---------------- */

    account(id) { return this.config.accounts.find((a) => a.id === Number(id)); },
    isCash(id) { return this.account(id)?.type === 'cash_drawer'; },

    openCheckout() {
      if (!this.hasItems) { SGMS.toast('info', 'Add items to the cart first'); return; }
      if (!this.till) { SGMS.toast('error', 'This device is not set up as a till yet. Connect to the internet once.'); return; }
      this.refreshPricing();
      const cash = this.config.cashAccountId || this.config.accounts[0]?.id;
      this.payments = this.payable > 0 ? [{ account: cash, amount: this.payable, ref: '' }] : [];
      this.tendered = null;
      this.result = null;
      this.cartOpen = false;
      this.checkoutOpen = true;
    },

    get paidTotal() { return round(this.payments.reduce((s, p) => s + (Number(p.amount) || 0), 0)); },
    get remaining() { return round(this.payable - this.paidTotal); },
    get cashPayment() { return this.payments.find((p) => this.isCash(p.account)); },

    get change() {
      const cash = this.cashPayment;
      if (!cash || !this.tendered) return 0;
      return Math.max(0, round(Number(this.tendered) - (Number(cash.amount) || 0)));
    },

    get quickCashOptions() {
      const due = this.cashPayment ? Number(this.cashPayment.amount) || 0 : this.payable;
      const opts = new Set([due]);
      for (const note of [500, 1000, 5000]) opts.add(Math.ceil(due / note) * note);
      return [...opts].filter((v) => v > 0).sort((a, b) => a - b).slice(0, 4);
    },

    setTendered(amount) {
      this.tendered = amount;
      if (!this.cashPayment && this.config.cashAccountId) {
        this.payments.unshift({ account: this.config.cashAccountId, amount: Math.min(amount, Math.max(0, this.remaining)), ref: '' });
      }
    },

    payFullWith(accountId) {
      this.payments = [{ account: accountId, amount: this.payable, ref: '' }];
      this.tendered = null;
    },

    addPayment() {
      const used = this.payments.map((p) => Number(p.account));
      const next = this.config.accounts.find((a) => !used.includes(a.id)) || this.config.accounts[0];
      this.payments.push({ account: next?.id, amount: Math.max(0, this.remaining), ref: '' });
    },

    removePayment(index) {
      this.payments.splice(index, 1);
    },

    putOnAccount() {
      if (!this.customer) { SGMS.toast('warning', 'Select a registered customer to sell on credit'); return; }
      this.payments = [];
      this.tendered = null;
    },

    get checkoutError() {
      if (this.remaining < -0.009) return 'Payments exceed the bill. Enter the net amount; change is calculated from cash tendered.';
      if (this.remaining > 0.009 && !this.customer) return 'Walk-in customers must pay in full.';
      if (this.payments.some((p) => !p.account)) return 'Choose an account for every payment.';
      return null;
    },

    /** The bill as the till prices it: the same lines the server would make. */
    saleLines() {
      const lines = P.deals.autoApply(this.dealLineInput(), this.liveAutoDeals, (id) => this.productOf(id)).lines
        .map(({ key, ...line }) => line);
      let group = 0;
      for (const set of this.dealSets) {
        const def = this.dealDef(set.deal);
        if (!def) continue;
        for (let n = 0; n < set.qty; n++) lines.push(...P.deals.setLines(def, set.pieces, ++group));
      }
      return lines;
    },

    buildSale(ref, seq) {
      const lines = this.saleLines();
      const taxRate = this.applyTax ? this.config.taxRate : 0;
      const totals = P.deals.totals(lines, this.discountAmount, taxRate);
      const payments = this.payments.filter((p) => Number(p.amount) > 0)
        .map((p) => ({ payment_account_id: Number(p.account), amount: round(p.amount), reference_no: p.ref || null }));

      return {
        kind: 'sale', ref, seq, at: new Date().toISOString(), user_id: config.user.id,
        customer_id: this.customer?.id || null,
        customer_ref: (!this.customer?.id && this.customer?.ref) || null,
        items: this.lineItems(),
        deal_sets: this.dealSets.map((s) => ({ deal_id: s.deal, pieces: s.pieces.map((p) => p.id), qty: s.qty })),
        lines,
        discount: this.discountAmount,
        apply_tax: this.applyTax,
        tax_rate: taxRate,
        payments,
        notes: this.notes || null,
        exchange_return_id: this.exchange?.id || null,
        exchange_ref: (!this.exchange?.id && this.exchange?.ref) || null,
        total: totals.total,
        tendered: Number(this.tendered) || 0,
        change: this.change,
      };
    },

    /** How the till remembers a sale it made offline (for returns and its receipt). */
    localSale(op, number) {
      const totals = P.deals.totals(op.lines, op.discount, op.tax_rate);
      const credit = this.exchange ? Math.min(this.exchange.credit, totals.total) : 0;
      const paid = round(op.payments.reduce((s, p) => s + p.amount, 0) + credit);
      return {
        id: null, ref: op.ref, local: true, n: number, at: op.at,
        cid: op.customer_id, cref: op.customer_ref, cn: this.customer?.label || null,
        sub: totals.subtotal, disc: totals.discount, coupon: 0, tax: totals.tax, ship: 0, total: totals.total,
        paid, due: Math.max(0, round(totals.total - paid)), ret: 0,
        items: op.lines.map((l, i) => {
          const ref = this.variantIndex[l.variant_id];
          const gross = round(l.quantity * l.unit_price);
          return {
            id: null, line: i, v: l.variant_id, name: ref?.p.n || 'Item', var: ref ? this.variantLabel(ref.v) : '',
            q: l.quantity, rq: 0, up: l.unit_price, d: l.discount, tp: round(gross - Math.min(gross, l.discount || 0)),
            deal: l.deal_id, g: l.deal_group, dn: l.deal_name,
          };
        }),
      };
    },

    stockOut(lines) {
      const stock = {};
      for (const l of lines) stock[l.variant_id] = (stock[l.variant_id] || 0) - l.quantity;
      return stock;
    },

    async sendLive(op) {
      const res = await P.call('POST', config.urls.sync, { till_id: this.till.id, live: true, ops: [op] }, { refresh: config.urls.page, timeout: 25000 });
      if (res.till) await this.adoptTill(res.till);
      return res.results?.[0] || { ok: false, message: 'No answer from the server.' };
    },

    async enqueue(kind, op, extra = {}) {
      const entry = { ref: op.ref, n: Date.now() + Math.random(), kind, till_id: this.till.id, status: 'pending', error: null, tries: 0, at: op.at || new Date().toISOString(), op, ...extra };
      if (this.db) await this.db.put(plain(entry));
      this.queue.push(entry);
      this.markPending();
      return entry;
    },

    async submit() {
      if (this.submitting || this.checkoutError) return;
      if (!this.till) { SGMS.toast('error', 'This device is not set up as a till yet. Connect to the internet once.'); return; }
      this.submitting = true;

      try {
        const ref = P.uuid();
        const seq = await this.nextSeq('sale');
        const op = this.buildSale(ref, seq);
        const stock = this.stockOut(op.lines);
        let result = null;

        // Online: the server checks and saves it now.
        if (this.online && !this.signedOut) {
          try {
            const r = await this.sendLive(op);
            if (!r.ok) {
              await this.releaseSeq('sale', seq);
              SGMS.toast('error', r.message);
              return;
            }
            if (r.seq) this.till.saleSeq = Math.max(this.till.saleSeq, r.seq);
            this.moveStock(stock);
            this.mergeSales([r.stored], false);
            result = { live: true, sale: r.sale, receipt_url: r.receipt_url, view_url: r.view_url };
          } catch (e) {
            if (e.kind === 'invalid') {
              await this.releaseSeq('sale', seq);
              SGMS.toast('error', e.message);
              return;
            }
            this.apiProblem(e); // no connection or signed out: keep it on the till
          }
        }

        // Offline (or the connection dropped): keep it on the till and send it later.
        if (!result) {
          const number = this.tillNumber('sale', seq);
          const sale = this.localSale(op, number);
          await this.enqueue('sale', op, { stock, label: `Sale ${number}`, total: sale.total });
          this.sales.push(sale);
          const html = P.receipt.html(this.receiptDoc(sale, op), this.config.receipt || {});
          result = { live: false, html, sale: { invoice: number, total: sale.total, paid: sale.paid, due: sale.due, customer: sale.cn || 'Walk-in Customer' } };
        }

        result.change = this.change;
        this.result = result;
        this.exchange = null;
        this.config.exchange = null;
        this.cart = [];
        this.dealSets = [];
        this.pricing = null;
        this.customer = null;
        this.discountValue = 0;
        this.notes = '';
        this.persist();
        this.derive();
        await this.saveSnapshot();
        await this.saveSales();

        if (this.config.autoPrint) this.printResult();
        if (!result.live) this.syncNow();
      } catch (e) {
        console.error(e);
        SGMS.toast('error', 'Could not complete the sale. Please try again.');
      } finally {
        this.submitting = false;
      }
    },

    printResult() {
      if (!this.result) return;
      if (this.result.live) SGMS.print(this.result.receipt_url);
      else P.receipt.print(this.result.html);
    },

    receiptDoc(sale, op) {
      const rows = [['Items', String(sale.items.reduce((s, i) => s + i.q, 0))], ['Subtotal', this.num(sale.sub)]];
      if (sale.disc > 0) rows.push(['Discount', '-' + this.num(sale.disc)]);
      if (sale.tax > 0) rows.push([`Tax (${this.config.taxRate}%)`, this.num(sale.tax)]);
      rows.push(['TOTAL', `${this.config.currency} ${this.num(sale.total)}`, 'grand']);

      const payments = op.payments.map((p) => [this.account(p.payment_account_id)?.name || 'Payment', p.amount]);
      if (op.exchange_return_id || op.exchange_ref) payments.push(['Exchange credit', round(sale.paid - op.payments.reduce((s, p) => s + p.amount, 0))]);
      if (op.tendered > 0) payments.push(['Cash tendered', op.tendered], ['Change', op.change, 'bold']);
      if (sale.due > 0) payments.push(['Balance due (on account)', sale.due, 'bold']);

      return {
        title: 'Invoice', number: sale.n, at: sale.at, cashier: config.user.name, customer: sale.cn, phone: this.customer?.phone,
        lines: sale.items.map((i) => ({ name: i.name, variant: i.var, qty: i.q, price: i.up, discount: i.d, label: i.dn ? 'Deal: ' + i.dn : 'Discount' })),
        rows, payments, note: 'Saved offline',
      };
    },

    num(n) {
      return Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },

    newSale() {
      this.checkoutOpen = false;
      this.result = null;
      this.$nextTick(() => this.$refs.search?.focus());
    },

    /* ---------------- Sync ---------------- */

    /** Send everything waiting on this till, oldest first. */
    async syncNow(manual = false) {
      if (this.syncing || !this.db) return;
      if (!this.queue.length) {
        if (manual) SGMS.toast('success', 'Nothing is waiting to be sent.');
        return;
      }
      if (!navigator.onLine) {
        this.online = false;
        if (manual) SGMS.toast('warning', 'No internet. The till will send them when the connection is back.');
        return;
      }

      this.syncing = true;
      let saved = 0;
      let flagged = 0;
      let failed = 0;

      try {
        const groups = new Map();
        for (const entry of this.queue) {
          if (!groups.has(entry.till_id)) groups.set(entry.till_id, []);
          groups.get(entry.till_id).push(entry);
        }

        for (const [tillId, entries] of groups) {
          for (let i = 0; i < entries.length; i += 20) {
            const chunk = entries.slice(i, i + 20);
            const res = await P.call('POST', config.urls.sync, { till_id: tillId, live: false, ops: chunk.map((e) => plain(e.op)) }, { refresh: config.urls.page, timeout: 90000 });
            if (res.till && this.till?.id === res.till.id) await this.adoptTill(res.till);

            for (let j = 0; j < chunk.length; j++) {
              const entry = chunk[j];
              const r = res.results?.[j] || { ok: false, message: 'No answer from the server.' };
              if (r.ok) {
                await this.synced(entry, r);
                saved++;
                if (r.flags?.length) flagged++;
              } else {
                entry.status = 'error';
                entry.error = r.message;
                entry.tries = (entry.tries || 0) + 1;
                await this.db.put(plain(entry));
                failed++;
              }
            }
          }
        }

        this.lastSync = Date.now();
        await this.db.set(this.key('meta'), { lastSync: this.lastSync });
        this.online = true;
        this.signedOut = false;
      } catch (e) {
        this.apiProblem(e, manual);
      } finally {
        this.queue = await this.db.queue();
        this.syncing = false;
        this.markPending();
        this.buildCustomers();
        this.derive();
        await this.saveSnapshot();
        await this.saveSales();
      }

      if (saved) {
        SGMS.toast(flagged ? 'warning' : 'success', `${saved} offline ${saved === 1 ? 'change' : 'changes'} sent to the server` + (flagged ? ` (${flagged} marked for a manager to check)` : '') + '.');
        this.refresh();
      }
      if (failed && manual) SGMS.toast('error', `${failed} could not be sent yet. Open the sync panel to see why.`);
    },

    /** The server saved a queued change: forget it here and point later changes at what it became. */
    async synced(entry, r) {
      await this.db.drop(entry.ref);
      this.queue = this.queue.filter((e) => e.ref !== entry.ref);

      if (entry.kind === 'customer') {
        this.customersRaw = this.customersRaw.filter(([id]) => id !== r.id);
        this.customersRaw.push([r.id, r.customer.label, r.customer.phone, r.customer.balance]);
        for (const other of this.queue) {
          if (other.kind === 'sale' && other.op.customer_ref === entry.ref) {
            other.op.customer_id = r.id;
            other.op.customer_ref = null;
            other.op.merged = !!r.merged;
            await this.db.put(plain(other));
          }
        }
        for (const s of this.sales) if (s.cref === entry.ref) { s.cid = r.id; s.cref = null; }
        if (this.customer?.ref === entry.ref) this.customer = { ...this.customer, id: r.id, ref: null, local: false };
        for (const h of this.held) if (h.customer?.ref === entry.ref) h.customer = { ...h.customer, id: r.id, ref: null, local: false };
        this.writeHeld();
        this.persist();
      }

      if (entry.kind === 'sale') {
        this.moveStock(entry.stock);
        this.mergeSales([r.stored], false);
      }

      if (entry.kind === 'return') {
        this.moveStock(entry.stock);
        const sale = this.saleFor(entry.op);
        if (sale) this.applyReturn(sale, entry.op, entry.value);
        if (this.exchange?.ref === entry.ref) this.exchange = { ...this.exchange, id: r.id };
      }
    },

    async dropEntry(entry) {
      if (!config.user.manager) return;
      const ok = await SGMS.confirm({
        title: `Delete ${entry.label} from this till?`,
        text: 'It has not reached the server. Deleting it here loses it for good: only do this if it was entered by mistake.',
        confirmText: 'Delete',
      });
      if (!ok) return;
      await this.db.drop(entry.ref);
      this.queue = this.queue.filter((e) => e.ref !== entry.ref);
      this.sales = this.sales.filter((s) => s.ref !== entry.ref || !s.local);
      this.markPending();
      this.buildCustomers();
      this.derive();
      await this.saveSales();
    },

    guardLogout(event) {
      if (!this.queue.length) return;
      event.preventDefault();
      SGMS.confirm({
        title: 'Sales are waiting to be sent',
        text: `${this.queue.length} ${this.queue.length === 1 ? 'change is' : 'changes are'} still on this till. Connect to the internet and let the till sync before signing out.`,
        confirmText: 'Sync now', icon: 'warning', danger: false,
      }).then((go) => { if (go) this.syncNow(true); });
    },

    /* ---------------- Returns, refunds and exchanges ---------------- */

    openReturn() {
      if (!this.till) { SGMS.toast('error', 'This device is not set up as a till yet. Connect to the internet once.'); return; }
      this.ret = { phase: 'find', query: '', error: '', sale: null, qty: {}, pay: this.defaultRefund(), reason: '', restock: true, saving: false, done: null, finding: false };
      this.$nextTick(() => this.$refs.retSearch?.focus());
    },

    closeReturn() {
      if (this.ret?.saving) return;
      this.ret = null;
      this.$nextTick(() => this.$refs.search?.focus());
    },

    defaultRefund() {
      const cash = this.config.cashAccountId || this.config.accounts[0]?.id;
      return cash ? 'account:' + cash : 'ledger';
    },

    get recentSales() {
      const q = (this.ret?.query || '').trim().toUpperCase();
      return this.sales.slice()
        .filter((s) => !q || s.n.toUpperCase().includes(q) || (s.cn || '').toUpperCase().includes(q))
        .sort((a, b) => (b.at > a.at ? 1 : -1))
        .slice(0, 12);
    },

    matchSale(term) {
      const q = term.trim().toUpperCase();
      if (!q) return null;
      const digits = /^\d+$/.test(q);
      return this.sales.find((s) => s.n.toUpperCase() === q)
        || (digits ? this.sales.find((s) => s.n === 'INV-' + pad(q, 6) || s.n.toUpperCase().endsWith('-' + pad(q, 5))) : null);
    },

    async findSale() {
      const ret = this.ret;
      ret.error = '';
      let sale = this.matchSale(ret.query);

      if (!sale && this.online && !this.signedOut) {
        ret.finding = true;
        try {
          const res = await P.call('GET', P.query(config.urls.invoice, { number: ret.query.trim() }));
          if (res.sale) {
            sale = { ...res.sale, remote: true };
            this.mergeSales([sale], false);
          }
        } catch (e) {
          this.apiProblem(e);
        } finally {
          ret.finding = false;
        }
      }

      if (!sale) {
        ret.error = this.online ? 'No invoice found with that number.' : 'No invoice with that number on this till (it keeps the last 30 days).';
        return;
      }
      this.pickSale(sale);
    },

    pickSale(sale) {
      this.ret.sale = sale;
      this.ret.qty = {};
      this.ret.phase = 'items';
      this.ret.error = '';
      if (this.ret.pay === 'ledger' && !this.saleCustomer(sale)) this.ret.pay = this.defaultRefund();
    },

    saleFor(op) {
      return this.sales.find((s) => (op.sale_id && s.id === op.sale_id) || (op.sale_ref && s.ref === op.sale_ref)) || null;
    },

    /** Returns of this sale still waiting on the till. */
    pendingReturns(sale) {
      return this.queue.filter((e) => e.kind === 'return' && ((sale.id && e.op.sale_id === sale.id) || (sale.ref && e.op.sale_ref === sale.ref)));
    },

    /** The sale as it stands after returns not sent yet. */
    effectiveSale(sale) {
      const copy = plain(sale);
      for (const entry of this.pendingReturns(sale)) this.applyReturn(copy, entry.op, entry.value);
      return copy;
    },

    applyReturn(sale, op, value) {
      for (const row of op.items) {
        const item = row.item_id ? sale.items.find((i) => i.id === row.item_id) : sale.items[row.line];
        if (item) item.rq += row.quantity;
      }
      if (value) {
        sale.ret = round(sale.ret + value.total);
        sale.due = Math.max(0, round(sale.due - value.adjusted));
      }
    },

    get retSale() { return this.ret?.sale ? this.effectiveSale(this.ret.sale) : null; },

    returnable(i) {
      const item = this.retSale?.items[i];
      return item ? Math.max(0, item.q - item.rq) : 0;
    },

    setRetQty(i, value) {
      const sale = this.retSale;
      const item = sale.items[i];
      const qty = Math.max(0, Math.min(this.returnable(i), parseInt(value, 10) || 0));
      if (item.g) {
        // Pieces sold together in a deal come back together.
        sale.items.forEach((other, j) => {
          if (other.g === item.g) this.ret.qty[j] = qty > 0 ? this.returnable(j) : 0;
        });
      } else {
        this.ret.qty[i] = qty;
      }
      this.ret.qty = { ...this.ret.qty };
    },

    returnAll() {
      this.retSale.items.forEach((_, i) => { this.ret.qty[i] = this.returnable(i); });
      this.ret.qty = { ...this.ret.qty };
    },

    get retValue() {
      return this.retSale ? P.returns.returnValue(this.retSale, this.ret.qty) : { lines: [], total: 0, adjusted: 0, remaining: 0 };
    },

    get retCount() { return Object.values(this.ret?.qty || {}).reduce((s, q) => s + (q || 0), 0); },

    saleCustomer(sale) {
      if (sale.cid) return this.customers.find((c) => c.id === sale.cid) || { id: sale.cid, ref: null, label: sale.cn || 'Customer', phone: '', balance: 0 };
      if (sale.cref) return this.customers.find((c) => c.ref === sale.cref) || null;
      return null;
    },

    refundMethod(pay) {
      if (pay === 'ledger' || pay === 'exchange') return { method: pay, account: null };
      const account = this.account(pay.split(':')[1]);
      const method = { cash_drawer: 'cash', bank: 'bank', wallet: 'wallet' }[account?.type] || 'cash';
      return { method, account: account?.id || null };
    },

    async saveReturn() {
      const ret = this.ret;
      const sale = ret.sale;
      if (!this.retCount) { SGMS.toast('warning', 'Choose the items coming back.'); return; }
      const { method, account } = this.refundMethod(ret.pay);
      if (method === 'ledger' && !this.saleCustomer(sale)) { SGMS.toast('warning', 'Account credit is only for registered customers.'); return; }

      ret.saving = true;
      try {
        const value = this.retValue;
        const ref = P.uuid();
        const seq = await this.nextSeq('return');
        const items = Object.entries(ret.qty).filter(([, q]) => q > 0).map(([i, q]) => (
          sale.items[i].id ? { item_id: sale.items[i].id, quantity: q } : { line: Number(i), quantity: q }
        ));
        const op = {
          kind: 'return', ref, seq, at: new Date().toISOString(), user_id: config.user.id,
          sale_id: sale.id || null, sale_ref: sale.id ? null : sale.ref, items, method, account_id: account,
          reason: ret.reason || null, restock: ret.restock, total: value.total,
        };
        const stock = {};
        if (ret.restock) for (const [i, q] of Object.entries(ret.qty)) if (q > 0) stock[sale.items[i].v] = (stock[sale.items[i].v] || 0) + q;

        let done = null;

        if (this.online && !this.signedOut) {
          try {
            const r = await this.sendLive(op);
            if (!r.ok) {
              await this.releaseSeq('return', seq);
              SGMS.toast('error', r.message);
              return;
            }
            if (r.seq) this.till.returnSeq = Math.max(this.till.returnSeq, r.seq);
            this.moveStock(stock);
            this.applyReturn(sale, op, value);
            done = { live: true, id: r.id, ref: null, number: r.number, total: r.total, refunded: r.refunded, credit: r.credit, pending: r.pending_exchange };
          } catch (e) {
            if (e.kind === 'invalid') {
              await this.releaseSeq('return', seq);
              SGMS.toast('error', e.message);
              return;
            }
            this.apiProblem(e);
          }
        }

        if (!done) {
          const number = this.tillNumber('return', seq);
          await this.enqueue('return', op, { stock, value, label: `Return ${number}`, total: value.total });
          const pending = method === 'exchange' && value.remaining > 0;
          done = {
            live: false, id: null, ref, number, total: value.total,
            refunded: ['cash', 'bank', 'wallet'].includes(method) ? value.remaining : 0,
            credit: pending ? value.remaining : 0, pending,
          };
        }

        done.method = method;
        done.account = account;
        done.adjusted = value.adjusted;
        done.lines = value.lines.map((l) => ({ ...l, item: sale.items[l.index] }));
        done.sale = sale.n;
        done.at = op.at;
        done.customer = sale.cn;
        this.derive();
        await this.saveSnapshot();
        await this.saveSales();

        if (done.pending) {
          // Exchange: the credit pays for the new items.
          this.exchange = { id: done.id, ref: done.id ? null : ref, number: done.number, credit: done.credit, customer: this.saleCustomer(sale) };
          if (this.exchange.customer) this.customer = { ...this.exchange.customer, sub: this.customerSub(this.exchange.customer) };
          this.persist();
          this.ret = null;
          SGMS.toast('success', `Return ${done.number} saved. Exchange credit ${this.money(done.credit)}: add the new items.`);
          return;
        }

        ret.done = done;
        ret.phase = 'done';
        if (!done.live) this.syncNow();
      } catch (e) {
        console.error(e);
        SGMS.toast('error', 'Could not save the return. Please try again.');
      } finally {
        ret.saving = false;
      }
    },

    printReturn() {
      const d = this.ret?.done;
      if (!d) return;
      const how = d.method === 'ledger' ? 'Credited to account' : d.method === 'exchange' ? 'Exchange credit' : `Refunded from ${this.account(d.account)?.name || 'cash'}`;
      const rows = [['Invoice', d.sale], ['Total returned', `${this.config.currency} ${this.num(d.total)}`, 'grand']];
      if (d.adjusted > 0) rows.push(['Cleared from balance due', '-' + this.num(d.adjusted)]);
      P.receipt.print(P.receipt.html({
        title: 'Return', number: d.number, at: d.at, cashier: config.user.name, customer: d.customer,
        lines: d.lines.map((l) => ({ name: l.item.name, variant: l.item.var, qty: l.quantity, price: l.unit, discount: 0 })),
        rows, payments: [[how, round(d.total - d.adjusted)]], note: d.live ? '' : 'Saved offline',
      }, this.config.receipt || {}));
    },

    async dropExchange() {
      const ok = await SGMS.confirm({
        title: 'Remove the exchange credit from this bill?',
        text: `The credit stays on return ${this.exchange.number}. Settle it later from Sales › Returns.`,
        confirmText: 'Remove', danger: false,
      });
      if (!ok) return;
      this.exchange = null;
      this.config.exchange = null;
      this.customer = null;
      this.persist();
    },

    /* ---------------- Hold / recall & persistence ---------------- */

    persist() {
      SGMS.store.set(this.config.storageKey, JSON.stringify({
        cart: this.cart, dealSets: this.dealSets, customer: this.customer, discountValue: this.discountValue,
        discountType: this.discountType, priceMode: this.priceMode, exchange: this.exchange,
      }));
      this.schedulePricing();
    },

    restore() {
      try {
        const saved = JSON.parse(SGMS.store.get(this.config.storageKey) || 'null');
        if (!saved) return;
        this.cart = saved.cart || [];
        this.dealSets = this.liveSets(saved.dealSets);
        this.customer = saved.customer || null;
        this.discountValue = saved.discountValue || 0;
        this.discountType = saved.discountType || 'amount';
        this.priceMode = saved.priceMode || 'retail';
        this.exchange = saved.exchange || null;
      } catch (e) { /* ignore corrupt storage */ }
    },

    /** Saved deal sets whose deal still runs at the POS. */
    liveSets(sets) {
      return (Array.isArray(sets) ? sets : []).filter((s) => {
        const def = this.dealDef(s.deal);
        return def && P.deals.running(def);
      });
    },

    readHeld() {
      try { return JSON.parse(SGMS.store.get(this.config.storageKey + '-held') || '[]'); } catch (e) { return []; }
    },

    writeHeld() {
      SGMS.store.set(this.config.storageKey + '-held', JSON.stringify(this.held.slice(0, 15)));
    },

    hold() {
      if (!this.hasItems) return;
      this.held.unshift({
        at: Date.now(),
        label: this.customer?.label || 'Walk-in',
        total: this.total,
        items: this.itemCount,
        cart: JSON.parse(JSON.stringify(this.cart)),
        dealSets: JSON.parse(JSON.stringify(this.dealSets)),
        customer: this.customer,
        discountValue: this.discountValue,
        discountType: this.discountType,
      });
      this.writeHeld();
      this.clearCart(false);
      SGMS.toast('info', 'Cart held — recall it from "Held"');
    },

    async recall(index) {
      if (this.hasItems && !(await SGMS.confirm({ title: 'Replace the current cart?', text: 'The current cart will be held first.', danger: false }))) return;
      if (this.hasItems) this.hold();
      const h = this.held.splice(index, 1)[0];
      this.cart = h.cart;
      this.dealSets = this.liveSets(h.dealSets);
      this.customer = h.customer;
      this.discountValue = h.discountValue;
      this.discountType = h.discountType;
      this.pricing = null;
      this.syncCartStock();
      this.writeHeld();
      this.persist();
      this.heldOpen = false;
    },

    dropHeld(index) {
      this.held.splice(index, 1);
      this.writeHeld();
    },

    timeAgo(ts) {
      const m = Math.round((Date.now() - ts) / 60000);
      return m < 1 ? 'just now' : m < 60 ? `${m} min ago` : `${Math.round(m / 60)} h ago`;
    },

    /* ---------------- Keyboard ---------------- */

    onKey(e) {
      if (e.key === 'F2') { e.preventDefault(); this.$refs.search?.focus(); return; }
      if (e.key === 'F9') { e.preventDefault(); if (this.dealPick || this.ret) return; this.checkoutOpen ? this.submit() : this.openCheckout(); return; }
      if (e.key === 'Escape') {
        if (this.dealPick) { this.closeDeal(); return; }
        if (this.ret) { this.closeReturn(); return; }
        this.picker = null; this.customerOpen = false; this.heldOpen = false; this.syncOpen = false;
        if (!this.submitting && !this.result) this.checkoutOpen = false;
        return;
      }

      // Barcode scanners "type" into the page: route stray keystrokes to the
      // search box, or to the deal popup's scan field while it is open.
      const t = e.target;
      const typing = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);
      if (!typing && !this.checkoutOpen && !this.ret && !this.syncOpen && e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
        (this.dealPick ? this.$refs.dealScan : this.$refs.search)?.focus();
      }
    },
  }));
});
