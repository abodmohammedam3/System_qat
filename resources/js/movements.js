/* ============================================================
   حركات المخزون — ربط كامل بـ Laravel API + التابات
   ============================================================ */
// ─── أداة تهريب HTML (الفحص F-10: DOM-XSS) ───
function escHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[c]);
}



/* ============================================================
   الثوابت
   ============================================================ */

const MOVEMENT_TYPE_LABELS = {
    supply: 'توريد مخزني',
    issue: 'صرف مخزني',
    purchase: 'توريد شراء',
    sale: 'صرف بيع',
    purchase_return: 'مرتجع شراء',
    sale_return: 'مرتجع بيع',
    sorting_out: 'فرز/تحويل وحدات (خروج)',
    sorting_in: 'فرز/تحويل وحدات (دخول)',
};

const MOVEMENT_DIRECTION_LABELS = {
    in: 'دخول',
    out: 'خروج',
};

const PIECE_UNIT_NAMES = ['الحبة', 'حبة', 'حبه', 'حب', 'قطعة', 'قطعه'];
const DEFAULT_PROFIT_MARGIN = 0.20;

if (typeof window !== 'undefined') {
    window.DEFAULT_PROFIT_MARGIN = DEFAULT_PROFIT_MARGIN;
    window.PIECE_UNIT_NAMES = PIECE_UNIT_NAMES;
}

/* ============================================================
   الحالة العامة
   ============================================================ */

let movementMode = 'view';
let currentMovementType = null;
let currentMovementId = null;
let activeMovementRow = null;
let activeWarehouseTarget = null;
let isSavingMovement = false;

let activeTab = 'movements';

// ─── كاش العرض (يستخدمه جدول الأرصدة فقط) ───
let stockBalancesCache = [];

// ─── كاش التسعير الكامل (لا يتأثر بفلتر الفواتير أبدًا) ───
let stockBalancesForPricing = [];
let stockBalancesPricingStale = true;

let balancesLoaded = false;

let balancesInvoiceFilter = null;
let balanceInvoicesCache = [];
let balanceInvoicePickerInstance = null;

async function ensureStockBalancesCache() {
    if (stockBalancesForPricing.length && !stockBalancesPricingStale) return;
    try {
        const res = await apiGet('/operation/movements/helpers/stock-balances');
        stockBalancesForPricing = Array.isArray(res.data) ? res.data : [];
        stockBalancesPricingStale = false;
        balancesLoaded = true;
    } catch (e) {
        stockBalancesForPricing = [];
    }
}

let activeSortingBalance = null;
let sortingFromBalanceModalInstance = null;

/* ============================================================
   الكاش
   ============================================================ */

const cache = {
    warehouses: [],
    items: [],
    types: [],
    units: [],
};

/* ============================================================
   النوافذ
   ============================================================ */

let movementItemModal,
    movementTypeModal,
    movementWarehouseModal,
    movementUnitModal,
    pricingEditModal;

const CSRF_TOKEN = document.querySelector('meta[name="csrf-token"]')?.content || '';

/* ============================================================
   Helpers
   ============================================================ */

function apiHeaders(json = false) {
    const h = { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF_TOKEN };
    if (json) h['Content-Type'] = 'application/json';
    return h;
}

async function apiGet(url) {
    const r = await fetch(url, { headers: apiHeaders() });
    if (!r.ok) throw new Error(`فشل الطلب: ${r.status}`);
    return r.json();
}

async function apiSend(url, method, body) {
    const r = await fetch(url, {
        method, headers: apiHeaders(true), body: JSON.stringify(body),
    });
    const json = await r.json().catch(() => ({}));
    if (!r.ok) {
        let message = json.message || 'فشل الطلب';
        if (json.errors) {
            message = Object.values(json.errors).flat().join(' | ');
        } else if (json.error) {
            message = json.error;
        }
        const e = new Error(message);
        e.errors = json.errors;
        e.raw = json;
        console.error('API Error:', json);
        throw e;
    }
    return json;
}

function debounce(fn, ms = 200) {
    let t;
    return (...args) => { clearTimeout(t); t = setTimeout(() => fn(...args), ms); };
}

function cloneTemplate(id) {
    const tpl = document.getElementById(id);
    if (!tpl) throw new Error(`Template not found: ${id}`);
    return tpl.content.firstElementChild.cloneNode(true);
}

function unwrap(data) {
    if (Array.isArray(data)) return data;
    if (data && Array.isArray(data.data)) return data.data;
    return [];
}

function notify(message, type = 'info') {
    if (typeof window.showSystemToast === 'function') {
        window.showSystemToast(message, type);
    } else {
        console.warn(`[${type}] ${message}`);
        alert(message);
    }
}

function movementConfirm(message, opts = {}) {
    if (typeof window.appConfirm === 'function') {
        return window.appConfirm(message, opts);
    }
    return Promise.resolve(window.confirm(message));
}

function formatMoney(v) {
    if (window.Utils && typeof Utils.formatAmount === 'function') {
        return Utils.formatAmount(v);
    }
    return Number(v || 0).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}

function toFixed2(v) {
    return Number(v || 0).toFixed(2);
}

function isKiloUnit(unitName) {
    if (!unitName) return false;
    const n = String(unitName).trim().toLowerCase();
    return n.includes('كيلو') || n.includes('كجم') || n === 'kg' || n.includes('kilogram');
}

function findDefaultPieceUnit() {
    const byType = (cache.units || []).find(u => (u.unit_type || 'unclassified') === 'counting');
    if (byType) return byType;
    for (const name of PIECE_UNIT_NAMES) {
        const found = cache.units.find(u => u.UnitName === name);
        if (found) return found;
    }
    return null;
}

/* ============================================================
   ✅ استخراج رقم مستند الفرز من صف الرصيد
   ============================================================ */
function resolveSortDocumentNumber(row) {
    if (!row) return null;

    const candidates = [
        row.document_number,
        row.sort_document_number,
        row.sorting_document_number,
        row.reverse_document_number,
        row.source_document_number,
        row.sort_doc_number,
    ];

    for (const c of candidates) {
        if (c !== null && c !== undefined && String(c).trim() !== '') {
            return String(c).trim();
        }
    }
    return null;
}

/**
 * هل الصف يُمثّل حركة فرز؟
 * يفحص عدة إشارات بديلة لتفادي اختلاف تسميات الحقول بين الوضعين
 * (مفلتر / غير مفلتر) وبين النسخ المختلفة من الـ backend.
 */
function isSortedBalanceRow(row, sortDocNumber) {
    if (!row) return false;

    const flag = row.is_sorted;
    if (flag === true || flag === 1 || flag === '1' || flag === 'true' ||
        flag === 'TRUE' || flag === 'True') {
        return true;
    }
    if (flag === false || flag === 0 || flag === '0' || flag === 'false') {
        // قد يبقى الفرز مستنتجًا من حقول أخرى
    }

    if (sortDocNumber && /SORT-/i.test(sortDocNumber)) return true;

    const mt = String(row.movement_type || '').toLowerCase();
    if (mt.includes('sorting')) return true;

    const st = String(row.source_type || '').toLowerCase();
    if (st === 'sorting') return true;

    return false;
}

/* ============================================================
   التهيئة
   ============================================================ */

document.addEventListener('DOMContentLoaded', async () => {

    const initModal = (id) => {
        const el = document.getElementById(id);
        if (!el) { console.warn(`⚠️ Modal غير موجود: #${id}`); return null; }
        return new bootstrap.Modal(el);
    };

    movementItemModal = initModal('movementItemModal');
    movementTypeModal = initModal('movementTypeModal');
    movementWarehouseModal = initModal('movementWarehouseModal');
    movementUnitModal = initModal('movementUnitModal');
    sortingFromBalanceModalInstance = initModal('sortingFromBalanceModal');
    pricingEditModal = initModal('pricingEditModal');

    initTabs();

    await preloadAll();

    setMovementMode('view');
    clearMovementForm();

    document.getElementById('balanceInvSearch')?.addEventListener('input',
        debounce(renderInvoicesForBalances, 250)
    );

    // ✅ التحقق الحيّ من سعر البيع
    document.getElementById('movementDetails')?.addEventListener('input', (e) => {
        if (e.target.classList?.contains('movement-sale-price')) {
            validateSalePrice(e.target.closest('tr'));
        }
    });

    const activeInput = document.getElementById('activeMovementTab');
    if (activeInput && activeInput.value === 'balances') {
        loadStockBalances();
    }
});

async function preloadAll() {
    try {
        const [warehouses, items, types, units] = await Promise.all([
            apiGet('/setting/inventory/warehouses/list'),
            apiGet('/setting/inventory/items/list'),
            apiGet('/setting/inventory/types/list'),
            apiGet('/setting/inventory/units/list'),
        ]);

        cache.warehouses = unwrap(warehouses);
        cache.items = unwrap(items);
        cache.types = unwrap(types);
        cache.units = unwrap(units);

        console.log('✅ تم تحميل البيانات المرجعية', {
            warehouses: cache.warehouses.length,
            items: cache.items.length,
            types: cache.types.length,
            units: cache.units.length,
        });
    } catch (e) {
        console.error('فشل تحميل البيانات المرجعية', e);
        notify('تعذّر تحميل البيانات المرجعية', 'danger');
    }
}

