// resources/js/pages/purchase-distribution.js
import { typeLabel, nextOtherCustomerRow, copyRowSettings, participantsAfterPicker } from './purchase-distribution-logic.js';

let BootstrapModal = null;
async function ensureBootstrap() {
    if (BootstrapModal) return BootstrapModal;
    if (window.bootstrap?.Modal) { BootstrapModal = window.bootstrap.Modal; return BootstrapModal; }
    try { const m = await import('bootstrap'); BootstrapModal = m.Modal; return BootstrapModal; }
    catch (e) { console.error('[dist] Bootstrap غير متاح:', e); return null; }
}

document.addEventListener('DOMContentLoaded', () => {

    const ROUTES = {
        invoices: '/operation/purchases/distribution/invoices',
        items: (id) => `/operation/purchases/distribution/invoices/${id}/items`,
        customers: '/operation/purchases/distribution/customers',
        save: '/operation/purchases/distribution/save',
        show: (id) => `/operation/purchases/distribution/${id}`,
    };
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

    let rowSeq = 0;
    const nextRowId = () => `temp-${++rowSeq}`;

    const state = {
        distributionId: null,
        invoices: {},
        invoiceRows: [],
        selectedInvoiceIds: new Set(),
        activeInvoiceId: null,
        customerInfo: {},
        rowsByItem: {},
        unitsCache: null,
        typesCache: null,
        countingUnitMissingWarned: false,
        modalItemId: null,
        modalInvoiceId: null,
        // العملاء المشاركون في التوزيع (يُختارون مرة واحدة وينتقلون بين كل الأصناف)
        participantCustomers: [],
        // المحددون حاليًا في نافذة اختيار العملاء (يبقى عبر البحث والتفريغ)
        pickerSelected: new Map(),
        // بعد الحفظ من المودال: لا يُنقل المشاركون للصنف التالي
        skipCarryForItemId: null,
        modalSaving: false,
    };

    const $ = (id) => document.getElementById(id);
    const num = (v) => { const n = parseFloat(v); return isNaN(n) ? 0 : n; };
    const fmt = (v, d = 2) => num(v).toFixed(d);
    const escapeHtml = (s) => String(s ?? '').replace(/[&<>"']/g, (c) =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const debounce = (fn, ms) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };

    // ============================================================
    // الوحدات: التصنيف المخزن unit_type هو المرجع (مطابق للخادم):
    //   - weight       : conversion_factor = عدد الجرامات للوحدة الواحدة
    //   - counting     : وزن الحبة يُدخل في صف التوزيع (unit_weight)
    //   - unclassified : لا تشارك في أي تحويل (تُستبعد من قائمة الوحدات)
    // ============================================================
    const unitById = (unitId) =>
        (state.unitsCache || []).find(x => String(x.UnitID) === String(unitId)) || null;

    const unitTypeOf = (unitId) => unitById(unitId)?.unit_type || 'unclassified';

    const isCountingUnitId = (unitId) => unitTypeOf(unitId) === 'counting';

    const isPieceUnitId = isCountingUnitId; // توثيق: وحدة العدّ = "الحبة/القطعة"

    const gramsForUnit = (unitId, pieceWeightGrams) => {
        const u = unitById(unitId);
        if (!u) return null;
        const t = u.unit_type || 'unclassified';
        if (t === 'counting') {
            const w = num(pieceWeightGrams);
            return w > 0 ? w : null;
        }
        if (t === 'weight') {
            const f = parseFloat(u.conversion_factor);
            return f > 0 ? f : null;
        }
        return null;
    };

    function batchUnitId(item) {
        return item?.unit_id ?? null;
    }

    function defaultCountingUnitId(item) {
        const activeCounting = (state.unitsCache || []).find(
            u => (u.is_active === undefined || parseInt(u.is_active, 10) === 1 || u.is_active === true)
                && (u.unit_type || 'unclassified') === 'counting'
        );
        if (activeCounting) return activeCounting.UnitID;

        if (!state.countingUnitMissingWarned) {
            state.countingUnitMissingWarned = true;
            toastWarning('لا توجد وحدة عدّ (نوعها "عدّ") نشطة في شاشة الوحدات — تم استخدام وحدة الدفعة مؤقتاً.');
        }
        return batchUnitId(item);
    }

    async function ensureUnitsCache() {
        if (state.unitsCache) return state.unitsCache;
        try {
            const res = await fetch('/setting/inventory/units/list?full=1', {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const json = await res.json();
            state.unitsCache = Array.isArray(json.data) ? json.data : [];
        } catch (e) {
            state.unitsCache = [];
        }
        return state.unitsCache;
    }

    async function ensureTypesCache() {
        if (state.typesCache) return state.typesCache;
        try {
            const res = await fetch('/setting/inventory/types/list?full=1', {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const json = await res.json();
            state.typesCache = Array.isArray(json.data) ? json.data : [];
        } catch (e) {
            state.typesCache = [];
        }
        return state.typesCache;
    }

    function chosenUnitIdForRow(row, item) {
        return row?.unitId ?? defaultCountingUnitId(item) ?? batchUnitId(item) ?? null;
    }

    function availableUnitOptions(item) {
        const base = batchUnitId(item);
        const all = state.unitsCache || [];
        const baseType = base !== null ? unitTypeOf(base) : 'unclassified';
        const out = [];
        (all || []).forEach(u => {
            const uid = u.UnitID;
            if (String(uid) === String(base)) { out.push(u); return; }
            if (baseType === 'unclassified') return;
            const t = u.unit_type || 'unclassified';
            if (t === 'unclassified') return;
            if (t === 'weight' && !(parseFloat(u.conversion_factor) > 0)) return;
            out.push(u);
        });
        if (!out.length && base !== null) {
            out.push({ UnitID: base, UnitName: item.unit_name || '' });
        }
        return out;
    }

    async function api(url, opts = {}) {
        const res = await fetch(url, {
            ...opts,
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrf,
                ...(opts.headers || {}),
            },
        });
        const text = await res.text();
        let data;
        try { data = text ? JSON.parse(text) : {}; }
        catch { data = { message: text || `HTTP ${res.status}` }; }
        if (!res.ok) throw new Error(data.message || `HTTP ${res.status}`);
        return data;
    }

    function showToast(msg, type = 'info') {
        if (typeof window.showSystemToast === 'function') {
            window.showSystemToast(msg, type);
            return;
        }
        console.log(`[dist:${type}] ${msg}`);
    }
    const toastSuccess = (m) => showToast(m, 'success');
    const toastError = (m) => showToast(m, 'danger');
    const toastWarning = (m) => showToast(m, 'warning');
    const toastInfo = (m) => showToast(m, 'info');

    async function confirmDialog(msg, opts = {}) {
        if (typeof window.appConfirm === 'function') {
            try { return await window.appConfirm(msg, opts); }
            catch (e) { console.warn('[dist] appConfirm فشل، استخدام confirm الأصلي', e); }
        }
        return window.confirm(msg);
    }

    function updateModeBadge() {
        const badge = $('distributionModeBadge');
        if (!badge) return;
        if (state.distributionId) {
            badge.className = 'badge bg-warning-subtle text-warning';
            badge.innerHTML = `<i class="bi bi-pencil-square me-1"></i> وضع التعديل`;
        } else {
            badge.className = 'badge bg-success-subtle text-success';
            badge.innerHTML = `<i class="bi bi-plus-circle me-1"></i> توزيع جديد`;
        }
    }

    const mainTabsEl = document.getElementById('mainTabs');
    const mainTabsPanes = mainTabsEl ? {
        distribute: document.getElementById('tab-distribute'),
        issue: document.getElementById('tab-issue'),
        history: document.getElementById('tab-history'),
    } : null;

    function activateMainTab(name) {
        if (!mainTabsEl || !mainTabsPanes?.[name]) return;
        mainTabsEl.querySelectorAll('.nav-link').forEach(t => {
            const active = t.dataset.tab === name;
            t.classList.toggle('active', active);
            t.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        Object.entries(mainTabsPanes).forEach(([k, el]) => {
            el?.classList.toggle('d-none', k !== name);
        });
        try {
            const url = new URL(window.location);
            url.searchParams.set('tab', name);
            window.history.replaceState({}, '', url);
        } catch (e) { }
    }

    if (mainTabsEl) {
        mainTabsEl.querySelectorAll('.nav-link').forEach(btn => {
            btn.addEventListener('click', () => activateMainTab(btn.dataset.tab));
        });
        const urlTab = new URLSearchParams(location.search).get('tab');
        if (urlTab && mainTabsPanes[urlTab]) activateMainTab(urlTab);
    }

    function findEmptyAllocations() {
        const empty = [];
        Object.entries(state.rowsByItem).forEach(([itemId, rows]) => {
            (rows || []).forEach(r => {
                if (r.isInvoiced) return; // الصفوف المفوترة لا تُعتبر "فارغة"
                if (num(r.quantity) <= 0 || num(r.quantityBase) <= 0) {
                    empty.push({ itemId: parseInt(itemId, 10), custId: parseInt(r.customerId, 10), rowId: r.rowId });
                }
            });
        });
        return empty;
    }

    function getEmptyCustomersForItem(itemId) {
        const rows = state.rowsByItem[itemId] || [];
        const names = [];
        rows.forEach(r => {
            if (num(r.quantity) <= 0 || num(r.quantityBase) <= 0) {
                const info = state.customerInfo[r.customerId];
                names.push(info?.name || `#${r.customerId}`);
            }
        });
        return names;
    }

    function removeEmptyCustomersForItem(itemId) {
        const rows = state.rowsByItem[itemId] || [];
        const before = rows.length;
        const kept = rows.filter(r => r.isInvoiced || (num(r.quantity) > 0 && num(r.quantityBase) > 0));
        const removedCount = before - kept.length;
        if (kept.length === 0) {
            delete state.rowsByItem[itemId];
        } else {
            state.rowsByItem[itemId] = kept;
        }
        pruneOrphanCustomers();
        return removedCount;
    }

    function pruneOrphanCustomers() {
        const inUse = new Set();
        Object.values(state.rowsByItem).forEach(rows =>
            (rows || []).forEach(r => inUse.add(String(r.customerId))));
        Object.keys(state.customerInfo).forEach(cid => {
            if (!inUse.has(String(cid))) delete state.customerInfo[cid];
        });
    }

    function findItem(movementDetailId) {
        for (const invId in state.invoices) {
            const found = (state.invoices[invId].items || []).find(it => it.id == movementDetailId);
            if (found) return found;
        }
        return null;
    }

    function findInvoiceOfItem(movementDetailId) {
        for (const invId in state.invoices) {
            if ((state.invoices[invId].items || []).some(it => it.id == movementDetailId)) {
                return state.invoices[invId];
            }
        }
        return null;
    }

    // ============================================================
    // مودال الفواتير
    // ============================================================
    let invoiceModalInstance = null;

    async function openInvoiceModal() {
        const modalEl = $('invoicePickerModal');
        if (!modalEl) return;
        const Modal = await ensureBootstrap();
        if (Modal) {
            if (!invoiceModalInstance) invoiceModalInstance = new Modal(modalEl);
            invoiceModalInstance.show();
        } else {
            modalEl.style.display = 'block';
            modalEl.classList.add('show');
            document.body.classList.add('modal-open');
        }
        state.selectedInvoiceIds.clear();
        loadInvoices();
    }

    function hideInvoiceModal() {
        const modalEl = $('invoicePickerModal');
        if (invoiceModalInstance) invoiceModalInstance.hide();
        else if (modalEl) {
            modalEl.style.display = 'none';
            modalEl.classList.remove('show');
            document.body.classList.remove('modal-open');
            document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
        }
    }

    $('btnPickInvoice')?.addEventListener('click', openInvoiceModal);
    $('btnAddInvoice')?.addEventListener('click', openInvoiceModal);
    document.querySelectorAll('#invoicePickerModal [data-bs-dismiss="modal"]').forEach(btn =>
        btn.addEventListener('click', hideInvoiceModal));

    if ($('invoiceFilterDateFrom')) {
        $('invoiceFilterDateFrom').value = new Date().toISOString().slice(0, 10);
    }

    $('invoiceFilterDateFrom')?.addEventListener('change', loadInvoices);
    $('invoiceFilterDateTo')?.addEventListener('change', loadInvoices);
    $('invoiceFilterWarehouse')?.addEventListener('change', loadInvoices);
    $('invoiceFilterStatus')?.addEventListener('change', loadInvoices);
    $('invoiceFilterNumber')?.addEventListener('input', debounce(loadInvoices, 400));
    $('invoiceFilterSupplier')?.addEventListener('input', debounce(loadInvoices, 400));
    $('invoiceClearBtn')?.addEventListener('click', () => {
        if ($('invoiceFilterDateFrom')) $('invoiceFilterDateFrom').value = '';
        if ($('invoiceFilterDateTo')) $('invoiceFilterDateTo').value = '';
        if ($('invoiceFilterNumber')) $('invoiceFilterNumber').value = '';
        if ($('invoiceFilterSupplier')) $('invoiceFilterSupplier').value = '';
        if ($('invoiceFilterWarehouse')) $('invoiceFilterWarehouse').value = '';
        if ($('invoiceFilterStatus')) $('invoiceFilterStatus').value = 'posted';
        loadInvoices();
    });

    $('invoiceSelectAllBtn')?.addEventListener('click', () => {
        (state.invoiceRows || []).forEach(inv => {
            if (inv.eligible && !state.invoices[inv.id]) {
                state.selectedInvoiceIds.add(Number(inv.id));
            }
        });
        renderInvoiceRows(state.invoiceRows || []);
    });

    $('invoiceClearSelectionBtn')?.addEventListener('click', () => {
        state.selectedInvoiceIds.clear();
        renderInvoiceRows(state.invoiceRows || []);
    });

    $('invoiceAddSelectedBtn')?.addEventListener('click', addSelectedInvoices);

    async function loadInvoices() {
        $('invoiceLoading')?.classList.remove('d-none');
        $('invoiceEmpty')?.classList.add('d-none');
        $('invoiceError')?.classList.add('d-none');
        const wrap = $('invoiceTableWrapper');
        if (wrap) wrap.style.opacity = '0.4';
        try {
            const params = new URLSearchParams({
                date_from: $('invoiceFilterDateFrom')?.value || '',
                date_to: $('invoiceFilterDateTo')?.value || '',
                invoice_number: $('invoiceFilterNumber')?.value.trim() || '',
                supplier: $('invoiceFilterSupplier')?.value.trim() || '',
                warehouse_id: $('invoiceFilterWarehouse')?.value || '',
                status: $('invoiceFilterStatus')?.value || 'posted',
            });
            const res = await api(`${ROUTES.invoices}?${params}`);
            const rows = res.data || [];
            state.invoiceRows = rows;

            // إبقاء التحديد على الفواتير الظاهرة فقط
            const visibleIds = new Set(rows.map(r => Number(r.id)));
            state.selectedInvoiceIds = new Set(
                [...state.selectedInvoiceIds].filter(id => visibleIds.has(id))
            );

            renderInvoiceRows(rows);
        } catch (e) {
            const errEl = $('invoiceError');
            if (errEl) {
                errEl.innerHTML = `<i class="bi bi-exclamation-triangle me-1"></i> ${escapeHtml('فشل: ' + e.message)}`;
                errEl.classList.remove('d-none');
            }
        } finally {
            $('invoiceLoading')?.classList.add('d-none');
            if (wrap) wrap.style.opacity = '1';
        }
    }

    function updateInvoiceSelectionSummary() {
        const rows = (state.invoiceRows || []).filter(
            inv => state.selectedInvoiceIds.has(Number(inv.id)) && inv.eligible && !state.invoices[inv.id]
        );
        const count = rows.length;
        const lots = rows.reduce((s, r) => s + (parseInt(r.items_count, 10) || 0), 0);
        const available = rows.reduce((s, r) => s + num(r.available_quantity), 0);
        const currencies = [...new Set(rows.map(r => r.currency_code).filter(Boolean))];

        const summaryEl = $('invoiceSelectionSummary');
        if (summaryEl) {
            summaryEl.textContent = count
                ? `المختار: ${count} فاتورة — أصناف متاحة: ${lots} — الكمية المتاحة: ${fmt(available, 3)}${currencies.length ? ' — ' + currencies.join('، ') : ''}`
                : 'لم يتم تحديد أي فاتورة.';
        }

        const btn = $('invoiceAddSelectedBtn');
        if (btn) {
            btn.disabled = count === 0;
            btn.innerHTML = `<i class="bi bi-plus-circle me-1"></i> إضافة المحدد (${count})`;
        }
    }

    function renderInvoiceRows(rows) {
        const body = $('invoiceTableBody');
        if (!body) return;
        body.innerHTML = '';
        if (!rows.length) {
            $('invoiceEmpty')?.classList.remove('d-none');
            updateInvoiceSelectionSummary();
            return;
        }
        rows.forEach((inv, i) => {
            const id = Number(inv.id);
            const already = !!state.invoices[inv.id];
            const eligible = !!inv.eligible && !already;
            const checked = already || state.selectedInvoiceIds.has(id);

            const tr = document.createElement('tr');
            if (checked) tr.classList.add(eligible ? 'table-primary' : 'table-secondary');
            else if (!inv.eligible) tr.classList.add('table-secondary');

            const statusBadge = already
                ? '<span class="badge bg-success-subtle text-success">مضافة</span>'
                : (inv.eligible
                    ? '<span class="badge bg-success-subtle text-success">مؤهلة</span>'
                    : `<span class="badge bg-secondary-subtle text-secondary">${escapeHtml(inv.ineligible_reason || 'غير مؤهلة')}</span>`);

            tr.innerHTML = `
                <td class="text-center">
                    <input type="checkbox" class="form-check-input invoice-pick-cb" data-inv-id="${id}"
                        ${checked ? 'checked' : ''} ${eligible ? '' : 'disabled'}>
                </td>
                <td class="text-muted text-center">${i + 1}</td>
                <td class="fw-semibold">${escapeHtml(inv.invoice_number ?? inv.id)}</td>
                <td class="text-muted text-center">${escapeHtml(inv.invoice_date ?? '—')}</td>
                <td>${escapeHtml(inv.supplier ?? '—')}</td>
                <td class="small text-muted">${escapeHtml(inv.warehouse ?? '—')}</td>
                <td class="text-center small">${escapeHtml(inv.currency_code || '—')}</td>
                <td class="text-end" dir="ltr">${fmt(inv.total)}</td>
                <td class="text-end small ${num(inv.available_quantity) > 0 ? 'text-success' : 'text-danger'}" dir="ltr">
                    ${fmt(inv.available_quantity, 3)}
                </td>
                <td class="text-center">${statusBadge}</td>
            `;

            const cb = tr.querySelector('.invoice-pick-cb');
            cb?.addEventListener('change', () => {
                if (cb.checked) state.selectedInvoiceIds.add(id);
                else state.selectedInvoiceIds.delete(id);
                tr.classList.toggle('table-primary', cb.checked);
                updateInvoiceSelectionSummary();
            });

            body.appendChild(tr);
        });

        updateInvoiceSelectionSummary();
    }

    async function loadInvoiceIntoState(inv, { silent = false } = {}) {
        if (!inv || state.invoices[inv.id]) return true;
        try {
            const url = state.distributionId
                ? `${ROUTES.items(inv.id)}?exclude_distribution_id=${encodeURIComponent(state.distributionId)}`
                : ROUTES.items(inv.id);
            const res = await api(url);
            if (!res.success) {
                if (!silent) toastError(res.message || `تعذر تحميل أصناف الفاتورة ${inv.invoice_number}.`);
                return false;
            }
            state.invoices[inv.id] = {
                id: inv.id,
                number: inv.invoice_number,
                date: inv.invoice_date,
                supplier: inv.supplier,
                warehouse: inv.warehouse || '',
                currency_code: inv.currency_code || null,
                items: res.data || [],
            };
            if (state.activeInvoiceId == null) state.activeInvoiceId = inv.id;
            (state.invoices[inv.id].items || []).forEach(it => ensureParticipantsOnItem(it.id));
            return true;
        } catch (e) {
            if (!silent) toastError(`فشل تحميل الفاتورة ${inv.invoice_number}: ${e.message}`);
            return false;
        }
    }

    async function addSelectedInvoices() {
        const rows = state.invoiceRows || [];
        const targets = rows.filter(
            inv => state.selectedInvoiceIds.has(Number(inv.id)) && inv.eligible && !state.invoices[inv.id]
        );

        if (!targets.length) {
            toastWarning('لم يتم تحديد أي فاتورة مؤهلة.');
            return;
        }

        const btn = $('invoiceAddSelectedBtn');
        const originalText = btn ? btn.innerHTML : '';

        if (btn) btn.disabled = true;

        let added = 0;
        let failed = 0;

        for (let i = 0; i < targets.length; i++) {
            const inv = targets[i];
            if (btn) {
                btn.innerHTML = `<span class="spinner-border spinner-border-sm me-2"></span> ${i + 1} / ${targets.length}`;
            }
            const ok = await loadInvoiceIntoState(inv);
            if (ok) {
                added++;
                state.selectedInvoiceIds.delete(Number(inv.id));
            } else {
                failed++;
            }
        }

        if (btn) {
            btn.disabled = false;
            btn.innerHTML = originalText;
        }

        hideInvoiceModal();
        renderTabs();
        renderItems();
        renderSummary();
        updateInvoiceSelectionSummary();

        if (added) toastSuccess(`أُضيفت ${added} فاتورة.`);
        if (failed) toastError(`تعذر تحميل ${failed} فاتورة — راجع الرسائل.`);
    }

    async function removeInvoice(invoiceId) {
        const inv = state.invoices[invoiceId];
        if (!inv) return;

        // حماية: منع حذف فاتورة تحتوي صفوفًا مفوترة
        const hasInvoicedRows = Object.keys(state.rowsByItem).some(mdId =>
            (inv.items || []).some(it => String(it.id) === String(mdId)) &&
            (state.rowsByItem[mdId] || []).some(r => r.isInvoiced)
        );
        if (hasInvoicedRows) {
            toastError(`لا يمكن حذف الفاتورة ${inv.number} — تحتوي على صفوف مفوترة بالفعل.`);
            return;
        }

        const hasAlloc = hasAllocationForInvoice(invoiceId);
        const msg = hasAlloc
            ? `الفاتورة ${inv.number} تحتوي على توزيعات. حذفها سيحذف كل توزيعاتها. متابعة؟`
            : `حذف الفاتورة ${inv.number}؟`;
        const ok = await confirmDialog(msg, {
            title: hasAlloc ? 'حذف فاتورة تحتوي توزيعات' : 'حذف فاتورة',
            okText: 'حذف', danger: true,
        });
        if (!ok) return;

        delete state.invoices[invoiceId];
        Object.keys(state.rowsByItem).forEach(mdId => {
            if ((inv.items || []).some(it => it.id == mdId)) {
                delete state.rowsByItem[mdId];
            }
        });
        pruneOrphanCustomers();

        if (state.activeInvoiceId == invoiceId) {
            const remaining = Object.keys(state.invoices);
            state.activeInvoiceId = remaining[0] || null;
        } else if (state.activeInvoiceId === 'all' && Object.keys(state.invoices).length === 0) {
            state.activeInvoiceId = null;
        }

        renderTabs();
        renderItems();
        renderSummary();
        toastInfo(`حُذفت الفاتورة ${inv.number}.`);
    }

    function hasAllocationForInvoice(invoiceId) {
        const inv = state.invoices[invoiceId];
        if (!inv) return false;
        return (inv.items || []).some(it => getAllocatedQty(it.id) > 0);
    }

    function renderTabs() {
        const box = $('invoicesTabsBox');
        if (!box) return;
        box.innerHTML = '';

        const invoices = Object.values(state.invoices);

        if (!invoices.length) {
            box.innerHTML = `
                <div class="text-muted small text-center w-100 py-2">
                    <i class="bi bi-inbox fs-4 d-block mb-1 opacity-50"></i>
                    لم تُضف فواتير بعد — اضغط «إضافة فاتورة» للبدء.
                </div>`;
            return;
        }

        if (invoices.length > 1) {
            const allModeActive = state.activeInvoiceId === 'all';
            const remainingItemsCount = invoices.reduce((sum, inv) =>
                sum + (inv.items || []).filter(it => num(it.available) - getAllocatedQty(it.id) > 0.000001).length, 0);

            const allBtn = document.createElement('button');
            allBtn.type = 'button';
            allBtn.className = `btn btn-sm ${allModeActive ? 'btn-primary' : 'btn-outline-primary'} d-flex align-items-center gap-2 me-1`;
            allBtn.innerHTML = `
                <i class="bi bi-collection"></i>
                <span class="fw-semibold">كل الأصناف</span>
                <span class="badge ${allModeActive ? 'bg-white text-primary' : 'bg-light text-dark border'}">${remainingItemsCount}</span>
            `;
            allBtn.addEventListener('click', () => {
                state.activeInvoiceId = 'all';
                renderTabs();
                renderItems();
            });
            box.appendChild(allBtn);
        }

        invoices.forEach(inv => {
            const distCount = (inv.items || []).filter(it => getAllocatedQty(it.id) > 0).length;
            const totalCount = (inv.items || []).length;

            let badgeClass = 'bg-secondary-subtle text-secondary';
            if (distCount === totalCount && totalCount > 0) badgeClass = 'bg-success-subtle text-success';
            else if (distCount > 0) badgeClass = 'bg-warning-subtle text-warning';

            const isActive = state.activeInvoiceId == inv.id;
            const supplier = inv.supplier || '—';

            const wrapper = document.createElement('div');
            wrapper.className = 'd-flex align-items-stretch flex-shrink-0';
            wrapper.innerHTML = `
                <button type="button"
                        class="btn btn-sm ${isActive ? 'btn-primary' : 'btn-outline-secondary'} d-flex align-items-center gap-2 rounded-end-0"
                        data-tab-id="${inv.id}">
                    <i class="bi bi-file-earmark-text"></i>
                    <span class="fw-semibold">${escapeHtml(inv.number)}</span>
                    <span class="badge ${isActive ? 'bg-white text-primary' : badgeClass}">
                        ${escapeHtml(supplier)}
                    </span>
                </button>
                <button type="button"
                        class="btn btn-sm ${isActive ? 'btn-primary' : 'btn-outline-secondary'} rounded-start-0 border-start-0 px-2"
                        data-close-id="${inv.id}" title="حذف الفاتورة" aria-label="حذف الفاتورة">
                    <i class="bi bi-x-lg"></i>
                </button>
            `;
            box.appendChild(wrapper);
        });

        box.querySelectorAll('button[data-tab-id]').forEach(btn => {
            btn.addEventListener('click', () => {
                state.activeInvoiceId = parseInt(btn.dataset.tabId, 10);
                renderTabs();
                renderItems();
            });
        });
        box.querySelectorAll('button[data-close-id]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                removeInvoice(btn.dataset.closeId);
            });
        });
    }

    $('itemsSearch')?.addEventListener('input', renderItems);
    $('itemsClearBtn')?.addEventListener('click', () => {
        if ($('itemsSearch')) {
            $('itemsSearch').value = '';
            renderItems();
        }
    });

    // الأصناف المعروضة حاليًا: أصناف الفاتورة النشطة أو كل الأصناف في وضع «كل الأصناف»
    function getVisibleItems() {
        if (state.activeInvoiceId === 'all') {
            const list = [];
            Object.values(state.invoices).forEach(inv => {
                (inv.items || []).forEach(item => list.push({ item, inv }));
            });
            return list;
        }

        const inv = state.activeInvoiceId ? state.invoices[state.activeInvoiceId] : null;
        return (inv?.items || []).map(item => ({ item, inv }));
    }

    function renderItems() {
        const body = $('itemsTableBody');
        if (!body) return;
        body.innerHTML = '';

        const allMode = state.activeInvoiceId === 'all';
        const visible = getVisibleItems();
        const activeInv = !allMode && state.activeInvoiceId ? state.invoices[state.activeInvoiceId] : null;

        $('itemsSourceHeader')?.classList.toggle('d-none', !allMode);

        if ($('activeInvoiceLabel')) {
            if (allMode) {
                $('activeInvoiceLabel').textContent = `كل الأصناف (${visible.length})`;
            } else {
                $('activeInvoiceLabel').textContent = activeInv
                    ? `${activeInv.number} — ${activeInv.supplier}`
                    : '—';
            }
        }

        if (!visible.length) {
            if ($('itemsTableWrapper')) $('itemsTableWrapper').style.display = 'none';
            if ($('itemsEmpty')) {
                $('itemsEmpty').classList.remove('d-none');
                const msg = allMode
                    ? 'لا توجد أصناف متاحة في الفواتير المختارة.'
                    : (activeInv ? 'لا توجد أصناف متاحة في هذه الفاتورة.' : 'اختر فاتورة أو أضف واحدة.');
                $('itemsEmpty').innerHTML = `<i class="bi bi-inbox fs-3 d-block mb-1 opacity-50"></i><div class="small">${msg}</div>`;
            }
            return;
        }

        $('itemsEmpty')?.classList.add('d-none');
        if ($('itemsTableWrapper')) $('itemsTableWrapper').style.display = '';

        const filter = ($('itemsSearch')?.value || '').trim().toLowerCase();

        visible.forEach(({ item, inv }) => {
            const searchStr = `${item.item_name} ${item.code} ${item.type_name} ${item.unit_name} ${allMode ? `${inv.number} ${inv.supplier} ${inv.warehouse || ''}` : ''}`.toLowerCase();
            if (filter && !searchStr.includes(filter)) return;

            const alloc = getAllocatedQty(item.id);
            const remaining = Math.max(0, num(item.available) - alloc);
            const hasAlloc = alloc > 0;

            const tr = document.createElement('tr');
            if (hasAlloc) tr.classList.add('table-success');
            tr.innerHTML = `
                <td style="width:36px">
                    <button type="button"
                            class="btn btn-sm ${hasAlloc ? 'btn-primary' : 'btn-outline-primary'}"
                            data-open-modal="${item.id}" title="توزيع" aria-label="توزيع">
                        <i class="bi bi-sliders"></i>
                    </button>
                </td>
                <td class="fw-semibold">${escapeHtml(item.item_name)}</td>
                <td class="${allMode ? '' : 'd-none'}">
                    <div class="small fw-semibold">${escapeHtml(inv.number || '—')}</div>
                    <div class="text-muted" style="font-size:0.7rem;">${escapeHtml(inv.supplier || '—')}${inv.warehouse ? ' — ' + escapeHtml(inv.warehouse) : ''}</div>
                </td>
                <td>${escapeHtml(item.type_name || '—')}</td>
                <td>${escapeHtml(item.unit_name || '—')}</td>
                <td class="small text-muted">${escapeHtml(item.code || '—')}</td>
                <td class="text-end fw-semibold ${remaining <= 0 ? 'text-danger' : 'text-success'}" dir="ltr">
                    ${fmt(remaining, 3)}
                </td>
                <td class="text-end text-muted" dir="ltr">${fmt(item.unit_cost)}</td>
                <td class="text-end text-muted" dir="ltr">${fmt(item.sale_price)}</td>
            `;
            body.appendChild(tr);
        });

        body.querySelectorAll('button[data-open-modal]').forEach(btn =>
            btn.addEventListener('click', () => openAllocationModal(btn.dataset.openModal)));
    }

    let allocationModalInstance = null;
    let allowAllocationModalClose = false;

    $('allocationModal')?.addEventListener('hidden.bs.modal', () => {
        allowAllocationModalClose = false;
    });

    $('allocationModal')?.addEventListener('hide.bs.modal', async (e) => {
        if (allowAllocationModalClose) return;

        const itemId = state.modalItemId;
        if (!itemId) return;

        const item = findItem(itemId);
        if (!item) return;

        const rows = state.rowsByItem[itemId] || [];

        let invalidPrices = [];
        rows.forEach(r => {
            if (num(r.quantity) > 0 && num(r.price) <= 0) {
                invalidPrices.push(state.customerInfo[r.customerId]?.name || `#${r.customerId}`);
            }
        });

        if (invalidPrices.length > 0) {
            e.preventDefault();
            e.stopPropagation();

            document.querySelectorAll('#allocationTableBody .alloc-price-input').forEach(inp => {
                const rid = inp.dataset.rowId;
                const r = rows.find(x => x.rowId === rid);
                if (r && num(r.quantity) > 0 && num(r.price) <= 0) {
                    inp.classList.add('border-danger');
                } else {
                    inp.classList.remove('border-danger');
                }
            });

            const preview = invalidPrices.slice(0, 3).join('، ');
            const more = invalidPrices.length > 3 ? ` و${invalidPrices.length - 3} آخرين` : '';
            toastError(`لا يمكن إغلاق المودال — يوجد صف بسعر فارغ أو صفر: «${preview}»${more}. يرجى إدخال السعر أو مسح الكمية.`);
            return;
        }

        // الصفوف بلا كمية تُهمل ولا تمنع الإغلاق
        allowAllocationModalClose = true;
        if (allocationModalInstance) allocationModalInstance.hide();
        else if ($('allocationModal')) {
            $('allocationModal').style.display = 'none';
            $('allocationModal').classList.remove('show');
            document.body.classList.remove('modal-open');
            document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
        }
    });

    async function openAllocationModal(itemId) {
        const modalEl = $('allocationModal');
        if (!modalEl) return;

        const inv = findInvoiceOfItem(itemId);
        if (!inv) return;

        state.modalItemId = itemId;
        state.modalInvoiceId = inv.id;
        allowAllocationModalClose = false;

        await ensureUnitsCache();
        await ensureTypesCache();

        renderAllocationModal();

        const Modal = await ensureBootstrap();
        if (Modal) {
            if (!allocationModalInstance) allocationModalInstance = new Modal(modalEl);
            allocationModalInstance.show();
        } else {
            modalEl.style.display = 'block';
            modalEl.classList.add('show');
            document.body.classList.add('modal-open');
        }
    }

    function getAllocatedQty(movementDetailId) {
        const rows = state.rowsByItem[movementDetailId] || [];
        return rows.reduce((s, r) => s + num(r.quantityBase), 0);
    }

    // كمية بوحدة الصف → كمية بوحدة الدفعة (null عند تعذّر التحويل)
    function convertRowToBatchQty(row, item) {
        const qtyEntered = Math.max(0, num(row.quantity));
        const unitId = chosenUnitIdForRow(row, item);
        const batch = batchUnitId(item);

        if (qtyEntered <= 0) return 0;
        if (unitId === null || batch === null || String(unitId) === String(batch)) return qtyEntered;

        const gf = gramsForUnit(unitId, num(row.unitWeightGrams));
        const gt = gramsForUnit(batch, num(row.unitWeightGrams));

        if (gf === null || gt === null || gt <= 0) return null;
        return (qtyEntered * gf) / gt;
    }

    // كمية بوحدة الدفعة → كمية بوحدة الصف (null عند تعذّر التحويل)
    function convertBatchQtyToRow(batchQty, row, item) {
        const unitId = chosenUnitIdForRow(row, item);
        const batch = batchUnitId(item);
        if (unitId === null || batch === null || String(unitId) === String(batch)) return batchQty;

        const gf = gramsForUnit(unitId, num(row.unitWeightGrams));
        const gt = gramsForUnit(batch, num(row.unitWeightGrams));
        if (gf === null || gt === null || gf <= 0) return null;

        return (batchQty * gt) / gf;
    }

    // هل إجمالي البيع أقل من إجمالي التكلفة للصف؟
    function isPriceBelowCost(row, item) {
        if (!item) return false;
        const saleTotal = num(row.quantity) * num(row.price);
        const costTotal = num(row.quantityBase) * num(item.unit_cost);
        return saleTotal > 0 && costTotal > 0 && saleTotal + 0.0001 < costTotal;
    }

    // يُطبّق قيد المتاح فعليًا على الصف ويُعيد { clamped, maxForField }
    function enforceAvailable(row, item) {
        const rows = state.rowsByItem[item?.id] || [];
        const others = rows
            .filter(x => x.rowId !== row.rowId)
            .reduce((s, x) => s + num(x.quantityBase), 0);
        const maxForField = Math.max(0, num(item.available) - others);

        if (num(row.quantityBase) > maxForField + 0.000001) {
            row.quantityBase = maxForField;
            const clampedQty = convertBatchQtyToRow(maxForField, row, item);
            if (clampedQty !== null && clampedQty > 0) {
                row.quantity = Math.floor(clampedQty * 1000) / 1000;
            } else {
                row.quantity = '';
                row.quantityBase = 0;
            }
            return { clamped: true, maxForField };
        }
        return { clamped: false, maxForField };
    }

    function defaultPriceForUnit(unitId, weightGrams, item) {
        const batchPrice = num(item.sale_price);
        const batch = batchUnitId(item);
        if (unitId === null || batch === null || String(unitId) === String(batch)) return batchPrice;

        const gf = gramsForUnit(unitId, num(weightGrams));
        const gt = gramsForUnit(batch, num(weightGrams));
        if (gf === null || gt === null || gt <= 0 || gf <= 0) return 0;

        return batchPrice * (gf / gt);
    }

    function costPriceForUnit(unitId, weightGrams, item) {
        const batchCost = num(item.unit_cost);
        const batch = batchUnitId(item);
        if (unitId === null || batch === null || String(unitId) === String(batch)) return batchCost;

        const gf = gramsForUnit(unitId, num(weightGrams));
        const gt = gramsForUnit(batch, num(weightGrams));
        if (gf === null || gt === null || gt <= 0 || gf <= 0) return null;
        return batchCost * (gf / gt);
    }

    // إضافة سطر جديد للعميل مباشرةً تحت آخر سطر يخصه
    function addRowForCustomer(itemId, customerId) {
        const item = findItem(itemId);
        if (!item) return;

        const targetCustomerId = parseInt(customerId, 10);
        const unitId = defaultCountingUnitId(item);
        const defaultPrice = defaultPriceForUnit(unitId, '', item);

        const newRow = {
            rowId: nextRowId(),
            customerId: targetCustomerId,
            typeId: null,
            unitId: unitId,
            unitWeightGrams: '',
            quantity: '',
            quantityBase: 0,
            price: defaultPrice > 0 ? Number(defaultPrice.toFixed(2)) : '',
            priceManuallyEdited: false,
            isInvoiced: false,
            savedDetailId: null,
            invalidConversion: false,
            _costWarned: false,
        };

        state.rowsByItem[itemId] = state.rowsByItem[itemId] || [];
        const rows = state.rowsByItem[itemId];

        let lastCustomerIdx = -1;
        for (let i = rows.length - 1; i >= 0; i--) {
            if (parseInt(rows[i].customerId, 10) === targetCustomerId) {
                lastCustomerIdx = i;
                break;
            }
        }

        if (lastCustomerIdx !== -1) {
            rows.splice(lastCustomerIdx + 1, 0, newRow);
        } else {
            rows.push(newRow);
        }
    }

    // نسخ إعدادات صف (النوع/الوحدة/الوزن/السعر) إلى الصف التالي لعميل آخر فقط
    // (لا يُضاف صف جديد لنفس العميل — الإضافة عبر زر "+" بجانب زر النسخ)
    function copyRowSettingsToNextCustomer(itemId, rowId) {
        const rows = state.rowsByItem[itemId] || [];
        const source = rows.find(x => x.rowId === rowId);
        const item = findItem(itemId);
        if (!source || !item) return false;

        const target = nextOtherCustomerRow(rows, rowId);
        if (!target) {
            toastInfo('لا يوجد صف لعميل آخر بعد هذا الصف لنقل الإعدادات إليه.');
            return false;
        }
        if (target.isInvoiced) {
            toastWarning('الصف التالي لعميل آخر مفوتر بالفعل ولا يمكن تعديل إعداداته.');
            return false;
        }

        const targetIdx = rows.indexOf(target);
        const updated = copyRowSettings(source, target);
        const base = convertRowToBatchQty(updated, item);
        updated.invalidConversion = base === null;
        updated.quantityBase = base === null ? 0 : base;
        enforceAvailable(updated, item);
        rows[targetIdx] = updated;

        const targetName = state.customerInfo[updated.customerId]?.name || `#${updated.customerId}`;
        toastSuccess(`نُقلت الإعدادات إلى الصف التالي للعميل «${targetName}».`);
        return true;
    }

    // ============================================================
    // العملاء المشاركون: اختيار مرة واحدة ينتقل بين كل أصناف الفواتير
    // ============================================================
    function normalizeCustomer(c) {
        return {
            id: parseInt(c.id, 10),
            name: c.name || `#${c.id}`,
            phone: c.phone || '',
            code: c.code || '',
        };
    }

    function addParticipant(c) {
        const cust = normalizeCustomer(c);
        if (!cust.id) return false;
        if (!state.customerInfo[cust.id]) state.customerInfo[cust.id] = cust;
        if (state.participantCustomers.some(p => parseInt(p.id, 10) === cust.id)) return false;
        state.participantCustomers.push(cust);
        return true;
    }

    function removeParticipant(customerId) {
        const cid = parseInt(customerId, 10);
        state.participantCustomers = state.participantCustomers.filter(p => parseInt(p.id, 10) !== cid);
        // يُحذف الصف فقط إذا لم تُدخل له كمية؛ الصفوف المفوترة أو ذات الكمية تبقى
        Object.keys(state.rowsByItem).forEach(mdId => {
            const rows = state.rowsByItem[mdId] || [];
            const kept = rows.filter(r => !(parseInt(r.customerId, 10) === cid && !r.isInvoiced && num(r.quantity) <= 0));
            if (kept.length) state.rowsByItem[mdId] = kept;
            else delete state.rowsByItem[mdId];
        });
    }

    function ensureParticipantsOnItem(itemId) {
        const item = findItem(itemId);
        if (!item || !state.participantCustomers.length) return 0;
        state.rowsByItem[itemId] = state.rowsByItem[itemId] || [];
        let added = 0;
        state.participantCustomers.forEach(p => {
            const cid = parseInt(p.id, 10);
            if (!state.customerInfo[cid]) state.customerInfo[cid] = normalizeCustomer(p);
            if (!state.rowsByItem[itemId].some(r => parseInt(r.customerId, 10) === cid)) {
                addRowForCustomer(itemId, cid);
                added++;
            }
        });
        return added;
    }

    function ensureParticipantsOnAllItems() {
        Object.values(state.invoices).forEach(inv =>
            (inv.items || []).forEach(it => ensureParticipantsOnItem(it.id)));
    }

    function captureModalFocus() {
        const active = document.activeElement;
        if (!active || !active.closest('#allocationTableBody')) return null;

        const tr = active.closest('tr[data-row-id]');
        if (!tr) return null;

        const fieldClass = [
            'alloc-type-input',
            'alloc-unit-input',
            'alloc-weight-input',
            'alloc-input',
            'alloc-price-input',
        ].find(cls => active.classList.contains(cls));

        return fieldClass ? { rowId: tr.dataset.rowId, fieldClass } : null;
    }

    function restoreModalFocus(focusState) {
        if (!focusState) return;
        const tr = document.querySelector(`#allocationTableBody tr[data-row-id="${CSS.escape(focusState.rowId)}"]`);
        const target = tr?.querySelector(`.${focusState.fieldClass}`);
        if (target && !target.disabled && !target.readOnly && !target.classList.contains('d-none') && target.offsetParent !== null) {
            target.focus();
            if (typeof target.select === 'function' && target.tagName === 'INPUT') {
                target.select();
            }
        }
    }

    function renderAllocationModal() {
        const focusState = captureModalFocus();

        const itemId = state.modalItemId;
        const item = findItem(itemId);
        const inv = findInvoiceOfItem(itemId);
        if (!item || !inv) return;

        const alloc = getAllocatedQty(itemId);
        const remaining = Math.max(0, num(item.available) - alloc);
        const noRemaining = remaining <= 0;

        if ($('allocItemName')) $('allocItemName').textContent = item.item_name;
        if ($('allocInvoiceNumber')) $('allocInvoiceNumber').textContent = `${inv.number} — المورد: ${inv.supplier || '—'}`;
        if ($('allocAvailable')) $('allocAvailable').textContent = fmt(item.available, 3);
        if ($('allocAllocated')) $('allocAllocated').textContent = fmt(alloc, 3);
        if ($('allocRemaining')) $('allocRemaining').textContent = fmt(remaining, 3);
        if ($('allocUnitCost')) $('allocUnitCost').textContent = fmt(item.unit_cost);

        const navList = getVisibleItems();
        const idx = navList.findIndex(x => String(x.item.id) === String(itemId));
        const total = navList.length;
        if ($('allocItemCounter')) $('allocItemCounter').textContent = `${idx + 1} من ${total}`;
        if ($('btnPrevItem')) $('btnPrevItem').disabled = idx <= 0;
        if ($('btnNextItem')) $('btnNextItem').disabled = idx >= total - 1;

        const tbody = $('allocationTableBody');
        if (!tbody) return;
        tbody.innerHTML = '';

        const rows = state.rowsByItem[itemId] || [];

        if (!rows.length) {
            tbody.innerHTML = `
                <tr><td colspan="8" class="text-center text-muted py-3 small">
                    <i class="bi bi-person-plus fs-4 d-block mb-1 opacity-50"></i>
                    أضف عميلًا لتوزيع الكميات.
                </td></tr>`;
            return;
        }

        const unitList = availableUnitOptions(item);
        const typeList = state.typesCache || [];

        rows.forEach(r => {
            const info = state.customerInfo[r.customerId] || { name: '—', phone: '' };
            const curUnit = chosenUnitIdForRow(r, item);
            const pieceUnitSelected = curUnit !== null && isPieceUnitId(curUnit);
            const curQty = num(r.quantity);
            const curWeight = num(r.unitWeightGrams);
            const curPrice = num(r.price);
            const curTotal = curQty * curPrice;

            const isEmpty = curQty <= 0;
            const locked = !!r.isInvoiced;
            const editable = !locked && (!isEmpty || !noRemaining);

            const unitOptions = unitList
                .map(u => `<option value="${escapeHtml(String(u.UnitID))}" ${String(u.UnitID) === String(curUnit) ? 'selected' : ''}>${escapeHtml(u.UnitName || '')}</option>`)
                .join('');

            const curType = r.typeId ?? '';
            const typeOptions = typeList.length === 0
                ? '<option value="">جارٍ تحميل الأنواع…</option>'
                : '<option value="">اختر النوع</option>' + typeList
                    .filter(t => parseInt(t.is_active, 10) === 1 || String(t.id) === String(curType))
                    .map(t => `<option value="${escapeHtml(String(t.id))}" ${String(t.id) === String(curType) ? 'selected' : ''}>${escapeHtml(typeLabel(t))}</option>`)
                    .join('');

            const isWeightMissing = pieceUnitSelected && String(curUnit) !== String(batchUnitId(item)) && curWeight <= 0;
            const isPriceInvalid = curQty > 0 && curPrice <= 0;
            const isPriceBelowCostRow = curQty > 0 && curPrice > 0 && isPriceBelowCost(r, item);
            const isInvalidConversion = !!r.invalidConversion;
            const showPrice = curQty > 0;

            const tr = document.createElement('tr');
            tr.dataset.rowId = r.rowId;
            if (locked) tr.classList.add('table-light');

            tr.innerHTML = `
                <td>
                    <div class="fw-semibold small">
                        ${escapeHtml(info.name)}
                        ${locked ? '<span class="badge bg-info-subtle text-info ms-1">مفوتر</span>' : ''}
                        ${!locked && isEmpty ? '<i class="bi bi-exclamation-circle-fill text-danger ms-1" title="لم تُدخل كمية"></i>' : ''}
                        ${isPriceBelowCostRow ? '<i class="bi bi-exclamation-triangle-fill text-warning ms-1" title="سعر البيع أقل من سعر التكلفة"></i>' : ''}
                        ${isInvalidConversion ? '<i class="bi bi-exclamation-octagon-fill text-danger ms-1" title="تعذّر تحويل الوحدة — تحقق من وزن الحبة"></i>' : ''}
                    </div>
                    ${info.phone ? `<div class="text-muted" style="font-size:0.7rem;">${escapeHtml(info.phone)}</div>` : ''}
                </td>
                <td class="text-center">
                    <select class="form-select form-select-sm alloc-type-input ${curType ? '' : 'border-danger'}" data-row-id="${r.rowId}" ${editable ? '' : 'disabled'}>
                        ${typeOptions}
                    </select>
                    <div class="text-muted text-truncate mt-1" style="font-size:0.68rem;" title="الرعوي: ${escapeHtml(inv.supplier || '—')}">
                        <i class="bi bi-person-badge"></i> ${escapeHtml(inv.supplier || '—')}
                    </div>
                </td>
                <td class="text-center">
                    <select class="form-select form-select-sm alloc-unit-input" data-row-id="${r.rowId}" ${editable ? '' : 'disabled'}>
                        ${unitOptions}
                    </select>
                </td>
                <td class="text-center">
                    ${pieceUnitSelected ? `
                        <input type="text"
                               inputmode="decimal"
                               autocomplete="off"
                               dir="ltr"
                               class="form-control form-control-sm text-center alloc-weight-input ${editable ? '' : 'bg-body-secondary'} ${isWeightMissing ? 'border-danger' : ''}"
                               data-row-id="${r.rowId}"
                               value="${r.unitWeightGrams !== '' && r.unitWeightGrams !== null ? r.unitWeightGrams : ''}"
                               ${editable ? '' : 'readonly'}
                               placeholder="جرام">
                    ` : '<span class="text-muted small">—</span>'}
                </td>
                <td>
                    <input type="text"
                           inputmode="decimal"
                           autocomplete="off"
                           dir="ltr"
                           class="form-control form-control-sm text-center alloc-input ${editable ? '' : 'bg-body-secondary'} ${(isEmpty && editable) || isInvalidConversion ? 'border-danger' : ''}"
                           data-row-id="${r.rowId}"
                           value="${curQty > 0 ? curQty : ''}"
                           ${editable ? '' : 'readonly'}
                           placeholder="${editable ? (isInvalidConversion ? 'تحقق من الوزن' : 'الكمية') : '—'}"
                           title="${isInvalidConversion ? 'تعذّر تحويل الوحدة — تحقق من وزن الحبة' : ''}">
                </td>
                <td class="text-center">
                    <span class="price-placeholder text-muted small ${showPrice ? 'd-none' : ''}">أدخل الكمية</span>
                    <input type="text"
                           inputmode="decimal"
                           autocomplete="off"
                           dir="ltr"
                           class="form-control form-control-sm text-center alloc-price-input ${showPrice ? '' : 'd-none'} ${editable ? '' : 'bg-body-secondary'} ${isPriceInvalid ? 'border-danger' : (isPriceBelowCostRow ? 'border-warning' : '')}"
                           data-row-id="${r.rowId}"
                           value="${curPrice > 0 ? curPrice : ''}"
                           ${editable ? '' : 'readonly'}
                           title="${isPriceBelowCostRow ? 'سعر البيع أقل من سعر التكلفة' : ''}">
                </td>
                <td class="text-center">
                    <input type="text"
                           class="form-control form-control-sm text-center bg-light fw-bold text-success alloc-total-input ${showPrice ? '' : 'd-none'}"
                           value="${curTotal > 0 ? fmt(curTotal) : ''}"
                           readonly
                           tabindex="-1"
                           dir="ltr">
                </td>
                <td class="text-center text-nowrap">
                    <button type="button" tabindex="-1" class="btn btn-sm btn-link text-primary p-0 me-1 alloc-copy-row"
                            data-row-id="${r.rowId}" title="نسخ إعدادات الصف (بدون الكمية)" aria-label="نسخ إعدادات الصف">
                        <i class="bi bi-files"></i>
                    </button>
                    <button type="button" tabindex="-1" class="btn btn-sm btn-link text-success p-0 me-1 alloc-add-row"
                            data-customer="${r.customerId}" title="إضافة صف آخر لنفس العميل" aria-label="إضافة صف آخر لنفس العميل">
                        <i class="bi bi-plus-circle"></i>
                    </button>
                    ${locked ? '' : `
                    <button type="button" tabindex="-1" class="btn btn-sm btn-link text-danger p-0 alloc-remove"
                            data-row-id="${r.rowId}" title="حذف الصف" aria-label="حذف الصف">
                        <i class="bi bi-x-lg"></i>
                    </button>`}
                </td>
            `;
            tbody.appendChild(tr);
        });

        const bindDecimalKeys = (inp) => {
            inp.addEventListener('keydown', (e) => {
                const ch = e.key;
                if (ch === 'Enter') { e.preventDefault(); inp.blur(); return; }
                if (['Backspace', 'Delete', 'Tab', 'Escape', 'ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(ch)) return;
                if ((e.ctrlKey || e.metaKey) && ['a', 'c', 'v', 'x', 'z', 'y'].includes(String(ch).toLowerCase())) return;
                if (/[0-9]/.test(ch)) return;
                if (ch === '.') {
                    if (inp.value.includes('.')) e.preventDefault();
                    return;
                }
                e.preventDefault();
            });
        };

        tbody.querySelectorAll('.alloc-input').forEach(inp => {
            if (inp.readOnly) {
                inp.addEventListener('click', (e) => {
                    e.preventDefault();
                    toastWarning('هذا الصف غير قابل للتعديل.');
                    inp.blur();
                });
                inp.addEventListener('focus', () => inp.blur());
            } else {
                bindDecimalKeys(inp);
                inp.addEventListener('input', () => handleModalAllocLiveInput(inp));
                inp.addEventListener('blur', () => handleModalAllocInput(inp));
            }
        });

        tbody.querySelectorAll('.alloc-weight-input').forEach(inp => {
            if (inp.readOnly) return;
            bindDecimalKeys(inp);
            inp.addEventListener('input', () => handleWeightInput(inp));
            inp.addEventListener('blur', () => renderAllocationModal());
        });

        tbody.querySelectorAll('.alloc-price-input').forEach(inp => {
            if (inp.readOnly) return;
            bindDecimalKeys(inp);
            inp.addEventListener('input', () => handleModalPriceInput(inp, false));
            inp.addEventListener('blur', () => handleModalPriceInput(inp, true));
        });

        tbody.querySelectorAll('.alloc-unit-input').forEach(sel => {
            if (sel.disabled) return;
            sel.addEventListener('change', () => handleUnitChange(sel));
        });

        tbody.querySelectorAll('.alloc-type-input').forEach(sel => {
            if (sel.disabled) return;
            sel.addEventListener('change', () => handleTypeChange(sel));
        });

        // تنقل سلس بالـ Tab و Shift+Tab بين حقول الجدول
        const tableFieldsSelector =
            '.alloc-type-input:not(:disabled), ' +
            '.alloc-unit-input:not(:disabled), ' +
            '.alloc-weight-input:not([readonly]), ' +
            '.alloc-input:not([readonly]), ' +
            '.alloc-price-input:not([readonly]):not(.d-none)';

        tbody.querySelectorAll(tableFieldsSelector).forEach(el => {
            el.addEventListener('keydown', (e) => {
                if (e.key !== 'Tab') return;

                const allFields = Array.from(tbody.querySelectorAll(tableFieldsSelector))
                    .filter(f => f.offsetParent !== null);
                const idx = allFields.indexOf(el);
                if (idx === -1) return;

                const nextIdx = e.shiftKey ? idx - 1 : idx + 1;
                if (nextIdx >= 0 && nextIdx < allFields.length) {
                    e.preventDefault();
                    const nextEl = allFields[nextIdx];
                    el.blur();

                    const updatedFields = Array.from(tbody.querySelectorAll(tableFieldsSelector))
                        .filter(f => f.offsetParent !== null);
                    const target = updatedFields[nextIdx] || nextEl;
                    target?.focus();
                    if (target?.tagName === 'INPUT' && typeof target.select === 'function') {
                        target.select();
                    }
                }
            });
        });

        tbody.querySelectorAll('.alloc-copy-row').forEach(btn => {
            btn.addEventListener('click', () => {
                if (copyRowSettingsToNextCustomer(itemId, btn.dataset.rowId)) {
                    renderAllocationModal();
                    renderItems();
                    renderSummary();
                    renderTabs();
                }
            });
        });

        tbody.querySelectorAll('.alloc-add-row').forEach(btn => {
            btn.addEventListener('click', () => {
                addRowForCustomer(itemId, btn.dataset.customer);
                renderAllocationModal();
            });
        });

        tbody.querySelectorAll('.alloc-remove').forEach(btn =>
            btn.addEventListener('click', async () => {
                const rid = btn.dataset.rowId;
                const list = state.rowsByItem[itemId] || [];
                const target = list.find(x => x.rowId === rid);
                if (!target) return;
                if (target.isInvoiced) {
                    toastError('لا يمكن حذف صف مفوتر بالفعل.');
                    return;
                }

                const info = state.customerInfo[target.customerId];
                if (num(target.quantity) > 0) {
                    const ok = await confirmDialog(
                        `حذف هذا الصف للعميل «${info?.name || ''}» (الكمية: ${fmt(target.quantity, 3)})؟`,
                        { title: 'حذف صف', okText: 'حذف', danger: true }
                    );
                    if (!ok) return;
                }

                const next = list.filter(x => x.rowId !== rid);
                if (next.length === 0) delete state.rowsByItem[itemId];
                else state.rowsByItem[itemId] = next;

                pruneOrphanCustomers();
                renderAllocationModal();
                renderItems();
                renderSummary();
                renderTabs();
            }));

        restoreModalFocus(focusState);
    }

    function handleModalAllocLiveInput(input) {
        const itemId = state.modalItemId;
        const rowId = input.dataset.rowId;
        const item = findItem(itemId);
        const rows = state.rowsByItem[itemId] || [];
        const r = rows.find(x => x.rowId === rowId);
        if (!item || !r) return;

        r.quantity = input.value;
        const base = convertRowToBatchQty(r, item);
        r.invalidConversion = base === null;
        r.quantityBase = base === null ? 0 : base;

        const { clamped, maxForField } = enforceAvailable(r, item);
        if (clamped) {
            input.value = r.quantity === '' ? '' : r.quantity;
            toastWarning(`الكمية المطلوبة تتجاوز المتاح (${fmt(maxForField, 3)} ${item.unit_name || ''}) — تم تقييدها.`);
        }

        const totalAlloc = getAllocatedQty(itemId);
        const remaining = Math.max(0, num(item.available) - totalAlloc);
        if ($('allocAllocated')) $('allocAllocated').textContent = fmt(totalAlloc, 3);
        if ($('allocRemaining')) $('allocRemaining').textContent = fmt(remaining, 3);

        const finalQty = num(r.quantity);
        const tr = input.closest('tr');
        if (tr) {
            const priceInput = tr.querySelector('.alloc-price-input');
            const totalInput = tr.querySelector('.alloc-total-input');
            const placeholder = tr.querySelector('.price-placeholder');

            if (finalQty > 0) {
                if (priceInput) priceInput.classList.remove('d-none');
                if (totalInput) totalInput.classList.remove('d-none');
                if (placeholder) placeholder.classList.add('d-none');

                syncAutoPrice(r, item);
                const priceShown = num(r.price);
                if (priceInput) {
                    priceInput.value = priceShown > 0 ? r.price : '';
                    priceInput.classList.toggle('border-danger', priceShown <= 0);
                    priceInput.classList.toggle('border-warning',
                        priceShown > 0 && isPriceBelowCost(r, item));
                }
                if (totalInput) totalInput.value = (finalQty * priceShown) > 0 ? fmt(finalQty * priceShown) : '';
            } else {
                if (priceInput) priceInput.classList.add('d-none');
                if (totalInput) totalInput.classList.add('d-none');
                if (placeholder) placeholder.classList.remove('d-none');
            }
        }

        renderSummary();
        renderTabs();
    }

    function handleModalAllocInput(input) {
        const itemId = state.modalItemId;
        const rowId = input.dataset.rowId;
        const item = findItem(itemId);
        const rows = state.rowsByItem[itemId] || [];
        const r = rows.find(x => x.rowId === rowId);
        if (!item || !r) return;

        const raw = String(input.value ?? '').trim();
        if (raw === '' || num(raw) <= 0) {
            r.quantity = '';
            r.quantityBase = 0;
            r.invalidConversion = false;
        } else {
            r.quantity = num(raw);
            const base = convertRowToBatchQty(r, item);
            r.invalidConversion = base === null;
            r.quantityBase = base === null ? 0 : base;
        }

        enforceAvailable(r, item);

        renderAllocationModal();
        renderItems();
        renderSummary();
        renderTabs();
    }

    function handleModalPriceInput(input, isFinal = false) {
        const itemId = state.modalItemId;
        const rowId = input.dataset.rowId;
        const item = findItem(itemId);
        const rows = state.rowsByItem[itemId] || [];
        const r = rows.find(x => x.rowId === rowId);
        if (!r || !item) return;

        r.price = input.value;
        const price = Math.max(0, num(input.value));
        r.priceManuallyEdited = price > 0;

        if (!isFinal) {
            r._costWarned = false;
        }

        input.classList.toggle('border-danger', price <= 0 && num(r.quantity) > 0);

        const belowCost = isPriceBelowCost(r, item);
        input.classList.toggle('border-warning', belowCost && price > 0);

        if (isFinal && belowCost && price > 0 && num(r.quantity) > 0 && !r._costWarned) {
            r._costWarned = true;

            const custName = state.customerInfo[r.customerId]?.name || `#${r.customerId}`;
            const unitId = chosenUnitIdForRow(r, item);
            const batchId = batchUnitId(item);
            const unitName = unitById(unitId)?.UnitName || '';
            const batchUnitName = unitById(batchId)?.UnitName || '';
            const sameUnit = String(unitId) === String(batchId);

            const rowCost = costPriceForUnit(unitId, r.unitWeightGrams, item);
            const originalCost = `${fmt(item.unit_cost)} ${batchUnitName}`.trim();

            const costDisplay = sameUnit || rowCost === null
                ? originalCost
                : `${fmt(rowCost)} ${unitName} (الأصلية: ${originalCost})`;

            toastWarning(
                `⚠️ سعر البيع (${fmt(price)} ${unitName}) أقل من سعر التكلفة ` +
                `(${costDisplay}) — العميل «${custName}» — الصنف «${item.item_name}».`
            );
        }

        const tr = input.closest('tr');
        if (tr) {
            const totalInput = tr.querySelector('.alloc-total-input');
            const qtyEntered = num(r.quantity);
            if (totalInput) totalInput.value = (qtyEntered * price) > 0 ? fmt(qtyEntered * price) : '';
        }

        renderSummary();
    }

    function syncAutoPrice(row, item) {
        if (row.priceManuallyEdited && num(row.price) > 0) return;
        const defP = defaultPriceForUnit(chosenUnitIdForRow(row, item), row.unitWeightGrams, item);
        row.price = defP > 0 ? Number(defP.toFixed(2)) : '';
    }

    function handleUnitChange(select) {
        const itemId = state.modalItemId;
        const rowId = select.dataset.rowId;
        const item = findItem(itemId);
        const rows = state.rowsByItem[itemId] || [];
        const r = rows.find(x => x.rowId === rowId);
        if (!item || !r) return;

        r.unitId = select.value;
        if (!isPieceUnitId(r.unitId)) {
            r.unitWeightGrams = '';
        }

        const base = convertRowToBatchQty(r, item);
        r.invalidConversion = base === null;
        r.quantityBase = base === null ? 0 : base;

        const { clamped, maxForField } = enforceAvailable(r, item);
        if (clamped) {
            toastWarning(`الكمية بعد تغيير الوحدة تتجاوز المتاح — تم تقييدها إلى ${fmt(r.quantity, 3)} (الحد ${fmt(maxForField, 3)}).`);
        }

        r._costWarned = false;
        syncAutoPrice(r, item);

        renderAllocationModal();
        renderItems();
        renderSummary();
        renderTabs();
    }

    function handleTypeChange(sel) {
        const itemId = state.modalItemId;
        const rowId = sel.dataset.rowId;
        const rows = state.rowsByItem[itemId] || [];
        const r = rows.find(x => x.rowId === rowId);
        if (!r) return;

        r.typeId = sel.value ? parseInt(sel.value, 10) : null;
        sel.classList.toggle('border-danger', !sel.value);
    }

    function handleWeightInput(input) {
        const itemId = state.modalItemId;
        const rowId = input.dataset.rowId;
        const item = findItem(itemId);
        const rows = state.rowsByItem[itemId] || [];
        const r = rows.find(x => x.rowId === rowId);
        if (!item || !r) return;

        r.unitWeightGrams = input.value;
        const base = convertRowToBatchQty(r, item);
        r.invalidConversion = base === null;
        r.quantityBase = base === null ? 0 : base;

        const { clamped, maxForField } = enforceAvailable(r, item);
        if (clamped) {
            toastWarning(`المكافئ الوزني يتجاوز المتاح — تم تقييد الكمية إلى ${fmt(r.quantity, 3)} (الحد ${fmt(maxForField, 3)}).`);
        }

        r._costWarned = false;
        syncAutoPrice(r, item);

        const tr = input.closest('tr');
        if (tr) {
            const qtyInput = tr.querySelector('.alloc-input');
            if (qtyInput && clamped) qtyInput.value = r.quantity === '' ? '' : r.quantity;

            const priceInput = tr.querySelector('.alloc-price-input');
            const totalInput = tr.querySelector('.alloc-total-input');
            const curQty = num(r.quantity);
            const curPrice = num(r.price);
            if (priceInput) {
                priceInput.value = curPrice > 0 ? r.price : '';
                priceInput.classList.toggle('border-danger', curQty > 0 && curPrice <= 0);
                priceInput.classList.toggle('border-warning',
                    curQty > 0 && curPrice > 0 && isPriceBelowCost(r, item));
            }
            if (totalInput) {
                totalInput.value = (curQty * curPrice) > 0 ? fmt(curQty * curPrice) : '';
            }
        }

        const totalAlloc = getAllocatedQty(itemId);
        const remaining = Math.max(0, num(item.available) - totalAlloc);
        if ($('allocAllocated')) $('allocAllocated').textContent = fmt(totalAlloc, 3);
        if ($('allocRemaining')) $('allocRemaining').textContent = fmt(remaining, 3);

        renderSummary();
        renderTabs();
    }

    function navigateItem(direction) {
        const currentItemId = state.modalItemId;
        if (!currentItemId) return;

        // التنقل مسموح دائمًا — الصفوف بلا كمية تُهمل
        const navList = getVisibleItems();
        const idx = navList.findIndex(x => String(x.item.id) === String(currentItemId));
        if (idx === -1) return;
        const newIdx = idx + direction;
        if (newIdx < 0 || newIdx >= navList.length) return;

        const nextEntry = navList[newIdx];
        const nextItem = nextEntry.item;

        // بعد الحفظ من المودال: «التالي» ينتقل للفاتورة/الصنف التالي بدون نقل العملاء
        const skipCarry = direction > 0
            && state.skipCarryForItemId
            && String(state.skipCarryForItemId) === String(currentItemId);
        if (skipCarry) state.skipCarryForItemId = null;

        const copiedCount = skipCarry ? 0 : ensureParticipantsOnItem(nextItem.id);

        state.modalItemId = nextItem.id;
        state.modalInvoiceId = nextEntry.inv.id;
        renderAllocationModal();
        renderItems();
        renderSummary();
        renderTabs();

        if (copiedCount > 0) {
            toastInfo(`أُضيف ${copiedCount} من العملاء المشاركين إلى الصنف «${nextItem.item_name}».`);
        }
    }

    $('btnPrevItem')?.addEventListener('click', () => navigateItem(-1));
    $('btnNextItem')?.addEventListener('click', () => navigateItem(+1));

    let accountPickerInstance = null;

    function ensureMultiSelectUI() {
        const results = $('AccountPickerResults');
        const table = results?.closest('table');
        if (!table) return;

        const headerRow = table.querySelector('thead tr');
        if (headerRow && !headerRow.querySelector('.multi-check-col')) {
            const th = document.createElement('th');
            th.className = 'multi-check-col';
            th.style.width = '40px';
            th.innerHTML = `<input type="checkbox" class="form-check-input" id="AccountPickerSelectAll" title="تحديد الكل" aria-label="تحديد الكل">`;
            headerRow.insertBefore(th, headerRow.firstChild);

            $('AccountPickerSelectAll')?.addEventListener('change', (e) => {
                document.querySelectorAll('#AccountPickerResults .account-checkbox:not(:disabled)').forEach(cb => {
                    cb.checked = e.target.checked;
                    setPickerSelectedFromCheckbox(cb, e.target.checked);
                });
                updateSelectedCount();
            });
        }

        const body = document.querySelector('#AccountPickerModal .modal-body');
        if (body && !$('AccountPickerFooter')) {
            const footer = document.createElement('div');
            footer.id = 'AccountPickerFooter';
            footer.className = 'd-flex justify-content-between align-items-center mt-3 pt-3 border-top';
            footer.innerHTML = `
                <div class="text-muted small">
                    <i class="bi bi-check2-square me-1"></i>
                    المحدد: <span class="fw-bold text-primary" id="AccountPickerSelectedCount">0</span>
                </div>
                <button type="button" class="btn btn-success" id="AccountPickerAddSelected">
                    <i class="bi bi-check2-circle me-1"></i> <span id="AccountPickerApplyLabel">تطبيق الاختيار</span>
                </button>
            `;
            body.appendChild(footer);

            $('AccountPickerAddSelected')?.addEventListener('click', () => {
                applyPickerSelection(Array.from(state.pickerSelected.values()));
                closeAccountPicker();
            });
        }
    }

    function setPickerSelectedFromCheckbox(cb, checked) {
        if (!cb) return;
        const id = String(cb.dataset.id);
        if (checked) {
            state.pickerSelected.set(id, normalizeCustomer({
                id: cb.dataset.id,
                name: cb.dataset.name,
                phone: cb.dataset.phone || '',
                code: cb.dataset.code || '',
            }));
        } else {
            state.pickerSelected.delete(id);
        }
    }

    function updateSelectedCount() {
        const count = state.pickerSelected.size;
        const el = $('AccountPickerSelectedCount');
        const label = $('AccountPickerApplyLabel');
        if (el) el.textContent = count;
        if (label) label.textContent = `تطبيق الاختيار (${count})`;
    }

    async function openAccountPicker() {
        if (!state.modalItemId) { toastError('افتح مودال صنف أولًا.'); return; }
        const modalEl = $('AccountPickerModal');
        if (!modalEl) { toastError('مودال الحسابات غير محمّل.'); return; }

        window.__accountPickerOwner = 'allocation';

        const Modal = await ensureBootstrap();
        if (Modal) {
            if (!accountPickerInstance) accountPickerInstance = new Modal(modalEl);
            accountPickerInstance.show();
        } else {
            modalEl.style.display = 'block';
            modalEl.classList.add('show');
            document.body.classList.add('modal-open');
        }

        document.querySelectorAll('#AccountPickerTabs .nav-link').forEach(tab => {
            if (tab.dataset.type === 'customer') {
                tab.classList.remove('d-none'); tab.classList.add('active');
            } else {
                tab.classList.add('d-none'); tab.classList.remove('active');
            }
        });
        const balanceCol = $('AccountPickerColBalance');
        if (balanceCol) balanceCol.classList.add('d-none');

        ensureMultiSelectUI();

        // تبدأ المحددات من العملاء المشاركين الحاليين وتبقى عند البحث والتفريغ
        state.pickerSelected = new Map(state.participantCustomers.map(p => [String(p.id), normalizeCustomer(p)]));

        if ($('AccountPickerSearch')) $('AccountPickerSearch').value = '';
        if ($('AccountPickerResults')) {
            $('AccountPickerResults').innerHTML = `
                <tr><td colspan="5" class="text-center text-muted py-4">ابدأ البحث</td></tr>`;
        }
        if ($('AccountPickerTitle')) $('AccountPickerTitle').textContent = 'اختيار عملاء (متعدد)';
        updateSelectedCount();
        if ($('AccountPickerSearch')) $('AccountPickerSearch').focus();

        loadAccounts();
    }

    function closeAccountPicker() {
        const modalEl = $('AccountPickerModal');
        if (accountPickerInstance) accountPickerInstance.hide();
        else if (modalEl) {
            modalEl.style.display = 'none';
            modalEl.classList.remove('show');
            document.body.classList.remove('modal-open');
            document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
        }

        window.__accountPickerOwner = null;
    }

    $('btnAddCustomerToItem')?.addEventListener('click', openAccountPicker);
    document.querySelectorAll('#AccountPickerModal [data-bs-dismiss="modal"]').forEach(btn =>
        btn.addEventListener('click', closeAccountPicker));

    $('AccountPickerSearch')?.addEventListener('input', debounce(() => {
        if (window.__accountPickerOwner !== 'allocation') return;
        loadAccounts();
    }, 400));

    $('AccountPickerClearBtn')?.addEventListener('click', () => {
        if (window.__accountPickerOwner !== 'allocation') return;
        if ($('AccountPickerSearch')) $('AccountPickerSearch').value = '';
        loadAccounts();
    });

    async function loadAccounts() {
        const term = ($('AccountPickerSearch')?.value || '').trim();
        const results = $('AccountPickerResults');
        if (!results) return;

        if (term.length > 0 && term.length < 2) {
            results.innerHTML = `
                <tr><td colspan="5" class="text-center text-muted py-4">
                    اكتب حرفين على الأقل للبحث.
                </td></tr>`;
            return;
        }

        results.innerHTML = `
            <tr><td colspan="5" class="text-center text-muted py-4">
                <div class="spinner-border spinner-border-sm text-primary"></div>
                <span class="ms-2">جارٍ التحميل...</span>
            </td></tr>`;

        try {
            const res = await api(`${ROUTES.customers}?q=${encodeURIComponent(term)}`);
            const rows = res.data || [];
            if (!rows.length) {
                results.innerHTML = `
                    <tr><td colspan="5" class="text-center text-muted py-4">
                        لا نتائج مطابقة.
                    </td></tr>`;
                return;
            }

            const currentRows = state.modalItemId
                ? (state.rowsByItem[state.modalItemId] || [])
                : [];

            results.innerHTML = '';
            rows.forEach(c => {
                const sid = String(c.id);
                const isSelected = state.pickerSelected.has(sid);
                const rowExists = currentRows.some(r => String(r.customerId) === sid);
                // مضاف للصنف الحالي لكنه ليس ضمن الاختيار العام (مثلًا من توزيع محفوظ)
                const lockedAdded = rowExists && !isSelected;

                const tr = document.createElement('tr');
                if (lockedAdded) tr.classList.add('table-secondary');

                tr.innerHTML = `
                    <td class="text-center">
                        <input type="checkbox"
                               class="form-check-input account-checkbox"
                               data-id="${escapeHtml(String(c.id))}"
                               data-name="${escapeHtml(c.name)}"
                               data-phone="${escapeHtml(c.phone || '')}"
                               data-code="${escapeHtml(c.code || '')}"
                               ${(isSelected || lockedAdded) ? 'checked' : ''}
                               ${lockedAdded ? 'disabled' : ''}>
                    </td>
                    <td class="text-center text-muted">${escapeHtml(c.code ?? c.id)}</td>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-person-circle text-success"></i>
                            <span class="fw-semibold">${escapeHtml(c.name)}</span>
                            ${isSelected ? '<span class="badge bg-success-subtle text-success ms-1">مختار</span>' : ''}
                            ${lockedAdded ? '<span class="badge bg-secondary-subtle text-secondary ms-1">مضاف</span>' : ''}
                        </div>
                    </td>
                    <td class="d-none"></td>
                    <td dir="ltr" class="text-end">${escapeHtml(c.phone || '—')}</td>
                `;

                const cb = tr.querySelector('.account-checkbox');

                tr.addEventListener('click', (e) => {
                    if (lockedAdded || e.target.tagName === 'INPUT') return;
                    if (!cb) return;
                    cb.checked = !cb.checked;
                    setPickerSelectedFromCheckbox(cb, cb.checked);
                    updateSelectedCount();
                });

                cb?.addEventListener('change', () => {
                    if (lockedAdded) return;
                    setPickerSelectedFromCheckbox(cb, cb.checked);
                    updateSelectedCount();
                });

                results.appendChild(tr);
            });

            updateSelectedCount();
        } catch (e) {
            results.innerHTML = `
                <tr><td colspan="5" class="text-center text-danger py-4">
                    فشل: ${escapeHtml(e.message)}
                </td></tr>`;
        }
    }

    // تطبيق اختيار العملاء: المختارون يصبحون «مشاركين» في كل أصناف الفواتير،
    // وغير المختارين تُحذف صفوفهم الفارغة فقط (الكميات المدخلة لا تُمس)
    function applyPickerSelection(selectedCustomers) {
        const result = participantsAfterPicker(state.participantCustomers, selectedCustomers);

        result.removedIds.forEach(id => {
            if (!selectedCustomers.some(c => String(c.id) === String(id))) removeParticipant(id);
        });

        let addedCount = 0;
        result.participants.forEach(p => {
            if (addParticipant(p)) addedCount++;
            if (!state.customerInfo[p.id]) state.customerInfo[p.id] = normalizeCustomer(p);
        });

        ensureParticipantsOnAllItems();
        pruneOrphanCustomers();
        state.participantCustomers.forEach(p => {
            if (!state.customerInfo[p.id]) state.customerInfo[p.id] = normalizeCustomer(p);
        });

        // أي عملاء بلا صف لم يعد لهم أثر في customerInfo
        Object.values(state.rowsByItem).forEach(rows =>
            (rows || []).forEach(r => {
                const sid = String(r.customerId);
                if (!state.customerInfo[r.customerId]) {
                    const p = state.participantCustomers.find(x => String(x.id) === sid);
                    if (p) state.customerInfo[r.customerId] = normalizeCustomer(p);
                }
            }));

        renderAllocationModal();
        renderItems();
        renderSummary();
        renderTabs();

        toastSuccess(
            addedCount > 0
                ? `أُضيف ${addedCount} عميل إلى كل أصناف الفواتير.`
                : 'حُدّث اختيار العملاء.'
        );
    }

    function renderSummary() {
        let itemsCount = 0, cost = 0, sale = 0;
        const customersSet = new Set();

        Object.values(state.invoices).forEach(inv => {
            (inv.items || []).forEach(item => {
                const rows = state.rowsByItem[item.id] || [];
                const alloc = getAllocatedQty(item.id);

                if (alloc > 0) {
                    itemsCount++;
                    cost += alloc * num(item.unit_cost);

                    rows.forEach(r => {
                        if (num(r.quantity) > 0) {
                            customersSet.add(String(r.customerId));
                            sale += num(r.quantity) * num(r.price);
                        }
                    });
                }
            });
        });

        if ($('sumItemsCount')) $('sumItemsCount').textContent = itemsCount;
        if ($('sumCustomersCount')) $('sumCustomersCount').textContent = customersSet.size;
        if ($('sumCost')) $('sumCost').textContent = fmt(cost);
        if ($('sumSale')) $('sumSale').textContent = fmt(sale);
    }

    $('btnSaveDraft')?.addEventListener('click', () => save());

    $('btnSaveAllocation')?.addEventListener('click', async () => {
        if (state.modalSaving) return;
        const itemId = state.modalItemId;
        state.modalSaving = true;
        const btn = $('btnSaveAllocation');
        if (btn) btn.disabled = true;
        try {
            const ok = await save({ keepModalOpen: true });
            if (ok) {
                // الحفظ من المودال: يبقى المودال مفتوحًا، و«التالي» ينتقل بدون نقل العملاء
                state.skipCarryForItemId = itemId;
            }
        } finally {
            state.modalSaving = false;
            if (btn) btn.disabled = false;
        }
    });

    async function save({ keepModalOpen = false } = {}) {
        if (!Object.keys(state.invoices).length) {
            toastError('اختر فاتورة واحدة على الأقل.');
            return false;
        }

        const distDate = $('distributionDate')?.value;
        if (!distDate) {
            toastError('تاريخ التوزيع مطلوب.');
            return false;
        }

        // الصفوف بلا كمية تُهمل ولا تمنع الحفظ
        const modalItemId = state.modalItemId;
        const modalInvoiceId = state.modalInvoiceId;

        let invalidPrice = null;
        for (const [mdId, rows] of Object.entries(state.rowsByItem)) {
            const item = findItem(mdId);
            if (!item) continue;

            for (const r of (rows || [])) {
                if (r.isInvoiced) continue;
                if (num(r.quantity) > 0 && num(r.price) <= 0) {
                    invalidPrice = { mdId, custId: r.customerId, item, cust: state.customerInfo[r.customerId] };
                    break;
                }
            }
            if (invalidPrice) break;
        }

        if (invalidPrice) {
            toastError(`لا يمكن الحفظ — السعر فارغ أو صفر للعميل «${invalidPrice.cust?.name || ''}» على الصنف «${invalidPrice.item.item_name}».`);

            const invOfItem = findInvoiceOfItem(invalidPrice.mdId);
            if (invOfItem) {
                state.activeInvoiceId = invOfItem.id;
                renderTabs();
                renderItems();

                state.modalItemId = invalidPrice.mdId;
                state.modalInvoiceId = invOfItem.id;
                allowAllocationModalClose = false;
                renderAllocationModal();

                const Modal = await ensureBootstrap();
                const modalEl = $('allocationModal');
                if (Modal && modalEl) {
                    if (!allocationModalInstance) allocationModalInstance = new Modal(modalEl);
                    allocationModalInstance.show();
                }
            }
            return false;
        }

        await ensureUnitsCache();
        await ensureTypesCache();

        const errors = [];
        const details = [];
        Object.entries(state.rowsByItem).forEach(([mdId, rows]) => {
            const item = findItem(mdId);
            if (!item) return;
            const batch = batchUnitId(item);

            (rows || []).forEach(r => {
                if (num(r.quantity) <= 0) return;

                const unitId = chosenUnitIdForRow(r, item);
                const typeId = r.typeId;
                const isPiece = unitId !== null && isPieceUnitId(unitId);
                const custName = state.customerInfo[r.customerId]?.name || `#${r.customerId}`;
                const label = `«${item.item_name}» للعميل «${custName}»`;

                if (!typeId) errors.push(`${label}: النوع إلزامي.`);
                if (unitId === null) errors.push(`${label}: الوحدة مطلوبة.`);
                if (isPiece && batch !== null && String(unitId) !== String(batch) && !(num(r.unitWeightGrams) > 0)) {
                    errors.push(`${label}: وزن الحبة بالجرام إلزامي عند اختيار وحدة عدّ.`);
                }

                if (r.invalidConversion) {
                    errors.push(`${label}: تعذّر تحويل الوحدة — أدخل وزن الحبة بالجرام.`);
                    return;
                }

                if (num(r.quantityBase) > num(item.available) + 0.000001) {
                    errors.push(`${label}: الكمية تتجاوز المتاح (${fmt(item.available, 3)}).`);
                    return;
                }

                if (r.isInvoiced) return;

                details.push({
                    movement_detail_id: parseInt(mdId, 10),
                    purchase_invoice_id: parseInt(item.purchase_invoice_id, 10),
                    movement_id: parseInt(item.movement_id, 10),
                    customer_id: parseInt(r.customerId, 10),
                    type_id: typeId ? parseInt(typeId, 10) : null,
                    unit_id: unitId !== null ? parseInt(String(unitId), 10) : null,
                    unit_weight: isPiece && num(r.unitWeightGrams) > 0 ? num(r.unitWeightGrams) : null,
                    quantity: num(r.quantity),
                    sale_price: num(r.price),
                });
            });
        });

        if (errors.length) {
            toastError(errors.slice(0, 3).join(' ') + (errors.length > 3 ? ` (+${errors.length - 3} أخطاء أخرى)` : ''));
            return false;
        }

        if (!details.length) {
            toastError('لا توجد كميات موزعة للحفظ.');
            return false;
        }

        const payload = {
            id:                state.distributionId,
            distribution_date: distDate,
            notes:             $('distributionNotes')?.value || null,
            details,
        };

        if ($('btnSaveDraft')) $('btnSaveDraft').disabled = true;
        try {
            const res = await api(ROUTES.save, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });
            toastSuccess(res.message + ` (${res.code})`);
            state.distributionId = res.id;
            updateModeBadge();
            const url = new URL(window.location);
            url.searchParams.set('id', res.id);
            window.history.replaceState({}, '', url);

            await loadExisting(res.id, { silent: keepModalOpen });

            if (keepModalOpen && modalItemId && findItem(modalItemId)) {
                // إبقاء المودال مفتوحًا يعرض التوزيع المحفوظ للصنف الحالي
                state.modalItemId = modalItemId;
                state.modalInvoiceId = modalInvoiceId;
                const invOfItem = findInvoiceOfItem(modalItemId);
                if (invOfItem) state.activeInvoiceId = invOfItem.id;
                renderTabs();
                renderItems();
                renderSummary();
                allowAllocationModalClose = false;
                renderAllocationModal();
            }
            return true;
        } catch (e) {
            toastError('فشل الحفظ: ' + e.message);
            return false;
        } finally {
            if ($('btnSaveDraft')) $('btnSaveDraft').disabled = false;
        }
    }

    async function loadExisting(id, { silent = false } = {}) {
        try {
            const res = await api(ROUTES.show(id));
            if (!res.success) return;

            state.invoices = {};
            state.activeInvoiceId = null;
            state.customerInfo = {};
            state.rowsByItem = {};
            state.participantCustomers = [];
            state.pickerSelected = new Map();
            state.skipCarryForItemId = null;
            state.modalItemId = null;
            state.modalInvoiceId = null;

            state.distributionId = res.header.id;
            updateModeBadge();
            if ($('distributionDate')) $('distributionDate').value = res.header.distribution_date || '';
            if ($('distributionNotes')) $('distributionNotes').value = res.header.notes || '';

            await ensureUnitsCache();
            await ensureTypesCache();

            const invoiceIds = [...new Set((res.details || []).map(d => d.purchase_invoice_id).filter(Boolean))];
            await Promise.all(invoiceIds.map(async invId => {
                try {
                    const invRes = await api(ROUTES.items(invId) + `?exclude_distribution_id=${encodeURIComponent(id)}`);
                    if (invRes.success) {
                        state.invoices[invId] = {
                            id: invId,
                            number: invRes.invoice.invoice_number,
                            date: invRes.invoice.invoice_date,
                            supplier: invRes.invoice.supplier,
                            warehouse: invRes.invoice.warehouse || '',
                            currency_code: invRes.invoice.currency_code || null,
                            items: invRes.data || [],
                        };
                    }
                } catch (e) { /* تخطي */ }
            }));

            (res.details || []).forEach(d => {
                if (num(d.quantity) <= 0) return;

                state.customerInfo[d.customer_id] = {
                    id: d.customer_id,
                    name: d.customer_name || `#${d.customer_id}`,
                    phone: d.customer_phone || '',
                    code: d.customer_code || '',
                };

                const item = findItem(d.movement_detail_id);
                const batch = item ? batchUnitId(item) : null;
                const chosen = d.unit_id ?? batch;
                const baseQty = num(d.quantity_base) > 0 ? num(d.quantity_base) : num(d.quantity);

                state.rowsByItem[d.movement_detail_id] = state.rowsByItem[d.movement_detail_id] || [];
                state.rowsByItem[d.movement_detail_id].push({
                    rowId: nextRowId(),
                    customerId: parseInt(d.customer_id, 10),
                    typeId: d.type_id ? parseInt(d.type_id, 10) : null,
                    unitId: chosen,
                    unitWeightGrams: num(d.unit_weight) > 0 ? num(d.unit_weight) : '',
                    quantity: num(d.quantity),
                    quantityBase: baseQty,
                    price: num(d.sale_price),
                    priceManuallyEdited: num(d.sale_price) > 0,
                    isInvoiced: !!d.is_invoiced,
                    savedDetailId: d.id,
                    invalidConversion: false,
                    _costWarned: false,
                });
            });

            // المشاركون = العملاء الموزع لهم فعلًا في التوزيع المحفوظ
            Object.values(state.rowsByItem).forEach(rows =>
                (rows || []).forEach(r => {
                    const info = state.customerInfo[r.customerId];
                    if (info) addParticipant(info);
                }));

            pruneOrphanCustomers();
            state.participantCustomers.forEach(p => {
                if (!state.customerInfo[p.id]) state.customerInfo[p.id] = normalizeCustomer(p);
            });

            const firstInvId = Object.keys(state.invoices)[0];
            state.activeInvoiceId = firstInvId ? parseInt(firstInvId, 10) : null;

            renderTabs();
            renderItems();
            renderSummary();
            if (!silent) toastInfo(`تم تحميل التوزيع ${res.header.code} — وضع التعديل.`);
        } catch (e) {
            toastError('فشل تحميل التوزيع: ' + e.message);
        }
    }

    $('btnCancelAll')?.addEventListener('click', resetScreen);
    $('btnNew')?.addEventListener('click', async () => {
        const ok = await confirmDialog('بدء توزيع جديد؟ سيتم فقدان البيانات الحالية إن لم تُحفظ.', {
            title: 'توزيع جديد', okText: 'بدء جديد', danger: true,
        });
        if (!ok) return;
        window.location.href = window.location.pathname;
    });

    async function resetScreen() {
        const ok = await confirmDialog('تفريغ الشاشة من كل البيانات؟', {
            title: 'تفريغ الشاشة', okText: 'تفريغ', danger: true,
        });
        if (!ok) return;

        state.distributionId = null;
        state.invoices = {};
        state.activeInvoiceId = null;
        state.customerInfo = {};
        state.rowsByItem = {};
        state.participantCustomers = [];
        state.pickerSelected = new Map();
        state.skipCarryForItemId = null;
        state.modalItemId = null;
        state.modalInvoiceId = null;
        updateModeBadge();
        if ($('distributionNotes')) $('distributionNotes').value = '';
        if ($('itemsSearch')) $('itemsSearch').value = '';
        renderTabs();
        renderItems();
        renderSummary();
        toastInfo('تم تفريغ الشاشة.');
    }

    if ($('distributionDate') && !$('distributionDate').value) {
        $('distributionDate').value = new Date().toISOString().slice(0, 10);
    }

    Promise.all([ensureUnitsCache(), ensureTypesCache()]).then(() => {
        renderItems();
        renderSummary();
    });

    const urlId = new URLSearchParams(window.location.search).get('id');
    if (urlId) loadExisting(urlId);

    updateModeBadge();
    renderTabs();
    renderItems();
    renderSummary();
});
