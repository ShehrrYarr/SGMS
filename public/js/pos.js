/**
 * SGMS POS terminal (Alpine component).
 *
 * The catalogue for the branch is loaded once from the Volt component and
 * searched/filtered client side, so tapping products and scanning barcodes
 * is instant. Only checkout, customer search and lookups hit the server,
 * where every price and total is validated again.
 *
 * Deals: set deals (bundle, buy X get Y, multi-buy) are cards in the grid.
 * Tapping one walks the cashier through a popup, one step per piece, and
 * adds the finished set to the cart as one block. Percent / amount off deals
 * apply to loose lines by themselves (worked out on the server).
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

  Alpine.data('posTerminal', (config) => ({
    config,
    loading: true,
    products: [],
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

    // UI state
    picker: null,
    dealPick: null,
    cartOpen: false,
    checkoutOpen: false,
    heldOpen: false,
    customerOpen: false,
    customerQuery: '',
    customerResults: [],
    customerLoading: false,
    newCustomer: { open: false, name: '', phone: '', saving: false },

    // Checkout
    payments: [],
    tendered: null,
    submitting: false,
    result: null,
    held: [],

    // Price cuts that apply by themselves (from the server)
    pricing: null,
    _pricingSeq: 0,
    _pricingTimer: null,

    init() {
      this.colorMap = Object.fromEntries((config.colors || []).map((c) => [c.id, c]));
      this.sizeMap = Object.fromEntries((config.sizes || []).map((s, i) => [s.id, { ...s, sort: i }]));
      this.applyTax = config.taxRate > 0;
      this.restore();
      if (config.exchange?.customer) this.customer = config.exchange.customer;
      this.held = this.readHeld();
      this.load();

      this._onKey = (e) => this.onKey(e);
      window.addEventListener('keydown', this._onKey);
    },

    destroy() {
      window.removeEventListener('keydown', this._onKey);
    },

    async load() {
      this.loading = true;
      try {
        this.products = await this.$wire.catalog();
        this.buildIndex();
        this.syncCartStock();
      } finally {
        this.loading = false;
      }
      this.refreshPricing();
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

    /** Deal cards: all of them under the Deals chip, first on "All", matching ones when searching. */
    get visibleDeals() {
      const deals = this.config.deals || [];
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
      const found = await this.$wire.findByCode(code);
      if (!found) {
        SGMS.toast('warning', `No item found for "${code}"`);
        return;
      }
      if (!this.variantIndex[found.v.id]) {
        let product = this.products.find((p) => p.id === found.p.id);
        if (!product) {
          product = { ...found.p, v: [] };
          this.products.push(product);
        }
        product.v.push(found.v);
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
        SGMS.toast('warning', `Only ${Math.max(0, v.q)} in stock — ${p.n} (${this.variantLabel(v)})`);
        if (v.q <= used) return;
        qty = v.q - used;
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
        SGMS.toast('warning', `Only ${max} more in stock for ${line.name}`);
        qty = max;
        if (qty <= 0) { this.remove(line); return; }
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
      this.customer = this.config.exchange?.customer || null;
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

    /* Price cuts that apply by themselves on loose lines (server-worked). */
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
    get exchangeCredit() { return this.config.exchange ? Math.min(this.config.exchange.credit, this.total) : 0; },
    get payable() { return round(this.total - this.exchangeCredit); },

    lineItems() {
      return this.cart.map((l) => ({ variant_id: l.id, quantity: l.qty, unit_price: round(l.price), discount: round(l.discount) }));
    },

    schedulePricing() {
      clearTimeout(this._pricingTimer);
      this._pricingTimer = setTimeout(() => this.refreshPricing(), 250);
    },

    async refreshPricing() {
      clearTimeout(this._pricingTimer);
      if (!this.cart.length || !this.config.autoDeals) {
        this.pricing = null;
        return;
      }

      const seq = ++this._pricingSeq;
      try {
        const res = await this.$wire.pricing({ items: this.lineItems() });
        if (seq !== this._pricingSeq) return; // a newer request is on its way
        if (!res.ok) { SGMS.toast('error', res.message); return; }
        this.pricing = res;
      } catch (e) {
        if (seq === this._pricingSeq) SGMS.toast('error', 'Could not check deals. Please try again.');
      }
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
      if (!this.dealAvailable(deal)) {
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
        SGMS.toast('warning', `No more ${ref.p.n} (${this.variantLabel(ref.v)}) in stock.`);
        return;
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
      return this.stepAccepts(id) && this.pickRemaining(id) > 0 ? id : null;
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
          SGMS.toast('warning', `Not enough ${piece.name} (${piece.variant}) in stock for another set.`);
          return;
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

    async searchCustomers() {
      this.customerLoading = true;
      try {
        this.customerResults = await this.$wire.searchCustomers(this.customerQuery);
      } finally {
        this.customerLoading = false;
      }
    },

    openCustomerSearch() {
      if (this.config.exchange?.customer) return;
      this.customerOpen = true;
      this.customerQuery = '';
      this.searchCustomers();
      this.$nextTick(() => this.$refs.customerSearch?.focus());
    },

    chooseCustomer(c) {
      this.customer = c;
      this.customerOpen = false;
      this.persist();
    },

    walkIn() {
      if (this.config.exchange?.customer) return;
      this.customer = null;
      this.persist();
    },

    async saveNewCustomer() {
      this.newCustomer.saving = true;
      try {
        const res = await this.$wire.quickCustomer(this.newCustomer.name, this.newCustomer.phone);
        if (!res.ok) { SGMS.toast('error', res.message); return; }
        this.chooseCustomer(res.customer);
        this.newCustomer = { open: false, name: '', phone: '', saving: false };
        SGMS.toast('success', 'Customer added');
      } finally {
        this.newCustomer.saving = false;
      }
    },

    /* ---------------- Checkout ---------------- */

    account(id) { return this.config.accounts.find((a) => a.id === Number(id)); },
    isCash(id) { return this.account(id)?.type === 'cash_drawer'; },

    async openCheckout() {
      if (!this.hasItems) { SGMS.toast('info', 'Add items to the cart first'); return; }
      if (this.config.autoDeals && this.cart.length) await this.refreshPricing();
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

    async submit() {
      if (this.submitting || this.checkoutError) return;
      this.submitting = true;

      const payload = {
        items: this.lineItems(),
        deal_sets: this.dealSets.map((s) => ({ deal_id: s.deal, pieces: s.pieces.map((p) => p.id), qty: s.qty })),
        customer_id: this.customer?.id || null,
        discount: this.discountAmount,
        apply_tax: this.applyTax,
        payments: this.payments.filter((p) => Number(p.amount) > 0).map((p) => ({ payment_account_id: Number(p.account), amount: round(p.amount), reference_no: p.ref || null })),
        notes: this.notes || null,
        tendered: Number(this.tendered) || 0,
        change: this.change,
      };

      try {
        const res = await this.$wire.checkout(payload);
        if (!res.ok) { SGMS.toast('error', res.message); return; }

        for (const [id, qty] of Object.entries(res.stock)) {
          const ref = this.variantIndex[id];
          if (ref) ref.v.q -= qty;
        }

        this.result = { ...res, change: this.change };
        this.config.exchange = null;
        this.cart = [];
        this.dealSets = [];
        this.pricing = null;
        this.customer = null;
        this.discountValue = 0;
        this.notes = '';
        this.persist();

        if (this.config.autoPrint) SGMS.print(res.receipt_url);
      } catch (e) {
        SGMS.toast('error', 'Could not complete the sale. Please try again.');
      } finally {
        this.submitting = false;
      }
    },

    newSale() {
      this.checkoutOpen = false;
      this.result = null;
      this.$nextTick(() => this.$refs.search?.focus());
    },

    /* ---------------- Hold / recall & persistence ---------------- */

    persist() {
      SGMS.store.set(this.config.storageKey, JSON.stringify({
        cart: this.cart, dealSets: this.dealSets, customer: this.customer, discountValue: this.discountValue,
        discountType: this.discountType, priceMode: this.priceMode,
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
      } catch (e) { /* ignore corrupt storage */ }
    },

    /** Saved deal sets whose deal still runs at the POS. */
    liveSets(sets) {
      return (Array.isArray(sets) ? sets : []).filter((s) => this.dealDef(s.deal));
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
      if (e.key === 'F9') { e.preventDefault(); if (this.dealPick) return; this.checkoutOpen ? this.submit() : this.openCheckout(); return; }
      if (e.key === 'Escape') {
        if (this.dealPick) { this.closeDeal(); return; }
        this.picker = null; this.customerOpen = false; this.heldOpen = false;
        if (!this.submitting && !this.result) this.checkoutOpen = false;
        return;
      }

      // Barcode scanners "type" into the page: route stray keystrokes to the
      // search box, or to the deal popup's scan field while it is open.
      const t = e.target;
      const typing = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);
      if (!typing && !this.checkoutOpen && e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
        (this.dealPick ? this.$refs.dealScan : this.$refs.search)?.focus();
      }
    },
  }));
});