/* ============================================================
   التابات
   ============================================================ */

function initTabs() {
    const tabs = document.querySelectorAll('#movementTabs .nav-link');
    if (!tabs.length) return;

    const activeInput = document.getElementById('activeMovementTab');

    tabs.forEach(tab => {
        tab.addEventListener('shown.bs.tab', function () {
            const tabName = this.dataset.tab || 'movements';
            activeTab = tabName;

            if (activeInput) activeInput.value = tabName;

            if (tabName === 'balances' && !balancesLoaded) {
                loadStockBalances();
            }
        });
    });
}

/* ============================================================
   أوضاع الشاشة
   ============================================================ */

function setMovementMode(mode) {
    if (mode !== 'view' && mode !== 'add') return;
    movementMode = mode;

    const hasMovement = !!currentMovementId;

    const editableHeaderIds = [
        'movementDate', 'movementDocumentNumber', 'movementStatement', 'movementWarehouse',
    ];

    editableHeaderIds.forEach(id => {
        const el = document.getElementById(id);
        if (!el) return;
        if (mode === 'add') el.removeAttribute('readonly');
        else el.setAttribute('readonly', true);
    });

    const btnAddRow = document.getElementById('btnAddMovementRow');
    if (btnAddRow) btnAddRow.disabled = (mode === 'view');

    const saveActions = document.getElementById('movementSaveActions');
    if (saveActions) {
        if (mode === 'add') saveActions.classList.remove('d-none');
        else saveActions.classList.add('d-none');
    }

    const btnSupply = document.getElementById('btnAddSupplyMovement');
    const btnIssue = document.getElementById('btnAddIssueMovement');
    const btnPrint = document.getElementById('btnPrintMovement');

    if (mode === 'add') {
        if (btnSupply) btnSupply.disabled = true;
        if (btnIssue) btnIssue.disabled = true;
        if (btnPrint) btnPrint.disabled = true;
    } else {
        if (btnSupply) btnSupply.disabled = hasMovement;
        if (btnIssue) btnIssue.disabled = hasMovement;
        if (btnPrint) btnPrint.disabled = !hasMovement;
    }

    document.querySelectorAll('#movementDetails .movement-detail-row').forEach(row => {
        applyRowMode(row);
    });
}

/* ============================================================
   تفريغ النموذج
   ============================================================ */

function clearMovementForm() {
    currentMovementId = null;
    currentMovementType = null;
    activeMovementRow = null;
    activeWarehouseTarget = null;

    setValue('movementDisplayId', '');
    setValue('movementType', '');
    setValue('movementDirection', '');
    setValue('movementDate', '');
    setValue('movementDocumentNumber', '');
    setValue('movementStatement', '');
    setValue('movementWarehouse', '');
    setValue('movementWarehouseId', '');

    const tbody = document.getElementById('movementDetails');
    if (tbody) tbody.replaceChildren();

    setValue('movementTotal', '0.00');

    const searchResults = document.getElementById('movementSearchResults');
    if (searchResults) searchResults.classList.add('d-none');

    const btnPrint = document.getElementById('btnPrintMovement');
    if (btnPrint) btnPrint.disabled = true;

    setMovementMode('view');
}

/* ============================================================
   إدارة الصفوف
   ============================================================ */

function addMovementRow() {
    if (movementMode !== 'add') return;

    const tbody = document.getElementById('movementDetails');
    if (!tbody) return;

    const row = cloneTemplate('movementRowTemplate');

    const headerWarehouseId = getValue('movementWarehouseId');
    const headerWarehouseName = getValue('movementWarehouse');

    if (headerWarehouseId && headerWarehouseName) {
        row.querySelector('.movement-warehouse-id').value = headerWarehouseId;
        row.querySelector('.movement-warehouse').value = headerWarehouseName;
    }

    tbody.appendChild(row);
    enableMovementRow(row);
    renumberMovementRows();
    calculateMovementTotal();

    return row;
}

function enableMovementRow(row) {
    if (!row) return;
    applyRowMode(row);
}

function applyRowMode(row) {
    if (!row) return;
    const isView = movementMode === 'view';
    row.querySelectorAll('input').forEach(input => {
        if (input.classList.contains('movement-total')) return;
        if (input.type === 'hidden') return;
        if (isView) input.setAttribute('readonly', true);
        else input.removeAttribute('readonly');
    });
}

function renumberMovementRows() {
    document.querySelectorAll('#movementDetails .movement-detail-row')
        .forEach((row, index) => {
            const numEl = row.querySelector('.movement-row-number');
            if (numEl) numEl.textContent = index + 1;
        });
}

/* ============================================================
   الحسابات
   ============================================================ */

function calculateMovementRow(element) {
    if (!element) return;

    let row = null;
    if (element.tagName === 'TR') row = element;
    else if (element.closest) row = element.closest('tr');
    if (!row) return;

    const quantity = parseFloat(row.querySelector('.movement-quantity')?.value) || 0;
    const unitCost = parseFloat(row.querySelector('.movement-unit-cost')?.value) || 0;
    const total = quantity * unitCost;

    const totalInput = row.querySelector('.movement-total');
    if (totalInput) totalInput.value = total.toFixed(2);

    calculateMovementTotal();
}

function calculateMovementTotal() {
    let total = 0;
    document.querySelectorAll('#movementDetails .movement-detail-row').forEach(row => {
        const rowTotal = parseFloat(row.querySelector('.movement-total')?.value) || 0;
        total += rowTotal;
    });
    setValue('movementTotal', total.toFixed(2));
}

function validateSalePrice(row) {
    if (!row) return;

    const minPriceInput = row.querySelector('.movement-min-price');
    const maxPriceInput = row.querySelector('.movement-max-price');
    const salePriceInput = row.querySelector('.movement-sale-price');
    if (!salePriceInput) return;

    const min = minPriceInput && minPriceInput.value !== '' ? parseFloat(minPriceInput.value) : null;
    const max = maxPriceInput && maxPriceInput.value !== '' ? parseFloat(maxPriceInput.value) : null;
    const sale = salePriceInput.value !== '' ? parseFloat(salePriceInput.value) : null;

    salePriceInput.classList.remove('is-invalid');
    if (sale === null) return;
    if (min !== null && sale < min) { salePriceInput.classList.add('is-invalid'); return; }
    if (max !== null && sale > max) salePriceInput.classList.add('is-invalid');
}

/* ============================================================
   KeyDown Handlers
   ============================================================ */

function movementItemKeyDown(e) {
    if (movementMode !== 'add') return;
    if (e.key === 'Enter' || (e.key === 'Tab' && e.target.value.trim())) {
        e.preventDefault();
        activeMovementRow = e.target.closest('tr');
        openMovementItemModal();
    }
}

function movementTypeKeyDown(e) {
    if (movementMode !== 'add') return;
    if (e.key === 'Enter' || (e.key === 'Tab' && e.target.value.trim())) {
        e.preventDefault();
        activeMovementRow = e.target.closest('tr');
        openMovementTypeModal();
    }
}

function movementWarehouseRowKeyDown(e) {
    if (movementMode !== 'add') return;
    if (e.key === 'Enter' || (e.key === 'Tab' && e.target.value.trim())) {
        e.preventDefault();
        activeMovementRow = e.target.closest('tr');
        activeWarehouseTarget = 'row';
        openMovementWarehouseModal();
    }
}

function movementWarehouseHeaderKeyDown(e) {
    if (movementMode !== 'add') return;
    if (e.key === 'Enter' || (e.key === 'Tab' && e.target.value.trim())) {
        e.preventDefault();
        activeMovementRow = null;
        activeWarehouseTarget = 'header';
        openMovementWarehouseModal();
    }
}

function movementUnitKeyDown(e) {
    if (movementMode !== 'add') return;
    if (e.key === 'Enter' || (e.key === 'Tab' && e.target.value.trim())) {
        e.preventDefault();
        activeMovementRow = e.target.closest('tr');
        openMovementUnitModal();
    }
}

/* ============================================================
   Modal الصنف
   ============================================================ */

function openMovementItemModal() {
    if (movementMode !== 'add' || !movementItemModal) return;
    if (!activeMovementRow) return;

    document.getElementById('movementItemSearchInput').value =
        activeMovementRow.querySelector('.movement-item')?.value || '';

    movementItemModal.show();
    setTimeout(() => {
        document.getElementById('movementItemSearchInput').focus();
        searchMovementItems();
    }, 200);
}

function searchMovementItems() {
    const search = document.getElementById('movementItemSearchInput').value.trim();
    const tbody = document.getElementById('movementItemResults');
    tbody.replaceChildren();

    const filtered = cache.items.filter(i =>
        !search || (i.itemName2 || '').includes(search) || String(i.itemID || '').includes(search)
    );

    filtered.forEach(item => {
        const tr = cloneTemplate('movementItemRowTemplate');
        tr.querySelector('.c-id').textContent = item.itemID;
        tr.querySelector('.c-name').textContent = item.itemName2 ?? '';
        tr.addEventListener('click', () => selectMovementItem(item.itemID, item.itemName2));
        tbody.appendChild(tr);
    });
}

