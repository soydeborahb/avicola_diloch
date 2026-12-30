(function () {
  "use strict";

  var FALLBACK_LOCS = [
    { id: 1, name: "Matriz", address: "Colón entre la 13 y 14, Guayaquil", schedule: "Lun a Sáb 7:00 a.m. – 2:00 p.m.", maps_url: "https://maps.app.goo.gl/sPQay8PzMKW88b4fA?g_st=ic", allowed_ips: "127.0.0.1,::1" },
    { id: 2, name: "Sucursal 15 y 4 de Noviembre", address: "15 y 4 de Noviembre, Guayaquil", schedule: "Lun a Vie 7:00 a.m. – 6:30 p.m. · Sáb 7:00 a.m. – 6:00 p.m.", maps_url: "https://maps.app.goo.gl/DoMBQBB9xFkog9nV7", allowed_ips: "127.0.0.1,::1" },
    { id: 3, name: "Sucursal Vergeles", address: "Vergeles Mz. 97, Solar 26, diagonal al gimnasio Samuray", schedule: "Lun a Sáb 7:00 a.m. – 6:30 p.m.", maps_url: "https://maps.app.goo.gl/Yevgx4d8ZEEpVhzc9?g_st=ic", allowed_ips: "127.0.0.1,::1" }
  ];

  var FALLBACK_PRODUCTS = [
    { id: 1, sku: "POLLO-ENT", name: "Pollo entero fresco", unit_price_cents: 1250 },
    { id: 2, sku: "PECHUGA", name: "Pechuga de pollo (lb)", unit_price_cents: 450 },
    { id: 3, sku: "ALITAS", name: "Bandeja de alitas", unit_price_cents: 650 },
    { id: 4, sku: "PRESAS", name: "Mix de presas familiares", unit_price_cents: 1050 },
    { id: 5, sku: "HUEVOS-30", name: "Cubeta de 30 huevos", unit_price_cents: 425 },
    { id: 6, sku: "COMBO-DILOCH", name: "Combo Familiar Diloch", unit_price_cents: 1800 }
  ];

  var PERMISSION_CATALOG = [
    ["resumen.ver", "Ver resumen e indicadores"],
    ["caja.operar", "Operar Caja y registrar ventas"],
    ["clientes.ver", "Consultar clientes e historial"],
    ["clientes.editar", "Editar datos básicos de clientes"],
    ["compras.anular", "Anular compras manuales (reverso auditado)"],
    ["premios.entregar", "Entregar premios en local"],
    ["premios.configurar", "Editar opciones de premio"],
    ["sitio.gestionar", "Gestionar promociones, banner, horarios, precios y WhatsApp"],
    ["contabilidad.ver", "Ver Contabilidad y reportes"],
    ["contabilidad.registrar", "Registrar ingresos, egresos y cierres"],
    ["auditoria.ver", "Ver Auditoría forense e IPs"],
    ["roles.gestionar", "Crear roles y configurar IPs"],
    ["usuarios.gestionar", "Crear y asignar usuarios internos"],
    ["reconciliar.ejecutar", "Ejecutar conciliación de wallet"]
  ];

  var PANES = ["panel", "tarjeta", "mis-ubicaciones", "perfil", "ajustes"];
  var ADM = ["admin", "caja", "clientes", "premios", "sitio", "contabilidad", "roles", "auditoria", "qr-registro"];
  var PUB = ["inicio", "ubicaciones", "ingresar", "registro", "recuperar", "restablecer", "verificar", "completar-cedula", "revisa-correo"];
  var DEMO_STORAGE_KEY = "diloch_local_preview_v3";
  var CHART_COLORS = ["#C8102E", "#2F7D3B", "#FFC72C", "#3A1410", "#D95D39", "#4A7C59"];

  var DEFAULT_SITE_SETTINGS = {
    promo_banner_enabled: "0",
    promo_banner_text: "",
    whatsapp_number: "593963914531",
    whatsapp_message: "Holaa, quiero comprar en la sucursal...",
    support_email: "soporte@avicoladiloch.com"
  };

  var state = {
    user: null,
    branches: FALLBACK_LOCS,
    products: FALLBACK_PRODUCTS,
    siteSettings: Object.assign({}, DEFAULT_SITE_SETTINGS),
    promotions: [],
    rewardOptions: [],
    siteAdminData: null,
    editingRoleCode: null,
    pointsPerCard: 10,
    minPurchaseDollars: 10,
    walletData: null,
    adminData: null,
    accountingData: null,
    rolesData: null,
    selectedClientCode: null,
    lastRegisteredEmail: "",
    googleClientId: "",
    googleInitDone: false,
    pendingGoogle: null,
    qrRenderedFor: null,
    busy: false,
    demoMode: false
  };

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }

  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function money(cents) {
    return "$" + (Number(cents || 0) / 100).toFixed(2);
  }

  function fmtDate(iso) {
    if (!iso) return "-";
    var s = String(iso);
    var d = new Date(s.indexOf("T") === -1 && s.indexOf(" ") > -1 ? s.replace(" ", "T") + "Z" : s);
    if (isNaN(d.getTime())) return s;
    return d.toLocaleDateString("es-EC", { day: "2-digit", month: "short" });
  }

  function fmtDateTime(iso) {
    if (!iso) return "-";
    var s = String(iso);
    var d = new Date(s.indexOf("T") === -1 && s.indexOf(" ") > -1 ? s.replace(" ", "T") + "Z" : s);
    if (isNaN(d.getTime())) return s;
    return d.toLocaleString("es-EC", {
      day: "2-digit",
      month: "2-digit",
      year: "numeric",
      hour: "2-digit",
      minute: "2-digit",
      second: "2-digit"
    });
  }

  function tr(cells) {
    return "<tr><td>" + cells.join("</td><td>") + "</td></tr>";
  }

  function trClick(cells, purchaseId) {
    return '<tr class="click-row" data-purchase-id="' + esc(purchaseId) + '" title="Clic para ver factura detallada"><td>' + cells.join("</td><td>") + "</td></tr>";
  }

  function formatProdCell(p) {
    var name = String(p.product_name || "Compra");
    var m = name.match(/^(.*?)(\s*\(\+\d+\s+más\))$/i);
    if (m) {
      return esc(m[1]) + ' <span class="detail-pill">' + esc(m[2].trim()) + " · ver factura</span>";
    }
    return esc(name) + ' <span class="detail-pill">Ver detalle</span>';
  }

  function taxIdBase(raw) {
    var d = String(raw || "").replace(/\D+/g, "");
    if (d.length === 13 && d.slice(-3) === "001") return d.slice(0, 10);
    return d;
  }

  function taxIdsMatch(a, b) {
    var ba = taxIdBase(a);
    var bb = taxIdBase(b);
    return !!ba && ba === bb;
  }

  function isConsumidorFinal(raw) {
    var d = String(raw || "").replace(/\D+/g, "");
    return !d || d === "9999999999999" || d === "9999999999";
  }

  function toast(msg) {
    var el = $("#toast");
    el.textContent = msg;
    el.style.display = "block";
    clearTimeout(toast._t);
    toast._t = setTimeout(function () { el.style.display = "none"; }, 2700);
  }

  function uuid() {
    if (window.crypto && typeof window.crypto.randomUUID === "function") {
      return window.crypto.randomUUID();
    }
    return "idemp-" + Date.now() + "-" + Math.random().toString(16).slice(2);
  }

  function parseSriXmlClient(xmlText) {
    var trimmed = String(xmlText || "").trim();
    if (!trimmed) throw new Error("El archivo XML está vacío.");
    var parser = new DOMParser();
    var doc = parser.parseFromString(trimmed, "text/xml");
    if (doc.querySelector("parsererror")) {
      throw new Error("El archivo no es un XML válido.");
    }
    var root = doc.documentElement;
    var facturaDoc = doc;
    var numAut = "";
    if (root && root.nodeName === "autorizacion") {
      var nAut = root.querySelector("numeroAutorizacion");
      numAut = nAut ? nAut.textContent.trim() : "";
      var comp = root.querySelector("comprobante");
      if (!comp || !comp.textContent.trim()) throw new Error("El XML autorizado no contiene <comprobante>.");
      var inner = comp.textContent.trim();
      facturaDoc = parser.parseFromString(inner, "text/xml");
      if (facturaDoc.querySelector("parsererror")) throw new Error("No se pudo leer la factura dentro de <comprobante>.");
    }
    var fact = facturaDoc.documentElement;
    if (!fact || fact.nodeName !== "factura") {
      throw new Error("El XML no corresponde a una factura electrónica del SRI (<factura>).");
    }
    function txt(parent, sel) {
      var n = parent ? parent.querySelector(sel) : null;
      return n ? n.textContent.trim() : "";
    }
    var claveAcceso = txt(fact, "infoTributaria > claveAcceso") || numAut;
    if (!claveAcceso) throw new Error("Falta <claveAcceso> en el XML.");
    var estab = txt(fact, "infoTributaria > estab") || "001";
    var pto = txt(fact, "infoTributaria > ptoEmi") || "001";
    var sec = txt(fact, "infoTributaria > secuencial") || "000000001";
    var rawDate = txt(fact, "infoFactura > fechaEmision");
    var issueDate = todayStr();
    var m = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(rawDate);
    if (m) issueDate = m[3] + "-" + m[2] + "-" + m[1];
    else if (/^\d{4}-\d{2}-\d{2}$/.test(rawDate)) issueDate = rawDate;

    var buyerTaxId = txt(fact, "infoFactura > identificacionComprador");
    var buyerName = txt(fact, "infoFactura > razonSocialComprador");
    var totalFloat = parseFloat((txt(fact, "infoFactura > importeTotal") || "0").replace(",", "."));
    var totalCents = Math.round(totalFloat * 100);
    if (!totalCents || totalCents <= 0) throw new Error("El importeTotal del XML debe ser mayor a $0.00.");

    var items = [];
    Array.prototype.slice.call(fact.querySelectorAll("detalles > detalle")).forEach(function (det) {
      var qty = parseFloat((txt(det, "cantidad") || "1").replace(",", ".")) || 1;
      var unitP = parseFloat((txt(det, "precioUnitario") || "0").replace(",", ".")) || 0;
      var subP = parseFloat((txt(det, "precioTotalSinImpuesto") || String(qty * unitP)).replace(",", ".")) || 0;
      items.push({
        code: txt(det, "codigoPrincipal"),
        name: txt(det, "descripcion") || "Producto",
        quantity: qty,
        unitPriceCents: Math.max(0, Math.round(unitP * 100)),
        totalCents: Math.max(0, Math.round(subP * 100))
      });
    });
    if (!items.length) {
      items.push({ code: "SRI", name: "Factura SRI " + estab + "-" + pto + "-" + sec, quantity: 1, unitPriceCents: totalCents, totalCents: totalCents });
    }
    return {
      claveAcceso: claveAcceso.slice(0, 49),
      invoiceNumber: estab + "-" + pto + "-" + sec,
      issueDate: issueDate,
      buyerTaxId: buyerTaxId,
      buyerName: buyerName,
      totalCents: totalCents,
      items: items
    };
  }

  function hasPerm(perm) {
    if (!state.user) return false;
    if (state.user.role === "ADMIN") return true;
    return Array.isArray(state.user.permissions) && state.user.permissions.indexOf(perm) > -1;
  }

  function isLocalHost() {
    return location.hostname === "localhost" || location.hostname === "127.0.0.1" || location.protocol === "file:";
  }

  function todayStr() {
    var d = new Date();
    return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
  }

  function currentMonthStr() {
    return todayStr().slice(0, 7);
  }

  /* ========================================================================
   * MODO VISTA PREVIA LOCAL (solo localhost cuando no hay PHP/MySQL activo)
   * ====================================================================== */
  function seedDemoDb() {
    var now = Date.now();
    var month = currentMonthStr();
    var today = todayStr();
    var roles = [
      { code: "ADMIN", name: "Administrador", description: "Control total del sistema, roles, contabilidad y auditoría", permissions: PERMISSION_CATALOG.map(function (p) { return p[0]; }), is_system: 1 },
      { code: "OPERATOR", name: "Cajero / Operador", description: "Registra ventas en caja, consulta clientes y entrega premios", permissions: ["resumen.ver", "caja.operar", "clientes.ver", "premios.entregar"], is_system: 1 },
      { code: "CONTADOR", name: "Contador", description: "Gestiona ingresos, egresos, libro diario, balance general y cuadro de caja", permissions: ["resumen.ver", "contabilidad.ver", "contabilidad.registrar"], is_system: 0 },
      { code: "AUDITOR", name: "Auditor", description: "Solo lectura a auditoría forense, IPs, conciliación y reportes", permissions: ["resumen.ver", "clientes.ver", "contabilidad.ver", "auditoria.ver"], is_system: 1 },
      { code: "CUSTOMER", name: "Cliente", description: "Tarjeta Diloch, QR personal e historial", permissions: ["wallet.own"], is_system: 1 }
    ];
    var staff = [
      { id: 1, email: "admin@diloch.com", full_name: "Administrador Diloch", phone: "0990000001", role: "ADMIN", branch_id: 1, branch_name: "Vergeles" },
      { id: 2, email: "caja@diloch.com", full_name: "Cajero Principal", phone: "0990000002", role: "OPERATOR", branch_id: 1, branch_name: "Vergeles" },
      { id: 3, email: "contador@diloch.com", full_name: "Contador Diloch", phone: "0990000004", role: "CONTADOR", branch_id: 1, branch_name: "Vergeles" },
      { id: 4, email: "auditor@diloch.com", full_name: "Auditor Diloch", phone: "0990000003", role: "AUDITOR", branch_id: null, branch_name: null }
    ];
    var clients = [
      { id: 101, accountCode: "D001", fullName: "María Pérez", phone: "0991234567", taxId: "0912345678", email: "cliente@ejemplo.com", points: 6, notifyPoints: true, notifyPromos: true },
      { id: 102, accountCode: "D002", fullName: "José Zambrano", phone: "0987654321", taxId: "0923456789", email: "jose@ejemplo.com", points: 10, notifyPoints: true, notifyPromos: true },
      { id: 103, accountCode: "D003", fullName: "Lucía Mora", phone: "0974561230", taxId: "0934567890", email: "lucia@ejemplo.com", points: 3, notifyPoints: true, notifyPromos: true }
    ];
    var purchases = [];
    var purchaseItems = [];
    var journalEntries = [
      {
        id: 1, entry_date: month + "-01", entry_kind: "ADJUSTMENT", branch_id: 1, branch_name: "Vergeles",
        reference: "APERTURA-01", description: "Capital inicial de operación en caja", amount_cents: 50000, status: "POSTED", actor_email: "contador@diloch.com",
        lines: [
          { account_code: "101", account_name: "Caja General (Efectivo)", debit_cents: 50000, credit_cents: 0 },
          { account_code: "301", account_name: "Capital Social", debit_cents: 0, credit_cents: 50000 }
        ]
      },
      {
        id: 2, entry_date: month + "-02", entry_kind: "EXPENSE", branch_id: 1, branch_name: "Vergeles",
        reference: "PROV-884", description: "Compra de lote de pollo fresco a granja", amount_cents: 14500, status: "POSTED", actor_email: "contador@diloch.com",
        lines: [
          { account_code: "501", account_name: "Costo de Mercadería / Compra de Pollo", debit_cents: 14500, credit_cents: 0 },
          { account_code: "101", account_name: "Caja General (Efectivo)", debit_cents: 0, credit_cents: 14500 }
        ]
      }
    ];

    var pid = 1;
    var jid = 3;
    clients.forEach(function (c, i) {
      var includeLow = i === 2;
      var total = c.points + (includeLow ? 1 : 0);
      for (var k = 0; k < total; k++) {
        var isLow = includeLow && k === 1;
        var br = FALLBACK_LOCS[(k + i) % FALLBACK_LOCS.length];
        var prod = FALLBACK_PRODUCTS[(k + i) % FALLBACK_PRODUCTS.length];
        var qty = isLow ? 1 : (k % 2) + 1;
        var cents = isLow ? 820 : prod.unit_price_cents * qty;
        var dt = new Date(now - (12 - k - i) * 86400000);
        var dtStr = dt.toISOString().slice(0, 10);
        purchases.push({
          id: pid,
          accountCode: c.accountCode,
          branchId: br.id,
          branch_name: br.name,
          product_name: prod.name,
          quantity: qty,
          amount_cents: cents,
          points_awarded: isLow ? 0 : 1,
          note: isLow ? "Menos de $10" : "",
          sri_access_key: "DEMO-" + pid,
          created_at: dt.toISOString()
        });
        purchaseItems.push({
          purchase_id: pid,
          product_code: prod.sku || "-",
          product_name: prod.name,
          quantity: qty,
          unit_price_cents: isLow ? cents : prod.unit_price_cents,
          total_cents: cents
        });
        journalEntries.push({
          id: jid++,
          entry_date: dtStr.slice(0, 7) === month ? dtStr : today,
          entry_kind: "INCOME",
          branch_id: br.id,
          branch_name: br.name,
          reference: "CAJA-" + pid,
          description: "Venta Caja #" + pid + ": " + prod.name + " x" + qty + " (" + c.accountCode + ")",
          amount_cents: cents,
          status: "POSTED",
          actor_email: "caja@diloch.com",
          lines: [
            { account_code: "101", account_name: "Caja General (Efectivo)", debit_cents: cents, credit_cents: 0 },
            { account_code: "401", account_name: "Ingresos por Ventas Avícolas", debit_cents: 0, credit_cents: cents }
          ]
        });
        pid++;
      }
    });

    var accounts = [
      { id: 1, code: "101", name: "Caja General (Efectivo)", account_type: "ASSET", normal_balance: "DEBIT" },
      { id: 2, code: "102", name: "Bancos", account_type: "ASSET", normal_balance: "DEBIT" },
      { id: 3, code: "103", name: "Inventario de Mercadería Avícola", account_type: "ASSET", normal_balance: "DEBIT" },
      { id: 4, code: "201", name: "Proveedores por Pagar", account_type: "LIABILITY", normal_balance: "CREDIT" },
      { id: 5, code: "301", name: "Capital Social", account_type: "EQUITY", normal_balance: "CREDIT" },
      { id: 6, code: "401", name: "Ingresos por Ventas Avícolas", account_type: "REVENUE", normal_balance: "CREDIT" },
      { id: 7, code: "402", name: "Otros Ingresos", account_type: "REVENUE", normal_balance: "CREDIT" },
      { id: 8, code: "501", name: "Costo de Mercadería / Compra de Pollo", account_type: "EXPENSE", normal_balance: "DEBIT" },
      { id: 9, code: "502", name: "Gastos Operativos (Local, Luz, Agua, Sueldos)", account_type: "EXPENSE", normal_balance: "DEBIT" }
    ];

    return {
      currentUser: null,
      branches: JSON.parse(JSON.stringify(FALLBACK_LOCS)),
      products: JSON.parse(JSON.stringify(FALLBACK_PRODUCTS)),
      roles: roles,
      staff: staff,
      clients: clients,
      purchases: purchases,
      purchaseItems: purchaseItems,
      redemptions: [],
      rewardOptions: [
        { id: 1, title: "Pollo entero", points_required: 10 },
        { id: 2, title: "Bandeja de alitas", points_required: 10 },
        { id: 3, title: "Descuento de $5 en tu próxima compra", points_required: 10 }
      ],
      accounts: accounts,
      journalEntries: journalEntries,
      cashClosures: [],
      runs: [
        { id: 1, created_at: new Date(now).toISOString(), executed_by_name: "Administrador Diloch", total_wallets_checked: 3, mismatched_wallets: 0, status: "MATCHED" }
      ],
      auditLogs: [
        { id: 3, created_at: new Date(now - 120000).toISOString(), actor_email: "caja@diloch.com", actor_role: "OPERATOR", event_category: "TRANSACTION", action: "PURCHASE_RECORDED", details_text: "Ejemplo alerta: venta registrada fuera de IP autorizada", branch_name: "Vergeles", ip_address: "190.152.44.19", ip_authorized: 0 },
        { id: 2, created_at: new Date(now - 300000).toISOString(), actor_email: "caja@diloch.com", actor_role: "OPERATOR", event_category: "CLICK", action: "UI_CLICK", details_text: "Clic en: Caja", branch_name: "Vergeles", ip_address: "127.0.0.1", ip_authorized: 1 },
        { id: 1, created_at: new Date(now - 600000).toISOString(), actor_email: "admin@diloch.com", actor_role: "ADMIN", event_category: "AUTH", action: "LOGIN_SUCCESS", details_text: "Inicio de sesión (ADMIN)", branch_name: "Vergeles", ip_address: "127.0.0.1", ip_authorized: 1 }
      ]
    };
  }

  function loadDemoDb() {
    var db = null;
    try { db = JSON.parse(localStorage.getItem(DEMO_STORAGE_KEY)); } catch (e) {}
    if (!db || !Array.isArray(db.roles) || !Array.isArray(db.journalEntries)) {
      db = seedDemoDb();
      saveDemoDb(db);
    } else if (!db.branches || !db.branches[0] || !db.branches[0].maps_url) {
      db.branches = FALLBACK_LOCS.map(function (fb, idx) {
        var cur = (db.branches && db.branches[idx]) || {};
        return Object.assign({}, fb, { allowed_ips: cur.allowed_ips || fb.allowed_ips });
      });
      saveDemoDb(db);
    }
    return db;
  }

  function saveDemoDb(db) {
    try { localStorage.setItem(DEMO_STORAGE_KEY, JSON.stringify(db)); } catch (e) {}
  }

  function normalizeCode(raw) {
    var s = String(raw || "").trim();
    var m = s.match(/[?&]cliente=([^&#]+)/i);
    if (m) {
      try { s = decodeURIComponent(m[1]); } catch (e) { s = m[1]; }
    }
    return s.trim().toUpperCase().replace(/^DILOCH-/, "");
  }

  function getRolePerms(db, roleCode) {
    var r = db.roles.filter(function (x) { return x.code === roleCode; })[0];
    return r ? r.permissions : [];
  }

  function detectDemoBranchByIp(db, ip) {
    if (!ip) return null;
    for (var i = 0; i < db.branches.length; i++) {
      var list = String(db.branches[i].allowed_ips || "").split(",").map(function (s) { return s.trim(); }).filter(Boolean);
      if (list.indexOf(ip) > -1) return { id: db.branches[i].id, name: db.branches[i].name };
    }
    return null;
  }

  function pushDemoAudit(db, user, cat, action, details, branchId) {
    var ip = "127.0.0.1";
    var resolvedId = (branchId !== undefined && branchId !== null && Number(branchId) > 0) ? Number(branchId) : null;
    var br = resolvedId ? db.branches.filter(function (b) { return b.id === resolvedId; })[0] : null;
    if (!br && resolvedId === null) {
      var det = detectDemoBranchByIp(db, ip);
      br = det ? db.branches.filter(function (b) { return b.id === det.id; })[0] : null;
    }
    var list = br ? String(br.allowed_ips || "").split(",").map(function (s) { return s.trim(); }).filter(Boolean) : [];
    var allowed = !!(br && list.indexOf(ip) > -1);
    db.auditLogs.unshift({
      id: Date.now() + Math.floor(Math.random() * 1000),
      created_at: new Date().toISOString(),
      actor_email: user ? user.email : "sistema",
      actor_role: user ? user.role : "-",
      event_category: cat,
      action: action,
      details_text: details,
      branch_name: br ? br.name : null,
      ip_address: ip,
      ip_authorized: allowed ? 1 : 0
    });
    if (db.auditLogs.length > 250) db.auditLogs = db.auditLogs.slice(0, 250);
  }

  function demoApi(url, opts) {
    var db = loadDemoDb();
    var body = opts && opts.body ? JSON.parse(opts.body) : {};
    var parsed = new URL(url, location.origin);
    var path = parsed.pathname.split("/").pop();
    var action = parsed.searchParams.get("action") || "";

    function fail(status, msg) {
      var err = new Error(msg);
      err.status = status;
      return Promise.reject(err);
    }

    if (path === "public.php") {
      return Promise.resolve({
        branches: db.branches,
        products: db.products,
        rewardOptions: db.rewardOptions,
        pointsPerCard: 10,
        minPurchaseDollars: 10
      });
    }

    if (path === "auth.php") {
      if (action === "me") {
        if (!db.currentUser) return fail(401, "No autenticado.");
        db.currentUser.permissions = getRolePerms(db, db.currentUser.role);
        return Promise.resolve({ user: db.currentUser });
      }
      if (action === "logout") {
        if (db.currentUser) pushDemoAudit(db, db.currentUser, "AUTH", "LOGOUT", "Cierre de sesión", null);
        db.currentUser = null;
        saveDemoDb(db);
        return Promise.resolve({ ok: true });
      }
      if (action === "recover") {
        return Promise.resolve({ message: "Revisa tu correo: te enviamos el enlace (vista previa local)." });
      }
      if (action === "login") {
        var em = String(body.email || "").trim().toLowerCase();
        var staffHit = db.staff.filter(function (s) { return s.email.toLowerCase() === em; })[0];
        if (staffHit) {
          db.currentUser = {
            id: staffHit.id,
            email: staffHit.email,
            fullName: staffHit.full_name,
            phone: staffHit.phone || "",
            role: staffHit.role,
            branchId: staffHit.branch_id,
            permissions: getRolePerms(db, staffHit.role),
            notifyPoints: true,
            notifyPromos: true
          };
          pushDemoAudit(db, db.currentUser, "AUTH", "LOGIN_SUCCESS", "Inicio de sesión (" + staffHit.role + ")", null);
          saveDemoDb(db);
          return Promise.resolve({ user: db.currentUser });
        }
        var found = db.clients.filter(function (c) { return c.email.toLowerCase() === em; })[0];
        if (!found) return fail(401, "No encontramos esa cuenta. Usa cliente@ejemplo.com, admin@diloch.com o crea una cuenta nueva.");
        db.currentUser = {
          id: found.id, email: found.email, fullName: found.fullName, phone: found.phone, taxId: found.taxId || "",
          role: "CUSTOMER", permissions: getRolePerms(db, "CUSTOMER"),
          notifyPoints: found.notifyPoints, notifyPromos: found.notifyPromos, accountCode: found.accountCode
        };
        pushDemoAudit(db, db.currentUser, "AUTH", "LOGIN_SUCCESS", "Inicio de sesión cliente", null);
        saveDemoDb(db);
        return Promise.resolve({ user: db.currentUser });
      }
      if (action === "register") {
        var rem = String(body.email || "").trim().toLowerCase();
        if (db.clients.some(function (c) { return c.email.toLowerCase() === rem; })) {
          return fail(409, "Ese correo ya tiene una cuenta registrada.");
        }
        var nextNum = db.clients.length + 1;
        var code = "D" + ("00" + nextNum).slice(-3);
        var cleanTax = String(body.taxId || "").replace(/\D+/g, "");
        var newClient = {
          id: 100 + nextNum, accountCode: code,
          fullName: String(body.fullName || "").trim(),
          phone: String(body.phone || "").trim(),
          taxId: cleanTax,
          email: rem, points: 0, notifyPoints: true, notifyPromos: true
        };
        db.clients.push(newClient);
        db.currentUser = {
          id: newClient.id, email: newClient.email, fullName: newClient.fullName, phone: newClient.phone, taxId: cleanTax,
          role: "CUSTOMER", permissions: getRolePerms(db, "CUSTOMER"),
          notifyPoints: true, notifyPromos: true, accountCode: code
        };
        pushDemoAudit(db, db.currentUser, "AUTH", "USER_REGISTERED", "Registro de cliente (" + code + ")", null);
        saveDemoDb(db);
        return Promise.resolve({ user: db.currentUser });
      }
    }

    if (path === "wallet.php") {
      if (!db.currentUser) return fail(401, "No autenticado.");
      if (action === "purchase_detail") {
        var reqPid = Number(parsed.searchParams.get("id") || 0);
        var pDet = db.purchases.filter(function (p) { return p.id === reqPid; })[0];
        if (!pDet) return fail(404, "Factura o compra no encontrada.");
        if (db.currentUser.role === "CUSTOMER" && pDet.accountCode !== db.currentUser.accountCode) {
          return fail(403, "No autorizado.");
        }
        var cDet = db.clients.filter(function (c) { return c.accountCode === pDet.accountCode; })[0];
        var detItems = (db.purchaseItems || []).filter(function (it) { return it.purchase_id === reqPid; });
        if (!detItems.length) {
          var uQty = Math.max(1, Number(pDet.quantity || 1));
          detItems = [{
            product_code: "-",
            product_name: pDet.product_name || "Compra",
            quantity: uQty,
            unit_price_cents: Math.round(pDet.amount_cents / uQty),
            total_cents: pDet.amount_cents
          }];
        }
        return Promise.resolve({
          purchase: Object.assign({}, pDet, {
            customer_name: cDet ? cDet.fullName : "-",
            account_code: pDet.accountCode
          }),
          items: detItems
        });
      }
      var me = db.clients.filter(function (c) { return c.id === db.currentUser.id; })[0];
      if (!me) return fail(404, "Billetera no encontrada.");

      if (action === "me") {
        var myPurchases = db.purchases.filter(function (p) { return p.accountCode === me.accountCode; }).slice().reverse();
        var myReds = db.redemptions.filter(function (r) { return r.accountCode === me.accountCode; });
        return Promise.resolve({
          user: db.currentUser,
          wallet: { id: me.id, accountCode: me.accountCode, qrPayload: "DILOCH-" + me.accountCode, currentBalance: me.points, unitLabel: "PTS", status: "ACTIVE" },
          purchases: myPurchases,
          redemptions: myReds.filter(function (r) { return r.status === "COMPLETED"; }).slice().reverse(),
          pendingRedemption: myReds.filter(function (r) { return r.status === "PENDING_PICKUP"; })[0] || null,
          rewardOptions: db.rewardOptions,
          pointsPerCard: 10,
          minPurchaseDollars: 10
        });
      }
      if (action === "select-reward") {
        if (me.points < 10) return fail(400, "Necesitas 10 puntos para elegir tu premio.");
        var opt = db.rewardOptions.filter(function (o) { return o.id === Number(body.rewardOptionId); })[0];
        if (!opt) return fail(404, "Premio no encontrado.");
        var ex = db.redemptions.filter(function (r) { return r.accountCode === me.accountCode && r.status === "PENDING_PICKUP"; })[0];
        if (!ex) {
          ex = {
            id: Date.now(), accountCode: me.accountCode, customer_name: me.fullName,
            voucher_code: "CANJE-" + Math.random().toString(16).slice(2, 8).toUpperCase(),
            reward_title: opt.title, status: "PENDING_PICKUP",
            created_at: new Date().toISOString(), delivered_at: null, branch_name: null
          };
          db.redemptions.push(ex);
          pushDemoAudit(db, db.currentUser, "TRANSACTION", "REWARD_SELECTED", "Eligió premio: " + opt.title, null);
          saveDemoDb(db);
        }
        return Promise.resolve({ redemption: ex });
      }
      if (action === "profile") {
        if (body.fullName !== undefined) { me.fullName = body.fullName; db.currentUser.fullName = body.fullName; }
        if (body.phone !== undefined) { me.phone = body.phone; db.currentUser.phone = body.phone; }
        if (body.taxId !== undefined) { me.taxId = String(body.taxId || "").replace(/\D+/g, ""); db.currentUser.taxId = me.taxId; }
        if (body.email !== undefined) { me.email = body.email; db.currentUser.email = body.email; }
        if (body.notifyPoints !== undefined) { me.notifyPoints = !!body.notifyPoints; db.currentUser.notifyPoints = !!body.notifyPoints; }
        if (body.notifyPromos !== undefined) { me.notifyPromos = !!body.notifyPromos; db.currentUser.notifyPromos = !!body.notifyPromos; }
        saveDemoDb(db);
        return Promise.resolve({ ok: true });
      }
      if (action === "password") {
        return Promise.resolve({ ok: true });
      }
    }

    if (path === "admin.php") {
      if (action === "track") {
        if (db.currentUser) {
          pushDemoAudit(db, db.currentUser, "CLICK", "UI_CLICK", "Clic en: " + String(body.label || body.target || ""), null);
          saveDemoDb(db);
        }
        return Promise.resolve({ ok: true });
      }
      if (!db.currentUser || db.currentUser.role === "CUSTOMER") return fail(403, "Acceso denegado.");

      if (action === "overview") {
        var q = String(parsed.searchParams.get("q") || "").trim().toLowerCase();
        var branchStats = db.branches.map(function (b) {
          var list = db.purchases.filter(function (p) { return p.branchId === b.id; });
          return {
            branchId: b.id, branchName: b.name,
            purchaseCount: list.length,
            totalAmountCents: list.reduce(function (a, p) { return a + p.amount_cents; }, 0),
            totalPointsAwarded: list.reduce(function (a, p) { return a + p.points_awarded; }, 0)
          };
        });
        var prodMap = {};
        var sourceItems = Array.isArray(db.purchaseItems) && db.purchaseItems.length ? db.purchaseItems : db.purchases;
        sourceItems.forEach(function (it) {
          var pn = it.product_name || "Factura SRI";
          if (!prodMap[pn]) prodMap[pn] = { productName: pn, unitsSold: 0, orderCount: 0, totalAmountCents: 0 };
          prodMap[pn].unitsSold += Number(it.quantity || 1);
          prodMap[pn].orderCount += 1;
          prodMap[pn].totalAmountCents += Number(it.total_cents || it.amount_cents || 0);
        });
        var productStats = Object.keys(prodMap).map(function (k) { return prodMap[k]; })
          .sort(function (a, b) { return b.unitsSold - a.unitsSold || b.totalAmountCents - a.totalAmountCents; });

        var dayMap = {};
        db.purchases.forEach(function (p) {
          var dKey = String(p.created_at || "").slice(0, 10) || todayStr();
          if (!dayMap[dKey]) dayMap[dKey] = { saleDate: dKey, orderCount: 0, totalAmountCents: 0 };
          dayMap[dKey].orderCount += 1;
          dayMap[dKey].totalAmountCents += Number(p.amount_cents || 0);
        });
        var dailySales = Object.keys(dayMap).sort().slice(-7).map(function (k) { return dayMap[k]; });

        var clients = db.clients.map(function (c) {
          var ps = db.purchases.filter(function (p) { return p.accountCode === c.accountCode; });
          var spent = ps.reduce(function (a, p) { return a + p.amount_cents; }, 0);
          var pend = db.redemptions.filter(function (r) { return r.accountCode === c.accountCode && r.status === "PENDING_PICKUP"; })[0];
          return {
            walletId: c.id, accountCode: c.accountCode, points: c.points, walletStatus: "ACTIVE",
            fullName: c.fullName, phone: c.phone, email: c.email,
            purchaseCount: ps.length, totalSpentCents: spent,
            pendingRewardTitle: pend ? pend.reward_title : null
          };
        }).filter(function (c) {
          return !q || (c.fullName + " " + c.email + " " + c.phone + " " + c.accountCode).toLowerCase().indexOf(q) > -1;
        });

        var recent = db.purchases.slice(-12).reverse().map(function (p) {
          var c = db.clients.filter(function (x) { return x.accountCode === p.accountCode; })[0];
          return Object.assign({}, p, { customer_name: c ? c.fullName : "-", account_code: p.accountCode });
        });
        var pendReds = db.redemptions.filter(function (r) { return r.status === "PENDING_PICKUP"; }).map(function (r) {
          return Object.assign({}, r, { account_code: r.accountCode });
        });
        var delivReds = db.redemptions.filter(function (r) { return r.status === "COMPLETED"; }).slice().reverse();
        var totalSales = db.purchases.reduce(function (a, p) { return a + p.amount_cents; }, 0);
        var totalPts = db.purchases.reduce(function (a, p) { return a + p.points_awarded; }, 0);

        return Promise.resolve({
          branches: db.branches,
          products: db.products,
          currentIp: "127.0.0.1",
          detectedBranch: detectDemoBranchByIp(db, "127.0.0.1"),
          schemaWarnings: [],
          kpis: {
            totalClients: db.clients.length,
            totalPurchases: db.purchases.length,
            totalSalesCents: totalSales,
            avgTicketCents: db.purchases.length ? Math.round(totalSales / db.purchases.length) : 0,
            topProductName: productStats[0] ? productStats[0].productName : "Sin ventas aún",
            topProductUnits: productStats[0] ? productStats[0].unitsSold : 0,
            totalPointsIssued: totalPts,
            deliveredRewards: delivReds.length,
            pendingRewards: pendReds.length
          },
          branchStats: branchStats,
          productStats: productStats,
          dailySales: dailySales,
          recentPurchases: recent,
          clients: clients,
          pendingRedemptions: pendReds,
          deliveredRedemptions: delivReds,
          rewardOptions: db.rewardOptions
        });
      }

      if (action === "client") {
        var codeParam = normalizeCode(parsed.searchParams.get("code"));
        var cl = db.clients.filter(function (c) { return c.accountCode === codeParam; })[0];
        if (!cl) return fail(404, "Cliente no encontrado.");
        var ps2 = db.purchases.filter(function (p) { return p.accountCode === cl.accountCode; }).slice().reverse();
        var reds2 = db.redemptions.filter(function (r) { return r.accountCode === cl.accountCode; });
        return Promise.resolve({
          client: {
            walletId: cl.id, accountCode: cl.accountCode, points: cl.points, status: "ACTIVE",
            fullName: cl.fullName, phone: cl.phone, email: cl.email,
            totalSpentCents: ps2.reduce(function (a, p) { return a + p.amount_cents; }, 0),
            pendingRedemption: reds2.filter(function (r) { return r.status === "PENDING_PICKUP"; })[0] || null,
            deliveredRedemptions: reds2.filter(function (r) { return r.status === "COMPLETED"; })
          },
          purchases: ps2
        });
      }

      if (action === "import_xml") {
        var parsedXml;
        try {
          parsedXml = parseSriXmlClient(body.xml || "");
        } catch (errXml) {
          return fail(400, errXml.message);
        }
        var dup = db.purchases.filter(function (p) { return p.sri_access_key === parsedXml.claveAcceso; })[0];
        if (dup) {
          var dupCl = db.clients.filter(function (c) { return c.accountCode === dup.accountCode; })[0];
          return Promise.resolve({
            replayed: true,
            invoiceNumber: parsedXml.invoiceNumber,
            claveAcceso: parsedXml.claveAcceso,
            accountCode: dup.accountCode,
            pointsAwarded: dup.points_awarded,
            pointsAfter: dupCl ? dupCl.points : 0,
            note: "Factura SRI ya registrada anteriormente",
            totalCents: dup.amount_cents
          });
        }

        var brX = db.branches.filter(function (b) { return b.id === Number(body.branchId); })[0] || db.branches[0];
        var clX = null;
        var usedQrX = !!(body.customerCode && String(body.customerCode).trim() !== "");
        if (usedQrX) {
          var xc = normalizeCode(body.customerCode);
          clX = db.clients.filter(function (c) { return c.accountCode === xc; })[0];
        } else if (!isConsumidorFinal(parsedXml.buyerTaxId)) {
          clX = db.clients.filter(function (c) { return taxIdsMatch(c.taxId, parsedXml.buyerTaxId); })[0];
        }
        if (!clX) {
          return fail(404, "No encontramos tarjeta asociada a la cédula/RUC " + (parsedXml.buyerTaxId || "consumidor final") + ". Escanea el QR del cliente arriba y vuelve a subir.");
        }
        if (usedQrX && !isConsumidorFinal(parsedXml.buyerTaxId)) {
          var clTax = String(clX.taxId || "").trim();
          if (!clTax) {
            pushDemoAudit(db, db.currentUser, "SECURITY", "SRI_XML_TAX_MISSING",
              "Bloqueado XML " + parsedXml.invoiceNumber + ": tarjeta " + clX.accountCode + " sin cédula para validar " + parsedXml.buyerTaxId, brX.id);
            saveDemoDb(db);
            return fail(409, "La tarjeta " + clX.accountCode + " (" + clX.fullName + ") no tiene cédula/RUC registrada en su perfil para validar esta factura de " + parsedXml.buyerName + " (" + parsedXml.buyerTaxId + "). No se agregó punto.");
          }
          if (!taxIdsMatch(clTax, parsedXml.buyerTaxId)) {
            pushDemoAudit(db, db.currentUser, "SECURITY", "SRI_XML_TAX_MISMATCH",
              "Bloqueado XML " + parsedXml.invoiceNumber + ": cédula " + parsedXml.buyerTaxId + " no coincide con " + clX.accountCode + " (" + clTax + ")", brX.id);
            saveDemoDb(db);
            return fail(409, "La cédula/RUC de la factura (" + parsedXml.buyerTaxId + " · " + parsedXml.buyerName + ") NO coincide con la registrada en la tarjeta " + clX.accountCode + " (" + clTax + "). No se acreditó ningún punto.");
          }
        }

        var hasPendX = db.redemptions.some(function (r) { return r.accountCode === clX.accountCode && r.status === "PENDING_PICKUP"; });
        var awardedX = 0;
        var noteX = "";
        if (clX.points >= 10 || hasPendX) {
          noteX = "Tarjeta llena: canjea tu premio";
        } else if (parsedXml.totalCents >= 1000) {
          awardedX = 1;
          clX.points += 1;
        } else {
          noteX = "Menos de $10";
        }

        var pIdX = db.purchases.length + 1;
        var firstIt = parsedXml.items[0];
        var summaryProdX = parsedXml.items.length > 1 ? firstIt.name + " (+" + (parsedXml.items.length - 1) + " más)" : firstIt.name;
        var totalUnitsX = parsedXml.items.reduce(function (a, i) { return a + Math.max(1, Math.round(i.quantity)); }, 0);

        db.purchases.push({
          id: pIdX, accountCode: clX.accountCode, branchId: brX.id, branch_name: brX.name,
          product_name: summaryProdX, quantity: totalUnitsX, amount_cents: parsedXml.totalCents,
          points_awarded: awardedX, note: noteX, source: "XML_SRI", sri_access_key: parsedXml.claveAcceso,
          invoice_number: parsedXml.invoiceNumber, customer_tax_id: parsedXml.buyerTaxId, created_at: new Date().toISOString()
        });
        if (!Array.isArray(db.purchaseItems)) db.purchaseItems = [];
        parsedXml.items.forEach(function (it) {
          db.purchaseItems.push({
            purchase_id: pIdX,
            product_code: it.code || "-",
            product_name: it.name,
            quantity: it.quantity,
            unit_price_cents: it.unitPriceCents || 0,
            total_cents: it.totalCents
          });
        });

        db.journalEntries.unshift({
          id: Date.now(), entry_date: parsedXml.issueDate || todayStr(), entry_kind: "INCOME",
          branch_id: brX.id, branch_name: brX.name, reference: parsedXml.invoiceNumber,
          description: "Factura SRI " + parsedXml.invoiceNumber + " (" + clX.accountCode + ") - " + summaryProdX,
          amount_cents: parsedXml.totalCents, status: "POSTED", actor_email: db.currentUser.email,
          lines: [
            { account_code: "101", account_name: "Caja General (Efectivo)", debit_cents: parsedXml.totalCents, credit_cents: 0 },
            { account_code: "401", account_name: "Ingresos por Ventas Avícolas", debit_cents: 0, credit_cents: parsedXml.totalCents }
          ]
        });
        pushDemoAudit(db, db.currentUser, "TRANSACTION", "SRI_XML_IMPORTED",
          "Importó XML SRI " + parsedXml.invoiceNumber + " (" + money(parsedXml.totalCents) + ") -> " + clX.accountCode + " (+" + awardedX + " pt)", brX.id);
        saveDemoDb(db);

        return Promise.resolve({
          replayed: false, purchaseId: pIdX, invoiceNumber: parsedXml.invoiceNumber,
          claveAcceso: parsedXml.claveAcceso, accountCode: clX.accountCode,
          pointsAwarded: awardedX, pointsAfter: clX.points, note: noteX,
          totalCents: parsedXml.totalCents, itemsCount: parsedXml.items.length
        });
      }

      if (action === "caja") {
        var cCode = normalizeCode(body.customerCode);
        var cl3 = db.clients.filter(function (c) { return c.accountCode === cCode; })[0];
        if (!cl3) return fail(404, "No encontramos ese código.");
        var br3 = db.branches.filter(function (b) { return b.id === Number(body.branchId); })[0] || db.branches[0];
        var prod3 = db.products.filter(function (p) { return p.id === Number(body.productId); })[0];
        var pName3 = prod3 ? prod3.name : (body.productName || "Compra general");
        var qty3 = Math.max(1, Number(body.quantity || 1));
        var cents3 = Math.round(Number(body.amountDollars || 0) * 100);
        var hasPend = db.redemptions.some(function (r) { return r.accountCode === cl3.accountCode && r.status === "PENDING_PICKUP"; });
        var awarded = 0;
        var note = "";
        if (cl3.points >= 10 || hasPend) {
          note = "Tarjeta llena: canjea tu premio";
        } else if (cents3 >= 1000) {
          awarded = 1;
          cl3.points += 1;
        } else {
          note = "Menos de $10";
        }
        var newId = db.purchases.length + 1;
        var newP = {
          id: newId, accountCode: cl3.accountCode, branchId: br3.id, branch_name: br3.name,
          product_name: pName3, quantity: qty3, amount_cents: cents3,
          points_awarded: awarded, note: note, created_at: new Date().toISOString()
        };
        db.purchases.push(newP);
        db.journalEntries.unshift({
          id: Date.now(), entry_date: todayStr(), entry_kind: "INCOME",
          branch_id: br3.id, branch_name: br3.name, reference: "CAJA-" + newId,
          description: "Venta Caja #" + newId + ": " + pName3 + " x" + qty3 + " (" + cl3.accountCode + ")",
          amount_cents: cents3, status: "POSTED", actor_email: db.currentUser.email,
          lines: [
            { account_code: "101", account_name: "Caja General (Efectivo)", debit_cents: cents3, credit_cents: 0 },
            { account_code: "401", account_name: "Ingresos por Ventas Avícolas", debit_cents: 0, credit_cents: cents3 }
          ]
        });
        pushDemoAudit(db, db.currentUser, "TRANSACTION", "PURCHASE_RECORDED",
          "Venta #" + newId + " en " + br3.name + ": " + pName3 + " x" + qty3 + " (" + money(cents3) + ") -> " + cl3.accountCode, br3.id);
        saveDemoDb(db);
        return Promise.resolve({ purchase: { id: newP.id, pointsAwarded: awarded, note: note }, pointsAfter: cl3.points });
      }

      if (action === "deliver") {
        var rItem = db.redemptions.filter(function (r) { return r.id === Number(body.redemptionId); })[0];
        if (!rItem) return fail(404, "Canje no encontrado.");
        var cl4 = db.clients.filter(function (c) { return c.accountCode === rItem.accountCode; })[0];
        var br4 = db.branches.filter(function (b) { return b.id === Number(body.branchId); })[0] || db.branches[0];
        rItem.status = "COMPLETED";
        rItem.branch_name = br4.name;
        rItem.delivered_at = new Date().toISOString();
        if (cl4) cl4.points = 0;
        pushDemoAudit(db, db.currentUser, "TRANSACTION", "REDEMPTION_DELIVERED", "Entregó premio '" + rItem.reward_title + "' en " + br4.name, br4.id);
        saveDemoDb(db);
        return Promise.resolve({ ok: true });
      }

      if (action === "options") {
        db.rewardOptions = (body.options || []).map(function (t, i) { return { id: i + 1, title: t, points_required: 10 }; });
        pushDemoAudit(db, db.currentUser, "ADMIN", "REWARD_OPTIONS_UPDATED", "Actualizó opciones de premios", null);
        saveDemoDb(db);
        return Promise.resolve({ ok: true });
      }

      if (action === "roles") {
        if (!opts || !opts.method || opts.method === "GET") {
          return Promise.resolve({
            roles: db.roles,
            staff: db.staff,
            branches: db.branches,
            currentIp: "127.0.0.1",
            detectedBranch: detectDemoBranchByIp(db, "127.0.0.1")
          });
        }
        if (opts.method === "POST") {
          var codeR = String(body.code || "").trim().toUpperCase().replace(/[^A-Z0-9_]/g, "_");
          if (codeR.length < 2 || !body.name || !Array.isArray(body.permissions) || !body.permissions.length) {
            return fail(400, "Completa código, nombre y al menos un permiso.");
          }
          if (db.roles.some(function (r) { return r.code === codeR; })) return fail(409, "Ese código de rol ya existe.");
          db.roles.push({ code: codeR, name: body.name, description: body.description || "", permissions: body.permissions, is_system: 0 });
          pushDemoAudit(db, db.currentUser, "ADMIN", "ROLE_CREATED", "Creó rol " + body.name + " (" + codeR + ")", null);
          saveDemoDb(db);
          return Promise.resolve({ ok: true, code: codeR });
        }
      }

      if (action === "staff_user") {
        var emS = String(body.email || "").trim().toLowerCase();
        if (db.staff.some(function (s) { return s.email.toLowerCase() === emS; })) return fail(409, "Ese correo ya existe.");
        var brS = db.branches.filter(function (b) { return b.id === Number(body.branchId); })[0];
        db.staff.push({
          id: Date.now(), email: emS, full_name: body.fullName, phone: "",
          role: body.role, branch_id: brS ? brS.id : null, branch_name: brS ? brS.name : null
        });
        pushDemoAudit(db, db.currentUser, "ADMIN", "STAFF_USER_CREATED", "Creó usuario interno " + emS + " (" + body.role + ")", brS ? brS.id : null);
        saveDemoDb(db);
        return Promise.resolve({ ok: true });
      }

      if (action === "staff_role") {
        var stU = db.staff.filter(function (s) { return s.id === Number(body.userId); })[0];
        if (!stU) return fail(404, "Usuario no encontrado.");
        stU.role = body.role;
        pushDemoAudit(db, db.currentUser, "SECURITY", "USER_ROLE_CHANGED", "Cambió rol de " + stU.email + " a " + body.role, null);
        saveDemoDb(db);
        return Promise.resolve({ ok: true });
      }

      if (action === "branch_ips") {
        var brI = db.branches.filter(function (b) { return b.id === Number(body.branchId); })[0];
        if (!brI) return fail(404, "Sucursal no encontrada.");
        brI.allowed_ips = body.allowedIps;
        pushDemoAudit(db, db.currentUser, "SECURITY", "BRANCH_IPS_UPDATED", "Actualizó IPs autorizadas de " + brI.name + ": " + body.allowedIps, brI.id);
        saveDemoDb(db);
        return Promise.resolve({ ok: true });
      }

      if (action === "audit") {
        var uF = String(parsed.searchParams.get("user") || "").trim().toLowerCase();
        var catF = String(parsed.searchParams.get("category") || "ALL").toUpperCase();
        var susp = parsed.searchParams.get("onlySuspicious") === "1";
        var filteredLogs = db.auditLogs.filter(function (l) {
          if (uF && String(l.actor_email || "").toLowerCase().indexOf(uF) === -1) return false;
          if (catF !== "ALL" && l.event_category !== catF) return false;
          if (susp && Number(l.ip_authorized) === 1) return false;
          return true;
        });
        return Promise.resolve({ runs: db.runs, auditLogs: filteredLogs, currentIp: "127.0.0.1" });
      }

      if (action === "reconcile") {
        var run = { id: Date.now(), created_at: new Date().toISOString(), executed_by_name: db.currentUser.fullName, total_wallets_checked: db.clients.length, mismatched_wallets: 0, status: "MATCHED" };
        db.runs.unshift(run);
        pushDemoAudit(db, db.currentUser, "ADMIN", "RECONCILIATION_RUN", "Ejecutó conciliación de billetera: MATCHED", null);
        saveDemoDb(db);
        return Promise.resolve({ result: run });
      }
    }

    if (path === "accounting.php") {
      if (!db.currentUser || !hasPerm("contabilidad.ver")) return fail(403, "Sin permiso contable.");
      if (action === "summary") {
        var month = parsed.searchParams.get("month") || currentMonthStr();
        var bParam = parsed.searchParams.get("branchId") || "ALL";
        var bNum = /^\d+$/.test(bParam) ? Number(bParam) : null;

        var monthEntries = db.journalEntries.filter(function (e) {
          if (String(e.entry_date || "").slice(0, 7) !== month) return false;
          if (bNum !== null && Number(e.branch_id) !== bNum) return false;
          return true;
        });

        var cashIn = 0;
        var cashOut = 0;
        var monthIncome = 0;
        var monthExpense = 0;

        monthEntries.forEach(function (e) {
          if (e.status !== "POSTED") return;
          if (e.entry_kind === "INCOME") { cashIn += e.amount_cents; monthIncome += e.amount_cents; }
          if (e.entry_kind === "EXPENSE") { cashOut += e.amount_cents; monthExpense += e.amount_cents; }
        });

        var accTotals = {};
        db.accounts.forEach(function (a) { accTotals[a.code] = { deb: 0, cred: 0 }; });
        db.journalEntries.forEach(function (e) {
          if (e.status !== "POSTED") return;
          if (String(e.entry_date || "").slice(0, 7) > month) return;
          if (bNum !== null && Number(e.branch_id) !== bNum) return;
          (e.lines || []).forEach(function (l) {
            if (!accTotals[l.account_code]) accTotals[l.account_code] = { deb: 0, cred: 0 };
            accTotals[l.account_code].deb += Number(l.debit_cents || 0);
            accTotals[l.account_code].cred += Number(l.credit_cents || 0);
          });
        });

        var assets = [];
        var liabilities = [];
        var equity = [];
        var totA = 0;
        var totL = 0;
        var totE = 0;
        var accInc = 0;
        var accExp = 0;
        db.accounts.forEach(function (a) {
          var t = accTotals[a.code] || { deb: 0, cred: 0 };
          var bal = a.normal_balance === "DEBIT" ? (t.deb - t.cred) : (t.cred - t.deb);
          if (a.account_type === "ASSET") { assets.push({ code: a.code, name: a.name, balanceCents: bal }); totA += bal; }
          if (a.account_type === "LIABILITY") { liabilities.push({ code: a.code, name: a.name, balanceCents: bal }); totL += bal; }
          if (a.account_type === "EQUITY") { equity.push({ code: a.code, name: a.name, balanceCents: bal }); totE += bal; }
          if (a.account_type === "REVENUE") accInc += (t.cred - t.deb);
          if (a.account_type === "EXPENSE") accExp += (t.deb - t.cred);
        });
        var retained = accInc - accExp;

        var closures = db.cashClosures.filter(function (c) {
          if (String(c.closure_date || "").slice(0, 7) !== month) return false;
          if (bNum !== null && Number(c.branch_id) !== bNum) return false;
          return true;
        });

        return Promise.resolve({
          month: month,
          accounts: db.accounts,
          journalEntries: monthEntries,
          cashBox: { incomeCents: cashIn, expenseCents: cashOut, netCashCents: cashIn - cashOut, closures: closures },
          incomeStatement: { incomeCents: monthIncome, expenseCents: monthExpense, netProfitCents: monthIncome - monthExpense },
          balanceSheet: {
            assets: assets, liabilities: liabilities, equity: equity,
            retainedEarningsCents: retained, totalAssetsCents: totA, totalLiabilitiesCents: totL, totalEquityCents: totE + retained
          }
        });
      }

      if (action === "entry") {
        var centsE = Math.round(Number(body.amountDollars || 0) * 100);
        if (centsE <= 0 || !body.description) return fail(400, "Descripción y monto válidos requeridos.");
        var brE = db.branches.filter(function (b) { return b.id === Number(body.branchId); })[0];
        var dAcc = db.accounts.filter(function (a) { return a.code === body.debitAccountCode; })[0];
        var cAcc = db.accounts.filter(function (a) { return a.code === body.creditAccountCode; })[0];
        if (!dAcc || !cAcc || dAcc.code === cAcc.code) return fail(400, "Cuentas contables inválidas o repetidas.");
        var je = {
          id: Date.now(), entry_date: body.entryDate || todayStr(), entry_kind: body.entryKind,
          branch_id: brE ? brE.id : null, branch_name: brE ? brE.name : "General",
          reference: body.reference || "", description: body.description,
          amount_cents: centsE, status: "POSTED", actor_email: db.currentUser.email,
          lines: [
            { account_code: dAcc.code, account_name: dAcc.name, debit_cents: centsE, credit_cents: 0 },
            { account_code: cAcc.code, account_name: cAcc.name, debit_cents: 0, credit_cents: centsE }
          ]
        };
        db.journalEntries.unshift(je);
        pushDemoAudit(db, db.currentUser, "ACCOUNTING", "ACCOUNTING_ENTRY_POSTED", "Asiento " + body.entryKind + " " + money(centsE) + ": " + body.description, brE ? brE.id : null);
        saveDemoDb(db);
        return Promise.resolve({ id: je.id, ok: true });
      }

      if (action === "void") {
        var jeV = db.journalEntries.filter(function (j) { return j.id === Number(body.entryId); })[0];
        if (!jeV) return fail(404, "Asiento no encontrado.");
        jeV.status = "VOIDED";
        pushDemoAudit(db, db.currentUser, "ACCOUNTING", "ACCOUNTING_ENTRY_VOIDED", "Anuló asiento #" + jeV.id, jeV.branch_id);
        saveDemoDb(db);
        return Promise.resolve({ ok: true });
      }

      if (action === "cash_close") {
        var brC = db.branches.filter(function (b) { return b.id === Number(body.branchId); })[0] || db.branches[0];
        var dtC = body.closureDate || todayStr();
        var openC = Math.round(Number(body.openingDollars || 0) * 100);
        var countedC = Math.round(Number(body.countedDollars || 0) * 100);
        var inC = 0;
        var outC = 0;
        db.journalEntries.forEach(function (j) {
          if (j.status !== "POSTED" || j.entry_date !== dtC || Number(j.branch_id) !== brC.id) return;
          if (j.entry_kind === "INCOME") inC += j.amount_cents;
          if (j.entry_kind === "EXPENSE") outC += j.amount_cents;
        });
        var expC = openC + inC - outC;
        var diffC = countedC - expC;
        db.cashClosures.unshift({
          id: Date.now(), closure_date: dtC, branch_id: brC.id, branch_name: brC.name,
          opening_balance_cents: openC, cash_income_cents: inC, cash_expense_cents: outC,
          expected_balance_cents: expC, counted_balance_cents: countedC, difference_cents: diffC,
          notes: body.notes || "", closed_by_name: db.currentUser.fullName
        });
        pushDemoAudit(db, db.currentUser, "ACCOUNTING", "CASH_CLOSURE_RECORDED", "Cierre de caja " + dtC + " en " + brC.name, brC.id);
        saveDemoDb(db);
        return Promise.resolve({ ok: true, differenceCents: diffC });
      }
    }

    return fail(404, "Endpoint no encontrado.");
  }

  function api(url, opts) {
    if (state.demoMode) {
      return demoApi(url, opts);
    }
    var options = Object.assign({ credentials: "same-origin", headers: {} }, opts || {});
    if (options.body instanceof FormData) {
      options.headers["X-Requested-With"] = "XMLHttpRequest";
    } else if (options.body && !options.headers["Content-Type"]) {
      options.headers["Content-Type"] = "application/json";
    }
    return fetch(url, options).then(function (res) {
      return res.text().then(function (text) {
        var data = {};
        try { data = text ? JSON.parse(text) : {}; } catch (e) {
          if (isLocalHost()) {
            state.demoMode = true;
            return demoApi(url, opts);
          }
          throw new Error("Respuesta inválida del servidor.");
        }
        if (res.status === 501 && data.staticPreview && isLocalHost()) {
          state.demoMode = true;
          return demoApi(url, opts);
        }
        if (!res.ok) {
          var err = new Error(data.error || "Error en la solicitud");
          err.status = res.status;
          throw err;
        }
        return data;
      });
    });
  }

  function trackClick(target, label) {
    if (!state.user) return;
    var brEl = $("#curB");
    api("api/admin.php?action=track", {
      method: "POST",
      body: JSON.stringify({
        target: target,
        label: label,
        branchId: brEl && brEl.value ? Number(brEl.value) : null
      })
    }).catch(function () {});
  }

  /* ---------- GRÁFICOS SVG PUROS ---------- */
  function renderBarChart(containerId, items, valueKey, labelKey) {
    var el = $("#" + containerId);
    if (!el) return;
    if (!items || items.length === 0) {
      el.innerHTML = "<p class='small'>Sin datos suficientes para graficar.</p>";
      return;
    }
    var maxVal = Math.max.apply(null, items.map(function (i) { return Number(i[valueKey] || 0); })) || 100;
    var w = 440;
    var h = 210;
    var padB = 34;
    var padT = 26;
    var chartH = h - padB - padT;
    var slot = w / items.length;
    var barW = Math.min(54, slot * 0.56);

    var bars = items.map(function (item, idx) {
      var val = Number(item[valueKey] || 0);
      var barH = Math.max(4, Math.round((val / maxVal) * chartH));
      var x = Math.round(idx * slot + (slot - barW) / 2);
      var y = padT + (chartH - barH);
      var color = CHART_COLORS[idx % CHART_COLORS.length];
      var lbl = String(item[labelKey] || "").slice(0, 12);
      return '<rect x="' + x + '" y="' + y + '" width="' + barW + '" height="' + barH + '" rx="6" fill="' + color + '" stroke="#3A1410" stroke-width="2">' +
        "<title>" + esc(item[labelKey]) + ": " + esc(money(val)) + "</title></rect>" +
        '<text x="' + (x + barW / 2) + '" y="' + (y - 6) + '" text-anchor="middle" font-size="11" font-weight="800" fill="currentColor">' + esc(money(val)) + "</text>" +
        '<text x="' + (x + barW / 2) + '" y="' + (h - 10) + '" text-anchor="middle" font-size="11" font-weight="700" fill="currentColor">' + esc(lbl) + "</text>";
    }).join("");

    el.innerHTML = '<svg class="chart-svg" viewBox="0 0 ' + w + " " + h + '" role="img" aria-label="Gráfico de barras">' +
      '<line x1="8" y1="' + (padT + chartH) + '" x2="' + (w - 8) + '" y2="' + (padT + chartH) + '" stroke="currentColor" stroke-opacity="0.3" stroke-width="2" />' +
      bars + "</svg>";
  }

  function renderPieChart(containerId, items) {
    var el = $("#" + containerId);
    if (!el) return;
    var total = (items || []).reduce(function (a, i) { return a + Number(i.totalAmountCents || 0); }, 0);
    if (!items || items.length === 0 || total <= 0) {
      el.innerHTML = "<p class='small'>Sin ventas de productos registradas.</p>";
      return;
    }

    var cx = 80;
    var cy = 80;
    var r = 68;
    var startAngle = -Math.PI / 2;
    var paths = [];
    var legend = [];

    items.slice(0, 6).forEach(function (item, idx) {
      var val = Number(item.totalAmountCents || 0);
      var frac = val / total;
      var angle = frac * Math.PI * 2;
      var endAngle = startAngle + angle;
      var color = CHART_COLORS[idx % CHART_COLORS.length];

      if (frac >= 0.999) {
        paths.push('<circle cx="' + cx + '" cy="' + cy + '" r="' + r + '" fill="' + color + '" stroke="#3A1410" stroke-width="2" />');
      } else {
        var x1 = cx + r * Math.cos(startAngle);
        var y1 = cy + r * Math.sin(startAngle);
        var x2 = cx + r * Math.cos(endAngle);
        var y2 = cy + r * Math.sin(endAngle);
        var large = angle > Math.PI ? 1 : 0;
        paths.push(
          '<path d="M ' + cx + " " + cy + " L " + x1.toFixed(2) + " " + y1.toFixed(2) +
          " A " + r + " " + r + " 0 " + large + " 1 " + x2.toFixed(2) + " " + y2.toFixed(2) +
          ' Z" fill="' + color + '" stroke="#3A1410" stroke-width="2"><title>' +
          esc(item.productName) + ": " + esc(money(val)) + "</title></path>"
        );
      }

      legend.push(
        '<li><span class="legend-dot" style="background:' + color + '"></span><span><b>' +
        esc(item.productName) + "</b> (" + Math.round(frac * 100) + "% · " + esc(item.unitsSold) + " uds · " + esc(money(val)) + ")</span></li>"
      );
      startAngle = endAngle;
    });

    el.innerHTML = '<div class="pie-wrap"><svg width="160" height="160" viewBox="0 0 160 160" role="img" aria-label="Gráfico de pastel">' +
      paths.join("") + '<circle cx="80" cy="80" r="24" fill="var(--paper)" stroke="#3A1410" stroke-width="2"/></svg>' +
      '<ul class="legend">' + legend.join("") + "</ul></div>";
  }

  /* ---------- EXPORTAR CSV ---------- */
  function downloadCsv(filename, headers, rows) {
    var lines = [headers].concat(rows).map(function (cols) {
      return cols.map(function (v) {
        var s = String(v == null ? "" : v).replace(/"/g, '""');
        return '"' + s + '"';
      }).join(",");
    });
    var blob = new Blob(["\uFEFF" + lines.join("\r\n")], { type: "text/csv;charset=utf-8;" });
    var a = document.createElement("a");
    a.href = URL.createObjectURL(blob);
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
  }

  function dots(n, total) {
    var max = total || 10;
    var h = "";
    for (var i = 1; i <= max; i++) {
      if (i <= n) h += '<div class="dot f">' + (i === max ? "🎁" : "🍗") + "</div>";
      else if (i === max) h += '<div class="dot g">⭐</div>';
      else h += '<div class="dot"></div>';
    }
    return h;
  }

  function parseScheduleTimeToMin(str) {
    var m = /(\d{1,2}):(\d{2})\s*(a\.?\s*m\.?|p\.?\s*m\.?)?/i.exec(String(str || ""));
    if (!m) return null;
    var h = parseInt(m[1], 10);
    var min = parseInt(m[2], 10);
    var ap = (m[3] || "").toLowerCase().replace(/\s+|\./g, "");
    if (ap === "pm" && h < 12) h += 12;
    if (ap === "am" && h === 12) h = 0;
    return h * 60 + min;
  }

  function getEcuadorNowParts() {
    try {
      var fmt = new Intl.DateTimeFormat("en-US", {
        timeZone: "America/Guayaquil",
        weekday: "short",
        hour: "2-digit",
        minute: "2-digit",
        hour12: false
      });
      var parts = fmt.formatToParts(new Date());
      var wdMap = { Sun: 0, Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6 };
      var wd = 1, hh = 12, mm = 0;
      parts.forEach(function (p) {
        if (p.type === "weekday" && wdMap[p.value] !== undefined) wd = wdMap[p.value];
        if (p.type === "hour") hh = parseInt(p.value, 10) % 24;
        if (p.type === "minute") mm = parseInt(p.value, 10);
      });
      return { day: wd, minutes: hh * 60 + mm };
    } catch (e) {
      var d = new Date(Date.now() - 5 * 3600000);
      return { day: d.getUTCDay(), minutes: d.getUTCHours() * 60 + d.getUTCMinutes() };
    }
  }

  function branchOpenStatus(schedule) {
    var raw = String(schedule || "").trim();
    if (!raw) return null;
    var dayMap = { dom: 0, lun: 1, mar: 2, mie: 3, mié: 3, jue: 4, vie: 5, sab: 6, sáb: 6 };
    var now = getEcuadorNowParts();
    var segments = raw.split(/\s*[·|\/;]\s*/);
    var parsedAny = false;
    for (var i = 0; i < segments.length; i++) {
      var seg = segments[i].trim();
      var dm = /(dom|lun|mar|mi[eé]|jue|vie|s[aá]b)(?:\s*(?:a|-|–)\s*(dom|lun|mar|mi[eé]|jue|vie|s[aá]b))?/i.exec(seg);
      var tm = /(\d{1,2}:\d{2}\s*(?:a\.?\s*m\.?|p\.?\s*m\.?)?)\s*(?:–|-|a)\s*(\d{1,2}:\d{2}\s*(?:a\.?\s*m\.?|p\.?\s*m\.?)?)/i.exec(seg);
      if (!dm || !tm) continue;
      var d1 = dayMap[dm[1].toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "")];
      var d2 = dm[2] ? dayMap[dm[2].toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "")] : d1;
      var openMin = parseScheduleTimeToMin(tm[1]);
      var closeMin = parseScheduleTimeToMin(tm[2]);
      if (d1 === undefined || d2 === undefined || openMin === null || closeMin === null) continue;
      parsedAny = true;
      var inDay = d1 <= d2 ? (now.day >= d1 && now.day <= d2) : (now.day >= d1 || now.day <= d2);
      if (inDay) {
        if (now.minutes >= openMin && now.minutes < closeMin) {
          return { open: true, label: "🟢 Abierto ahora · Cierra " + tm[2].trim() };
        }
        return { open: false, label: "🔴 Cerrado ahora" };
      }
    }
    return parsedAny ? { open: false, label: "🔴 Cerrado hoy" } : null;
  }

  function renderBranchesAndProducts() {
    var html = state.branches.map(function (b) {
      var safeUrl = /^https:\/\/maps\.app\.goo\.gl\/|^https:\/\/(www\.)?google\.com\/maps/i.test(String(b.maps_url || ""))
        ? b.maps_url
        : "";
      var st = branchOpenStatus(b.schedule);
      var stHtml = st ? '<div class="open-pill ' + (st.open ? "open" : "closed") + '">' + esc(st.label) + "</div>" : "";
      var mapBtn = safeUrl
        ? '<a class="btn sm" href="' + esc(safeUrl) + '" target="_blank" rel="noopener noreferrer">🗺️ Google Maps</a>'
        : "";
      var brWa = waUrl("Holaa, quiero comprar en la sucursal " + b.name + "...");
      var waBtn = brWa
        ? '<a class="btn sm wa-btn" href="' + esc(brWa) + '" target="_blank" rel="noopener noreferrer">💬 WhatsApp</a>'
        : "";
      var btns = (mapBtn || waBtn) ? '<div class="row" style="margin-top:12px">' + mapBtn + waBtn + "</div>" : "";
      return '<div class="card"><div class="pin">📍</div>' + stHtml + "<h3>" + esc(b.name) + "</h3><p>" + esc(b.address) + "</p><p>" + esc(b.schedule).replace(/\s*·\s*/g, "<br>") + "</p>" + btns + "</div>";
    }).join("");
    $$(".locs").forEach(function (el) { el.innerHTML = html; });

    ["curB", "ccBranch", "jeBranch", "stBranch"].forEach(function (id) {
      var sel = $("#" + id);
      if (!sel) return;
      var prev = sel.value;
      sel.innerHTML = (id === "stBranch" ? '<option value="">Todas / Corporativo</option>' : "") +
        state.branches.map(function (b) { return '<option value="' + esc(b.id) + '">' + esc(b.name) + "</option>"; }).join("");
      if (prev && Array.from(sel.options).some(function (o) { return o.value === prev; })) sel.value = prev;
    });

    ["accBranch", "ovBranch"].forEach(function (id) {
      var selB = $("#" + id);
      if (!selB) return;
      var prevA = selB.value || "ALL";
      selB.innerHTML = '<option value="ALL">Todas las sucursales</option>' +
        state.branches.map(function (b) { return '<option value="' + esc(b.id) + '">' + esc(b.name) + "</option>"; }).join("");
      selB.value = prevA;
    });
  }

  function renderQr(containerId, text, size) {
    var el = $("#" + containerId);
    if (!el) return;
    el.innerHTML = "";
    if (window.QRCode) new QRCode(el, { text: text, width: size || 160, height: size || 160 });
    else el.textContent = text;
  }

  function renderRegQRs() {
    var url = location.href.split("#")[0] + "#registro";
    renderQr("regQR", url, 150);
    renderQr("regQR2", url, 200);
  }

  function waUrl(customText) {
    var num = String((state.siteSettings && state.siteSettings.whatsapp_number) || "").replace(/\D+/g, "");
    if (!num) return "";
    if (num.length === 10 && num.charAt(0) === "0") {
      num = "593" + num.slice(1);
    } else if (num.length === 9 && num.charAt(0) === "9") {
      num = "593" + num;
    }
    var msg = customText || (state.siteSettings && state.siteSettings.whatsapp_message) || "Holaa, quiero comprar en la sucursal...";
    return "https://wa.me/" + num + "?text=" + encodeURIComponent(msg);
  }

  function updateWhatsAppFloatVisibility() {
    var fl = $("#waFloatBtn");
    if (fl) fl.hidden = true;
  }

  function renderSitePublicContent() {
    var s = state.siteSettings || DEFAULT_SITE_SETTINGS;
    var mainWa = waUrl();

    // Banner promocional en Inicio
    var banner = $("#promoBanner");
    var bannerText = $("#promoBannerText");
    var bannerWa = $("#promoBannerWa");
    if (banner && bannerText) {
      var showBanner = String(s.promo_banner_enabled) === "1" && String(s.promo_banner_text || "").trim() !== "";
      banner.hidden = !showBanner;
      bannerText.textContent = showBanner ? String(s.promo_banner_text).trim() : "";
      if (bannerWa) {
        bannerWa.hidden = !mainWa;
        if (mainWa) bannerWa.href = mainWa;
      }
    }

    // Promociones llamativas en Inicio (sin tienda/carrito; pedido en local o WhatsApp)
    var promosSec = $("#promosHome");
    var promosGrid = $("#promosGrid");
    var promosHeaderWa = $("#promosHeaderWa");
    var activePromos = Array.isArray(state.promotions) ? state.promotions : [];
    if (promosSec && promosGrid) {
      promosSec.hidden = activePromos.length === 0;
      if (promosHeaderWa) {
        promosHeaderWa.hidden = !mainWa;
        if (mainWa) promosHeaderWa.href = mainWa;
      }
      var storySlots = ["s1", "s2", "s3"];
      var storyEmojis = ["🍗", "🥩", "⭐"];
      promosGrid.innerHTML = activePromos.map(function (p, idx) {
        var slot = storySlots[idx % 3];
        var imgSafe = String(p.image_url || "").trim();
        var priceText = Number(p.price_cents || 0) > 0 ? money(p.price_cents) : "";
        var oldText = Number(p.original_price_cents || 0) > 0 ? money(p.original_price_cents) : "";
        var promoWa = waUrl("Holaa, quiero pedir la promoción " + p.title + (priceText ? " (" + priceText + ")" : "") + " en la sucursal...");
        var tagOpen = promoWa
          ? '<a class="promo-story ' + slot + (imgSafe ? " has-img" : "") + '" href="' + esc(promoWa) + '" target="_blank" rel="noopener noreferrer" aria-label="' + esc(p.title + (priceText ? " " + priceText : "") + " · Pedir por WhatsApp") + '">'
          : '<article class="promo-story ' + slot + (imgSafe ? " has-img" : "") + '">';
        var tagClose = promoWa ? "</a>" : "</article>";
        if (imgSafe) {
          var hoverPriceHtml = priceText
            ? '<div class="promo-hover-price">' +
                '<span class="promo-hover-pill"><strong>' + esc(priceText) + "</strong>" +
                  (oldText ? "<s>" + esc(oldText) + "</s>" : "") +
                "</span>" +
                (promoWa ? '<span class="promo-hover-cta">💬 Pedir por WhatsApp</span>' : "") +
              "</div>"
            : "";
          return tagOpen +
            '<img src="' + esc(imgSafe) + '" alt="' + esc(p.title) + '" loading="lazy">' +
            hoverPriceHtml +
            tagClose;
        }
        return tagOpen +
          '<div class="promo-story-fallback">' +
          '<div class="promo-story-emoji" aria-hidden="true">' + storyEmojis[idx % 3] + "</div>" +
          "<h3>" + esc(p.title) + "</h3>" +
          (p.description ? "<p>" + esc(p.description) + "</p>" : "") +
          (priceText ? '<span class="promo-story-price">' + esc(priceText) + "</span>" : "") +
          "</div>" +
          tagClose;
      }).join("");
    }

    // Premios ganables visibles en el Inicio
    var rewSec = $("#rewardsHome");
    var rewGrid = $("#homeRewardsGrid");
    var rewCta = $("#rewardsHomeCta");
    var rewOpts = Array.isArray(state.rewardOptions) ? state.rewardOptions : [];
    if (rewSec && rewGrid) {
      rewSec.hidden = rewOpts.length === 0;
      var rewIcons = ["🍗", "🎁", "🏷️", "⭐", "🎉"];
      rewGrid.innerHTML = rewOpts.map(function (o, idx) {
        var ptsReq = Number(o.points_required || state.pointsPerCard || 10);
        return '<div class="reward-home-card">' +
          '<div class="reward-home-icon" aria-hidden="true">' + rewIcons[idx % rewIcons.length] + "</div>" +
          '<div><h3>' + esc(o.title) + "</h3><p>Canjeable al completar " + esc(ptsReq) + " sellos</p></div>" +
          "</div>";
      }).join("");
      if (rewCta) {
        if (state.user) {
          rewCta.href = state.user.role === "CUSTOMER" ? "#tarjeta" : "#premios";
          rewCta.textContent = state.user.role === "CUSTOMER" ? "Ver mi tarjeta y sellos" : "Gestionar premios";
        } else {
          rewCta.href = "#registro";
          rewCta.textContent = "Crear mi tarjeta gratis";
        }
      }
    }

    // Contacto en Soporte del cliente y Modal Legal
    var supWa = $("#supportWaBtn");
    if (supWa) {
      supWa.hidden = !mainWa;
      if (mainWa) supWa.href = mainWa;
    }
    var mail = String(s.support_email || "soporte@avicoladiloch.com").trim();
    var supMail = $("#supportMailBtn");
    if (supMail) {
      supMail.href = "mailto:" + mail;
      supMail.textContent = "✉️ " + mail;
    }
    if ($("#legalSupportEmail")) {
      $("#legalSupportEmail").textContent = mail;
    }

    // Preguntas frecuentes (Soporte) dinámicas
    var faqList = $("#faqList");
    if (faqList && Array.isArray(state.faqs) && state.faqs.length > 0) {
      faqList.innerHTML = state.faqs.map(function (fq) {
        return "<details><summary>" + esc(fq.question) + "</summary><p>" + esc(fq.answer) + "</p></details>";
      }).join("");
    }

    var hashNow = (location.hash || "#inicio").slice(1).split("?")[0];
    updateWhatsAppFloatVisibility(ADM.indexOf(hashNow) > -1);
    initScrollReveal();
  }

  var EYE_OPEN_SVG = '<svg class="eye-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
  var EYE_CLOSED_SVG = '<svg class="eye-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.94 10.94 0 0 1 12 20C5.5 20 2 12 2 12a21.8 21.8 0 0 1 5.06-6.94"/><path d="M9.9 4.24A10.94 10.94 0 0 1 12 4c6.5 0 10 8 10 8a21.8 21.8 0 0 1-2.16 3.19"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><line x1="2" y1="2" x2="22" y2="22"/></svg>';

  var googleTokenClient = null;

  var verifyPollTimer = null;
  var verifyPollBusy = false;

  function stopVerificationPolling() {
    if (verifyPollTimer) {
      clearInterval(verifyPollTimer);
      verifyPollTimer = null;
    }
  }

  function pollVerificationOnce(manual) {
    if (verifyPollBusy || state.user) return;
    var tok = state.verifyPollToken || "";
    if (!tok) {
      try { tok = sessionStorage.getItem("diloch_verify_poll") || ""; } catch (e) {}
    }
    if (!tok) {
      if (manual) toast("Vuelve a iniciar sesión para generar un nuevo enlace.");
      return;
    }
    verifyPollBusy = true;
    api("api/auth.php?action=poll_verification", {
      method: "POST",
      body: JSON.stringify({ pollToken: tok })
    }).then(function (d) {
      if (d && d.verified && d.user) {
        stopVerificationPolling();
        state.verifyPollToken = "";
        try {
          sessionStorage.removeItem("diloch_verify_poll");
          sessionStorage.removeItem("diloch_verify_email");
        } catch (e) {}
        state.user = d.user;
        toast("¡Cuenta verificada! Abriendo tu Tarjeta Diloch...");
        location.hash = d.user.role === "CUSTOMER" ? "tarjeta" : "admin";
      } else if (manual) {
        toast("Aún no detectamos la verificación. Pulsa «Verificar cuenta» en tu correo.");
      }
    }).catch(function () {
      if (manual) toast("No se pudo comprobar en este momento. Intenta de nuevo.");
    }).finally(function () {
      verifyPollBusy = false;
    });
  }

  function startVerificationPolling() {
    stopVerificationPolling();
    pollVerificationOnce();
    verifyPollTimer = setInterval(pollVerificationOnce, 2500);
  }

  function showCheckEmailScreen(email, pollToken) {
    state.lastVerifyEmail = String(email || "").trim();
    if (pollToken) {
      state.verifyPollToken = String(pollToken);
      try { sessionStorage.setItem("diloch_verify_poll", state.verifyPollToken); } catch (e) {}
    }
    try { sessionStorage.setItem("diloch_verify_email", state.lastVerifyEmail); } catch (e) {}
    if ($("#checkEmailAddr")) $("#checkEmailAddr").textContent = state.lastVerifyEmail || "tu correo";
    location.hash = "revisa-correo";
    startVerificationPolling();
  }

  function submitGoogleAuthPayload(payload) {
    if (state.busy) return;
    state.busy = true;
    toast("Verificando tu cuenta de Google...");
    api("api/auth.php?action=google_login", {
      method: "POST",
      body: JSON.stringify(payload)
    }).then(function (d) {
      if (d.needsTaxId && d.pendingToken) {
        state.pendingGoogle = d;
        if ($("#gPendingToken")) $("#gPendingToken").value = d.pendingToken;
        if ($("#gTaxIntro")) {
          $("#gTaxIntro").innerHTML = "Hola <b>" + esc(d.fullName || "") + "</b> (<code>" + esc(d.email || "") + "</code>). Ingresa tu <b>Cédula o RUC</b> y luego te enviaremos el correo para verificar tu cuenta.";
        }
        if ($("#gTaxErr")) $("#gTaxErr").classList.remove("on");
        location.hash = "completar-cedula";
      } else if (d.needsVerification) {
        showCheckEmailScreen(d.email, d.pollToken);
      } else if (d.user) {
        state.user = d.user;
        toast("¡Bienvenido de vuelta!");
        location.hash = "tarjeta";
      }
    }).catch(function (err) {
      toast((err && err.message) || "No se pudo iniciar sesión con Google.");
    }).finally(function () { state.busy = false; });
  }

  function renderGoogleSignInButtons() {
    if (!state.googleClientId || !window.google || !window.google.accounts || !window.google.accounts.oauth2) return;
    if (!googleTokenClient) {
      googleTokenClient = window.google.accounts.oauth2.initTokenClient({
        client_id: state.googleClientId,
        scope: "openid email profile",
        callback: function (resp) {
          if (resp && resp.access_token) {
            submitGoogleAuthPayload({ accessToken: resp.access_token });
          } else if (resp && resp.error && resp.error !== "popup_closed_by_user") {
            toast("No se pudo completar el acceso con Google.");
          }
        }
      });
      state.googleInitDone = true;
    }
  }

  function initGoogleSignIn() {
    if (!state.googleClientId) return;
    if (window.google && window.google.accounts && window.google.accounts.oauth2) {
      renderGoogleSignInButtons();
      return;
    }
    if ($("#gsiScript")) return;
    var s = document.createElement("script");
    s.id = "gsiScript";
    s.src = "https://accounts.google.com/gsi/client";
    s.async = true;
    s.defer = true;
    s.onload = renderGoogleSignInButtons;
    document.head.appendChild(s);
  }

  function loadPublicConfig() {
    return api("api/public.php").then(function (data) {
      if (Array.isArray(data.branches) && data.branches.length > 0) state.branches = data.branches;
      if (Array.isArray(data.products) && data.products.length > 0) state.products = data.products;
      if (data.siteSettings && typeof data.siteSettings === "object") {
        state.siteSettings = Object.assign({}, DEFAULT_SITE_SETTINGS, data.siteSettings);
      }
      if (Array.isArray(data.promotions)) state.promotions = data.promotions;
      if (Array.isArray(data.rewardOptions)) state.rewardOptions = data.rewardOptions;
      if (Array.isArray(data.faqs)) state.faqs = data.faqs;
      if (data.googleClientId) state.googleClientId = String(data.googleClientId).trim();
      state.pointsPerCard = data.pointsPerCard || 10;
      state.minPurchaseDollars = data.minPurchaseDollars || 10;
      renderBranchesAndProducts();
      renderSitePublicContent();
      initGoogleSignIn();
    }).catch(function () {
      renderBranchesAndProducts();
      renderSitePublicContent();
    });
  }

  /* ---------- PANEL CLIENTE ---------- */
  function fillCustomerPanel() {
    return api("api/wallet.php?action=me").then(function (data) {
      state.walletData = data;
      var u = data.user;
      var w = data.wallet;
      var pts = w ? w.currentBalance : 0;
      var total = data.pointsPerCard || 10;

      $("#hola").textContent = "Hola, " + ((u.fullName || "cliente").split(" ")[0]);
      $("#pn").textContent = pts;
      $("#pb").style.width = Math.min(100, Math.round((pts / total) * 100)) + "%";

      if (data.pendingRedemption) {
        $("#pt").textContent = "Premio elegido: " + data.pendingRedemption.reward_title + " (" + data.pendingRedemption.voucher_code + ")";
      } else if (pts >= total) {
        $("#pt").textContent = "¡Tarjeta completa! Elige tu premio en Mi tarjeta.";
      } else {
        $("#pt").textContent = "Te faltan " + (total - pts) + " puntos para completar tu tarjeta.";
      }

      $("#myDots").innerHTML = dots(pts, total);
      $("#myStamp").classList.toggle("done", pts >= total);

      var boxHtml = "";
      if (data.pendingRedemption) {
        boxHtml = '<div class="voucher-card">' +
          '<span class="promo-kicker" style="background:var(--green);margin-bottom:6px">🎁 CUPÓN DE PREMIO LISTO</span>' +
          "<h3>" + esc(data.pendingRedemption.reward_title) + "</h3>" +
          '<div class="voucher-code-box">' + esc(data.pendingRedemption.voucher_code) + "</div>" +
          '<p style="margin:6px 0">Muestra este cupón y tu QR (<b>' + esc(w ? w.qrPayload : "") + "</b>) en cualquiera de nuestras sucursales en Guayaquil. Al retirarlo, tu tarjeta vuelve a empezar desde 0.</p>" +
          '<div class="row" style="margin-top:10px">' +
          '<button type="button" class="btn sm red" data-act="copy-voucher" data-v="' + esc(data.pendingRedemption.voucher_code) + '">📋 Copiar código</button>' +
          '<button type="button" class="btn sm ghost" data-act="print-report">🖨️ Guardar / Imprimir</button>' +
          "</div></div>";
      } else if (pts >= total) {
        boxHtml = '<div class="card"><h3>¡Completaste tu tarjeta! 🎉</h3><p>Elige tu premio:</p><div class="row">' +
          data.rewardOptions.map(function (o) {
            return '<button type="button" class="btn" data-act="pick" data-v="' + esc(o.id) + '">' + esc(o.title) + "</button>";
          }).join("") + "</div></div>";
      } else {
        boxHtml = "<p>Te faltan <b>" + (total - pts) + "</b> puntos para tu premio. Cada compra desde $" + esc(data.minPurchaseDollars) + " suma 1.</p>";
      }
      $("#rewBox").innerHTML = boxHtml;

      // Ocultar botón Instalar App si ya corre instalada (standalone)
      var isStandalone = (window.matchMedia && window.matchMedia("(display-mode: standalone)").matches) || window.navigator.standalone === true;
      if ($("#pwaInstallRow")) $("#pwaInstallRow").style.display = isStandalone ? "none" : "flex";

      $("#hist").innerHTML = data.purchases.length
        ? data.purchases.map(function (p) {
            var pLabel = Number(p.points_awarded) > 0 ? "+" + p.points_awarded + " punto" : esc(p.note || "Sin punto");
            return trClick([fmtDate(p.created_at), esc(p.branch_name), formatProdCell(p), money(p.amount_cents), '<span class="pts' + (Number(p.points_awarded) ? "" : " no") + '">' + pLabel + "</span>"], p.id);
          }).join("")
        : tr(["Aún no tienes compras", "", "", "", ""]);

      $("#rewH").innerHTML = data.redemptions.length
        ? data.redemptions.map(function (r) { return tr([fmtDate(r.delivered_at), esc(r.branch_name || "-"), esc(r.reward_title)]); }).join("")
        : tr(["Aún no has retirado premios", "", ""]);

      $("#e1").value = u.fullName || "";
      $("#e1").dataset.orig = u.fullName || "";
      $("#e2").value = u.phone || "";
      if ($("#eTax")) $("#eTax").value = u.taxId || "";
      $("#e3").value = u.email || "";
      if ($("#profSaveRow")) $("#profSaveRow").hidden = true;
      renderProfileAvatar(u);
      syncThemePickerUI();
      $("#n1").checked = !!u.notifyPoints;
      $("#n2").checked = !!u.notifyPromos;
      var hasPwd = u.hasPassword !== false;
      if ($("#s0Wrap")) $("#s0Wrap").style.display = hasPwd ? "block" : "none";
      if ($("#s0")) $("#s0").required = hasPwd;
      if ($("#passHeading")) $("#passHeading").textContent = hasPwd ? "Cambiar contraseña" : "Crear contraseña (opcional)";
      if ($("#passSaveBtn")) $("#passSaveBtn").textContent = hasPwd ? "Actualizar contraseña" : "Guardar contraseña";

      if (w) {
        $("#myCodeLabel").textContent = w.qrPayload;
        if (state.qrRenderedFor !== w.qrPayload) {
          var qrUrl = location.href.split("#")[0].split("?")[0] + "?cliente=" + encodeURIComponent(w.qrPayload) + "#caja";
          renderQr("qr", qrUrl, 180);
          state.qrRenderedFor = w.qrPayload;
        }
        if ($("#googleWalletWrap")) {
          $("#googleWalletWrap").hidden = !data.googleWalletEnabled;
        }
      }
    }).catch(function (err) {
      if (err.status === 401) { state.user = null; location.hash = "ingresar"; }
    });
  }

  function openPurchaseDetail(purchaseId) {
    if (!purchaseId || !$("#invModal") || !$("#invModalBody")) return;
    $("#invModalBody").innerHTML = "<p class='small'>Cargando factura detallada...</p>";
    $("#invModal").hidden = false;

    api("api/wallet.php?action=purchase_detail&id=" + encodeURIComponent(purchaseId))
      .then(function (d) {
        var p = d.purchase;
        var items = Array.isArray(d.items) ? d.items : [];
        var ptsText = Number(p.points_awarded) > 0
          ? '<span class="badge ok">+' + esc(p.points_awarded) + " punto</span>"
          : '<span class="badge mute">' + esc(p.note || "Sin punto") + "</span>";
        var invLabel = p.invoice_number ? "Factura SRI " + esc(p.invoice_number) : "Compra registrada";

        $("#invTitle").textContent = invLabel;
        $("#invModalBody").innerHTML =
          '<p class="small" style="margin:0 0 8px">Fecha: <b>' + esc(fmtDateTime(p.created_at)) + "</b> · Sucursal: <b>" + esc(p.branch_name || "-") + "</b> " + ptsText + "</p>" +
          '<p class="small" style="margin:0 0 8px">Cliente: <b>' + esc(p.customer_name || "-") + "</b> (<code>" + esc(p.account_code || "-") + "</code>)" +
          (p.customer_tax_id ? " · Cédula/RUC: <code>" + esc(p.customer_tax_id) + "</code>" : "") + "</p>" +
          (p.sri_access_key ? '<p class="small" style="margin:0 0 12px;word-break:break-all">Clave de acceso SRI: <code>' + esc(p.sri_access_key) + "</code></p>" : "") +
          '<div class="wrap"><table><thead><tr><th>Cód.</th><th>Producto</th><th>Cant.</th><th>P. Unit</th><th>Subtotal</th></tr></thead><tbody>' +
          items.map(function (it) {
            return tr([
              esc(it.product_code || "-"),
              esc(it.product_name || "-"),
              esc(it.quantity),
              money(it.unit_price_cents || 0),
              money(it.total_cents || 0)
            ]);
          }).join("") +
          '</tbody></table></div>' +
          '<div class="row" style="justify-content:flex-end;margin-top:14px"><b>Total factura: ' + money(p.amount_cents) + "</b></div>";
      })
      .catch(function (err) {
        $("#invModalBody").innerHTML = '<p class="small">' + esc(err.message || "No se pudo cargar el detalle.") + "</p>";
      });
  }

  function getEffectiveTheme() {
    var saved = "";
    try { saved = localStorage.getItem("diloch_theme") || ""; } catch (e) {}
    if (saved === "dark" || saved === "light") return saved;
    if (document.documentElement.dataset.theme === "dark") return "dark";
    if (document.documentElement.dataset.theme === "light") return "light";
    return (window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches) ? "dark" : "light";
  }

  function syncThemePickerUI() {
    var cur = getEffectiveTheme();
    $$("[data-theme-choice]").forEach(function (btn) {
      var active = btn.dataset.themeChoice === cur;
      btn.classList.toggle("on", active);
      btn.setAttribute("aria-checked", active ? "true" : "false");
    });
  }

  function setAppTheme(mode) {
    if (mode !== "light" && mode !== "dark") return;
    document.documentElement.dataset.theme = mode;
    try { localStorage.setItem("diloch_theme", mode); } catch (e) {}
    syncThemePickerUI();
    toast(mode === "dark" ? "Tema oscuro activado" : "Tema claro activado");
  }

  function renderProfileAvatar(u) {
    var img = $("#profAvatarImg");
    var init = $("#profAvatarInitial");
    var rem = $("#avatarRemoveBtn");
    if (!img || !init) return;
    var name = String((u && u.fullName) || (u && u.email) || "D").trim();
    var letter = name ? name.charAt(0).toUpperCase() : "D";
    var url = String((u && u.avatarUrl) || "").trim();
    init.textContent = letter;
    if (url) {
      img.src = url + (url.indexOf("?") > -1 ? "&" : "?") + "t=" + Date.now();
      img.hidden = false;
      init.hidden = true;
      if (rem) rem.hidden = false;
    } else {
      img.src = "";
      img.hidden = true;
      init.hidden = false;
      if (rem) rem.hidden = true;
    }
  }

  function openLegalModal(tab) {
    var modal = $("#legalModal");
    if (!modal) return;
    var active = (tab === "terminos" || tab === "aviso" || tab === "soporte") ? tab : "privacidad";
    var titles = {
      privacidad: "Políticas de Privacidad",
      terminos: "Términos y Condiciones",
      aviso: "Aviso Legal y Responsabilidad",
      soporte: "Guía de Ayuda y Soporte"
    };
    if ($("#legalTitle")) $("#legalTitle").textContent = titles[active] || "Políticas de Privacidad";
    if ($("#legal-privacidad")) $("#legal-privacidad").hidden = active !== "privacidad";
    if ($("#legal-terminos")) $("#legal-terminos").hidden = active !== "terminos";
    if ($("#legal-aviso")) $("#legal-aviso").hidden = active !== "aviso";
    if ($("#legal-soporte")) $("#legal-soporte").hidden = active !== "soporte";
    modal.hidden = false;
  }

  /* ---------- ESCÁNER DE QR CON CÁMARA EN CAJA ---------- */
  var qrScanState = { stream: null, rafId: 0, active: false, canvas: null, ctx: null };

  function stopQrScanner() {
    qrScanState.active = false;
    if (qrScanState.rafId) {
      cancelAnimationFrame(qrScanState.rafId);
      qrScanState.rafId = 0;
    }
    if (qrScanState.stream) {
      qrScanState.stream.getTracks().forEach(function (t) { try { t.stop(); } catch (e) {} });
      qrScanState.stream = null;
    }
    var vid = $("#qrVideo");
    if (vid) vid.srcObject = null;
    if ($("#qrScanModal")) $("#qrScanModal").hidden = true;
  }

  function loadJsQrFallback() {
    if (typeof window.jsQR === "function") return Promise.resolve(window.jsQR);
    return new Promise(function (resolve, reject) {
      var s = document.createElement("script");
      s.src = "https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.min.js";
      s.async = true;
      s.onload = function () {
        if (typeof window.jsQR === "function") resolve(window.jsQR);
        else reject(new Error("No se pudo iniciar el lector QR."));
      };
      s.onerror = function () { reject(new Error("Sin conexión para cargar el lector QR.")); };
      document.head.appendChild(s);
    });
  }

  function handleScannedQrText(rawText) {
    var codeOnly = normalizeCode(rawText);
    if (!codeOnly) return false;
    var fullCode = "DILOCH-" + codeOnly;
    stopQrScanner();
    if ($("#k1")) $("#k1").value = fullCode;
    if ($("#km1")) $("#km1").value = fullCode;
    if ($("#cfound")) $("#cfound").textContent = "Buscando " + fullCode + "...";
    lookupCajaClient(fullCode);
    toast("QR escaneado: " + fullCode);
    return true;
  }

  function openQrScanner() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      toast("Tu navegador no permite acceso a la cámara. Usa un lector USB o ingresa el código.");
      return;
    }
    var modal = $("#qrScanModal");
    var vid = $("#qrVideo");
    var st = $("#qrScanStatus");
    if (!modal || !vid) return;

    modal.hidden = false;
    if (st) st.textContent = "Abriendo cámara...";

    var detectorPromise = (typeof window.BarcodeDetector === "function")
      ? Promise.resolve(new window.BarcodeDetector({ formats: ["qr_code"] }))
      : loadJsQrFallback().then(function () { return null; });

    Promise.all([
      navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: "environment" } }, audio: false }),
      detectorPromise
    ]).then(function (res) {
      var stream = res[0];
      var nativeDetector = res[1];
      qrScanState.stream = stream;
      qrScanState.active = true;
      vid.srcObject = stream;
      vid.play().catch(function () {});
      if (st) st.textContent = "Apunta la cámara al código QR de la Tarjeta Diloch del cliente.";

      if (!qrScanState.canvas) {
        qrScanState.canvas = document.createElement("canvas");
        qrScanState.ctx = qrScanState.canvas.getContext("2d", { willReadFrequently: true });
      }

      function tick() {
        if (!qrScanState.active) return;
        if (vid.readyState >= 2 && vid.videoWidth > 0) {
          if (nativeDetector) {
            nativeDetector.detect(vid).then(function (codes) {
              if (!qrScanState.active) return;
              if (codes && codes.length && codes[0].rawValue && handleScannedQrText(codes[0].rawValue)) return;
              qrScanState.rafId = requestAnimationFrame(tick);
            }).catch(function () {
              if (qrScanState.active) qrScanState.rafId = requestAnimationFrame(tick);
            });
            return;
          } else if (typeof window.jsQR === "function") {
            qrScanState.canvas.width = vid.videoWidth;
            qrScanState.canvas.height = vid.videoHeight;
            qrScanState.ctx.drawImage(vid, 0, 0, vid.videoWidth, vid.videoHeight);
            var imgData = qrScanState.ctx.getImageData(0, 0, vid.videoWidth, vid.videoHeight);
            var found = window.jsQR(imgData.data, imgData.width, imgData.height, { inversionAttempts: "dontInvert" });
            if (found && found.data && handleScannedQrText(found.data)) return;
          }
        }
        qrScanState.rafId = requestAnimationFrame(tick);
      }
      qrScanState.rafId = requestAnimationFrame(tick);
    }).catch(function (err) {
      stopQrScanner();
      toast(err && err.name === "NotAllowedError"
        ? "Permiso de cámara denegado. Habilita la cámara para avicoladilochec.com en tu navegador."
        : (err && err.message) || "No se pudo abrir la cámara.");
    });
  }

  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape") {
      if ($("#invModal") && !$("#invModal").hidden) $("#invModal").hidden = true;
      if ($("#legalModal") && !$("#legalModal").hidden) $("#legalModal").hidden = true;
      if ($("#qrScanModal") && !$("#qrScanModal").hidden) stopQrScanner();
    }
  });

  /* ---------- PANEL ADMIN / KPIs / GRÁFICOS ---------- */
  function renderClientDetail(code) {
    if (!code) { $("#cdet").innerHTML = ""; return; }
    state.selectedClientCode = code;
    api("api/admin.php?action=client&code=" + encodeURIComponent(code)).then(function (data) {
      var c = data.client;
      var canDeliver = hasPerm("premios.entregar");
      var stHtml = "";
      if (c.pendingRedemption) {
        stHtml = "<p>Premio elegido: <b>" + esc(c.pendingRedemption.reward_title) + "</b> (" + esc(c.pendingRedemption.voucher_code) + ")</p>" +
          (canDeliver ? '<button type="button" class="btn red" data-act="retire" data-v="' + esc(c.pendingRedemption.id) + '">Marcar premio retirado</button>' : "");
      } else if (c.points >= state.pointsPerCard) {
        stHtml = "<p>Tarjeta completa. Esperando que el cliente elija su premio.</p>";
      }

      var canEditClient = hasPerm("clientes.editar");
      var canReverse = hasPerm("compras.anular");
      var editClientHtml = canEditClient
        ? '<div class="row" style="margin-top:12px">' +
          '<button type="button" class="btn sm" data-act="client-reset-pass" data-v="' + esc(c.userId || "") + '">🔑 Restablecer contraseña del cliente</button>' +
          "</div>" +
          '<details style="margin-top:14px"><summary>✏️ Editar datos básicos del cliente (Nombre, Cédula/RUC, Celular, Correo)</summary>' +
          '<form data-form="client_update" style="margin-top:12px">' +
          '<input type="hidden" id="ecUid" value="' + esc(c.userId || "") + '">' +
          '<div class="grid2" style="gap:12px">' +
          '<div><label for="ecName">Nombre completo</label><input id="ecName" value="' + esc(c.fullName) + '" required></div>' +
          '<div><label for="ecTax">Cédula o RUC (facturas SRI)</label><input id="ecTax" inputmode="numeric" maxlength="13" value="' + esc(c.taxId || "") + '" placeholder="Ej. 0912345678"></div>' +
          '<div><label for="ecPhone">Celular</label><input id="ecPhone" type="tel" value="' + esc(c.phone || "") + '"></div>' +
          '<div><label for="ecEmail">Correo</label><input id="ecEmail" type="email" value="' + esc(c.email) + '" required></div>' +
          "</div>" +
          '<div class="row"><button class="btn sm red" type="submit">Guardar datos del cliente</button></div>' +
          "</form></details>"
        : "";

      var headCols = canReverse
        ? "<tr><th>Fecha</th><th>Sucursal</th><th>Producto</th><th>Total</th><th>Puntos</th><th>Acción</th></tr>"
        : "<tr><th>Fecha</th><th>Sucursal</th><th>Producto</th><th>Total</th><th>Puntos</th></tr>";

      $("#cdet").innerHTML =
        '<div class="card" style="margin-top:20px"><h3>' + esc(c.fullName) + " · " + esc(c.accountCode) + "</h3>" +
        "<p>📞 " + esc(c.phone || "-") + " · ✉️ " + esc(c.email) + " · 🪪 Cédula/RUC: <b>" + esc(c.taxId || "Sin registrar") + "</b></p>" +
        "<p>Gastado: <b>" + money(c.totalSpentCents) + "</b> · Puntos: <b>" + c.points + "/10</b> · Premios retirados: <b>" + c.deliveredRedemptions.length + "</b></p>" +
        stHtml +
        editClientHtml +
        '<h3 style="margin-top:18px">Compras</h3><div class="wrap"><table><thead>' + headCols + "</thead><tbody>" +
        (data.purchases.length
          ? data.purchases.map(function (p) {
              var isVoid = String(p.note || "").indexOf("[ANULADA]") === 0;
              var ptsHtml = isVoid
                ? '<span class="badge err">' + esc(p.note) + "</span>"
                : '<span class="pts' + (Number(p.points_awarded) ? "" : " no") + '">' + (Number(p.points_awarded) ? "+" + p.points_awarded + " punto" : esc(p.note)) + "</span>";
              var cells = [fmtDate(p.created_at), esc(p.branch_name), formatProdCell(p), money(p.amount_cents), ptsHtml];
              if (canReverse) {
                var actCell = (p.source === "MANUAL" && !isVoid)
                  ? '<button type="button" class="btn sm ghost" data-act="reverse-purchase" data-v="' + esc(p.id) + '" title="Anulación auditada de compra manual">↩️ Anular</button>'
                  : (p.source === "XML_SRI" ? '<span class="badge mute">XML SRI</span>' : "");
                cells.push(actCell);
              }
              return trClick(cells, p.id);
            }).join("")
          : tr(canReverse ? ["Sin compras", "", "", "", "", ""] : ["Sin compras", "", "", "", ""])) +
        "</tbody></table></div></div>";
    }).catch(function () { $("#cdet").innerHTML = ""; });
  }

  function renderCajaTodayBar() {
    var bar = $("#cajaTodayBar");
    if (!bar || !state.adminData || !Array.isArray(state.adminData.todayBranchSummary)) return;
    var curId = Number(($("#curB") && $("#curB").value) || 0);
    var row = state.adminData.todayBranchSummary.filter(function (x) { return Number(x.branchId) === curId; })[0] || state.adminData.todayBranchSummary[0];
    if (!row) { bar.hidden = true; return; }
    bar.hidden = false;
    bar.innerHTML =
      "<span>🧾 Turno de hoy en <b>" + esc(row.branchName) + "</b>:</span>" +
      '<span><span class="badge ok">' + esc(row.orderCount) + ' ventas</span> <span class="badge warn">' + esc(money(row.totalAmountCents)) + '</span> <span class="badge mute">+' + esc(row.totalPointsAwarded) + " sellos</span></span>";
  }

  function lookupCajaClient(code) {
    var box = $("#cfound");
    if (!box) return;
    if (!code) { box.innerHTML = ""; return; }
    api("api/admin.php?action=client&code=" + encodeURIComponent(code)).then(function (d) {
      var c = d.client;
      var html = "Cliente: <b>" + esc(c.fullName) + "</b> · <b>" + esc(c.points) + "/10 sellos</b>";
      if (c.pendingRedemption) {
        var deliverBtn = hasPerm("premios.entregar")
          ? ' <button type="button" class="btn sm red" data-act="retire" data-v="' + esc(c.pendingRedemption.id) + '" style="margin-left:8px">🎁 Entregar premio ahora</button>'
          : "";
        html += '<div class="caja-alert-box ready">🎁 <b>¡Premio listo para retirar!</b> ' + esc(c.pendingRedemption.reward_title) + " (<code>" + esc(c.pendingRedemption.voucher_code) + "</code>)" + deliverBtn + "</div>";
      } else if (Number(c.points) >= state.pointsPerCard) {
        html += '<div class="caja-alert-box">⭐ <b>¡Tarjeta completa (10/10)!</b> El cliente ya puede elegir su premio gratis desde su celular.</div>';
      }
      box.innerHTML = html;
    }).catch(function () {
      box.textContent = "No encontramos ese código";
    });
  }

  function renderAdminClientsTable() {
    if (!state.adminData || !$("#ctb")) return;
    var all = Array.isArray(state.adminData.clients) ? state.adminData.clients : [];
    var mode = ($("#clientFilter") && $("#clientFilter").value) || "all";
    var nowMs = Date.now();

    var list = all.filter(function (c) {
      var pts = Number(c.points || 0);
      if (mode === "near") return pts >= 8 && pts < state.pointsPerCard && !c.pendingRewardTitle;
      if (mode === "ready") return !!c.pendingRewardTitle || pts >= state.pointsPerCard;
      if (mode === "inactive") {
        var refDate = c.lastPurchaseAt || c.registeredAt;
        if (!refDate) return true;
        var s = String(refDate);
        var ts = new Date(s.indexOf("T") === -1 && s.indexOf(" ") > -1 ? s.replace(" ", "T") + "Z" : s).getTime();
        return !isNaN(ts) && (nowMs - ts) > 30 * 86400000;
      }
      return true;
    });

    state.filteredClientsView = list;

    $("#ctb").innerHTML = list.length
      ? list.map(function (c) {
          var pts = Number(c.points || 0);
          var phoneDigits = String(c.phone || "").replace(/\D+/g, "");
          if (phoneDigits.length === 10 && phoneDigits.charAt(0) === "0") phoneDigits = "593" + phoneDigits.slice(1);
          else if (phoneDigits.length === 9 && phoneDigits.charAt(0) === "9") phoneDigits = "593" + phoneDigits;
          var firstName = String(c.fullName || "").split(" ")[0] || "cliente";
          var waText = c.pendingRewardTitle || pts >= state.pointsPerCard
            ? "¡Hola " + firstName + "! 🎉 Ya completaste tu Tarjeta Diloch en Avícola Diloch. ¡Te esperamos para retirar tu premio gratis!"
            : pts >= 8
              ? "¡Hola " + firstName + "! 🍗 Solo te faltan " + (state.pointsPerCard - pts) + " sello(s) para completar tu Tarjeta Diloch y llevarte tu premio gratis."
              : "¡Hola " + firstName + "! 🍗 Te saludamos de Avícola Diloch. Mira nuestras promociones vigentes en https://avicoladilochec.com";
          var waLink = phoneDigits.length >= 10
            ? ' <a class="btn sm wa-btn" href="https://wa.me/' + esc(phoneDigits) + "?text=" + encodeURIComponent(waText) + '" target="_blank" rel="noopener noreferrer" title="Escribir por WhatsApp">💬</a>'
            : "";
          return tr([
            esc(c.accountCode), esc(c.fullName), esc(c.phone), esc(c.email),
            esc(c.purchaseCount), money(c.totalSpentCents),
            esc(c.points) + "/10" + (c.pendingRewardTitle ? " 🎁" : ""),
            '<div class="staff-actions"><button type="button" class="btn sm" data-act="view" data-v="' + esc(c.accountCode) + '">Ver</button>' + waLink + "</div>"
          ]);
        }).join("")
      : tr(["Sin clientes para este filtro", "", "", "", "", "", "", ""]);
  }

  function overviewFilterQuery() {
    var q = ($("#qs") && $("#qs").value) || "";
    var period = ($("#ovPeriod") && $("#ovPeriod").value) || "all";
    var from = ($("#ovFrom") && $("#ovFrom").value) || "";
    var to = ($("#ovTo") && $("#ovTo").value) || "";
    var br = ($("#ovBranch") && $("#ovBranch").value) || "ALL";
    var parts = [];
    if (q) parts.push("q=" + encodeURIComponent(q));
    if (period) parts.push("period=" + encodeURIComponent(period));
    if (period === "custom" && from) parts.push("dateFrom=" + encodeURIComponent(from));
    if (period === "custom" && to) parts.push("dateTo=" + encodeURIComponent(to));
    if (br && br !== "ALL") parts.push("branchId=" + encodeURIComponent(br));
    return parts.length ? ("&" + parts.join("&")) : "";
  }

  function renderAdminPanel(activeTab) {
    $("#navResumen").style.display = hasPerm("resumen.ver") ? "flex" : "none";
    $("#navCaja").style.display = hasPerm("caja.operar") ? "flex" : "none";
    $("#navClientes").style.display = hasPerm("clientes.ver") ? "flex" : "none";
    $("#navPremios").style.display = (hasPerm("premios.entregar") || hasPerm("premios.configurar")) ? "flex" : "none";
    if ($("#navSitio")) $("#navSitio").style.display = hasPerm("sitio.gestionar") ? "flex" : "none";
    $("#navContabilidad").style.display = hasPerm("contabilidad.ver") ? "flex" : "none";
    $("#navRoles").style.display = (hasPerm("roles.gestionar") || hasPerm("usuarios.gestionar")) ? "flex" : "none";
    $("#navAuditoria").style.display = hasPerm("auditoria.ver") ? "flex" : "none";
    $("#optsForm").style.display = hasPerm("premios.configurar") ? "block" : "none";
    $("#reconcileRow").style.display = hasPerm("reconciliar.ejecutar") ? "flex" : "none";

    if (activeTab === "sitio" && hasPerm("sitio.gestionar")) {
      loadSiteManager();
    }
    if (activeTab === "contabilidad" && hasPerm("contabilidad.ver")) {
      loadAccounting();
    }
    if (activeTab === "roles" && (hasPerm("roles.gestionar") || hasPerm("usuarios.gestionar"))) {
      loadRolesAndSecurity();
    }
    if (activeTab === "auditoria" && hasPerm("auditoria.ver")) {
      loadAudit();
    }

    if (!hasPerm("resumen.ver") && !hasPerm("clientes.ver")) return Promise.resolve();

    return api("api/admin.php?action=overview" + overviewFilterQuery()).then(function (d) {
      state.adminData = d;
      if ($("#adminErr")) {
        if (Array.isArray(d.schemaWarnings) && d.schemaWarnings.length > 0) {
          $("#adminErr").innerHTML = "⚠️ Base de datos incompleta en el servidor (" + esc(d.schemaWarnings.join(" ")) + "). Ejecuta <code>database/upgrade_hostinger.sql</code> en phpMyAdmin.";
          $("#adminErr").classList.add("on");
        } else {
          $("#adminErr").textContent = "";
          $("#adminErr").classList.remove("on");
        }
      }
      if ($("#curIpBadge")) {
        $("#curIpBadge").innerHTML = d.detectedBranch
          ? "📍 Detectado en: <b>" + esc(d.detectedBranch.name) + "</b><br>IP: <code>" + esc(d.currentIp || "-") + "</code>"
          : "🏠 <b>Fuera de local</b> (IP externa)<br>IP: <code>" + esc(d.currentIp || "-") + "</code>";
      }
      if (Array.isArray(d.branches) && d.branches.length > 0) state.branches = d.branches;
      if (Array.isArray(d.products) && d.products.length > 0) state.products = d.products;
      if ($("#curB").options.length === 0 || ($("#ovBranch") && $("#ovBranch").options.length <= 1)) renderBranchesAndProducts();
      renderCajaTodayBar();

      $("#kpis").innerHTML = [
        ["Ventas totales", money(d.kpis.totalSalesCents), d.kpis.totalPurchases + " compras"],
        ["Ticket promedio", money(d.kpis.avgTicketCents), "Promedio por venta"],
        ["Producto más vendido", d.kpis.topProductName, d.kpis.topProductUnits + " unidades"],
        ["Clientes activos", d.kpis.totalClients, d.kpis.totalPointsIssued + " pts emitidos"],
        ["Premios entregados", d.kpis.deliveredRewards, d.kpis.pendingRewards + " por retirar"]
      ].map(function (k) {
        return '<div class="card kpi"><b>' + esc(k[1]) + "</b>" + esc(k[0]) + "<small>" + esc(k[2]) + "</small></div>";
      }).join("");

      renderBarChart("chartBarBranch", d.branchStats, "totalAmountCents", "branchName");
      renderPieChart("chartPieProducts", d.productStats);
      renderBarChart("chartBarDaily", (d.dailySales || []).map(function (x) {
        return { label: fmtDate(x.saleDate), totalAmountCents: x.totalAmountCents };
      }), "totalAmountCents", "label");

      $("#brt").innerHTML = d.branchStats.map(function (b) {
        return tr([esc(b.branchName), esc(b.purchaseCount), money(b.totalAmountCents), esc(b.totalPointsAwarded)]);
      }).join("");

      $("#recent").innerHTML = d.recentPurchases.length
        ? d.recentPurchases.map(function (p) {
            return trClick([
              fmtDate(p.created_at),
              esc(p.customer_name) + " (" + esc(p.account_code) + ")",
              formatProdCell(p),
              esc(p.branch_name),
              money(p.amount_cents),
              '<span class="pts' + (Number(p.points_awarded) ? "" : " no") + '">' + (Number(p.points_awarded) ? "+" + p.points_awarded + " punto" : esc(p.note)) + "</span>"
            ], p.id);
          }).join("")
        : tr(["Sin compras aún", "", "", "", "", ""]);

      renderAdminClientsTable();

      var canDeliver = hasPerm("premios.entregar");
      $("#pend").innerHTML = d.pendingRedemptions.length
        ? d.pendingRedemptions.map(function (r) {
            var btn = canDeliver ? '<button type="button" class="btn sm red" data-act="retire" data-v="' + esc(r.id) + '">Marcar retirado</button>' : "";
            return tr([esc(r.customer_name) + " (" + esc(r.account_code) + ")", esc(r.reward_title) + " (" + esc(r.voucher_code) + ")", btn]);
          }).join("")
        : tr(["Sin premios pendientes", "", ""]);

      $("#deliv").innerHTML = d.deliveredRedemptions.length
        ? d.deliveredRedemptions.map(function (r) {
            return tr([fmtDate(r.delivered_at), esc(r.customer_name), esc(r.branch_name || "-"), esc(r.reward_title)]);
          }).join("")
        : tr(["Aún no hay premios entregados", "", "", ""]);

      $("#optIn").value = d.rewardOptions.map(function (o) { return o.title; }).join(", ");
      if (state.selectedClientCode) renderClientDetail(state.selectedClientCode);
    }).catch(function (err) {
      if (err.status === 401) { state.user = null; location.hash = "ingresar"; return; }
      if ($("#adminErr")) {
        $("#adminErr").textContent = "Error al cargar el resumen: " + (err.message || "Verifica la base de datos en Hostinger (database/upgrade_hostinger.sql).");
        $("#adminErr").classList.add("on");
      }
      toast(err.message || "Error al cargar el panel");
    });
  }

  /* ---------- CONTABILIDAD ---------- */
  function loadAccounting() {
    if (!$("#accMonth").value) $("#accMonth").value = currentMonthStr();
    if (!$("#jeDate").value) $("#jeDate").value = todayStr();
    if (!$("#ccDate").value) $("#ccDate").value = todayStr();

    var month = $("#accMonth").value;
    var br = $("#accBranch").value || "ALL";
    var canWrite = hasPerm("contabilidad.registrar");
    $("#accNewBtn").style.display = canWrite ? "inline-block" : "none";
    $("#cashCloseForm").style.display = canWrite ? "block" : "none";

    api("api/accounting.php?action=summary&month=" + encodeURIComponent(month) + "&branchId=" + encodeURIComponent(br))
      .then(function (d) {
        state.accountingData = d;
        var cb = d.cashBox;
        var is = d.incomeStatement;
        var bs = d.balanceSheet;

        $("#accKpis").innerHTML = [
          ["Ingresos del mes", money(is.incomeCents), "Ventas + otros ingresos"],
          ["Egresos / Costos", money(is.expenseCents), "Compras y gastos operativos"],
          ["Utilidad neta del mes", money(is.netProfitCents), is.netProfitCents >= 0 ? "Resultado positivo" : "Déficit del período"],
          ["Saldo neto cuadro caja", money(cb.netCashCents), "Flujo neto en efectivo"]
        ].map(function (k) {
          return '<div class="card kpi"><b>' + esc(k[1]) + "</b>" + esc(k[0]) + "<small>" + esc(k[2]) + "</small></div>";
        }).join("");

        $("#closuresTb").innerHTML = cb.closures.length
          ? cb.closures.map(function (c) {
              return tr([c.closure_date, esc(c.branch_name), money(c.expected_balance_cents), money(c.counted_balance_cents), money(c.difference_cents)]);
            }).join("")
          : tr(["Sin cierres registrados este mes", "", "", "", ""]);

        $("#journalTb").innerHTML = d.journalEntries.length
          ? d.journalEntries.map(function (j) {
              var linesHtml = (j.lines || []).map(function (l) {
                return (l.debit_cents > 0 ? "Debe " : "Haber ") + esc(l.account_code + " " + l.account_name) + ": " + money(l.debit_cents || l.credit_cents);
              }).join("<br>");
              var kindBadge = j.entry_kind === "INCOME" ? '<span class="badge ok">INGRESO</span>'
                : j.entry_kind === "EXPENSE" ? '<span class="badge warn">EGRESO</span>'
                : '<span class="badge mute">AJUSTE</span>';
              var stBadge = j.status === "POSTED" ? '<span class="badge ok">CONTABILIZADO</span>' : '<span class="badge err">ANULADO</span>';
              var btnVoid = (canWrite && j.status === "POSTED")
                ? '<button type="button" class="btn sm ghost" data-act="void-entry" data-v="' + esc(j.id) + '">Anular</button>'
                : "";
              return tr([j.entry_date, kindBadge, esc(j.branch_name || "General"), esc(j.reference || "-"), esc(j.description), linesHtml, money(j.amount_cents), stBadge, btnVoid]);
            }).join("")
          : tr(["Sin asientos contables en este mes", "", "", "", "", "", "", "", ""]);

        var assetRows = bs.assets.map(function (a) { return tr([esc(a.code + " · " + a.name), money(a.balanceCents)]); }).join("");
        var liabRows = bs.liabilities.map(function (a) { return tr([esc(a.code + " · " + a.name), money(a.balanceCents)]); }).join("");
        var eqRows = bs.equity.map(function (a) { return tr([esc(a.code + " · " + a.name), money(a.balanceCents)]); }).join("");

        $("#balanceWrap").innerHTML =
          '<div class="card"><h3>Activos (Al cierre de ' + esc(d.month) + ')</h3><table><thead><tr><th>Cuenta</th><th>Saldo</th></tr></thead><tbody>' +
          assetRows + tr(["<b>TOTAL ACTIVOS</b>", "<b>" + money(bs.totalAssetsCents) + "</b>"]) + "</tbody></table></div>" +
          '<div class="card"><h3>Pasivos + Patrimonio</h3><table><thead><tr><th>Cuenta</th><th>Saldo</th></tr></thead><tbody>' +
          liabRows + eqRows +
          tr(["Resultado acumulado del período", money(bs.retainedEarningsCents)]) +
          tr(["<b>TOTAL PASIVO + PATRIMONIO</b>", "<b>" + money(bs.totalLiabilitiesCents + bs.totalEquityCents) + "</b>"]) +
          "</tbody></table></div>";

        if (Array.isArray(d.accounts)) {
          var accOpts = d.accounts.map(function (a) {
            return '<option value="' + esc(a.code) + '">' + esc(a.code + " - " + a.name) + "</option>";
          }).join("");
          var prevD = $("#jeDebit").value;
          var prevC = $("#jeCredit").value;
          $("#jeDebit").innerHTML = accOpts;
          $("#jeCredit").innerHTML = accOpts;
          if (prevD) $("#jeDebit").value = prevD;
          if (prevC) $("#jeCredit").value = prevC;
          if (!prevD || !prevC) syncAccountingDefaults();
        }
      }).catch(function () {});
  }

  function syncAccountingDefaults() {
    var k = $("#jeKind") ? $("#jeKind").value : "EXPENSE";
    if (!$("#jeDebit") || !$("#jeCredit")) return;
    if (k === "INCOME") {
      $("#jeDebit").value = "101";
      $("#jeCredit").value = "402";
    } else if (k === "EXPENSE") {
      $("#jeDebit").value = "502";
      $("#jeCredit").value = "101";
    }
  }

  /* ---------- SITIO WEB, PROMOCIONES, BANNER, HORARIOS Y PRECIOS ---------- */
  function updatePromoPreview(url) {
    var box = $("#prPreview");
    var img = $("#prPreviewImg");
    var badge = $("#prPreviewBadge");
    if (!box || !img) return;
    if (url) {
      img.src = url;
      if (badge && $("#prBadge")) badge.textContent = $("#prBadge").value.trim() || "¡OFERTA!";
      box.hidden = false;
    } else {
      img.src = "";
      box.hidden = true;
    }
  }

  function resetPromoForm() {
    if (!$("#promoForm")) return;
    $("#promoForm").reset();
    $("#prId").value = "0";
    $("#prImageUrl").value = "";
    $("#prBadge").value = "¡OFERTA!";
    $("#prActive").checked = true;
    $("#promoFormTitle").textContent = "Agregar nueva promoción";
    $("#promoSaveBtn").textContent = "Guardar promoción";
    if ($("#promoCancelBtn")) $("#promoCancelBtn").hidden = true;
    updatePromoPreview("");
  }

  function resetProductForm() {
    if (!$("#prodForm")) return;
    $("#prodForm").reset();
    $("#pdId").value = "0";
    $("#pdSku").disabled = false;
    $("#pdActive").checked = true;
    $("#prodFormTitle").textContent = "Agregar producto (uso interno)";
    if ($("#prodCancelBtn")) $("#prodCancelBtn").hidden = true;
  }

  function loadSiteManager() {
    api("api/admin.php?action=site_config").then(function (d) {
      state.siteAdminData = d;
      if ($("#sitioSchemaWarn")) {
        if (d.schemaMissing) {
          $("#sitioSchemaWarn").innerHTML = "⚠️ Falta ejecutar la migración <code>database/003_admin_cms_promos.sql</code> en phpMyAdmin para guardar el banner, WhatsApp y promociones.";
          $("#sitioSchemaWarn").classList.add("on");
        } else {
          $("#sitioSchemaWarn").textContent = "";
          $("#sitioSchemaWarn").classList.remove("on");
        }
      }

      // 1) Banner y WhatsApp
      var s = d.siteSettings || DEFAULT_SITE_SETTINGS;
      if ($("#setBannerOn")) $("#setBannerOn").checked = String(s.promo_banner_enabled) === "1";
      if ($("#setBannerText")) $("#setBannerText").value = s.promo_banner_text || "";
      if ($("#setWaNumber")) $("#setWaNumber").value = s.whatsapp_number || "";
      if ($("#setWaMsg")) $("#setWaMsg").value = s.whatsapp_message || "Holaa, quiero comprar en la sucursal...";
      if ($("#setSupportEmail")) $("#setSupportEmail").value = s.support_email || "soporte@avicoladiloch.com";

      // 2) Promociones guardadas
      var promos = Array.isArray(d.promotions) ? d.promotions : [];
      if ($("#adminPromosList")) {
        $("#adminPromosList").innerHTML = promos.length
          ? promos.map(function (p) {
              var thumb = p.image_url
                ? '<img src="' + esc(p.image_url) + '" alt="' + esc(p.title) + '">'
                : "🍗";
              var stBadge = Number(p.is_active) === 1
                ? '<span class="badge ok">Activa</span>'
                : '<span class="badge mute">Oculta</span>';
              var priceLine = Number(p.price_cents || 0) > 0
                ? "<b>" + money(p.price_cents) + "</b>" + (Number(p.original_price_cents || 0) > 0 ? " <small style='text-decoration:line-through'>" + money(p.original_price_cents) + "</small>" : "")
                : "<small>Sin precio</small>";
              return '<div class="admin-promo-item">' +
                '<div class="admin-promo-thumb">' + thumb + "</div>" +
                '<div>' +
                '<div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap"><b>' + esc(p.title) + "</b> " + stBadge + "</div>" +
                '<div class="small" style="margin:4px 0">' + priceLine + (p.badge_text ? ' · <span class="badge warn">' + esc(p.badge_text) + "</span>" : "") + "</div>" +
                (p.description ? '<div class="small" style="margin:2px 0 8px">' + esc(p.description) + "</div>" : "") +
                '<div class="staff-actions">' +
                '<button type="button" class="btn sm" data-act="promo-edit" data-v="' + esc(p.id) + '">✏️ Editar</button>' +
                '<button type="button" class="btn sm ghost" data-act="promo-delete" data-v="' + esc(p.id) + '">🗑️ Eliminar</button>' +
                "</div></div></div>";
            }).join("")
          : '<p class="small">Aún no hay promociones creadas. Usa el formulario de la izquierda para subir la primera.</p>';
      }

      // 3) Edición completa de sucursales (Nombre, Dirección, Horario, Maps y Estado)
      var branches = Array.isArray(d.branches) ? d.branches : [];
      if ($("#branchSchedulesWrap")) {
        $("#branchSchedulesWrap").innerHTML = branches.map(function (b) {
          var isAct = Number(b.is_active) === 1;
          return '<form class="card" data-form="branch_schedule" data-bid="' + esc(b.id) + '">' +
            '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap"><h3>📍 ' + esc(b.name) + "</h3>" +
            (isAct ? '<span class="badge ok">Activa</span>' : '<span class="badge mute">Oculta</span>') + "</div>" +
            '<label>Nombre del local</label>' +
            '<input name="name" value="' + esc(b.name || "") + '" maxlength="100" required>' +
            '<label>Dirección</label>' +
            '<input name="address" value="' + esc(b.address || "") + '" maxlength="200" required>' +
            '<label>Horario de atención</label>' +
            '<input name="schedule" value="' + esc(b.schedule || "") + '" maxlength="120" required>' +
            '<label>Enlace Google Maps</label>' +
            '<input name="mapsUrl" type="url" value="' + esc(b.maps_url || "") + '" maxlength="255" placeholder="https://maps.app.goo.gl/...">' +
            '<label class="check-inline" style="margin-top:10px"><input type="checkbox" name="isActive"' + (isAct ? " checked" : "") + "> Sucursal visible en la web</label>" +
            '<div class="row"><button type="submit" class="btn sm red">Guardar cambios</button></div>' +
            "</form>";
        }).join("");
      }

      // 4) Precios internos
      var prods = Array.isArray(d.products) ? d.products : [];
      if ($("#adminProductsTb")) {
        $("#adminProductsTb").innerHTML = prods.length
          ? prods.map(function (pr) {
              var stB = Number(pr.is_active) === 1 ? '<span class="badge ok">Activo</span>' : '<span class="badge mute">Inactivo</span>';
              return tr([
                "<code>" + esc(pr.sku) + "</code>",
                esc(pr.name),
                "<b>" + money(pr.unit_price_cents) + "</b>",
                stB,
                '<button type="button" class="btn sm" data-act="prod-edit" data-v="' + esc(pr.id) + '">✏️ Editar</button>'
              ]);
            }).join("")
          : tr(["Sin productos registrados", "", "", "", ""]);
      }

      // 5) Preguntas Frecuentes (FAQ)
      var faqs = Array.isArray(d.faqs) ? d.faqs : [];
      if ($("#adminFaqsList")) {
        $("#adminFaqsList").innerHTML = faqs.length
          ? faqs.map(function (fq) {
              var fSt = Number(fq.is_active) === 1 ? '<span class="badge ok">Visible</span>' : '<span class="badge mute">Oculta</span>';
              return '<div class="faq-admin-item">' +
                '<div style="display:flex;justify-content:space-between;gap:8px;align-items:center"><b>' + esc(fq.question) + "</b>" + fSt + "</div>" +
                '<p class="small" style="margin:6px 0 10px">' + esc(fq.answer) + "</p>" +
                '<div class="staff-actions">' +
                '<button type="button" class="btn sm" data-act="faq-edit" data-v="' + esc(fq.id) + '">✏️ Editar</button>' +
                '<button type="button" class="btn sm ghost" data-act="faq-delete" data-v="' + esc(fq.id) + '">🗑️ Eliminar</button>' +
                "</div></div>";
            }).join("")
          : '<p class="small">Sin preguntas frecuentes configuradas aún.</p>';
      }
    }).catch(function (err) {
      toast(err.message || "No se pudo cargar la configuración del sitio.");
    });
  }

  /* ---------- ROLES, USUARIOS E IPs ---------- */
  function resetRoleForm() {
    state.editingRoleCode = null;
    if ($("#rlCode")) { $("#rlCode").value = ""; $("#rlCode").disabled = false; }
    if ($("#rlName")) $("#rlName").value = "";
    if ($("#rlDesc")) $("#rlDesc").value = "";
    $$('input[name="rperm"]').forEach(function (c) { c.checked = false; });
    var h = document.querySelector('form[data-form="create_role"] h3');
    var btn = document.querySelector('form[data-form="create_role"] button[type="submit"]');
    if (h) h.textContent = "Crear rol personalizado";
    if (btn) btn.textContent = "Crear rol";
  }

  function loadRolesAndSecurity() {
    $("#permCheckboxes").innerHTML = PERMISSION_CATALOG.map(function (p) {
      return '<label><input type="checkbox" name="rperm" value="' + esc(p[0]) + '"> ' + esc(p[1]) + "</label>";
    }).join("");
    resetRoleForm();

    api("api/admin.php?action=roles").then(function (d) {
      state.rolesData = d;
      $("#rolesTb").innerHTML = d.roles.map(function (r) {
        var acts = "";
        if (r.code !== "ADMIN" && r.code !== "CUSTOMER") {
          acts += '<button type="button" class="btn sm" data-act="role-edit" data-v="' + esc(r.code) + '">✏️ Editar</button> ';
        }
        if (!Number(r.is_system)) {
          acts += '<button type="button" class="btn sm ghost" data-act="role-delete" data-v="' + esc(r.code) + '">🗑️</button>';
        }
        if (!acts) acts = '<span class="badge mute">Sistema</span>';
        return tr([
          "<code>" + esc(r.code) + "</code>",
          esc(r.name),
          esc(r.description || "-"),
          (r.permissions || []).map(function (p) { return '<span class="badge mute" style="margin:2px">' + esc(p) + "</span>"; }).join(" "),
          '<div class="staff-actions">' + acts + "</div>"
        ]);
      }).join("");

      var roleOptionsHtml = d.roles
        .filter(function (r) { return r.code !== "CUSTOMER"; })
        .map(function (r) { return '<option value="' + esc(r.code) + '">' + esc(r.name + " (" + r.code + ")") + "</option>"; })
        .join("");
      $("#stRole").innerHTML = roleOptionsHtml;

      var allBranches = d.branches || [];
      $("#staffTb").innerHTML = d.staff.map(function (s) {
        var isSelf = state.user && Number(state.user.id) === Number(s.id);
        var isActive = Number(s.is_active) === 1;
        var selectRole = '<select data-staff-role-edit="' + esc(s.id) + '" style="padding:.35em;font-size:.86rem"' + (isSelf ? " disabled" : "") + ">" +
          d.roles.filter(function (r) { return r.code !== "CUSTOMER"; }).map(function (r) {
            return '<option value="' + esc(r.code) + '"' + (r.code === s.role ? " selected" : "") + ">" + esc(r.code) + "</option>";
          }).join("") + "</select>";
        var selectBranch = '<select data-staff-branch-edit="' + esc(s.id) + '" style="padding:.35em;font-size:.86rem">' +
          '<option value="">Todas / Corporativo</option>' +
          allBranches.map(function (b) {
            return '<option value="' + esc(b.id) + '"' + (Number(s.branch_id) === Number(b.id) ? " selected" : "") + ">" + esc(b.name) + "</option>";
          }).join("") + "</select>";
        var statusBadge = isActive ? '<span class="badge ok">Activo</span>' : '<span class="badge err">Inactivo</span>';
        var toggleBtn = isSelf ? "" :
          '<button type="button" class="btn sm ' + (isActive ? "ghost" : "green") + '" data-act="staff-toggle" data-v="' + esc(s.id) + '" data-active="' + (isActive ? "0" : "1") + '">' +
          (isActive ? "Desactivar" : "Reactivar") + "</button>";
        return tr([
          "<b>" + esc(s.full_name) + "</b><br><small>" + esc(s.email) + "</small>",
          selectRole,
          selectBranch,
          statusBadge,
          '<div class="staff-actions">' +
          '<button type="button" class="btn sm red" data-act="staff-save" data-v="' + esc(s.id) + '">Guardar</button>' +
          '<button type="button" class="btn sm" data-act="staff-pass" data-v="' + esc(s.id) + '" title="Restablecer contraseña">🔑 Clave</button>' +
          toggleBtn +
          "</div>"
        ]);
      }).join("");

      var myIp = d.currentIp || "-";
      var detB = d.detectedBranch;
      if ($("#myIpInfo")) {
        $("#myIpInfo").innerHTML =
          '<p style="margin:0 0 6px"><b>Tu IP pública detectada en este momento:</b> <code>' + esc(myIp) + '</code> ' +
          (detB
            ? '<span class="badge ok">📍 Coincide con: ' + esc(detB.name) + "</span>"
            : '<span class="badge err">🏠 Fuera de local (no coincide con ninguna sucursal)</span>') +
          "</p>" +
          '<p class="small" style="margin:0">Google Maps solo ubica el edificio físico y no puede leer la IP del router. Para vincular cada sucursal, abre esta pantalla desde la computadora o Wi-Fi de ese local y pulsa <b>📍 Usar mi IP actual aquí</b> en la tarjeta correspondiente.</p>';
      }

      $("#branchIpsWrap").innerHTML = d.branches.map(function (b) {
        return '<form class="card" data-form="branch_ip" data-bid="' + esc(b.id) + '">' +
          "<h3>" + esc(b.name) + "</h3>" +
          '<label>IPs autorizadas (separadas por coma)</label>' +
          '<input name="ips" value="' + esc(b.allowed_ips || "127.0.0.1,::1") + '" required>' +
          '<div class="row">' +
          '<button type="button" class="btn sm" data-act="use_my_ip" data-v="' + esc(b.id) + '" data-ip="' + esc(myIp) + '">📍 Usar mi IP actual aquí</button>' +
          '<button type="submit" class="btn sm red">Guardar IPs</button>' +
          "</div></form>";
      }).join("");
    }).catch(function (err) {
      if ($("#myIpInfo")) {
        $("#myIpInfo").innerHTML = '<p style="margin:0">⚠️ No se pudieron cargar los roles/IPs: ' + esc(err.message || "Ejecuta database/upgrade_hostinger.sql en phpMyAdmin.") + "</p>";
      }
    });
  }

  /* ---------- AUDITORÍA FORENSE ---------- */
  function loadAudit() {
    var u = ($("#audUser") && $("#audUser").value.trim()) || "";
    var cat = ($("#audCat") && $("#audCat").value) || "ALL";
    var susp = $("#audSuspicious") && $("#audSuspicious").checked ? "1" : "0";

    api("api/admin.php?action=audit&user=" + encodeURIComponent(u) + "&category=" + encodeURIComponent(cat) + "&onlySuspicious=" + susp)
      .then(function (d) {
        $("#reconTb").innerHTML = d.runs.length
          ? d.runs.map(function (r) {
              var stB = r.status === "MATCHED" ? '<span class="badge ok">MATCHED</span>' : '<span class="badge err">' + esc(r.status) + "</span>";
              return tr([fmtDateTime(r.created_at), esc(r.executed_by_name), esc(r.total_wallets_checked), esc(r.mismatched_wallets), stB]);
            }).join("")
          : tr(["Sin conciliaciones ejecutadas", "", "", "", ""]);

        $("#auditTb").innerHTML = d.auditLogs.length
          ? d.auditLogs.map(function (l) {
              var ipOk = Number(l.ip_authorized) === 1;
              var ipBadge = ipOk
                ? '<span class="badge ok">✅ IP Local</span>'
                : '<span class="badge err">🚨 IP Externa</span>';
              var catBadge = l.event_category === "SECURITY" ? '<span class="badge err">SEGURIDAD</span>'
                : l.event_category === "TRANSACTION" ? '<span class="badge warn">VENTA/CANJE</span>'
                : l.event_category === "ACCOUNTING" ? '<span class="badge ok">CONTABLE</span>'
                : l.event_category === "CLICK" ? '<span class="badge mute">CLIC UI</span>'
                : '<span class="badge mute">' + esc(l.event_category || l.action) + "</span>";
              return tr([
                fmtDateTime(l.created_at),
                esc(l.actor_email || "sistema") + "<br><small>" + esc(l.actor_role || "-") + "</small>",
                catBadge,
                "<b>" + esc(l.action) + "</b><br><small>" + esc(l.details_text || (l.target_type + ":" + l.target_id)) + "</small>",
                l.branch_name ? esc(l.branch_name) : '<span class="badge mute">🏠 Fuera de local</span>',
                "<code>" + esc(l.ip_address || "-") + "</code><br>" + ipBadge
              ]);
            }).join("")
          : tr(["Sin eventos registrados para ese filtro", "", "", "", "", ""]);
      }).catch(function () {});
  }

  function syncPublicNavs() {
    var homeNav = $("#homeNav");
    var locNav = $("#locNav");
    var panelHref = state.user ? (state.user.role === "CUSTOMER" ? "#panel" : "#admin") : "";
    var panelLabel = state.user ? (state.user.role === "CUSTOMER" ? "🎫 Mi tarjeta" : "📊 Panel Admin") : "";
    if (homeNav) {
      homeNav.innerHTML = state.user
        ? '<a href="#ubicaciones">Ubicaciones</a><a class="cta" href="' + panelHref + '">' + panelLabel + '</a><a href="#salir">Salir</a>'
        : '<a href="#ubicaciones">Ubicaciones</a><a class="cta" href="#ingresar">Ingresar</a>';
    }
    if (locNav) {
      locNav.innerHTML = state.user
        ? '<a href="#inicio">Inicio</a><a class="cta" href="' + panelHref + '">' + panelLabel + '</a><a href="#salir">Salir</a>'
        : '<a href="#inicio">Inicio</a><a class="cta" href="#ingresar">Ingresar</a>';
    }
  }

  function capturePendingCliente() {
    var params = new URLSearchParams(location.search);
    var c = params.get("cliente");
    if (!c && location.hash.indexOf("cliente=") > -1) {
      var m = location.hash.match(/[?&]cliente=([^&#]+)/i);
      if (m) {
        try { c = decodeURIComponent(m[1]); } catch (e) { c = m[1]; }
      }
    }
    if (c) {
      var codeOnly = normalizeCode(c);
      if (codeOnly) {
        var fullCode = "DILOCH-" + codeOnly;
        try { sessionStorage.setItem("diloch_pending_cliente", fullCode); } catch (e) {}
        if (window.history && history.replaceState) {
          var cleanHash = location.hash.split("?")[0] || "#caja";
          history.replaceState(null, "", location.pathname + cleanHash);
        }
        return fullCode;
      }
    }
    try { return sessionStorage.getItem("diloch_pending_cliente") || ""; } catch (e) { return ""; }
  }

  function applyPendingClienteToCaja() {
    var pending = "";
    try { pending = sessionStorage.getItem("diloch_pending_cliente") || ""; } catch (e) {}
    if (!pending) return;
    try { sessionStorage.removeItem("diloch_pending_cliente"); } catch (e) {}
    if ($("#k1")) $("#k1").value = pending;
    if ($("#km1")) $("#km1").value = pending;
    lookupCajaClient(pending);
    toast("QR leído: " + pending);
  }

  function closeMobileNavs() {
    ["panel", "admin"].forEach(function (kind) {
      var side = $("#" + kind + "Side");
      var back = $('[data-mob-close="' + kind + '"].mob-backdrop');
      var btn = $('[data-mob-toggle="' + kind + '"]');
      if (side) side.classList.remove("open");
      if (back) back.hidden = true;
      if (btn) btn.setAttribute("aria-expanded", "false");
    });
  }

  function toggleMobileNav(kind) {
    var side = $("#" + kind + "Side");
    var back = $('[data-mob-close="' + kind + '"].mob-backdrop');
    var btn = $('[data-mob-toggle="' + kind + '"]');
    if (!side) return;
    var open = !side.classList.contains("open");
    closeMobileNavs();
    if (open) {
      side.classList.add("open");
      if (back) back.hidden = false;
      if (btn) btn.setAttribute("aria-expanded", "true");
    }
  }

  function scrollToPromosSoon() {
    var tries = 0;
    function attempt() {
      var el = $("#promosHome");
      if (el && !el.hidden) {
        el.scrollIntoView({ behavior: "smooth", block: "start" });
        return;
      }
      if (tries < 15) {
        tries++;
        setTimeout(attempt, 180);
      }
    }
    setTimeout(attempt, 80);
  }

  /* ---------- ROUTER ---------- */
  function route() {
    closeMobileNavs();
    capturePendingCliente();
    syncPublicNavs();
    var rawHash = (location.hash || "#inicio").slice(1).split("?")[0];
    if (rawHash === "soporte" && state.user && state.user.role === "CUSTOMER") {
      location.hash = "perfil";
      setTimeout(function () { openLegalModal("soporte"); }, 60);
      return;
    }
    var wantsPromosScroll = rawHash === "promociones" || rawHash === "promos" || rawHash === "promosHome";
    var h = wantsPromosScroll ? "inicio" : rawHash;
    if (h === "salir") {
      api("api/auth.php?action=logout", { method: "POST", body: "{}" }).finally(function () {
        state.user = null;
        state.walletData = null;
        state.adminData = null;
        state.qrRenderedFor = null;
        $("#qr").innerHTML = "";
        location.hash = "inicio";
      });
      return;
    }

    var isP = PANES.indexOf(h) > -1;
    var isA = ADM.indexOf(h) > -1;

    if ((isP && (!state.user || state.user.role !== "CUSTOMER")) ||
        (isA && (!state.user || state.user.role === "CUSTOMER"))) {
      if (!state.user) { location.hash = "ingresar"; return; }
      location.hash = state.user.role === "CUSTOMER" ? "panel" : "admin";
      return;
    }

    if (!isP && !isA && PUB.indexOf(h) < 0) h = "inicio";

    $$(".view").forEach(function (v) { v.classList.remove("on"); });
    $("#v-" + (isP ? "panel" : isA ? "admin" : h)).classList.add("on");

    if ($("#demoHint")) $("#demoHint").style.display = state.demoMode ? "block" : "none";

    if (isP) {
      try { sessionStorage.removeItem("diloch_pending_cliente"); } catch (ex) {}
      $$("#v-panel .pane").forEach(function (p) { p.classList.toggle("on", p.id === "p-" + h); });
      $$("#v-panel .side a[data-p], #v-panel .mob-tabs a[data-p]").forEach(function (a) { a.classList.toggle("on", a.dataset.p === h); });
      fillCustomerPanel();
    } else if (isA) {
      $$("#v-admin .pane").forEach(function (p) { p.classList.toggle("on", p.id === "a-" + h); });
      $$("#v-admin .side a[data-a]").forEach(function (a) { a.classList.toggle("on", a.dataset.a === h); });
      renderAdminPanel(h);
      if (h === "caja") applyPendingClienteToCaja();
      renderRegQRs();
    } else if (h === "ingresar" || h === "registro") {
      renderGoogleSignInButtons();
    } else if (h === "completar-cedula") {
      if (!$("#gPendingToken") || !$("#gPendingToken").value) {
        location.hash = "registro";
        return;
      }
    } else if (h === "inicio") {
      renderRegQRs();
      renderSitePublicContent();
      initScrollReveal();
    } else if (h === "restablecer") {
      var tok = "";
      var tm = location.hash.match(/[?&]token=([a-f0-9]+)/i);
      if (tm) tok = tm[1];
      if (!tok) tok = new URLSearchParams(location.search).get("token") || "";
      if ($("#rsToken")) $("#rsToken").value = tok;
      if ($("#rsMsg")) {
        if (!tok) {
          $("#rsMsg").textContent = "Este enlace no contiene un código de recuperación válido. Solicita uno nuevo en 'Olvidé mi contraseña'.";
          $("#rsMsg").className = "msg err on";
        } else {
          $("#rsMsg").textContent = "";
          $("#rsMsg").className = "msg";
        }
      }
    } else if (h === "verificar") {
      var vTok = "";
      var vm = location.hash.match(/[?&]token=([a-f0-9]+)/i);
      if (vm) vTok = vm[1];
      if (!vTok) vTok = new URLSearchParams(location.search).get("token") || "";
      if ($("#verTitle")) $("#verTitle").textContent = "Verificando tu cuenta…";
      if ($("#verText")) $("#verText").textContent = "Confirmando tu correo electrónico para abrir tu Tarjeta Diloch.";
      if ($("#verMsg")) { $("#verMsg").textContent = ""; $("#verMsg").className = "msg"; }
      if ($("#verLoginBtn")) $("#verLoginBtn").style.display = "none";

      if (!vTok) {
        if ($("#verTitle")) $("#verTitle").textContent = "Enlace incompleto";
        if ($("#verMsg")) { $("#verMsg").textContent = "Este enlace no contiene un código válido."; $("#verMsg").className = "msg err on"; }
        if ($("#verLoginBtn")) $("#verLoginBtn").style.display = "inline-block";
      } else {
        api("api/auth.php?action=verify_email", {
          method: "POST",
          body: JSON.stringify({ token: vTok })
        }).then(function (d) {
          state.user = d.user;
          if ($("#verTitle")) $("#verTitle").textContent = "✅ ¡Correo verificado!";
          if ($("#verText")) $("#verText").textContent = "Tu Tarjeta Diloch ya está activa. Abriendo tu tarjeta…";
          if ($("#verMsg")) {
            $("#verMsg").textContent = d.purpose === "MAGIC_LOGIN" ? "Acceso confirmado. ¡Bienvenido de vuelta!" : "¡Cuenta verificada con éxito!";
            $("#verMsg").className = "msg on";
          }
          setTimeout(function () {
            location.hash = d.user && d.user.role === "CUSTOMER" ? "tarjeta" : "admin";
          }, 800);
        }).catch(function (err) {
          if ($("#verTitle")) $("#verTitle").textContent = "Enlace expirado o usado";
          if ($("#verText")) $("#verText").textContent = "Puedes pedir un nuevo botón de acceso desde Ingresar.";
          if ($("#verMsg")) {
            $("#verMsg").textContent = (err && err.message) || "No se pudo verificar el enlace.";
            $("#verMsg").className = "msg err on";
          }
          if ($("#verLoginBtn")) $("#verLoginBtn").style.display = "inline-block";
        });
      }
    }
    if (h === "revisa-correo") {
      if (!state.lastVerifyEmail) {
        try { state.lastVerifyEmail = sessionStorage.getItem("diloch_verify_email") || ""; } catch (e) {}
      }
      if ($("#checkEmailAddr") && state.lastVerifyEmail) {
        $("#checkEmailAddr").textContent = state.lastVerifyEmail;
      }
      startVerificationPolling();
    } else {
      stopVerificationPolling();
    }
    if (h !== "caja" && qrScanState.active) stopQrScanner();
    updateWhatsAppFloatVisibility(isA);
    if (wantsPromosScroll) {
      scrollToPromosSoon();
    } else {
      window.scrollTo(0, 0);
    }
  }

  /* ---------- EVENTOS & TRACKER DE CLICS ---------- */
  document.addEventListener("click", function (e) {
    var mobToggle = e.target.closest("[data-mob-toggle]");
    if (mobToggle) {
      toggleMobileNav(mobToggle.dataset.mobToggle);
      return;
    }
    var mobClose = e.target.closest("[data-mob-close]");
    if (mobClose) {
      closeMobileNavs();
      return;
    }
    var navLink = e.target.closest("#v-admin .side a[data-a], #v-panel .side a[data-p], #v-panel .mob-tabs a[data-p]");
    if (navLink) {
      closeMobileNavs();
      trackClick("tab:" + (navLink.dataset.a || navLink.dataset.p), navLink.textContent.trim());
    }

    var subBtn = e.target.closest("#accTabs button[data-acc]");
    if (subBtn) {
      var targetSub = subBtn.dataset.acc;
      $$("#accTabs button").forEach(function (b) { b.classList.toggle("on", b === subBtn); });
      $$("#a-contabilidad .subpane").forEach(function (p) { p.classList.toggle("on", p.id === "acc-" + targetSub); });
      trackClick("subtab:" + targetSub, subBtn.textContent.trim());
      return;
    }

    var sitioSubBtn = e.target.closest("#sitioTabs button[data-sitio]");
    if (sitioSubBtn) {
      var targetSitio = sitioSubBtn.dataset.sitio;
      $$("#sitioTabs button").forEach(function (b) { b.classList.toggle("on", b === sitioSubBtn); });
      $$("#a-sitio .subpane").forEach(function (p) { p.classList.toggle("on", p.id === "sitio-" + targetSitio); });
      trackClick("subtab:sitio-" + targetSitio, sitioSubBtn.textContent.trim());
      return;
    }

    var pwdToggle = e.target.closest("[data-toggle-pwd]");
    if (pwdToggle) {
      var pInput = $("#" + pwdToggle.dataset.togglePwd);
      if (pInput) {
        var show = pInput.type === "password";
        pInput.type = show ? "text" : "password";
        pwdToggle.innerHTML = show ? EYE_OPEN_SVG : EYE_CLOSED_SVG;
      }
      return;
    }

    var themeBtn = e.target.closest("[data-theme-choice]");
    if (themeBtn) {
      setAppTheme(themeBtn.dataset.themeChoice);
      return;
    }

    var legalTrigger = e.target.closest("[data-legal]");
    if (legalTrigger) {
      e.preventDefault();
      openLegalModal(legalTrigger.dataset.legal);
      return;
    }

    var legalTabBtn = e.target.closest("#legalTabs button[data-legal-tab]");
    if (legalTabBtn) {
      openLegalModal(legalTabBtn.dataset.legalTab);
      return;
    }

    if (e.target.id === "legalClose" || e.target.id === "legalModal") {
      if ($("#legalModal")) $("#legalModal").hidden = true;
      return;
    }

    if (e.target.id === "qrScanClose" || e.target.id === "qrScanModal") {
      stopQrScanner();
      return;
    }

    if (e.target.id === "invClose" || e.target.id === "invModal") {
      if ($("#invModal")) $("#invModal").hidden = true;
      return;
    }

    if (e.target.id === "installClose" || e.target.id === "installModal") {
      if ($("#installModal")) $("#installModal").hidden = true;
      return;
    }

    var b = e.target.closest("[data-act]");
    if (!b) {
      var pRow = e.target.closest("[data-purchase-id]");
      if (pRow) {
        openPurchaseDetail(pRow.dataset.purchaseId);
      }
      return;
    }
    if (state.busy) return;
    var act = b.dataset.act;
    var val = b.dataset.v;
    trackClick("action:" + act, b.textContent.trim());

    if (act === "view") {
      renderClientDetail(val);
    } else if (act === "pick-avatar") {
      if ($("#avatarFile")) $("#avatarFile").click();
    } else if (act === "focus-prof-name") {
      if ($("#e1")) {
        $("#e1").focus();
        $("#e1").select();
      }
      if ($("#profSaveRow")) $("#profSaveRow").hidden = false;
    } else if (act === "remove-avatar") {
      state.busy = true;
      api("api/wallet.php?action=avatar_remove", { method: "POST", body: "{}" })
        .then(function () {
          if (state.user) state.user.avatarUrl = "";
          renderProfileAvatar(state.user || {});
          toast("Foto de perfil eliminada");
        })
        .catch(function (err) { toast(err.message || "No se pudo quitar la foto."); })
        .finally(function () { state.busy = false; });
    } else if (act === "google-oauth" || act === "google-prompt") {
      if (!state.googleClientId) {
        toast("El acceso con Google aún no está configurado en el servidor.");
        return;
      }
      renderGoogleSignInButtons();
      if (googleTokenClient) {
        googleTokenClient.requestAccessToken({ prompt: "select_account" });
      } else {
        toast("Cargando Google… intenta de nuevo en un segundo.");
      }
    } else if (act === "magic-login") {
      var mEmail = $("#l1") ? $("#l1").value.trim() : "";
      if (!mEmail || mEmail.indexOf("@") < 1) {
        if ($("#loginErr")) { $("#loginErr").textContent = "Escribe tu correo electrónico arriba primero."; $("#loginErr").classList.add("on"); }
        if ($("#l1")) $("#l1").focus();
        return;
      }
      if ($("#loginErr")) $("#loginErr").classList.remove("on");
      if ($("#loginInfo")) $("#loginInfo").classList.remove("on");
      state.busy = true;
      api("api/auth.php?action=magic_link", {
        method: "POST", body: JSON.stringify({ email: mEmail })
      }).then(function (d) {
        if ($("#loginInfo")) {
          $("#loginInfo").textContent = d.message;
          $("#loginInfo").className = "msg on";
        }
        toast("Revisa tu correo para entrar en 1 clic");
      }).catch(function (err) {
        if ($("#loginErr")) { $("#loginErr").textContent = err.message; $("#loginErr").classList.add("on"); }
      }).finally(function () { state.busy = false; });
    } else if (act === "check-verified-now") {
      pollVerificationOnce(true);
    } else if (act === "resend-verify-reg" || act === "resend-verify-login" || act === "resend-verify-screen") {
      var rvEmail = act === "resend-verify-screen"
        ? (state.lastVerifyEmail || "")
        : act === "resend-verify-reg"
          ? (state.lastRegisteredEmail || ($("#r3") ? $("#r3").value.trim() : ""))
          : ($("#l1") ? $("#l1").value.trim() : "");
      if (!rvEmail) { toast("Ingresa tu correo primero."); return; }
      state.busy = true;
      api("api/auth.php?action=resend_verification", {
        method: "POST", body: JSON.stringify({ email: rvEmail })
      }).then(function (d) {
        if (d && d.pollToken) {
          state.verifyPollToken = String(d.pollToken);
          try { sessionStorage.setItem("diloch_verify_poll", state.verifyPollToken); } catch (e) {}
          startVerificationPolling();
        }
        toast("Correo de verificación reenviado");
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "open-qr-scan") {
      openQrScanner();
    } else if (act === "pwa-install") {
      if (state.deferredInstallPrompt) {
        state.deferredInstallPrompt.prompt();
        state.deferredInstallPrompt.userChoice.finally(function () {
          state.deferredInstallPrompt = null;
        });
      } else if ($("#installModal")) {
        $("#installModal").hidden = false;
      }
    } else if (act === "copy-voucher" && val) {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(val).then(function () { toast("Código " + val + " copiado"); }).catch(function () { toast("Código: " + val); });
      } else {
        toast("Código: " + val);
      }
    } else if (act === "export-sales") {
      state.busy = true;
      toast("Preparando reporte de ventas...");
      api("api/admin.php?action=export_sales" + overviewFilterQuery()).then(function (d) {
        var list = Array.isArray(d.sales) ? d.sales : [];
        if (!list.length) { toast("No hay ventas en ese período para exportar."); return; }
        downloadCsv(
          "ventas-avicola-diloch-" + todayStr() + ".csv",
          ["ID", "Fecha y Hora", "Sucursal", "Origen", "Factura SRI", "Código Cliente", "Cliente", "Cédula / RUC", "Producto", "Cant.", "Total ($)", "Sellos", "Nota"],
          list.map(function (s) {
            return [
              s.id,
              fmtDateTime(s.created_at),
              s.branch_name || "",
              s.source || "",
              s.invoice_number || "",
              "DILOCH-" + (s.account_code || ""),
              s.customer_name || "",
              s.tax_id || "",
              s.product_name || "",
              s.quantity || 1,
              (Number(s.amount_cents || 0) / 100).toFixed(2),
              s.points_awarded || 0,
              s.note || ""
            ];
          })
        );
        toast("Reporte de ventas exportado (" + list.length + " registros)");
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "faq-reset") {
      if ($("#faqForm")) {
        $("#faqForm").reset();
        $("#fqId").value = "0";
        $("#fqActive").checked = true;
        $("#faqFormTitle").textContent = "Agregar pregunta frecuente";
        if ($("#faqCancelBtn")) $("#faqCancelBtn").hidden = true;
      }
    } else if (act === "faq-edit" && state.siteAdminData) {
      var fqItem = (state.siteAdminData.faqs || []).filter(function (x) { return String(x.id) === String(val); })[0];
      if (!fqItem) return;
      $("#fqId").value = fqItem.id;
      $("#fqQ").value = fqItem.question || "";
      $("#fqA").value = fqItem.answer || "";
      $("#fqSort").value = fqItem.sort_order || 0;
      $("#fqActive").checked = Number(fqItem.is_active) === 1;
      $("#faqFormTitle").textContent = "Editar pregunta #" + fqItem.id;
      if ($("#faqCancelBtn")) $("#faqCancelBtn").hidden = false;
      $("#faqForm").scrollIntoView({ behavior: "smooth", block: "start" });
    } else if (act === "faq-delete") {
      if (!window.confirm("¿Eliminar esta pregunta frecuente?")) return;
      state.busy = true;
      api("api/admin.php?action=faq_delete", { method: "DELETE", body: JSON.stringify({ id: Number(val) }) })
        .then(function () { toast("Pregunta eliminada"); loadSiteManager(); loadPublicConfig(); })
        .catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "export-clients") {
      var clientsList = Array.isArray(state.filteredClientsView) ? state.filteredClientsView : ((state.adminData && Array.isArray(state.adminData.clients)) ? state.adminData.clients : []);
      if (!clientsList.length) { toast("No hay clientes para exportar."); return; }
      downloadCsv(
        "clientes-avicola-diloch-" + todayStr() + ".csv",
        ["Código", "Nombre", "Cédula / RUC", "Celular", "Correo", "Compras", "Total Gastado ($)", "Puntos", "Premio Pendiente"],
        clientsList.map(function (c) {
          return [
            "DILOCH-" + c.accountCode,
            c.fullName || "",
            c.taxId || "",
            c.phone || "",
            c.email || "",
            c.purchaseCount || 0,
            (Number(c.totalSpentCents || 0) / 100).toFixed(2),
            c.points || 0,
            c.pendingRewardTitle || ""
          ];
        })
      );
      toast("Lista de clientes exportada en CSV");
    } else if (act === "client-reset-pass") {
      var cUid = Number(val);
      if (!cUid) return;
      var newClientPwd = window.prompt("Ingresa la nueva contraseña temporal para este cliente (mínimo 6 caracteres):");
      if (!newClientPwd) return;
      if (newClientPwd.length < 6) { toast("La contraseña debe tener al menos 6 caracteres."); return; }
      state.busy = true;
      api("api/admin.php?action=client_reset_password", {
        method: "POST",
        body: JSON.stringify({ userId: cUid, newPassword: newClientPwd })
      }).then(function () {
        toast("Contraseña del cliente actualizada y sesiones anteriores cerradas.");
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "reverse-purchase") {
      var pidRev = Number(val);
      if (!pidRev) return;
      var revReason = window.prompt("Motivo de anulación de esta compra manual (quedará en auditoría, mínimo 5 caracteres):");
      if (!revReason) return;
      revReason = revReason.trim();
      if (revReason.length < 5) { toast("Escribe un motivo más descriptivo (mínimo 5 caracteres)."); return; }
      if (!window.confirm("¿Confirmas anular esta compra manual? Se reversará el punto en el libro mayor y se anulará el asiento contable.")) return;
      state.busy = true;
      api("api/admin.php?action=reverse_manual_purchase", {
        method: "POST",
        body: JSON.stringify({ purchaseId: pidRev, reason: revReason })
      }).then(function (res) {
        toast("Compra anulada · Reverso: -" + (res.pointsReversed || 0) + " pt (Saldo: " + res.balanceAfter + "/10)");
        return renderAdminPanel("clientes");
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "google-wallet") {
      state.busy = true;
      var gwBtn = $("#googleWalletBtn");
      if (gwBtn) gwBtn.disabled = true;
      toast("Preparando tu tarjeta para Google Wallet...");
      api("api/wallet.php?action=google_wallet_link")
        .then(function (res) {
          if (res && res.saveUrl) {
            window.open(res.saveUrl, "_blank", "noopener,noreferrer");
          } else {
            toast("No se recibió el enlace de Google Wallet.");
          }
        })
        .catch(function (err) { toast(err.message || "Error al generar tarjeta de Google Wallet"); })
        .finally(function () {
          state.busy = false;
          if (gwBtn) gwBtn.disabled = false;
        });
    } else if (act === "pick") {
      state.busy = true;
      api("api/wallet.php?action=select-reward", {
        method: "POST", body: JSON.stringify({ rewardOptionId: Number(val) })
      }).then(function () {
        toast("Premio elegido. Preséntate en caja para retirarlo.");
        return fillCustomerPanel();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "retire") {
      state.busy = true;
      api("api/admin.php?action=deliver", {
        method: "POST", body: JSON.stringify({ redemptionId: Number(val), branchId: Number($("#curB").value) })
      }).then(function () {
        toast("Premio entregado. La tarjeta se reinició.");
        if ($("#k1") && $("#k1").value.trim()) lookupCajaClient($("#k1").value.trim());
        return renderAdminPanel("premios");
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "reconcile") {
      state.busy = true;
      api("api/admin.php?action=reconcile", { method: "POST", body: "{}" }).then(function (d) {
        toast("Conciliación " + d.result.status + ": " + d.result.mismatchedWallets + " discrepancias.");
        loadAudit();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "void-entry") {
      state.busy = true;
      api("api/accounting.php?action=void", { method: "POST", body: JSON.stringify({ entryId: Number(val) }) })
        .then(function () { toast("Asiento anulado"); loadAccounting(); })
        .catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "export-journal" && state.accountingData) {
      downloadCsv(
        "libro-diario-" + state.accountingData.month + ".csv",
        ["Fecha", "Tipo", "Sucursal", "Referencia", "Descripción", "Monto ($)", "Estado"],
        state.accountingData.journalEntries.map(function (j) {
          return [j.entry_date, j.entry_kind, j.branch_name || "General", j.reference || "", j.description, (j.amount_cents / 100).toFixed(2), j.status];
        })
      );
    } else if (act === "export-balance" && state.accountingData) {
      var bs = state.accountingData.balanceSheet;
      var rows = []
        .concat(bs.assets.map(function (a) { return ["ACTIVO", a.code, a.name, (a.balanceCents / 100).toFixed(2)]; }))
        .concat([["ACTIVO", "", "TOTAL ACTIVOS", (bs.totalAssetsCents / 100).toFixed(2)]])
        .concat(bs.liabilities.map(function (a) { return ["PASIVO", a.code, a.name, (a.balanceCents / 100).toFixed(2)]; }))
        .concat(bs.equity.map(function (a) { return ["PATRIMONIO", a.code, a.name, (a.balanceCents / 100).toFixed(2)]; }))
        .concat([["PATRIMONIO", "", "Resultado del período", (bs.retainedEarningsCents / 100).toFixed(2)]])
        .concat([["TOTAL", "", "TOTAL PASIVO + PATRIMONIO", ((bs.totalLiabilitiesCents + bs.totalEquityCents) / 100).toFixed(2)]]);
      downloadCsv("balance-general-" + state.accountingData.month + ".csv", ["Grupo", "Código", "Cuenta", "Saldo ($)"], rows);
    } else if (act === "print-report") {
      window.print();
    } else if (act === "sample-xml") {
      var rnd = String(Math.floor(100000000 + Math.random() * 899999999));
      var clv = "031220260109912345670012001001" + rnd + "1234567811";
      var xmlSample =
        '<?xml version="1.0" encoding="UTF-8"?>\n' +
        "<autorizacion>\n  <estado>AUTORIZADO</estado>\n  <numeroAutorizacion>" + clv + "</numeroAutorizacion>\n" +
        "  <comprobante><![CDATA[<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" +
        '<factura id="comprobante" version="1.1.0">\n' +
        "  <infoTributaria>\n    <razonSocial>AVICOLA DILOCH S.A.</razonSocial>\n    <ruc>0991234567001</ruc>\n" +
        "    <claveAcceso>" + clv + "</claveAcceso>\n    <estab>001</estab>\n    <ptoEmi>001</ptoEmi>\n    <secuencial>" + rnd + "</secuencial>\n  </infoTributaria>\n" +
        "  <infoFactura>\n    <fechaEmision>03/12/2026</fechaEmision>\n    <razonSocialComprador>MARIA PEREZ</razonSocialComprador>\n" +
        "    <identificacionComprador>0912345678</identificacionComprador>\n    <importeTotal>18.75</importeTotal>\n  </infoFactura>\n" +
        "  <detalles>\n" +
        "    <detalle><codigoPrincipal>POLLO-LB</codigoPrincipal><descripcion>Pollo faenado por libra</descripcion><cantidad>4.50</cantidad><precioUnitario>2.50</precioUnitario><precioTotalSinImpuesto>11.25</precioTotalSinImpuesto></detalle>\n" +
        '    <detalle><codigoPrincipal>ALITAS-KG</codigoPrincipal><descripcion>Alitas frescas</descripcion><cantidad>1.50</cantidad><precioUnitario>5.00</precioUnitario><precioTotalSinImpuesto>7.50</precioTotalSinImpuesto></detalle>\n' +
        '  </detalles>\n</factura>]]></comprobante>\n</autorizacion>';
      var bXml = new Blob([xmlSample], { type: "application/xml;charset=utf-8;" });
      var aXml = document.createElement("a");
      aXml.href = URL.createObjectURL(bXml);
      aXml.download = "factura-sri-diloch-" + rnd + ".xml";
      document.body.appendChild(aXml);
      aXml.click();
      document.body.removeChild(aXml);
      toast("XML de ejemplo descargado. Arrástralo a la zona punteada.");
    } else if (act === "use_my_ip") {
      var myIpVal = String(b.dataset.ip || "").trim();
      var bidNum = Number(val);
      if (!myIpVal || myIpVal === "-") {
        toast("No se detectó tu IP actual.");
        return;
      }
      var ipForm = b.closest("form");
      var ipInput = ipForm ? ipForm.querySelector('input[name="ips"]') : null;
      var curIps = ipInput ? ipInput.value.split(",").map(function (x) { return x.trim(); }).filter(Boolean) : [];
      var onlyLocalDefaults = curIps.every(function (x) { return x === "127.0.0.1" || x === "::1"; });
      var nextList = onlyLocalDefaults ? [myIpVal] : (curIps.indexOf(myIpVal) > -1 ? curIps : curIps.concat([myIpVal]));
      var nextIpsStr = nextList.join(",");
      if (ipInput) ipInput.value = nextIpsStr;
      state.busy = true;
      api("api/admin.php?action=branch_ips", {
        method: "PUT", body: JSON.stringify({ branchId: bidNum, allowedIps: nextIpsStr })
      }).then(function () {
        toast("IP " + myIpVal + " guardada en esta sucursal");
        return renderAdminPanel("roles");
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "confirm-pending-xml" && state.pendingXmlText) {
      submitSriXmlText(state.pendingXmlText);
    } else if (act === "clear-promo-img") {
      if ($("#prImageUrl")) $("#prImageUrl").value = "";
      if ($("#prFile")) $("#prFile").value = "";
      updatePromoPreview("");
    } else if (act === "promo-reset") {
      resetPromoForm();
    } else if (act === "promo-edit" && state.siteAdminData) {
      var promo = (state.siteAdminData.promotions || []).filter(function (x) { return String(x.id) === String(val); })[0];
      if (!promo) return;
      $("#prId").value = promo.id;
      $("#prTitle").value = promo.title || "";
      $("#prDesc").value = promo.description || "";
      $("#prPrice").value = (Number(promo.price_cents || 0) / 100).toFixed(2);
      $("#prOldPrice").value = promo.original_price_cents ? (Number(promo.original_price_cents) / 100).toFixed(2) : "";
      $("#prBadge").value = promo.badge_text || "¡OFERTA!";
      $("#prSort").value = promo.sort_order || 0;
      $("#prImageUrl").value = promo.image_url || "";
      $("#prActive").checked = Number(promo.is_active) === 1;
      $("#promoFormTitle").textContent = "Editar promoción #" + promo.id;
      $("#promoSaveBtn").textContent = "Actualizar promoción";
      if ($("#promoCancelBtn")) $("#promoCancelBtn").hidden = false;
      updatePromoPreview(promo.image_url || "");
      $("#promoForm").scrollIntoView({ behavior: "smooth", block: "start" });
    } else if (act === "promo-delete") {
      if (!window.confirm("¿Seguro que deseas eliminar esta promoción?")) return;
      state.busy = true;
      api("api/admin.php?action=promo_delete", {
        method: "DELETE", body: JSON.stringify({ id: Number(val) })
      }).then(function () {
        toast("Promoción eliminada");
        resetPromoForm();
        loadSiteManager();
        loadPublicConfig();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "prod-reset") {
      resetProductForm();
    } else if (act === "prod-edit" && state.siteAdminData) {
      var prItem = (state.siteAdminData.products || []).filter(function (x) { return String(x.id) === String(val); })[0];
      if (!prItem) return;
      $("#pdId").value = prItem.id;
      $("#pdSku").value = prItem.sku || "";
      $("#pdSku").disabled = true;
      $("#pdName").value = prItem.name || "";
      $("#pdPrice").value = (Number(prItem.unit_price_cents || 0) / 100).toFixed(2);
      $("#pdActive").checked = Number(prItem.is_active) === 1;
      $("#prodFormTitle").textContent = "Editar precio: " + prItem.name;
      if ($("#prodCancelBtn")) $("#prodCancelBtn").hidden = false;
      $("#prodForm").scrollIntoView({ behavior: "smooth", block: "start" });
    } else if (act === "role-edit" && state.rolesData) {
      var roleObj = (state.rolesData.roles || []).filter(function (r) { return r.code === val; })[0];
      if (!roleObj) return;
      state.editingRoleCode = roleObj.code;
      $("#rlCode").value = roleObj.code;
      $("#rlCode").disabled = true;
      $("#rlName").value = roleObj.name || "";
      $("#rlDesc").value = roleObj.description || "";
      var rp = roleObj.permissions || [];
      $$('input[name="rperm"]').forEach(function (c) { c.checked = rp.indexOf(c.value) > -1; });
      var hRole = document.querySelector('form[data-form="create_role"] h3');
      var bRole = document.querySelector('form[data-form="create_role"] button[type="submit"]');
      if (hRole) hRole.textContent = "Editar rol: " + roleObj.code;
      if (bRole) bRole.textContent = "Guardar cambios del rol";
      $("#rlName").scrollIntoView({ behavior: "smooth", block: "center" });
    } else if (act === "role-delete") {
      if (!window.confirm("¿Eliminar el rol personalizado " + val + "?")) return;
      state.busy = true;
      api("api/admin.php?action=roles", {
        method: "DELETE", body: JSON.stringify({ code: val })
      }).then(function () {
        toast("Rol eliminado");
        loadRolesAndSecurity();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "staff-save") {
      var uidSave = Number(val);
      var roleSel = document.querySelector('[data-staff-role-edit="' + uidSave + '"]');
      var brSel = document.querySelector('[data-staff-branch-edit="' + uidSave + '"]');
      state.busy = true;
      api("api/admin.php?action=staff_update", {
        method: "PUT",
        body: JSON.stringify({
          userId: uidSave,
          role: roleSel ? roleSel.value : undefined,
          branchId: brSel && brSel.value ? Number(brSel.value) : null
        })
      }).then(function () {
        toast("Usuario interno actualizado");
        loadRolesAndSecurity();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "staff-toggle") {
      var uidTog = Number(val);
      var nextAct = b.dataset.active === "1";
      if (!nextAct && !window.confirm("¿Desactivar este usuario? Se cerrará su sesión inmediatamente.")) return;
      state.busy = true;
      api("api/admin.php?action=staff_update", {
        method: "PUT",
        body: JSON.stringify({ userId: uidTog, isActive: nextAct })
      }).then(function () {
        toast(nextAct ? "Usuario reactivado" : "Usuario desactivado y sesión cerrada");
        loadRolesAndSecurity();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    } else if (act === "staff-pass") {
      var uidPass = Number(val);
      var newPwd = window.prompt("Ingresa la nueva contraseña para este usuario (mínimo 6 caracteres):");
      if (!newPwd) return;
      if (newPwd.length < 6) { toast("La contraseña debe tener al menos 6 caracteres."); return; }
      state.busy = true;
      api("api/admin.php?action=staff_update", {
        method: "PUT",
        body: JSON.stringify({ userId: uidPass, newPassword: newPwd })
      }).then(function () {
        toast("Contraseña restablecida correctamente");
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }
  });

  function renderXmlPreview(parsed, statusText, statusType) {
    var wrap = $("#xmlPreviewWrap");
    if (!wrap || !parsed) return;
    var badge = statusText
      ? '<span class="badge ' + (statusType || "ok") + '">' + esc(statusText) + "</span>"
      : '<button type="button" class="btn red sm" data-act="confirm-pending-xml">Confirmar y acreditar factura XML</button>';
    wrap.innerHTML =
      '<div class="card" style="background:var(--bg)">' +
      '<div class="row" style="margin-top:0;justify-content:space-between"><b>Factura SRI ' + esc(parsed.invoiceNumber) + "</b>" + badge + "</div>" +
      '<p class="small" style="margin:6px 0">Fecha: <b>' + esc(parsed.issueDate) + "</b> · Comprador: <b>" + esc(parsed.buyerName || "-") + "</b> (" + esc(parsed.buyerTaxId || "S/N") + ") · Total: <b>" + money(parsed.totalCents) + "</b></p>" +
      '<p class="small" style="margin:0 0 8px">Clave de acceso: <code>' + esc(parsed.claveAcceso) + "</code></p>" +
      '<div class="wrap"><table><thead><tr><th>Cód.</th><th>Producto (XML)</th><th>Cant.</th><th>P. Unit</th><th>Subtotal</th></tr></thead><tbody>' +
      parsed.items.map(function (it) {
        return tr([esc(it.code || "-"), esc(it.name), esc(it.quantity), money(it.unitPriceCents), money(it.totalCents)]);
      }).join("") +
      "</tbody></table></div></div>";
  }

  function submitSriXmlText(xmlText) {
    var parsed;
    try {
      parsed = parseSriXmlClient(xmlText);
    } catch (err) {
      toast(err.message);
      return Promise.resolve();
    }
    state.pendingXmlText = xmlText;
    renderXmlPreview(parsed, "Procesando...", "warn");
    return api("api/admin.php?action=import_xml", {
      method: "POST",
      body: JSON.stringify({
        xml: xmlText,
        branchId: Number($("#curB").value),
        customerCode: $("#k1") ? $("#k1").value.trim() : ""
      })
    }).then(function (d) {
      var msg = d.replayed
        ? "Factura ya procesada (" + d.accountCode + ")"
        : d.pointsAwarded > 0
          ? "Acreditado +" + d.pointsAwarded + " pt (" + d.pointsAfter + "/10) · " + d.accountCode
          : (d.note || "Factura registrada") + " · " + d.accountCode;
      renderXmlPreview(parsed, msg, d.replayed ? "warn" : "ok");
      toast(msg);
      state.pendingXmlText = null;
      return renderAdminPanel("caja");
    }).catch(function (err) {
      renderXmlPreview(parsed, err.message, "err");
      toast(err.message);
    });
  }

  function handleXmlFiles(fileList) {
    var files = Array.prototype.slice.call(fileList || []).filter(function (f) { return /\.xml$/i.test(f.name) || f.type.indexOf("xml") > -1; });
    if (!files.length) { toast("Selecciona al menos un archivo .xml del SRI."); return; }
    var auto = $("#xmlAutoSubmit") ? $("#xmlAutoSubmit").checked : true;
    files.reduce(function (chain, file) {
      return chain.then(function () {
        return file.text().then(function (txt) {
          if (auto || files.length > 1) {
            return submitSriXmlText(txt);
          }
          var parsed = parseSriXmlClient(txt);
          state.pendingXmlText = txt;
          renderXmlPreview(parsed, null);
        }).catch(function (err) {
          toast(file.name + ": " + err.message);
        });
      });
    }, Promise.resolve());
  }

  if ($("#xmlDrop")) {
    $("#xmlDrop").addEventListener("click", function () { $("#xmlFiles").click(); });
    $("#xmlDrop").addEventListener("dragover", function (e) { e.preventDefault(); $("#xmlDrop").classList.add("over"); });
    $("#xmlDrop").addEventListener("dragleave", function () { $("#xmlDrop").classList.remove("over"); });
    $("#xmlDrop").addEventListener("drop", function (e) {
      e.preventDefault();
      $("#xmlDrop").classList.remove("over");
      handleXmlFiles(e.dataTransfer.files);
    });
  }
  if ($("#xmlFiles")) {
    $("#xmlFiles").addEventListener("change", function (e) {
      handleXmlFiles(e.target.files);
      e.target.value = "";
    });
  }

  var searchTimer = null;
  var lookupTimer = null;
  var auditTimer = null;

  document.addEventListener("input", function (e) {
    if (e.target.id === "qs") {
      clearTimeout(searchTimer);
      searchTimer = setTimeout(function () { renderAdminPanel("clientes"); }, 220);
    }
    if (e.target.id === "k1") {
      var code = e.target.value.trim();
      clearTimeout(lookupTimer);
      if (!code) { $("#cfound").innerHTML = ""; return; }
      lookupTimer = setTimeout(function () {
        lookupCajaClient(code);
      }, 180);
    }
    if (e.target.id === "audUser") {
      clearTimeout(auditTimer);
      auditTimer = setTimeout(loadAudit, 220);
    }
    if (e.target.id === "prBadge" && $("#prPreviewBadge")) {
      var bt = e.target.value.trim();
      $("#prPreviewBadge").textContent = bt;
      $("#prPreviewBadge").style.display = bt ? "inline-block" : "none";
    }
  });

  document.addEventListener("change", function (e) {
    if (e.target.id === "accMonth" || e.target.id === "accBranch") loadAccounting();
    if (e.target.id === "jeKind") syncAccountingDefaults();
    if (e.target.id === "audCat" || e.target.id === "audSuspicious") loadAudit();
    if (e.target.id === "curB") renderCajaTodayBar();
    if (e.target.id === "clientFilter") renderAdminClientsTable();
    if (e.target.id === "ovPeriod" || e.target.id === "ovFrom" || e.target.id === "ovTo" || e.target.id === "ovBranch") {
      var isCust = ($("#ovPeriod") && $("#ovPeriod").value === "custom");
      if ($("#ovFromWrap")) $("#ovFromWrap").hidden = !isCust;
      if ($("#ovToWrap")) $("#ovToWrap").hidden = !isCust;
      renderAdminPanel("admin");
    }

    if (e.target.dataset && e.target.dataset.staffRole) {
      var uid = Number(e.target.dataset.staffRole);
      var newRole = e.target.value;
      api("api/admin.php?action=staff_role", {
        method: "PUT", body: JSON.stringify({ userId: uid, role: newRole })
      }).then(function () {
        toast("Rol actualizado");
        loadRolesAndSecurity();
      }).catch(function (err) { toast(err.message); });
    }

    if (e.target.id === "prFile") {
      var imgFile = e.target.files && e.target.files[0];
      if (!imgFile) return;
      if (imgFile.size > 5 * 1024 * 1024) {
        toast("La imagen debe pesar máximo 5 MB.");
        e.target.value = "";
        return;
      }
      var fd = new FormData();
      fd.append("image", imgFile);
      state.busy = true;
      toast("Subiendo imagen...");
      api("api/admin.php?action=promo_upload", { method: "POST", body: fd })
        .then(function (res) {
          if (res && res.imageUrl) {
            $("#prImageUrl").value = res.imageUrl;
            updatePromoPreview(res.imageUrl);
            toast("Imagen subida correctamente");
          }
        })
        .catch(function (err) { toast(err.message || "Error al subir imagen"); })
        .finally(function () { state.busy = false; e.target.value = ""; });
    }

    if (e.target.id === "avatarFile") {
      var avFile = e.target.files && e.target.files[0];
      if (!avFile) return;
      if (avFile.size > 3 * 1024 * 1024) {
        toast("La foto debe pesar máximo 3 MB.");
        e.target.value = "";
        return;
      }
      var avFd = new FormData();
      avFd.append("avatar", avFile);
      state.busy = true;
      toast("Subiendo foto de perfil...");
      api("api/wallet.php?action=avatar_upload", { method: "POST", body: avFd })
        .then(function (res) {
          if (res && res.avatarUrl) {
            if (state.user) state.user.avatarUrl = res.avatarUrl;
            renderProfileAvatar(state.user || { avatarUrl: res.avatarUrl });
            toast("Foto de perfil actualizada");
          }
        })
        .catch(function (err) { toast(err.message || "No se pudo subir la foto."); })
        .finally(function () { state.busy = false; e.target.value = ""; });
      return;
    }

    if (e.target.id === "n1" || e.target.id === "n2") {
      api("api/wallet.php?action=profile", {
        method: "PATCH", body: JSON.stringify({ notifyPoints: $("#n1").checked, notifyPromos: $("#n2").checked })
      }).then(function () { toast("Preferencias actualizadas"); })
        .catch(function (err) { toast(err.message); });
    }
  });

  document.addEventListener("submit", function (e) {
    var f = e.target.dataset.form;
    if (!f) return;
    e.preventDefault();
    if (state.busy) return;

    if (f === "login") {
      $("#loginErr").classList.remove("on");
      if ($("#loginInfo")) $("#loginInfo").classList.remove("on");
      if ($("#resendLoginWrap")) $("#resendLoginWrap").style.display = "none";
      var pwdVal = $("#l2").value;
      if (!pwdVal) {
        $("#loginErr").textContent = "Ingresa tu contraseña para continuar o inicia sesión con Google.";
        $("#loginErr").classList.add("on");
        return;
      }
      state.busy = true;
      api("api/auth.php?action=login", {
        method: "POST", body: JSON.stringify({ email: $("#l1").value.trim(), password: pwdVal })
      }).then(function (d) {
        if (d.needsVerification) {
          e.target.reset();
          showCheckEmailScreen(d.email, d.pollToken);
          return;
        }
        state.user = d.user;
        e.target.reset();
        var pendingCl = "";
        try { pendingCl = sessionStorage.getItem("diloch_pending_cliente") || ""; } catch (ex) {}
        if (d.user.role === "CUSTOMER") {
          location.hash = "panel";
        } else {
          location.hash = pendingCl ? "caja" : "admin";
        }
      }).catch(function (err) {
        $("#loginErr").textContent = err.message;
        $("#loginErr").classList.add("on");
        if (err.status === 403 && $("#resendLoginWrap")) {
          $("#resendLoginWrap").style.display = "flex";
        }
      }).finally(function () { state.busy = false; });
    }

    if (f === "register") {
      $("#regErr").classList.remove("on");
      if ($("#regOk")) $("#regOk").classList.remove("on");
      if ($("#regResendWrap")) $("#regResendWrap").style.display = "none";
      if ($("#rTerms") && !$("#rTerms").checked) {
        $("#regErr").textContent = "Debes aceptar la Política de Privacidad y los Términos del Programa.";
        $("#regErr").classList.add("on");
        return;
      }
      var regEmail = $("#r3").value.trim();
      state.busy = true;
      api("api/auth.php?action=register", {
        method: "POST",
        body: JSON.stringify({
          fullName: $("#r1") ? $("#r1").value.trim() : "",
          phone: $("#r2") ? $("#r2").value.trim() : "",
          taxId: $("#rTax") ? $("#rTax").value.trim() : "",
          email: regEmail,
          password: $("#r4") ? $("#r4").value : "",
          acceptedTerms: !$("#rTerms") || $("#rTerms").checked
        })
      }).then(function (d) {
        if (d.needsVerification) {
          state.lastRegisteredEmail = d.email || regEmail;
          e.target.reset();
          showCheckEmailScreen(d.email || regEmail, d.pollToken);
          return;
        }
        if (d.user) {
          state.user = d.user;
          e.target.reset();
          toast("¡Bienvenido! Tu Tarjeta Diloch ya está lista.");
          location.hash = "tarjeta";
        }
      }).catch(function (err) {
        $("#regErr").textContent = err.message;
        $("#regErr").classList.add("on");
      }).finally(function () { state.busy = false; });
    }

    if (f === "complete_google_signup") {
      $("#gTaxErr").classList.remove("on");
      if ($("#gTerms") && !$("#gTerms").checked) {
        $("#gTaxErr").textContent = "Debes aceptar la Política de Privacidad y los Términos del Programa.";
        $("#gTaxErr").classList.add("on");
        return;
      }
      state.busy = true;
      api("api/auth.php?action=complete_google_signup", {
        method: "POST",
        body: JSON.stringify({
          pendingToken: $("#gPendingToken").value,
          taxId: $("#gTaxInput").value.trim(),
          acceptedTerms: !$("#gTerms") || $("#gTerms").checked
        })
      }).then(function (d) {
        state.pendingGoogle = null;
        e.target.reset();
        if (d.needsVerification) {
          showCheckEmailScreen(d.email, d.pollToken);
          return;
        }
        state.user = d.user;
        toast("¡Tarjeta Diloch activada!");
        location.hash = "tarjeta";
      }).catch(function (err) {
        $("#gTaxErr").textContent = err.message;
        $("#gTaxErr").classList.add("on");
      }).finally(function () { state.busy = false; });
    }

    if (f === "recover") {
      state.busy = true;
      api("api/auth.php?action=recover", { method: "POST", body: JSON.stringify({ email: $("#c1").value.trim() }) })
        .then(function (d) { $("#recMsg").textContent = d.message; $("#recMsg").className = "msg on"; })
        .catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "reset_password") {
      var tokVal = $("#rsToken") ? $("#rsToken").value.trim() : "";
      var p1 = $("#rs1").value;
      var p2 = $("#rs2").value;
      if (!tokVal) {
        $("#rsMsg").textContent = "Enlace de recuperación inválido. Solicita uno nuevo.";
        $("#rsMsg").className = "msg err on";
        return;
      }
      if (p1 !== p2) {
        $("#rsMsg").textContent = "Las contraseñas no coinciden.";
        $("#rsMsg").className = "msg err on";
        return;
      }
      state.busy = true;
      api("api/auth.php?action=reset_password", {
        method: "POST",
        body: JSON.stringify({ token: tokVal, newPassword: p1 })
      }).then(function (d) {
        $("#rsMsg").textContent = d.message || "Contraseña actualizada. Redirigiendo...";
        $("#rsMsg").className = "msg on";
        e.target.reset();
        setTimeout(function () { location.hash = "ingresar"; }, 1600);
      }).catch(function (err) {
        $("#rsMsg").textContent = err.message || "No se pudo restablecer la contraseña.";
        $("#rsMsg").className = "msg err on";
      }).finally(function () { state.busy = false; });
    }

    if (f === "profile") {
      state.busy = true;
      api("api/wallet.php?action=profile", {
        method: "PATCH",
        body: JSON.stringify({
          fullName: $("#e1").value.trim(),
          phone: $("#e2").value.trim(),
          taxId: $("#eTax") ? $("#eTax").value.trim() : ""
        })
      }).then(function () {
        toast("Cambios guardados");
        if ($("#profSaveRow")) $("#profSaveRow").hidden = true;
        return fillCustomerPanel();
      })
        .catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "pass") {
      state.busy = true;
      api("api/wallet.php?action=password", {
        method: "POST", body: JSON.stringify({ currentPassword: $("#s0") ? $("#s0").value : "", newPassword: $("#s1").value })
      }).then(function () { e.target.reset(); toast("Contraseña guardada"); return fillCustomerPanel(); })
        .catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "caja") {
      state.busy = true;
      $("#cajaBtn").disabled = true;
      api("api/admin.php?action=caja", {
        method: "POST",
        body: JSON.stringify({
          customerCode: $("#km1").value.trim(),
          branchId: Number($("#curB").value),
          productId: 0,
          productName: $("#kmDesc").value.trim() || "Compra manual",
          quantity: 1,
          amountDollars: parseFloat($("#k2").value),
          idempotencyKey: uuid()
        })
      }).then(function (d) {
        var awarded = d.purchase ? Number(d.purchase.pointsAwarded) : 0;
        toast(awarded > 0 ? "+" + awarded + " punto (" + d.pointsAfter + "/10)" : (d.purchase && d.purchase.note) || "Compra registrada");
        e.target.reset();
        return renderAdminPanel("caja");
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; $("#cajaBtn").disabled = false; });
    }

    if (f === "opts") {
      var list = $("#optIn").value.split(",").map(function (s) { return s.trim(); }).filter(Boolean);
      if (!list.length) { toast("Ingresa al menos una opción."); return; }
      state.busy = true;
      api("api/admin.php?action=options", { method: "PUT", body: JSON.stringify({ options: list }) })
        .then(function () { toast("Opciones guardadas"); loadPublicConfig(); return renderAdminPanel("premios"); })
        .catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "journal_entry") {
      state.busy = true;
      api("api/accounting.php?action=entry", {
        method: "POST",
        body: JSON.stringify({
          entryKind: $("#jeKind").value,
          entryDate: $("#jeDate").value,
          branchId: Number($("#jeBranch").value),
          reference: $("#jeRef").value.trim(),
          debitAccountCode: $("#jeDebit").value,
          creditAccountCode: $("#jeCredit").value,
          description: $("#jeDesc").value.trim(),
          amountDollars: parseFloat($("#jeAmt").value)
        })
      }).then(function () {
        toast("Asiento contable registrado");
        $("#jeRef").value = "";
        $("#jeDesc").value = "";
        $("#jeAmt").value = "";
        loadAccounting();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "cash_close") {
      state.busy = true;
      api("api/accounting.php?action=cash_close", {
        method: "POST",
        body: JSON.stringify({
          closureDate: $("#ccDate").value,
          branchId: Number($("#ccBranch").value),
          openingDollars: parseFloat($("#ccOpen").value || "0"),
          countedDollars: parseFloat($("#ccCounted").value),
          notes: $("#ccNotes").value.trim()
        })
      }).then(function (d) {
        toast("Cierre guardado · Diferencia: " + money(d.differenceCents));
        $("#ccNotes").value = "";
        loadAccounting();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "create_role") {
      var perms = $$('input[name="rperm"]:checked').map(function (c) { return c.value; });
      if (!perms.length) { toast("Marca al menos un permiso."); return; }
      state.busy = true;
      var isEditRole = !!state.editingRoleCode;
      api("api/admin.php?action=roles", {
        method: isEditRole ? "PUT" : "POST",
        body: JSON.stringify({
          code: isEditRole ? state.editingRoleCode : $("#rlCode").value.trim(),
          name: $("#rlName").value.trim(),
          description: $("#rlDesc").value.trim(),
          permissions: perms
        })
      }).then(function () {
        toast(isEditRole ? "Rol actualizado correctamente" : "Rol creado correctamente");
        resetRoleForm();
        loadRolesAndSecurity();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "client_update") {
      state.busy = true;
      api("api/admin.php?action=client_update", {
        method: "PUT",
        body: JSON.stringify({
          userId: Number($("#ecUid").value),
          fullName: $("#ecName").value.trim(),
          taxId: $("#ecTax").value.trim(),
          phone: $("#ecPhone").value.trim(),
          email: $("#ecEmail").value.trim()
        })
      }).then(function () {
        toast("Datos del cliente actualizados");
        return renderAdminPanel("clientes");
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "site_settings") {
      state.busy = true;
      api("api/admin.php?action=site_settings", {
        method: "PUT",
        body: JSON.stringify({
          promo_banner_enabled: $("#setBannerOn").checked ? "1" : "0",
          promo_banner_text: $("#setBannerText").value.trim(),
          whatsapp_number: $("#setWaNumber").value.trim(),
          whatsapp_message: $("#setWaMsg").value.trim(),
          support_email: $("#setSupportEmail").value.trim()
        })
      }).then(function () {
        toast("Banner y WhatsApp guardados");
        loadSiteManager();
        loadPublicConfig();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "branch_schedule") {
      var bidSched = Number(e.target.dataset.bid);
      var bNameEl = e.target.querySelector('input[name="name"]');
      var bAddrEl = e.target.querySelector('input[name="address"]');
      var bSchedEl = e.target.querySelector('input[name="schedule"]');
      var bMapsEl = e.target.querySelector('input[name="mapsUrl"]');
      var bActEl = e.target.querySelector('input[name="isActive"]');
      state.busy = true;
      api("api/admin.php?action=branch_update", {
        method: "PUT",
        body: JSON.stringify({
          branchId: bidSched,
          name: bNameEl ? bNameEl.value.trim() : undefined,
          address: bAddrEl ? bAddrEl.value.trim() : undefined,
          schedule: bSchedEl ? bSchedEl.value.trim() : "",
          mapsUrl: bMapsEl ? bMapsEl.value.trim() : "",
          isActive: bActEl ? bActEl.checked : true
        })
      }).then(function () {
        toast("Sucursal actualizada en vivo");
        loadSiteManager();
        loadPublicConfig();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "faq_save") {
      state.busy = true;
      api("api/admin.php?action=faq_save", {
        method: "POST",
        body: JSON.stringify({
          id: Number($("#fqId").value || 0),
          question: $("#fqQ").value.trim(),
          answer: $("#fqA").value.trim(),
          sortOrder: Number($("#fqSort").value || 0),
          isActive: $("#fqActive").checked
        })
      }).then(function () {
        toast("Pregunta frecuente guardada");
        $("#faqForm").reset();
        $("#fqId").value = "0";
        $("#fqActive").checked = true;
        $("#faqFormTitle").textContent = "Agregar pregunta frecuente";
        if ($("#faqCancelBtn")) $("#faqCancelBtn").hidden = true;
        loadSiteManager();
        loadPublicConfig();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "notify_promo") {
      var sendW = $("#npWallet") && $("#npWallet").checked;
      var sendE = $("#npEmail") && $("#npEmail").checked;
      if (!sendW && !sendE) { toast("Marca al menos un canal (Google Wallet o Correo)."); return; }
      if (!window.confirm("¿Enviar ahora esta notificación promocional a tus clientes?")) return;
      state.busy = true;
      if ($("#npBtn")) $("#npBtn").disabled = true;
      api("api/admin.php?action=notify_promo", {
        method: "POST",
        body: JSON.stringify({
          title: $("#npTitle").value.trim(),
          message: $("#npMsg").value.trim(),
          sendWallet: sendW,
          sendEmail: sendE
        })
      }).then(function (r) {
        var parts = [];
        if (sendW) parts.push("Google Wallet: " + (r.walletOk ? "Enviado ✅" : "No enviado"));
        if (sendE) parts.push("Correos: " + (r.emailsSent || 0));
        toast("Aviso procesado · " + parts.join(" · "));
        e.target.reset();
        if ($("#npWallet")) $("#npWallet").checked = true;
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; if ($("#npBtn")) $("#npBtn").disabled = false; });
    }

    if (f === "branch_create") {
      state.busy = true;
      api("api/admin.php?action=branch_create", {
        method: "POST",
        body: JSON.stringify({
          name: $("#nbName").value.trim(),
          address: $("#nbAddr").value.trim(),
          schedule: $("#nbSched").value.trim(),
          mapsUrl: $("#nbMaps").value.trim()
        })
      }).then(function () {
        toast("Nueva sucursal agregada");
        e.target.reset();
        loadSiteManager();
        loadPublicConfig();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "promo_save") {
      state.busy = true;
      api("api/admin.php?action=promo_save", {
        method: "POST",
        body: JSON.stringify({
          id: Number($("#prId").value || 0),
          title: $("#prTitle").value.trim(),
          description: $("#prDesc").value.trim(),
          priceDollars: parseFloat($("#prPrice").value || "0"),
          originalPriceDollars: $("#prOldPrice").value ? parseFloat($("#prOldPrice").value) : null,
          badgeText: $("#prBadge").value.trim(),
          sortOrder: Number($("#prSort").value || 0),
          imageUrl: $("#prImageUrl").value.trim(),
          isActive: $("#prActive").checked
        })
      }).then(function () {
        toast("Promoción guardada y publicada");
        resetPromoForm();
        loadSiteManager();
        loadPublicConfig();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "product_save") {
      state.busy = true;
      api("api/admin.php?action=product_save", {
        method: "POST",
        body: JSON.stringify({
          id: Number($("#pdId").value || 0),
          sku: $("#pdSku").value.trim(),
          name: $("#pdName").value.trim(),
          priceDollars: parseFloat($("#pdPrice").value || "0"),
          isActive: $("#pdActive").checked
        })
      }).then(function () {
        toast("Precio interno guardado");
        resetProductForm();
        loadSiteManager();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "create_staff") {
      state.busy = true;
      api("api/admin.php?action=staff_user", {
        method: "POST",
        body: JSON.stringify({
          fullName: $("#stName").value.trim(),
          email: $("#stEmail").value.trim(),
          role: $("#stRole").value,
          branchId: $("#stBranch").value ? Number($("#stBranch").value) : null,
          password: $("#stPass").value
        })
      }).then(function () {
        toast("Usuario interno creado");
        e.target.reset();
        loadRolesAndSecurity();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }

    if (f === "branch_ip") {
      var bid = Number(e.target.dataset.bid);
      var ips = e.target.querySelector('input[name="ips"]').value.trim();
      state.busy = true;
      api("api/admin.php?action=branch_ips", {
        method: "PUT", body: JSON.stringify({ branchId: bid, allowedIps: ips })
      }).then(function () {
        toast("IPs autorizadas guardadas");
        loadRolesAndSecurity();
      }).catch(function (err) { toast(err.message); })
        .finally(function () { state.busy = false; });
    }
  });

  // Capturar evento de instalación PWA
  window.addEventListener("beforeinstallprompt", function (ev) {
    ev.preventDefault();
    state.deferredInstallPrompt = ev;
  });

  document.addEventListener("input", function (e) {
    if (e.target && e.target.id === "e1" && $("#profSaveRow")) {
      var changed = e.target.value.trim() !== String(e.target.dataset.orig || "").trim();
      $("#profSaveRow").hidden = !changed;
    }
  });

  function initScrollReveal() {
    var nodes = $$("[data-reveal]");
    if (!nodes.length) return;
    var reduceMotion = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    if (reduceMotion || typeof IntersectionObserver === "undefined") {
      nodes.forEach(function (el) { el.classList.add("is-visible"); });
      return;
    }
    if (!window._dilochRevealObs) {
      window._dilochRevealObs = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (entry.isIntersecting) {
            entry.target.classList.add("is-visible");
            window._dilochRevealObs.unobserve(entry.target);
          }
        });
      }, { threshold: 0.08, rootMargin: "0px 0px -30px 0px" });
    }
    nodes.forEach(function (el) {
      if (!el.classList.contains("is-visible")) {
        window._dilochRevealObs.observe(el);
      }
    });
  }

  syncThemePickerUI();
  initScrollReveal();
  $("#demoDots").innerHTML = dots(6, 10);
  window.addEventListener("hashchange", route);
  window.addEventListener("focus", function () {
    if ((location.hash || "").indexOf("#revisa-correo") === 0) pollVerificationOnce();
  });
  document.addEventListener("visibilitychange", function () {
    if (!document.hidden && (location.hash || "").indexOf("#revisa-correo") === 0) pollVerificationOnce();
  });

  loadPublicConfig().then(function () {
    return api("api/auth.php?action=me")
      .then(function (d) { state.user = d.user; })
      .catch(function () { state.user = null; });
  }).finally(function () {
    route();
    if (!state.user) pollVerificationOnce(false);
    if (state.demoMode) {
      toast("Vista previa local activa (sin PHP/MySQL)");
    }
  });
})();