function selectMovementItem(id, name) {
    if (!activeMovementRow) return;
    activeMovementRow.querySelector('.movement-item-id').value = id;
    activeMovementRow.querySelector('.movement-item').value = name;
    activeMovementRow.querySelector('.movement-type-id').value = '';
    activeMovementRow.querySelector('.movement-type').value = '';
    if (movementItemModal) movementItemModal.hide();
    setTimeout(() => activeMovementRow.querySelector('.movement-type')?.focus(), 250);
}

const _debouncedSearchItems = debounce(searchMovementItems, 200);
const _debouncedSearchTypes = debounce(searchMovementTypes, 200);
const _debouncedSearchWarehouses = debounce(searchMovementWarehouses, 200);
const _debouncedSearchUnits = debounce(searchMovementUnits, 200);

function movementItemInput(e) { _debouncedSearchItems(); }

/* ============================================================
   Modal النوع
   ============================================================ */

function openMovementTypeModal() {
    if (movementMode !== 'add' || !movementTypeModal) return;
    if (!activeMovementRow) return;

    const itemId = activeMovementRow.querySelector('.movement-item-id')?.value;
    if (!itemId) { notify('يرجى اختيار الصنف أولاً', 'warning'); return; }

    document.getElementById('movementTypeSearchInput').value =
        activeMovementRow.querySelector('.movement-type')?.value || '';

    movementTypeModal.show();
    setTimeout(() => {
        document.getElementById('movementTypeSearchInput').focus();
        searchMovementTypes();
    }, 200);
}

function searchMovementTypes() {
    const search = document.getElementById('movementTypeSearchInput').value.trim();
    const tbody = document.getElementById('movementTypeResults');
    tbody.replaceChildren();

    const filtered = cache.types.filter(t => !search || (t.name || '').includes(search));
    filtered.forEach(type => {
        const tr = cloneTemplate('movementTypeRowTemplate');
        tr.querySelector('.c-id').textContent = type.id;
        tr.querySelector('.c-name').textContent = type.name ?? '';
        tr.addEventListener('click', () => selectMovementType(type.id, type.name));
        tbody.appendChild(tr);
    });
}

function selectMovementType(id, name) {
    if (!activeMovementRow) return;
    activeMovementRow.querySelector('.movement-type-id').value = id;
    activeMovementRow.querySelector('.movement-type').value = name;
    if (movementTypeModal) movementTypeModal.hide();
    setTimeout(() => activeMovementRow.querySelector('.movement-code')?.focus(), 250);
}

function movementTypeInput(e) { _debouncedSearchTypes(); }

/* ============================================================
   Modal المخزن
   ============================================================ */

function openMovementWarehouseModal() {
    if (movementMode !== 'add' || !movementWarehouseModal) return;

    const currentValue = activeWarehouseTarget === 'header'
        ? getValue('movementWarehouse')
        : activeMovementRow?.querySelector('.movement-warehouse')?.value || '';

    document.getElementById('movementWarehouseSearchInput').value = currentValue;

    movementWarehouseModal.show();
    setTimeout(() => {
        document.getElementById('movementWarehouseSearchInput').focus();
        searchMovementWarehouses();
    }, 200);
}

function searchMovementWarehouses() {
    const search = document.getElementById('movementWarehouseSearchInput').value.trim();
    const tbody = document.getElementById('movementWarehouseResults');
    tbody.replaceChildren();

    const filtered = cache.warehouses.filter(w => !search || (w.StockName || '').includes(search));
    filtered.forEach(w => {
        const tr = cloneTemplate('movementWarehouseRowTemplate');
        tr.querySelector('.c-id').textContent = w.StockID;
        tr.querySelector('.c-name').textContent = w.StockName ?? '';
        tr.addEventListener('click', () => selectMovementWarehouse(w.StockID, w.StockName));
        tbody.appendChild(tr);
    });
}

function selectMovementWarehouse(id, name) {
    if (activeWarehouseTarget === 'header') {
        setValue('movementWarehouseId', id);
        setValue('movementWarehouse', name);
    } else if (activeMovementRow) {
        activeMovementRow.querySelector('.movement-warehouse-id').value = id;
        activeMovementRow.querySelector('.movement-warehouse').value = name;
    }

    if (movementWarehouseModal) movementWarehouseModal.hide();

    setTimeout(() => {
        if (activeWarehouseTarget === 'header') {
            const firstRow = document.querySelector('#movementDetails .movement-detail-row');
            if (firstRow) firstRow.querySelector('.movement-item')?.focus();
            else { const row = addMovementRow(); row?.querySelector('.movement-item')?.focus(); }
        } else if (activeMovementRow) {
            activeMovementRow.querySelector('.movement-unit')?.focus();
        }
    }, 250);
}

function movementWarehouseInput(e) { _debouncedSearchWarehouses(); }

/* ============================================================
   Modal الوحدة
   ============================================================ */

function openMovementUnitModal() {
    if (movementMode !== 'add' || !movementUnitModal) return;
    if (!activeMovementRow) return;

    document.getElementById('movementUnitSearchInput').value =
        activeMovementRow.querySelector('.movement-unit')?.value || '';

    movementUnitModal.show();
    setTimeout(() => {
        document.getElementById('movementUnitSearchInput').focus();
        searchMovementUnits();
    }, 200);
}

function searchMovementUnits() {
    const search = document.getElementById('movementUnitSearchInput').value.trim();
    const tbody = document.getElementById('movementUnitResults');
    tbody.replaceChildren();

    const filtered = cache.units.filter(u => !search || (u.UnitName || '').includes(search));
    filtered.forEach(u => {
        const tr = cloneTemplate('movementUnitRowTemplate');
        tr.querySelector('.c-id').textContent = u.UnitID;
        tr.querySelector('.c-name').textContent = u.UnitName ?? '';
        tr.addEventListener('click', () => selectMovementUnit(u.UnitID, u.UnitName));
        tbody.appendChild(tr);
    });
}

function selectMovementUnit(id, name) {
    if (!activeMovementRow) return;
    activeMovementRow.querySelector('.movement-unit-id').value = id;
    activeMovementRow.querySelector('.movement-unit').value = name;
    if (movementUnitModal) movementUnitModal.hide();
    setTimeout(() => activeMovementRow.querySelector('.movement-quantity')?.focus(), 250);
}

function movementUnitInput(e) { _debouncedSearchUnits(); }

/* ============================================================
   بدء الحركات (موحّد)
   ============================================================ */

async function startMovement(mode) {
    if (mode !== 'supply' && mode !== 'issue') return;

    clearMovementForm();
    currentMovementType = mode;
    setMovementMode('add');

    setValue('movementType', MOVEMENT_TYPE_LABELS[mode]);
    setValue('movementDirection',
        mode === 'supply' ? MOVEMENT_DIRECTION_LABELS.in : MOVEMENT_DIRECTION_LABELS.out
    );
    setTodayDate();

    const btnPrint = document.getElementById('btnPrintMovement');
    if (btnPrint) btnPrint.disabled = true;

    const displayEl = document.getElementById('movementDisplayId');
    if (displayEl) {
        try {
            const res = await apiGet('/operation/movements/next-number');
            displayEl.value = res.next_number || '';
        } catch (e) {
            displayEl.value = '';
            notify('تعذّر جلب رقم الحركة التالي', 'danger');
        }
    }

    document.getElementById('movementWarehouse')?.focus();
}

function startSupplyMovement() { return startMovement('supply'); }
function startIssueMovement()  { return startMovement('issue');  }

/* ============================================================
   البحث عن الحركات
   ============================================================ */

async function searchMovements() {
    const warehouseId = getValue('searchWarehouse');
    const movementType = getValue('searchMovementType');
    const dateFrom = getValue('searchDateFrom');
    const dateTo = getValue('searchDateTo');

    const params = new URLSearchParams();
    if (warehouseId) params.append('warehouse_id', warehouseId);
    if (movementType) params.append('movement_type', movementType);
    if (dateFrom) params.append('date_from', dateFrom);
    if (dateTo) params.append('date_to', dateTo);

    try {
        const raw = await apiGet('/operation/movements/list?' + params.toString());
        displayMovementSearchResults(unwrap(raw));
    } catch (e) {
        console.error(e);
        notify('فشل البحث عن الحركات', 'danger');
    }
}

function displayMovementSearchResults(results) {
    const container = document.getElementById('movementSearchResults');
    const tbody = document.getElementById('movementSearchResultsBody');
    if (!container || !tbody) return;

    tbody.replaceChildren();

    if (!results.length) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 7;
        td.className = 'text-center text-muted py-3';
        td.textContent = 'لا توجد حركات مطابقة للبحث.';
        tr.appendChild(td);
        tbody.appendChild(tr);
        container.classList.remove('d-none');
        return;
    }

    results.forEach((m, idx) => {
        const tr = document.createElement('tr');
        tr.style.cursor = 'pointer';

        const tdSerial = document.createElement('td');
        tdSerial.textContent = idx + 1;
        tr.appendChild(tdSerial);

        [
            m.display_id,
            m.movement_label || MOVEMENT_TYPE_LABELS[m.movement_type] || m.movement_type,
            MOVEMENT_DIRECTION_LABELS[m.direction] || m.direction,
            m.movement_date,
            m.document_number ?? '',
            m.warehouse_name ?? '',
        ].forEach(value => {
            const td = document.createElement('td');
            td.textContent = value;
            tr.appendChild(td);
        });

        tr.addEventListener('click', () => loadMovement(m.movement_id));
        tbody.appendChild(tr);
    });

    container.classList.remove('d-none');
}

/* ============================================================
   تحميل حركة
   ============================================================ */

function stockBalancesPricingLookup(itemId, typeId, warehouseId, unitId) {
    const none = { min_price: null, max_price: null };
    if (!Array.isArray(stockBalancesForPricing) || !stockBalancesForPricing.length) return none;

    const key = (id, type, wh, unit) => [id ?? '', type ?? '', wh ?? '', unit ?? ''].join('|');
    const target = key(itemId, typeId, warehouseId, unitId);
    const row = stockBalancesForPricing.find(
        r => key(r.item_id, r.type_id, r.warehouse_id, r.unit_id) === target
    );

    if (!row) return none;

    const toNum = (v) => (v === null || v === undefined || v === '' ? null : Number(v));
    const min = toNum(row.min_price);
    const max = toNum(row.max_price);

    return {
        min_price: (min !== null && min > 0) ? min : null,
        max_price: (max !== null && max > 0) ? max : null,
    };
}

async function loadMovement(movementId) {
    try {
        const res = await apiGet(`/operation/movements/${movementId}`);
        const h = res.header;
        const details = res.details || [];

        await ensureStockBalancesCache();
        clearMovementForm();

        setValue('movementDisplayId', h.display_id ?? '');
        setValue('movementType', h.movement_label || MOVEMENT_TYPE_LABELS[h.movement_type] || '');
        setValue('movementDirection', MOVEMENT_DIRECTION_LABELS[h.direction] || '');
        setValue('movementDate', h.movement_date ?? '');
        setValue('movementDocumentNumber', h.document_number ?? '');
        setValue('movementStatement', h.statement ?? '');
        setValue('movementWarehouse', h.warehouse_name ?? '');
        setValue('movementWarehouseId', h.warehouse_id ?? '');

        const tbody = document.getElementById('movementDetails');
        tbody.replaceChildren();

        details.forEach(d => {
            const row = cloneTemplate('movementRowTemplate');

            row.querySelector('.movement-item-id').value = d.item_id ?? '';
            row.querySelector('.movement-item').value = d.item_name ?? '';
            row.querySelector('.movement-type-id').value = d.type_id ?? '';
            row.querySelector('.movement-type').value = d.type_name ?? '';
            row.querySelector('.movement-code').value = d.code ?? '';
            row.querySelector('.movement-warehouse-id').value = d.warehouse_id ?? '';
            row.querySelector('.movement-warehouse').value = d.warehouse_name ?? '';
            row.querySelector('.movement-unit-id').value = d.unit_id ?? '';
            row.querySelector('.movement-unit').value = d.unit_name ?? '';
            row.querySelector('.movement-quantity').value = d.quantity ?? 0;
            row.querySelector('.movement-unit-cost').value = toFixed2(d.unit_cost);

            const knownPricing = stockBalancesPricingLookup(
                d.item_id, d.type_id, d.warehouse_id, d.unit_id
            );

            const minPrice = (d.min_price !== null && d.min_price !== undefined) ? d.min_price : knownPricing.min_price;
            const maxPrice = (d.max_price !== null && d.max_price !== undefined) ? d.max_price : knownPricing.max_price;

            const minEl = row.querySelector('.movement-min-price');
            const maxEl = row.querySelector('.movement-max-price');

            minEl.value = minPrice !== null ? toFixed2(minPrice) : '';
            maxEl.value = maxPrice !== null ? toFixed2(maxPrice) : '';

            const isFallback = (d.min_price === null || d.min_price === undefined)
                && (d.max_price === null || d.max_price === undefined)
                && (knownPricing.min_price !== null || knownPricing.max_price !== null);

            if (isFallback) {
                minEl.title = 'آخر تسعير معروف (غير محفوظ في هذه الحركة)';
                maxEl.title = 'آخر تسعير معروف (غير محفوظ في هذه الحركة)';
                minEl.classList.add('text-muted', 'fst-italic');
                maxEl.classList.add('text-muted', 'fst-italic');
            }

            row.querySelector('.movement-sale-price').value =
                (d.sale_price !== null && d.sale_price !== undefined) ? toFixed2(d.sale_price) : '0.00';

            row.querySelector('.movement-total').value = toFixed2(d.total);

            tbody.appendChild(row);
        });

        renumberMovementRows();
        calculateMovementTotal();
        setMovementMode('view');

        currentMovementId = h.movement_id;
        currentMovementType = h.movement_type;

        const btnPrint = document.getElementById('btnPrintMovement');
        if (btnPrint) btnPrint.disabled = false;

        const searchResults = document.getElementById('movementSearchResults');
        if (searchResults) searchResults.classList.add('d-none');

        notify('تم تحميل الحركة بنجاح', 'success');
    } catch (e) {
        notify('فشل تحميل الحركة: ' + e.message, 'danger');
    }
}

/* ============================================================
   حفظ حركة
   ============================================================ */

async function saveMovement() {
    if (isSavingMovement) return;
    if (movementMode !== 'add') return;

    if (!currentMovementType) { notify('لم يتم تحديد نوع الحركة.', 'warning'); return; }
    if (!validateMovement()) return;

    const payload = collectMovementData();

    isSavingMovement = true;
    const saveBtn = document.getElementById('btnSaveMovement');
    const cancelBtn = document.getElementById('btnCancelMovement');
    if (saveBtn) saveBtn.disabled = true;
    if (cancelBtn) cancelBtn.disabled = true;

    try {
        const r = await apiSend('/operation/movements', 'POST', payload);

        if (r.display_id) setValue('movementDisplayId', r.display_id);
        currentMovementId = r.movement_id;

        notify(r.message || 'تم حفظ حركة المخزون بنجاح', 'success');
        setMovementMode('view');

        stockBalancesPricingStale = true;

        const btnPrint = document.getElementById('btnPrintMovement');
        if (btnPrint) btnPrint.disabled = false;

    } catch (e) {
        let m = e.message;
        if (e.errors) m += ' — ' + Object.values(e.errors).flat().join(' | ');
        notify(m, 'danger');
    } finally {
        isSavingMovement = false;
        if (saveBtn) saveBtn.disabled = false;
        if (cancelBtn) cancelBtn.disabled = false;
    }
}

function collectMovementData() {
    const details = [];
    document.querySelectorAll('#movementDetails .movement-detail-row').forEach(row => {
        details.push({
            item_id: row.querySelector('.movement-item-id')?.value || null,
            type_id: row.querySelector('.movement-type-id')?.value || null,
            unit_id: row.querySelector('.movement-unit-id')?.value || null,
            code: row.querySelector('.movement-code')?.value || null,
            warehouse_id: row.querySelector('.movement-warehouse-id')?.value || null,
            quantity: parseFloat(row.querySelector('.movement-quantity')?.value) || 0,
            unit_cost: parseFloat(row.querySelector('.movement-unit-cost')?.value) || 0,
            min_price: row.querySelector('.movement-min-price')?.value !== ''
                ? parseFloat(row.querySelector('.movement-min-price').value) : null,
            max_price: row.querySelector('.movement-max-price')?.value !== ''
                ? parseFloat(row.querySelector('.movement-max-price').value) : null,
            sale_price: row.querySelector('.movement-sale-price')?.value !== ''
                ? parseFloat(row.querySelector('.movement-sale-price').value) : null,
        });
    });

    return {
        movement_type: currentMovementType,
        movement_date: getValue('movementDate'),
        document_number: getValue('movementDocumentNumber') || null,
        warehouse_id: getValue('movementWarehouseId') || null,
        statement: getValue('movementStatement') || null,
        details: details,
    };
}

function validateMovement() {
    if (!getValue('movementDate')) { notify('يرجى تحديد تاريخ الحركة.', 'warning'); return false; }
    if (!getValue('movementWarehouseId')) { notify('يرجى اختيار المخزن في رأس الحركة.', 'warning'); return false; }

    const rows = document.querySelectorAll('#movementDetails .movement-detail-row');
    if (!rows.length) { notify('يجب إضافة صنف واحد على الأقل.', 'warning'); return false; }

    for (const row of rows) {
        const itemId = row.querySelector('.movement-item-id')?.value;
        const typeId = row.querySelector('.movement-type-id')?.value;
        const unitId = row.querySelector('.movement-unit-id')?.value;
        const warehouseId = row.querySelector('.movement-warehouse-id')?.value;
        const quantity = parseFloat(row.querySelector('.movement-quantity')?.value) || 0;
        const unitCost = parseFloat(row.querySelector('.movement-unit-cost')?.value) || 0;

        if (!itemId) { notify('يجب اختيار الصنف في جميع الصفوف.', 'warning'); return false; }
        if (!typeId) { notify('يجب اختيار النوع في جميع الصفوف.', 'warning'); return false; }
        if (!warehouseId) { notify('يجب اختيار المخزن في جميع الصفوف.', 'warning'); return false; }
        if (!unitId) { notify('يجب اختيار الوحدة في جميع الصفوف.', 'warning'); return false; }
        if (quantity <= 0) { notify('الكمية يجب أن تكون أكبر من صفر.', 'warning'); return false; }
        if (unitCost < 0) { notify('سعر التكلفة لا يمكن أن يكون سالبًا.', 'warning'); return false; }

        const minPrice = row.querySelector('.movement-min-price')?.value;
        const maxPrice = row.querySelector('.movement-max-price')?.value;
        const salePrice = row.querySelector('.movement-sale-price')?.value;

        if (minPrice !== '' && maxPrice !== '' && parseFloat(minPrice) > parseFloat(maxPrice)) {
            notify('الحد الأدنى للسعر لا يمكن أن يكون أكبر من الحد الأعلى.', 'warning');
            return false;
        }

        if (salePrice !== '') {
            const sale = parseFloat(salePrice);
            if (minPrice !== '' && sale < parseFloat(minPrice)) { notify('سعر البيع أقل من الحد الأدنى.', 'warning'); return false; }
            if (maxPrice !== '' && sale > parseFloat(maxPrice)) { notify('سعر البيع أكبر من الحد الأعلى.', 'warning'); return false; }
        }
    }

    return true;
}

/* ============================================================
   إلغاء / طباعة
   ============================================================ */

async function cancelMovement() {
    if (movementMode !== 'add') return;

    const ok = await movementConfirm('هل تريد إلغاء الحركة الحالية؟', {
        title: 'إلغاء الحركة', okText: 'تأكيد الإلغاء', danger: true,
    });
    if (!ok) return;

    clearMovementForm();
    notify('تم إلغاء العملية', 'info');
}

function printMovement() {
    if (movementMode !== 'view' || !currentMovementId) {
        notify('يجب حفظ الحركة أولاً قبل طباعتها.', 'warning');
        return;
    }

    window.open(`/operation/movements/${currentMovementId}/print`, '_blank', 'width=900,height=700');
}

/* ============================================================
   ✅ عكس الفرز (Reverse Sorting)
   ============================================================ */

async function reverseSorting(documentNumber) {
    if (!documentNumber) {
        notify('رقم مستند الفرز مفقود', 'warning');
        return;
    }

    const ok = await movementConfirm(
        `سيتم عكس عملية الفرز ${documentNumber}.\n\n` +
        `سيتم:\n` +
        `• إنشاء حركات معكوسة (REV-SORT)\n` +
        `• حذف الحركات الأصلية (SORT)\n` +
        `• إعادة الكمية الأصلية للمخزون\n\n` +
        `متابعة؟`,
        { title: 'عكس الفرز', okText: 'عكس الفرز', cancelText: 'إلغاء', danger: true }
    );
    if (!ok) return;

    try {
        const data = await apiSend(
            `/operation/movements/sort/${encodeURIComponent(documentNumber)}/reverse`,
            'POST',
            {}
        );

        notify(data.message || 'تم عكس الفرز بنجاح', 'success');

        stockBalancesPricingStale = true;
        balancesLoaded = false;
        await loadStockBalances();

    } catch (e) {
        notify(e.message, 'danger');
    }
}

/* ============================================================
   Utilities
   ============================================================ */

function setTodayDate() {
    const input = document.getElementById('movementDate');
    if (!input) return;

    const today = new Date();
    const y = today.getFullYear();
    const m = String(today.getMonth() + 1).padStart(2, '0');
    const d = String(today.getDate()).padStart(2, '0');

    input.value = `${y}-${m}-${d}`;
}

function getValue(id) {
    const el = document.getElementById(id);
    return el ? (el.value || '') : '';
}

function setValue(id, value) {
    const el = document.getElementById(id);
    if (!el) return;

    const safeValue = value ?? '';

    if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') {
        el.value = safeValue;
    } else {
        el.textContent = safeValue;
    }
}

/* =========================================================================
   قسم أرصدة المخزون
   ========================================================================= */

async function openInvoicesPicker() {
    const modalEl = document.getElementById('balanceInvoicePickerModal');
    if (!modalEl) return;

    if (!balanceInvoicePickerInstance) {
        balanceInvoicePickerInstance = new bootstrap.Modal(modalEl);
    }
    balanceInvoicePickerInstance.show();

    const searchEl = document.getElementById('balanceInvSearch');
    if (searchEl) searchEl.value = '';

    await loadInvoicesForBalances();
}

async function loadInvoicesForBalances() {
    const tbody = document.getElementById('balanceInvoicesTbody');
    if (!tbody) return;

    tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-3"><div class="spinner-border spinner-border-sm"></div> تحميل...</td></tr>';

    try {
        const res = await apiGet('/operation/purchases/distribution/invoices');
        balanceInvoicesCache = res.data || [];
        renderInvoicesForBalances();
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="5" class="text-center text-danger py-3">فشل: ${escHtml(e.message)}</td></tr>`;
    }
}

function renderInvoicesForBalances() {
    const tbody = document.getElementById('balanceInvoicesTbody');
    if (!tbody) return;

    const search = (document.getElementById('balanceInvSearch')?.value || '').trim().toLowerCase();

    let rows = balanceInvoicesCache;
    if (search) {
        rows = balanceInvoicesCache.filter(inv =>
            (inv.invoice_number || '').toLowerCase().includes(search) ||
            (inv.supplier || '').toLowerCase().includes(search) ||
            (inv.invoice_date || '').toLowerCase().includes(search)
        );
    }

    tbody.replaceChildren();

    if (!rows.length) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 5;
        td.className = 'text-center text-muted py-3';
        td.textContent = 'لا توجد فواتير.';
        tr.appendChild(td);
        tbody.appendChild(tr);
        return;
    }

    rows.forEach((inv, i) => {
        const tr = document.createElement('tr');
        tr.style.cursor = 'pointer';

        const tdNum = document.createElement('td');
        tdNum.className = 'text-muted';
        tdNum.textContent = i + 1;
        tr.appendChild(tdNum);

        const tdInv = document.createElement('td');
        tdInv.className = 'fw-semibold';
        tdInv.textContent = inv.invoice_number ?? '';
        tr.appendChild(tdInv);

        const tdDate = document.createElement('td');
        tdDate.className = 'text-muted';
        tdDate.textContent = inv.invoice_date ?? '';
        tr.appendChild(tdDate);

        const tdSup = document.createElement('td');
        tdSup.textContent = inv.supplier ?? '';
        tr.appendChild(tdSup);

        const tdTotal = document.createElement('td');
        tdTotal.className = 'text-end';
        tdTotal.textContent = formatMoney(inv.total);
        tr.appendChild(tdTotal);

        tr.addEventListener('click', () => {
            balanceInvoicePickerInstance?.hide();
            applyInvoiceFilter(inv);
        });
        tbody.appendChild(tr);
    });
}

function applyInvoiceFilter(inv) {
    balancesInvoiceFilter = inv.id;

    const label = document.getElementById('selectedInvoiceLabel');
    const meta = document.getElementById('selectedInvoiceMeta');
    const clearBtn = document.getElementById('btnClearInvoiceFilter');

    if (label) label.innerHTML = `<span class="text-primary">#${escHtml(inv.invoice_number)}</span> — ${escHtml(inv.supplier)}`;
    if (meta) { meta.textContent = `التاريخ: ${inv.invoice_date}`; meta.style.display = ''; }
    if (clearBtn) clearBtn.disabled = false;

    loadStockBalances();
}

function clearInvoiceFilter() {
    balancesInvoiceFilter = null;

    const label = document.getElementById('selectedInvoiceLabel');
    const meta = document.getElementById('selectedInvoiceMeta');
    const clearBtn = document.getElementById('btnClearInvoiceFilter');

    if (label) label.textContent = 'كل الفواتير';
    if (meta) meta.style.display = 'none';
    if (clearBtn) clearBtn.disabled = true;

    loadStockBalances();
}

async function loadStockBalances() {
    const tbody = document.getElementById('balancesTableBody');
    if (tbody) {
        tbody.replaceChildren();
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 12;
        td.className = 'text-center text-muted py-4';
        td.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> جاري التحميل...';
        tr.appendChild(td);
        tbody.appendChild(tr);
    }

    try {
        const url = balancesInvoiceFilter
            ? `/operation/movements/helpers/stock-balances?purchase_invoice_id=${balancesInvoiceFilter}`
            : '/operation/movements/helpers/stock-balances';

        const res = await apiGet(url);
        stockBalancesCache = Array.isArray(res.data) ? res.data : [];
        balancesLoaded = true;

        if (!balancesInvoiceFilter) {
            stockBalancesForPricing = stockBalancesCache;
            stockBalancesPricingStale = false;
        }

        filterStockBalances();
    } catch (e) {
        console.error(e);
        notify('فشل تحميل الأرصدة', 'danger');
        if (tbody) {
            tbody.replaceChildren();
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 12;
            td.className = 'text-center text-danger py-4';
            td.textContent = 'فشل تحميل الأرصدة';
            tr.appendChild(td);
            tbody.appendChild(tr);
        }
    }
}

function filterStockBalances() {
    const search = (document.getElementById('balancesSearchInput')?.value || '').trim().toLowerCase();

    if (!search) {
        renderStockBalances(stockBalancesCache);
        return;
    }

    const filtered = stockBalancesCache.filter(row => {
        return (
            (row.item_name || '').toLowerCase().includes(search) ||
            (row.type_name || '').toLowerCase().includes(search) ||
            (row.code || '').toLowerCase().includes(search) ||
            (row.warehouse_name || '').toLowerCase().includes(search) ||
            (row.supplier_name || 'توريد عام').toLowerCase().includes(search) ||
            (row.unit_name || '').toLowerCase().includes(search)
        );
    });

    renderStockBalances(filtered);
}

function renderStockBalances(rows) {
    const tbody = document.getElementById('balancesTableBody');
    const hint = document.getElementById('balancesCountHint');
    if (!tbody) return;

    tbody.replaceChildren();

    if (hint) hint.textContent = `عدد النتائج: ${rows.length}`;

    if (!rows.length) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 12;
        td.className = 'text-center text-muted py-4';
        td.textContent = 'لا توجد أرصدة متاحة';
        tr.appendChild(td);
        tbody.appendChild(tr);
        return;
    }

    const fragment = document.createDocumentFragment();

    rows.forEach(row => {
        const tr = document.createElement('tr');
        tr.className = 'text-center';

        if (isKiloUnit(row.unit_name)) {
            tr.classList.add('row-kilo');
        }

        const tdItem = document.createElement('td');
        tdItem.className = 'text-start';
        tdItem.textContent = row.item_name || '—';
        tr.appendChild(tdItem);

        const tdType = document.createElement('td');
        tdType.textContent = row.type_name || '—';
        tr.appendChild(tdType);

        const tdCode = document.createElement('td');
        tdCode.textContent = row.code || '—';
        tr.appendChild(tdCode);

        const tdWh = document.createElement('td');
        tdWh.textContent = row.warehouse_name || '—';
        tr.appendChild(tdWh);

        const tdSup = document.createElement('td');
        tdSup.textContent = row.supplier_name || 'توريد عام';
        if (!row.supplier_account_id) tdSup.className = 'text-muted';
        tr.appendChild(tdSup);

        const tdUnit = document.createElement('td');
        tdUnit.textContent = row.unit_name || '—';
        tr.appendChild(tdUnit);

        const tdQty = document.createElement('td');
        tdQty.className = 'balance-qty amount-cell';
        const qty = Number(row.quantity) || 0;
        tdQty.textContent = Number.isInteger(qty) ? qty : qty.toFixed(2);
        tr.appendChild(tdQty);

        const tdCost = document.createElement('td');
        tdCost.className = 'amount-cell';
        tdCost.textContent = formatMoney(row.unit_cost);
        tr.appendChild(tdCost);

        const tdSale = document.createElement('td');
        const saleInput = document.createElement('input');
        saleInput.type = 'number';
        saleInput.className = 'form-control form-control-sm price-input bg-light';
        saleInput.value = toFixed2(row.sale_price);
        saleInput.step = '0.01';
        saleInput.min = '0';
        saleInput.readOnly = true;
        saleInput.tabIndex = -1;
        saleInput.style.cursor = 'not-allowed';
        saleInput.title = 'اضغط زر «تعديل» للتسعير';
        tdSale.appendChild(saleInput);
        tr.appendChild(tdSale);

        const tdMin = document.createElement('td');
        const minInput = document.createElement('input');
        minInput.type = 'number';
        minInput.className = 'form-control form-control-sm price-input bg-light';
        minInput.value = toFixed2(row.min_price);
        minInput.step = '0.01';
        minInput.min = '0';
        minInput.readOnly = true;
        minInput.tabIndex = -1;
        minInput.style.cursor = 'not-allowed';
        minInput.title = 'الحد الأدنى محسوب تلقائيًا من فاتورة الشراء';
        tdMin.appendChild(minInput);
        tr.appendChild(tdMin);

        const tdMax = document.createElement('td');
        const maxInput = document.createElement('input');
        maxInput.type = 'number';
        maxInput.className = 'form-control form-control-sm price-input bg-light';
        maxInput.value = toFixed2(row.max_price);
        maxInput.step = '0.01';
        maxInput.min = '0';
        maxInput.readOnly = true;
        maxInput.tabIndex = -1;
        maxInput.style.cursor = 'not-allowed';
        maxInput.title = 'اضغط زر «تعديل» للتسعير';
        tdMax.appendChild(maxInput);
        tr.appendChild(tdMax);

        const tdActions = document.createElement('td');
        const actionsWrap = document.createElement('div');
        actionsWrap.className = 'd-flex gap-1 justify-content-center';

        const btnEdit = document.createElement('button');
        btnEdit.type = 'button';
        btnEdit.className = 'btn btn-info btn-action';
        btnEdit.innerHTML = '<i class="bi bi-pencil"></i> تعديل';
        btnEdit.title = 'تعديل سعر البيع والحد الأعلى';
        if (qty <= 0) {
            btnEdit.disabled = true;
            btnEdit.title = 'لا يوجد رصيد لتعديل التسعير';
        }
        btnEdit.addEventListener('click', () => openPricingEdit(row, tr));
        actionsWrap.appendChild(btnEdit);

        const btnSort = document.createElement('button');
        btnSort.type = 'button';
        btnSort.className = 'btn btn-warning btn-action';
        btnSort.innerHTML = '<i class="bi bi-scissors"></i> فرز';
        btnSort.title = 'فرز / تحويل وحدات';
        if (qty <= 0) {
            btnSort.disabled = true;
            btnSort.title = 'لا يوجد رصيد للفرز';
        }
        btnSort.addEventListener('click', () => openSortingFromBalance(row));
        actionsWrap.appendChild(btnSort);

        /* ============================================================
           ✅ زر "عكس الفرز" — يظهر دائمًا للصفوف المفرزة
           سواء كان الفلتر مفعّلًا (فاتورة محددة) أم لا (كل الأرصدة)
           ============================================================ */
        const sortDocNumber = resolveSortDocumentNumber(row);
        const isSortedRow = isSortedBalanceRow(row, sortDocNumber);

        if (isSortedRow) {
            const btnReverse = document.createElement('button');
            btnReverse.type = 'button';
            btnReverse.className = 'btn btn-outline-warning btn-action';
            btnReverse.innerHTML = '<i class="bi bi-arrow-counterclockwise"></i> عكس';

            if (sortDocNumber) {
                btnReverse.title = `عكس فرز ${sortDocNumber}`;
                btnReverse.addEventListener('click', () => reverseSorting(sortDocNumber));
            } else {
                btnReverse.title = 'رقم مستند الفرز غير متوفر لهذا الصف';
                btnReverse.disabled = true;
            }

            actionsWrap.appendChild(btnReverse);
        }

        tdActions.appendChild(actionsWrap);
        tr.appendChild(tdActions);

        fragment.appendChild(tr);
    });

    tbody.appendChild(fragment);
}

async function updatePricingInline(rowData, changes) {
    const toNullable = (v) => {
        const n = Number(v);
        return (v === '' || v === null || v === undefined || isNaN(n) || n <= 0) ? null : n;
    };

    const saleValue = changes.sale_price !== undefined ? changes.sale_price : rowData.sale_price;
    const minValue = changes.min_price !== undefined ? changes.min_price : rowData.min_price;
    const maxValue = changes.max_price !== undefined ? changes.max_price : rowData.max_price;

    const payload = {
        item_id: rowData.item_id,
        warehouse_id: rowData.warehouse_id,
        unit_id: rowData.unit_id || null,
        supplier_account_id: rowData.supplier_account_id || null,
        sale_price: toNullable(saleValue),
        min_price: toNullable(minValue),
        max_price: toNullable(maxValue),
    };

    const sale = payload.sale_price;
    const min = payload.min_price;
    const max = payload.max_price;

    if (min !== null && max !== null && min > max) {
        notify(`الحد الأدنى (${min}) أكبر من الحد الأعلى (${max})`, 'warning');
        return false;
    }
    if (sale !== null && min !== null && sale < min) {
        notify(`سعر البيع (${sale}) أقل من الحد الأدنى (${min})`, 'warning');
        return false;
    }
    if (sale !== null && max !== null && sale > max) {
        notify(`سعر البيع (${sale}) أكبر من الحد الأعلى (${max})`, 'warning');
        return false;
    }

    try {
        await apiSend('/operation/movements/helpers/pricing', 'PUT', payload);

        rowData.sale_price = payload.sale_price ?? 0;
        rowData.min_price = payload.min_price ?? 0;
        rowData.max_price = payload.max_price ?? 0;

        const key = (r) => [r.item_id ?? '', r.type_id ?? '', r.warehouse_id ?? '', r.unit_id ?? ''].join('|');
        const targetKey = [rowData.item_id ?? '', rowData.type_id ?? '', rowData.warehouse_id ?? '', rowData.unit_id ?? ''].join('|');
        const cached = stockBalancesForPricing.find(r => key(r) === targetKey);
        if (cached) {
            cached.sale_price = rowData.sale_price;
            cached.min_price = rowData.min_price;
            cached.max_price = rowData.max_price;
        }

        notify('تم تحديث التسعير', 'success');
        return true;
    } catch (e) {
        console.error('updatePricingInline failed:', e);
        notify(e.message, 'danger');
        return false;
    }
}

/* =========================================================================
   مودال تعديل التسعير
   ========================================================================= */

let activePricingBalance = null;
let activePricingRowEl = null;

function openPricingEdit(rowData, rowEl) {
    activePricingBalance = rowData;
    activePricingRowEl = rowEl || null;

    document.getElementById('pricingItemName').textContent = rowData.item_name || '—';
    document.getElementById('pricingWarehouseName').textContent = rowData.warehouse_name || '—';
    document.getElementById('pricingUnitCost').textContent = formatMoney(rowData.unit_cost);
    document.getElementById('pricingMinPrice').textContent = formatMoney(rowData.min_price);

    document.getElementById('pricingSalePrice').value = toFixed2(rowData.sale_price);
    document.getElementById('pricingMaxPrice').value = toFixed2(rowData.max_price);

    pricingEditModal?.show();

    setTimeout(() => document.getElementById('pricingSalePrice')?.focus(), 400);
}

async function savePricingEdit() {
    if (!activePricingBalance) return;

    const btn = document.getElementById('btnSavePricing');
    if (btn) btn.disabled = true;

    try {
        const sale = parseFloat(document.getElementById('pricingSalePrice').value);
        const max = parseFloat(document.getElementById('pricingMaxPrice').value);

        const ok = await updatePricingInline(activePricingBalance, {
            sale_price: isNaN(sale) ? 0 : sale,
            max_price: isNaN(max) ? 0 : max,
        });

        if (!ok) return;

        if (activePricingRowEl) {
            const priceInputs = activePricingRowEl.querySelectorAll('input.price-input');
            if (priceInputs[0]) priceInputs[0].value = toFixed2(activePricingBalance.sale_price);
            if (priceInputs[1]) priceInputs[1].value = toFixed2(activePricingBalance.min_price);
            if (priceInputs[2]) priceInputs[2].value = toFixed2(activePricingBalance.max_price);
        }

        pricingEditModal?.hide();
    } finally {
        if (btn) btn.disabled = false;
    }
}

/* =========================================================================
   حذف الصنف
   ========================================================================= */

async function deleteItemFromPricingModal() {
    if (!activePricingBalance?.item_id) return;

    const itemId = activePricingBalance.item_id;
    const itemName = activePricingBalance.item_name || `#${itemId}`;
    const qty = Number(activePricingBalance.quantity) || 0;

    const ok = await movementConfirm(
        `الصنف "${itemName}" له رصيد حالي ${qty}.\n\n` +
        `حذف الصنف نهائيًا يستلزم ألا يكون مرتبطًا بأي فاتورة أو حركة.\n` +
        `إذا كان مرتبطًا، يمكنك تعطيله بدلًا من ذلك (يختفي من الشاشة، والبيانات التاريخية تبقى سليمة).\n\n` +
        `متابعة؟`,
        { title: 'حذف / تعطيل الصنف', okText: 'متابعة', danger: true }
    );
    if (!ok) return;

    const btn = document.getElementById('btnDeleteItemFromPricing');
    if (btn) btn.disabled = true;

    try {
        const r = await apiSend(`/setting/inventory/items/${itemId}`, 'DELETE', {});
        notify(r.message || 'تم حذف الصنف نهائيًا', 'success');
        pricingEditModal?.hide();
        stockBalancesPricingStale = true;
        await loadStockBalances();
    } catch (deleteErr) {
        try {
            const deactivate = await movementConfirm(
                `لا يمكن حذف الصنف "${itemName}" نهائيًا:\n\n${deleteErr.message}\n\n` +
                `هل تريد تعطيله بدلًا من ذلك؟\n` +
                `• سيختفي من قوائم الاختيار والأرصدة\n` +
                `• الفواتير والقيود والحركات التاريخية تبقى سليمة 100%`,
                { title: 'تعطيل الصنف بدلًا من الحذف', okText: 'تعطيل الصنف', cancelText: 'إلغاء', danger: false }
            );

            if (!deactivate) { notify('تم إلغاء العملية', 'info'); return; }

            await apiSend(`/setting/inventory/items/${itemId}/toggle-status`, 'PATCH', {});
            notify('تم تعطيل الصنف — سيختفي من الأرصدة', 'success');
            pricingEditModal?.hide();
            stockBalancesPricingStale = true;
            await loadStockBalances();
        } catch (deactivateErr) {
            notify(deactivateErr.message, 'danger');
        }
    } finally {
        if (btn) btn.disabled = false;
    }
}

/* =========================================================================
   الفرز من الأرصدة
   ========================================================================= */

function sortingUnitFactor(fromUnit, toUnit) {
    if (!fromUnit || !toUnit) return null;
    if ((fromUnit.unit_type || '') === 'weight' && (toUnit.unit_type || '') === 'weight') {
        const gf = parseFloat(fromUnit.conversion_factor);
        const gt = parseFloat(toUnit.conversion_factor);
        if (gf > 0 && gt > 0) return gf / gt;
    }
    return null;
}

function applySortingUnitConversion() {
    const fromSel = document.getElementById('sortingFromUnit');
    const toSel = document.getElementById('sortingToUnit');
    const inQtyEl = document.getElementById('sortingInputQty');
    const outEl = document.getElementById('sortingOutputQty');
    if (!fromSel || !toSel || !inQtyEl || !outEl) return;

    const fromUnit = (cache.units || []).find(u => String(u.UnitID) === String(fromSel.value));
    const toUnit = (cache.units || []).find(u => String(u.UnitID) === String(toSel.value));
    const factor = sortingUnitFactor(fromUnit, toUnit);

    const inQty = parseFloat(inQtyEl.value) || 0;
    if (factor && inQty > 0 && outEl.dataset.userEdited !== '1') {
        const converted = inQty * factor;
        outEl.value = String(Math.round(converted * 1000) / 1000);
    }
    calculateSortingFromBalance();
}

function populateSortingUnitSelects(rowData) {
    const fromSel = document.getElementById('sortingFromUnit');
    const toSel = document.getElementById('sortingToUnit');
    if (!fromSel || !toSel) return;

    const units = cache.units || [];
    const classifiedUnits = units.filter(u => (u.unit_type || 'unclassified') !== 'unclassified');
    const toUnits = classifiedUnits.length ? classifiedUnits : units;

    fromSel.replaceChildren();
    toSel.replaceChildren();

    units.forEach(u => {
        const optFrom = document.createElement('option');
        optFrom.value = u.UnitID;
        optFrom.textContent = u.UnitName ?? '';
        fromSel.appendChild(optFrom);
    });

    toUnits.forEach(u => {
        const optTo = document.createElement('option');
        optTo.value = u.UnitID;
        optTo.textContent = u.UnitName ?? '';
        toSel.appendChild(optTo);
    });

    const rowUnitId = rowData.unit_id != null ? String(rowData.unit_id) : '';
    if (rowUnitId && units.some(u => String(u.UnitID) === rowUnitId)) {
        fromSel.value = rowUnitId;
        fromSel.disabled = true;
    } else if (units.length) {
        fromSel.value = units[0].UnitID;
        fromSel.disabled = false;
    }

    const pieceUnit = findDefaultPieceUnit();
    const fromId = String(fromSel.value);
    if (pieceUnit && String(pieceUnit.UnitID) !== fromId) {
        toSel.value = pieceUnit.UnitID;
    } else {
        const alternative = toUnits.find(u => String(u.UnitID) !== fromId);
        if (alternative) toSel.value = alternative.UnitID;
    }

    const ensureDifferent = (changedSel, otherSel) => {
        if (changedSel.value && changedSel.value === otherSel.value) {
            const alternative = units.find(u => String(u.UnitID) !== String(changedSel.value));
            if (alternative) otherSel.value = alternative.UnitID;
        }
    };

    fromSel.onchange = () => { ensureDifferent(fromSel, toSel); applySortingUnitConversion(); };
    toSel.onchange = () => { ensureDifferent(toSel, fromSel); applySortingUnitConversion(); };
}

function openSortingFromBalance(rowData) {
    activeSortingBalance = rowData;

    document.getElementById('sortingItemName').textContent = rowData.item_name || '—';
    document.getElementById('sortingTypeName').textContent = rowData.type_name || '—';
    document.getElementById('sortingWarehouseName').textContent = rowData.warehouse_name || '—';

    const supplierEl = document.getElementById('sortingSupplierName');
    if (supplierEl) {
        supplierEl.textContent = rowData.supplier_name || 'توريد عام';
        supplierEl.className = rowData.supplier_account_id ? '' : 'text-muted';
    }

    document.getElementById('sortingAvailable').textContent = formatMoney(rowData.quantity);
    document.getElementById('sortingAvailableUnit').textContent = rowData.unit_name || '';
    document.getElementById('sortingUnitCost').textContent = formatMoney(rowData.unit_cost);

    populateSortingUnitSelects(rowData);

    const inQtyEl = document.getElementById('sortingInputQty');
    const outQtyEl = document.getElementById('sortingOutputQty');
    const saleEl = document.getElementById('sortingSalePrice');
    const minEl = document.getElementById('sortingMinPrice');
    const maxEl = document.getElementById('sortingMaxPrice');

    inQtyEl.value = rowData.quantity;
    outQtyEl.value = '';
    saleEl.value = '';
    minEl.value = '';
    maxEl.value = '';

    delete saleEl.dataset.userEdited;
    delete minEl.dataset.userEdited;
    delete maxEl.dataset.userEdited;
    delete outQtyEl.dataset.userEdited;

    applySortingUnitConversion();

    if (!saleEl.dataset.listenerAttached) {
        saleEl.addEventListener('input', () => saleEl.dataset.userEdited = '1');
        minEl.addEventListener('input', () => minEl.dataset.userEdited = '1');
        maxEl.addEventListener('input', () => maxEl.dataset.userEdited = '1');

        const clearEditedFlags = () => {
            delete saleEl.dataset.userEdited;
            delete minEl.dataset.userEdited;
            delete maxEl.dataset.userEdited;
            delete outQtyEl.dataset.userEdited;
        };

        inQtyEl.addEventListener('input', () => { clearEditedFlags(); applySortingUnitConversion(); });
        outQtyEl.addEventListener('input', () => { outQtyEl.dataset.userEdited = '1'; calculateSortingFromBalance(); });

        saleEl.dataset.listenerAttached = '1';
    }

    document.getElementById('sortingResultUnitCost').textContent = '0.00';
    document.getElementById('sortingResultTotal').textContent = '0.00';

    sortingFromBalanceModalInstance?.show();

    setTimeout(() => outQtyEl?.focus(), 400);
}

function calculateSortingFromBalance() {
    const saleInput = document.getElementById('sortingSalePrice');
    const minInput = document.getElementById('sortingMinPrice');
    const maxInput = document.getElementById('sortingMaxPrice');
    const resultUnitCostEl = document.getElementById('sortingResultUnitCost');
    const resultTotalEl = document.getElementById('sortingResultTotal');

    if (!activeSortingBalance) return;

    const inputQty = parseFloat(document.getElementById('sortingInputQty').value) || 0;
    const outputQty = parseFloat(document.getElementById('sortingOutputQty').value) || 0;
    const kgCost = parseFloat(activeSortingBalance.unit_cost) || 0;

    if (inputQty <= 0 || outputQty <= 0 || kgCost <= 0) {
        resultUnitCostEl.textContent = '0.00';
        resultTotalEl.textContent = '0.00';

        if (saleInput.dataset.userEdited !== '1') saleInput.value = '';
        if (minInput.dataset.userEdited !== '1') minInput.value = '';
        if (maxInput.dataset.userEdited !== '1') maxInput.value = '';

        return;
    }

    const totalCost = inputQty * kgCost;
    const unitCost = totalCost / outputQty;

    resultUnitCostEl.textContent = formatMoney(unitCost);
    resultTotalEl.textContent = formatMoney(totalCost);

    if (saleInput.dataset.userEdited !== '1') saleInput.value = (unitCost * (1 + DEFAULT_PROFIT_MARGIN)).toFixed(2);
    if (minInput.dataset.userEdited !== '1') minInput.value = unitCost.toFixed(2);
    if (maxInput.dataset.userEdited !== '1') maxInput.value = (unitCost * (1 + DEFAULT_PROFIT_MARGIN * 2)).toFixed(2);
}

async function saveSortingFromBalance() {
    if (!activeSortingBalance) return;

    const inputQty = parseFloat(document.getElementById('sortingInputQty').value) || 0;
    const outputQty = parseFloat(document.getElementById('sortingOutputQty').value) || 0;

    if (inputQty <= 0) { notify('الكمية المصدر يجب أن تكون أكبر من صفر', 'warning'); return; }
    if (outputQty <= 0) { notify('الكمية الناتجة يجب أن تكون أكبر من صفر', 'warning'); return; }

    const fromSel = document.getElementById('sortingFromUnit');
    const toSel = document.getElementById('sortingToUnit');
    const fromUnitId = fromSel ? parseInt(fromSel.value) : activeSortingBalance.unit_id;
    const toUnitId = toSel ? parseInt(toSel.value) : null;

    if (!fromUnitId || !toUnitId) { notify('يجب تحديد وحدة المصدر ووحدة الناتج', 'warning'); return; }
    if (fromUnitId === toUnitId) { notify('وحدة المصدر ووحدة الناتج يجب أن تكونا مختلفتين', 'warning'); return; }

    const batchIdToUse = activeSortingBalance.batch_id || null;

    if (!batchIdToUse) {
        const rowUnitId = activeSortingBalance.unit_id != null ? parseInt(activeSortingBalance.unit_id) : null;
        if (fromUnitId === rowUnitId && inputQty > Number(activeSortingBalance.quantity)) {
            notify(`الكمية المتاحة (${formatMoney(activeSortingBalance.quantity)}) أقل من المطلوب`, 'warning');
            return;
        }
    }

    const kgCost = parseFloat(activeSortingBalance.unit_cost) || 0;
    const unitCost = (inputQty * kgCost) / outputQty;
    const salePrice = parseFloat(document.getElementById('sortingSalePrice').value) || 0;

    if (salePrice > 0 && unitCost > 0 && salePrice < unitCost) {
        const deficit = ((unitCost - salePrice) / unitCost * 100).toFixed(1);
        const confirmed = await movementConfirm(
            `⚠️ تحذير: سعر البيع (${formatMoney(salePrice)}) أقل من تكلفة الوحدة الناتجة (${formatMoney(unitCost)}) بنسبة ${deficit}%.\n\nهل تريد المتابعة؟`,
            { title: 'تحذير تسعير', okText: 'متابعة', danger: true }
        );
        if (!confirmed) return;
    }

    const payload = {
        item_id: activeSortingBalance.item_id,
        type_id: activeSortingBalance.type_id,
        warehouse_id: activeSortingBalance.warehouse_id,
        input_unit_id: fromUnitId,
        output_unit_id: toUnitId,
        input_quantity: inputQty,
        output_quantity: outputQty,
        code: activeSortingBalance.code || null,
        supplier_account_id: activeSortingBalance.supplier_account_id || null,
        sale_price: parseFloat(document.getElementById('sortingSalePrice').value) || null,
        min_price: parseFloat(document.getElementById('sortingMinPrice').value) || null,
        max_price: parseFloat(document.getElementById('sortingMaxPrice').value) || null,
        batch_id: batchIdToUse,
    };

    const btn = document.getElementById('btnSaveSorting');
    if (btn) btn.disabled = true;

    try {
        await apiSend('/operation/movements/sort', 'POST', payload);

        notify('تم الفرز بنجاح', 'success');
        sortingFromBalanceModalInstance?.hide();

        stockBalancesPricingStale = true;
        balancesLoaded = false;
        setTimeout(() => loadStockBalances(), 400);
    } catch (e) {
        notify(e.message, 'danger');
    } finally {
        if (btn) btn.disabled = false;
    }
}

/* ═══════════════════════════════════════════════════════════
   تصدير الدوال
   ═══════════════════════════════════════════════════════════ */

Object.assign(window, {
    startSupplyMovement,
    startIssueMovement,
    searchMovements,
    saveMovement,
    cancelMovement,
    printMovement,
    addMovementRow,
    calculateMovementRow,
    calculateMovementTotal,
    validateSalePrice,

    movementItemKeyDown,
    movementTypeKeyDown,
    movementWarehouseRowKeyDown,
    movementWarehouseHeaderKeyDown,
    movementUnitKeyDown,

    movementItemInput,
    movementTypeInput,
    movementWarehouseInput,
    movementUnitInput,

    openMovementItemModal,
    openMovementTypeModal,
    openMovementWarehouseModal,
    openMovementUnitModal,

    searchMovementItems,
    searchMovementTypes,
    searchMovementWarehouses,
    searchMovementUnits,

    selectMovementItem,
    selectMovementType,
    selectMovementWarehouse,
    selectMovementUnit,

    loadMovement,
    clearMovementForm,
    setMovementMode,

    loadStockBalances,
    filterStockBalances,
    renderStockBalances,
    updatePricingInline,
    openPricingEdit,
    savePricingEdit,

    openSortingFromBalance,
    populateSortingUnitSelects,
    calculateSortingFromBalance,
    saveSortingFromBalance,

    openInvoicesPicker,
    loadInvoicesForBalances,
    renderInvoicesForBalances,
    applyInvoiceFilter,
    clearInvoiceFilter,

    reverseSorting,

    findDefaultPieceUnit,
    isKiloUnit,
    deleteItemFromPricingModal,

    // ✅ جديدة — قد تحتاجها للاختبار في Console
    resolveSortDocumentNumber,
    isSortedBalanceRow,
});