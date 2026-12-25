// resources/js/pages/customer-invoices.js
import '../receipt/accountPicker.js';

let BootstrapModal = null;
async function ensureBootstrap() {
    if (BootstrapModal) return BootstrapModal;
    if (window.bootstrap?.Modal) { BootstrapModal = window.bootstrap.Modal; return BootstrapModal; }
    try { const m = await import('bootstrap'); BootstrapModal = m.Modal; return BootstrapModal; }
    catch (e) { console.error('[inv] Bootstrap غير متاح:', e); return null; }
}

document.addEventListener('DOMContentLoaded', () => {

    const ROUTES = {
        distributions:          '/operation/purchases/distribution/distributions-for-invoice',
        distCustomers:          (id) => `/operation/purchases/distribution/distribution/${id}/customers`,
        distCustomerDetails:    (id, cid) => `/operation/purchases/distribution/distribution/${id}/customer/${cid}/details`,
        issueInvoice:           '/operation/purchases/distribution/issue-invoice',
        issueBulkInvoices:      '/operation/purchases/distribution/issue-bulk-invoices',
    };
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

    const state = {
        distribution:     null,
        customer:         null,
        details:          [],
        paymentMethod:    2,   // نقدي افتراضيًا
        paymentAccountId: null,
        bulkCustomers:    [],
        bulkResults:      {},
        bulkBusy:         false,
    };

    const $          = (id) => document.getElementById(id);
    const num        = (v) => { const n = parseFloat(v); return isNaN(n) ? 0 : n; };
    const fmt        = (v, d = 2) => num(v).toFixed(d);
    const escapeHtml = (s) => String(s ?? '').replace(/[&<>"']/g, (c) =>
        ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]));
    const debounce   = (fn, ms) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };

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

        if (!res.ok) {
            let msg = data.message || `HTTP ${res.status}`;
            if (data.errors && typeof data.errors === 'object') {
                const details = Object.entries(data.errors)
                    .map(([field, msgs]) => `• ${field}: ${Array.isArray(msgs) ? msgs.join(' / ') : msgs}`)
                    .join('\n');
                msg += '\n\n' + details;
            }
            throw new Error(msg);
        }
        return data;
    }

    function showToast(msg, type = 'info') {
        if (typeof window.showSystemToast === 'function') {
            window.showSystemToast(msg, type);
            return;
        }
        console.log(`[issue:${type}] ${msg}`);
    }
    const toastSuccess = (m) => showToast(m, 'success');
    const toastError   = (m) => showToast(m, 'danger');
    const toastWarning = (m) => showToast(m, 'warning');
    const toastInfo    = (m) => showToast(m, 'info');

    async function confirmDialog(msg, opts = {}) {
        if (typeof window.appConfirm === 'function') {
            try { return await window.appConfirm(msg, opts); }
            catch (e) { /* fallback */ }
        }
        return window.confirm(msg);
    }

    /**
     * تحديث رأس جدول التفاصيل ليطابق الأعمدة الثمانية المطلوبة بدقة.
     */
    function ensureDetailsTableHeader() {
        const tbody = $('invDetailsTbody');
        const table = tbody?.closest('table');
        const thead = table?.querySelector('thead');
        if (!thead) return;

        thead.innerHTML = `
            <tr class="small text-muted">
                <th style="width:38px" class="text-center">
                    <input type="checkbox"
                           class="form-check-input"
                           id="checkAllInvDetails"
                           checked
                           title="تحديد الكل"
                           aria-label="تحديد الكل">
                </th>
                <th class="fw-semibold">الصنف</th>
                <th class="fw-semibold">النوع</th>
                <th class="fw-semibold">الرمز</th>
                <th class="text-end fw-semibold" dir="ltr">الكمية</th>
                <th class="text-center fw-semibold">الوحدة</th>
                <th class="text-end fw-semibold" dir="ltr">سعر البيع</th>
                <th class="text-end fw-semibold" dir="ltr">الإجمالي</th>
            </tr>
        `;

        $('checkAllInvDetails')?.addEventListener('change', (e) => {
            const checked = e.target.checked;
            document.querySelectorAll('#invDetailsTbody .inv-detail-check').forEach(cb => {
                cb.checked = checked;
            });
            updateSummaryAndIssueButton();
        });
    }

    function syncCheckAllState() {
        const allBoxes = Array.from(document.querySelectorAll('#invDetailsTbody .inv-detail-check'));
        const checkAll = $('checkAllInvDetails');
        if (!checkAll) return;

        if (!allBoxes.length) {
            checkAll.checked = false;
            checkAll.indeterminate = false;
            return;
        }

        const checkedCount = allBoxes.filter(cb => cb.checked).length;
        checkAll.checked = checkedCount === allBoxes.length;
        checkAll.indeterminate = checkedCount > 0 && checkedCount < allBoxes.length;
    }

    // ============================================================
    // 1. اختيار التوزيع
    // ============================================================
    let distPickerInstance = null;
    let distListData = [];
    let distSearchTerm = '';

    $('btnPickDistribution')?.addEventListener('click', openDistPicker);

    async function openDistPicker() {
        const modalEl = $('distributionPickerModal');
        if (!modalEl) { toastError('مودال التوزيعات غير محمّل.'); return; }

        const Modal = await ensureBootstrap();
        if (Modal) {
            if (!distPickerInstance) distPickerInstance = new Modal(modalEl);
            distPickerInstance.show();
        } else {
            modalEl.style.display = 'block';
            modalEl.classList.add('show');
            document.body.classList.add('modal-open');
        }

        if ($('distSearchInput')) $('distSearchInput').value = '';
        distSearchTerm = '';

        loadDistributions();
    }

    function closeDistPicker() {
        const modalEl = $('distributionPickerModal');
        if (distPickerInstance) distPickerInstance.hide();
        else if (modalEl) {
            modalEl.style.display = 'none';
            modalEl.classList.remove('show');
            document.body.classList.remove('modal-open');
            document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
        }
    }

    document.querySelectorAll('#distributionPickerModal [data-bs-dismiss="modal"]').forEach(btn =>
        btn.addEventListener('click', closeDistPicker));

    $('distSearchInput')?.addEventListener('input', debounce((e) => {
        distSearchTerm = e.target.value.trim().toLowerCase();
        renderDistList();
    }, 300));

    $('distSearchClearBtn')?.addEventListener('click', () => {
        if ($('distSearchInput')) $('distSearchInput').value = '';
        distSearchTerm = '';
        renderDistList();
    });

    async function loadDistributions() {
        $('distLoading')?.classList.remove('d-none');
        $('distEmpty')?.classList.add('d-none');
        $('distError')?.classList.add('d-none');

        try {
            const res = await api(ROUTES.distributions);
            if (res?.success === false) {
                throw new Error(res.message || 'تعذر تحميل التوزيعات.');
            }
            distListData = Array.isArray(res?.data) ? res.data : [];
            renderDistList();
        } catch (e) {
            if ($('distError')) {
                $('distError').textContent = 'فشل تحميل التوزيعات: ' + e.message;
                $('distError').classList.remove('d-none');
            }
        } finally {
            $('distLoading')?.classList.add('d-none');
        }
    }

    function renderDistList() {
        const tbody = $('distTbodyForInvoice');
        if (!tbody) {
            console.warn('[inv] لم أجد #distTbodyForInvoice');
            return;
        }

        tbody.innerHTML = '';

        let rows = distListData;
        if (distSearchTerm) {
            rows = distListData.filter(d =>
                (d.code || '').toLowerCase().includes(distSearchTerm) ||
                (d.date || '').toLowerCase().includes(distSearchTerm)
            );
        }

        if ($('distEmpty')) {
            if (!rows.length) {
                $('distEmpty').textContent = distSearchTerm
                    ? 'لا توجد نتائج مطابقة.'
                    : 'لا توجد توزيعات غير مفوترة.';
                $('distEmpty').classList.remove('d-none');
            } else {
                $('distEmpty').classList.add('d-none');
            }
        }

        rows.forEach((d, i) => {
            const tr = document.createElement('tr');
            tr.style.cursor = 'pointer';
            tr.innerHTML = `
                <td class="text-muted text-center">${i + 1}</td>
                <td class="fw-semibold text-primary">${escapeHtml(d.code)}</td>
                <td class="text-muted small text-center">${escapeHtml(d.date || '—')}</td>
                <td class="text-center">${d.details_count ?? 0}</td>
                <td class="text-center">${d.customers_count ?? 0}</td>
                <td class="text-end text-success fw-semibold" dir="ltr">${fmt(d.total_sale)}</td>
            `;
            tr.addEventListener('click', () => {
                closeDistPicker();
                selectDistribution(d);
            });
            tbody.appendChild(tr);
        });
    }

    function selectDistribution(d) {
        if (!d || !d.id) {
            toastError('بيانات التوزيع غير صالحة.');
            return;
        }

        state.distribution = { id: d.id, code: d.code, date: d.date };
        state.customer = null;
        state.details  = [];

        resetCustomerSection();
        if ($('btnPickCustomer')) $('btnPickCustomer').disabled = false;
        if ($('btnBulkIssue')) $('btnBulkIssue').disabled = false;

        if ($('selectedDistributionLabel')) {
            $('selectedDistributionLabel').innerHTML = `
                <span class="text-primary">${escapeHtml(d.code)}</span>
                <span class="text-muted small"> · ${escapeHtml(d.date || '—')}</span>
            `;
        }
        if ($('selectedCustomerLabel')) {
            $('selectedCustomerLabel').textContent = 'اختر عميلًا من هذا التوزيع';
        }

        toastSuccess(`تم اختيار التوزيع ${d.code}.`);
    }

    // ============================================================
    // 2. اختيار العميل
    // ============================================================
    let custPickerInstance = null;
    let custListData = [];
    let custSearchTerm = '';

    $('btnPickCustomer')?.addEventListener('click', openCustPicker);

    async function openCustPicker() {
        if (!state.distribution) {
            toastError('اختر توزيعًا أولًا.');
            return;
        }
        const modalEl = $('customerPickerModal');
        if (!modalEl) { toastError('مودال العملاء غير محمّل.'); return; }

        const Modal = await ensureBootstrap();
        if (Modal) {
            if (!custPickerInstance) custPickerInstance = new Modal(modalEl);
            custPickerInstance.show();
        } else {
            modalEl.style.display = 'block';
            modalEl.classList.add('show');
            document.body.classList.add('modal-open');
        }

        if ($('custSearchInput')) $('custSearchInput').value = '';
        custSearchTerm = '';

        loadCustomers();
    }

    function closeCustPicker() {
        const modalEl = $('customerPickerModal');
        if (custPickerInstance) custPickerInstance.hide();
        else if (modalEl) {
            modalEl.style.display = 'none';
            modalEl.classList.remove('show');
            document.body.classList.remove('modal-open');
            document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
        }
    }

    document.querySelectorAll('#customerPickerModal [data-bs-dismiss="modal"]').forEach(btn =>
        btn.addEventListener('click', closeCustPicker));

    $('custSearchInput')?.addEventListener('input', debounce((e) => {
        custSearchTerm = e.target.value.trim().toLowerCase();
        renderCustList();
    }, 300));

    $('custSearchClearBtn')?.addEventListener('click', () => {
        if ($('custSearchInput')) $('custSearchInput').value = '';
        custSearchTerm = '';
        renderCustList();
    });

    async function loadCustomers() {
        $('custLoading')?.classList.remove('d-none');
        $('custEmpty')?.classList.add('d-none');
        $('custError')?.classList.add('d-none');

        try {
            const res = await api(ROUTES.distCustomers(state.distribution.id));
            if (res?.success === false) {
                throw new Error(res.message || 'تعذر تحميل العملاء.');
            }
            custListData = Array.isArray(res?.data) ? res.data : [];
            renderCustList();
        } catch (e) {
            if ($('custError')) {
                $('custError').textContent = 'فشل تحميل العملاء: ' + e.message;
                $('custError').classList.remove('d-none');
            }
        } finally {
            $('custLoading')?.classList.add('d-none');
        }
    }

    function renderCustList() {
        const tbody = $('custTbodyForInvoice');
        if (!tbody) return;
        tbody.innerHTML = '';

        let rows = custListData;
        if (custSearchTerm) {
            rows = custListData.filter(c =>
                (c.customer_name  || '').toLowerCase().includes(custSearchTerm) ||
                (c.customer_phone || '').toLowerCase().includes(custSearchTerm) ||
                (c.customer_code  || '').toLowerCase().includes(custSearchTerm)
            );
        }

        if (!rows.length) {
            if ($('custEmpty')) {
                $('custEmpty').textContent = custSearchTerm
                    ? 'لا توجد نتائج مطابقة.'
                    : 'لا يوجد عملاء في هذا التوزيع.';
                $('custEmpty').classList.remove('d-none');
            }
            return;
        }

        rows.forEach((c, i) => {
            const tr = document.createElement('tr');
            tr.style.cursor = 'pointer';
            tr.innerHTML = `
                <td class="text-muted text-center">${i + 1}</td>
                <td>
                    <div class="fw-semibold">
                        ${escapeHtml(c.customer_name)}
                        ${c.customer_code ? `<span class="text-muted small">(${escapeHtml(c.customer_code)})</span>` : ''}
                    </div>
                    ${c.customer_phone ? `<div class="text-muted small">${escapeHtml(c.customer_phone)}</div>` : ''}
                </td>
                <td class="text-center">${c.details_count ?? 0}</td>
                <td class="text-end text-success fw-semibold" dir="ltr">${fmt(c.total_sale)}</td>
            `;
            tr.addEventListener('click', () => {
                closeCustPicker();
                selectCustomer(c);
            });
            tbody.appendChild(tr);
        });
    }

    async function selectCustomer(c) {
        if (!c || !c.customer_id) {
            toastError('بيانات العميل غير مكتملة.');
            return;
        }

        state.customer = c;

        if ($('selectedCustomerLabel')) {
            $('selectedCustomerLabel').innerHTML = `
                <span class="text-success">${escapeHtml(c.customer_name)}</span>
                ${c.customer_phone ? `<span class="text-muted small">· ${escapeHtml(c.customer_phone)}</span>` : ''}
            `;
        }

        try {
            const res = await api(ROUTES.distCustomerDetails(state.distribution.id, c.customer_id));
            if (res?.success === false) {
                toastError(res.message || 'لا توجد تفاصيل.');
                return;
            }
            state.details = Array.isArray(res?.data) ? res.data : [];
            renderDetails(res?.summary || {});
            toastSuccess(`تم اختيار العميل «${c.customer_name}».`);
        } catch (e) {
            toastError('فشل تحميل تفاصيل العميل: ' + e.message);
        }
    }

    // ============================================================
    // 3. رسم التفاصيل (8 أعمدة تشمل التحديد والعملة)
    // ============================================================
    function renderDetails() {
        ensureDetailsTableHeader();

        const tbody = $('invDetailsTbody');
        if (!tbody) return;
        tbody.innerHTML = '';

        if (!state.details.length) {
            tbody.innerHTML = `
                <tr><td colspan="8" class="text-center text-muted py-4">
                    <i class="bi bi-inbox fs-3 d-block mb-1 opacity-50"></i>
                    لا توجد تفاصيل غير مفوترة.
                </td></tr>`;
            updateSummaryAndIssueButton();
            return;
        }

        const coinCodes = [...new Set(state.details.map(d => d.coin_code || 'ر.ي'))];
        const hasMultipleCurrencies = coinCodes.length > 1;

        state.details.forEach(d => {
            const qty = num(d?.quantity);
            const salePrice = num(d?.sale_price);
            const hasExplicitTotal = d?.total_sale !== undefined && d?.total_sale !== null && d?.total_sale !== '';
            const rowTotal = hasExplicitTotal ? num(d.total_sale) : (qty * salePrice);
            const codeVal = d?.code || d?.item_code || '—';
            const coinLabel = d?.coin_code || 'ر.ي';

            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td class="text-center">
                    <input type="checkbox"
                           class="form-check-input inv-detail-check"
                           data-id="${d?.id}"
                           data-coin="${escapeHtml(coinLabel)}"
                           checked>
                </td>
                <td class="fw-semibold small">${escapeHtml(d?.item_name || '—')}</td>
                <td class="small text-muted">${escapeHtml(d?.type_name || '—')}</td>
                <td class="text-muted small">${escapeHtml(codeVal)}</td>
                <td class="text-end fw-semibold text-success" dir="ltr">${fmt(qty, 3)}</td>
                <td class="text-center small text-muted">${escapeHtml(d?.unit_name || '—')}</td>
                <td class="text-end text-muted" dir="ltr">${fmt(salePrice)}</td>
                <td class="text-end fw-semibold" dir="ltr">${fmt(rowTotal)} ${escapeHtml(coinLabel)}</td>
            `;
            tbody.appendChild(tr);
        });

        tbody.querySelectorAll('.inv-detail-check').forEach(cb => {
            cb.addEventListener('change', () => {
                updateSummaryAndIssueButton();
            });
        });

        if (hasMultipleCurrencies) {
            toastWarning(`تنبيه: توجد أصناف بعملات شراء مختلفة (${coinCodes.join(' و ')}). حدد أصناف عملة واحدة لإصدار فاتورة لها.`);
        }

        updateSummaryAndIssueButton();
    }

    function updateSummaryAndIssueButton() {
        syncCheckAllState();

        const checkedBoxes = Array.from(document.querySelectorAll('#invDetailsTbody .inv-detail-check:checked'));
        const checkedIds = new Set(checkedBoxes.map(cb => parseInt(cb.dataset.id, 10)));
        const selectedDetails = (state.details || []).filter(d => checkedIds.has(parseInt(d.id, 10)));

        const selectedCount = selectedDetails.length;
        if ($('btnIssue')) $('btnIssue').disabled = selectedCount === 0;

        let totalSale = 0;
        const qtyByUnit = {};
        const selectedCoins = new Set();

        selectedDetails.forEach(d => {
            const qty = num(d.quantity);
            const price = num(d.sale_price);
            const rowTotal = (d.total_sale !== undefined && d.total_sale !== null && d.total_sale !== '')
                ? num(d.total_sale)
                : (qty * price);
            totalSale += rowTotal;

            const u = d.unit_name || '—';
            qtyByUnit[u] = (qtyByUnit[u] || 0) + qty;
            selectedCoins.add(d.coin_code || 'ر.ي');
        });

        if ($('invItemsCount')) $('invItemsCount').textContent = selectedCount;

        const qtyParts = Object.entries(qtyByUnit)
            .filter(([, q]) => num(q) > 0)
            .map(([u, q]) => `${fmt(q, 3)} ${escapeHtml(u)}`);
        if ($('invQty')) $('invQty').textContent = qtyParts.length ? qtyParts.join(' + ') : '—';

        const coinSuffix = selectedCoins.size === 1 ? [...selectedCoins][0] : 'ر.ي';
        if ($('invTotalSale')) $('invTotalSale').textContent = `${fmt(totalSale)} ${coinSuffix}`;
    }

    function resetCustomerSection() {
        ensureDetailsTableHeader();
        state.customer = null;
        state.details  = [];

        if ($('selectedCustomerLabel')) $('selectedCustomerLabel').textContent = 'اختر عميلًا من هذا التوزيع';

        const tbody = $('invDetailsTbody');
        if (tbody) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="8" class="text-center text-muted py-4">
                        اختر عميلًا من التوزيع لعرض تفاصيله.
                    </td>
                </tr>`;
        }

        if ($('invItemsCount')) $('invItemsCount').textContent = 0;
        if ($('invQty'))        $('invQty').textContent = '—';
        if ($('invTotalSale'))  $('invTotalSale').textContent = '0.00';
        if ($('btnIssue'))      $('btnIssue').disabled = true;
    }

    // ============================================================
    // 4. إلغاء العملية
    // ============================================================
    $('btnCancel')?.addEventListener('click', async () => {
        const ok = await confirmDialog('إلغاء العملية والعودة للبداية؟', {
            title: 'إلغاء', okText: 'متابعة', cancelText: 'تراجع', danger: true,
        });
        if (!ok) return;

        state.distribution     = null;
        state.customer         = null;
        state.details          = [];
        state.paymentMethod    = 2;
        state.paymentAccountId = null;

        const cashRadio = $('pmCash');
        if (cashRadio) cashRadio.checked = true;

        if ($('selectedDistributionLabel')) $('selectedDistributionLabel').textContent = 'لم يتم اختيار توزيع';
        const accountInput = $('paymentAccountTrigger');
        if (accountInput) accountInput.value = '';

        resetCustomerSection();
        updatePaymentAccountVisibility();
        if ($('btnPickCustomer')) $('btnPickCustomer').disabled = true;
        if ($('btnBulkIssue')) $('btnBulkIssue').disabled = true;

        toastInfo('تم إلغاء العملية.');
    });

    // ============================================================
    // 5. حساب الدفع
    // ============================================================
    $('paymentAccountTrigger')?.addEventListener('click', () => {
        if (state.paymentMethod === 1) {
            toastWarning('الآجل لا يحتاج حساب دفع.');
            return;
        }

        if (typeof window.AccountPicker === 'undefined') {
            toastError('مكوّن AccountPicker غير محمّل.');
            return;
        }

        window.__accountPickerOwner = 'payment';
        const type = state.paymentMethod === 3 ? 'bank' : 'cash';

        window.AccountPicker.open(type, (account) => {
            state.paymentAccountId = account.id;
            const input = $('paymentAccountTrigger');
            if (input) {
                input.value = account.code ? `${account.name} (${account.code})` : account.name;
            }
            toastSuccess(`تم اختيار: ${account.name}`);
        }, {
            allowedTypes: [type],
        });
    });

    document.querySelectorAll('input[name="paymentMethod"]').forEach(radio => {
        radio.addEventListener('change', (e) => {
            state.paymentMethod = parseInt(e.target.value, 10) || 2;
            state.paymentAccountId = null;
            const input = $('paymentAccountTrigger');
            if (input) input.value = '';
            updatePaymentAccountVisibility();
        });
    });

    function updatePaymentAccountVisibility() {
        const isCredit = state.paymentMethod === 1;
        if ($('paymentAccountWrapper')) {
            $('paymentAccountWrapper').style.display = isCredit ? 'none' : '';
        }
    }

    // ============================================================
    // 6. إصدار الفاتورة
    // ============================================================
    $('btnIssue')?.addEventListener('click', issueInvoice);

    async function issueInvoice() {
        if (!state.distribution) { toastError('اختر توزيعًا أولًا.'); return; }
        if (!state.customer) { toastError('اختر عميلًا أولًا.'); return; }
        if (!state.details.length) { toastError('لا توجد تفاصيل قابلة للفوترة.'); return; }
        if (state.paymentMethod !== 1 && !state.paymentAccountId) {
            toastError('اختر حساب الدفع أولًا (نقدي/بنك / محفظة / صراف).');
            return;
        }

        const checkedBoxes = Array.from(document.querySelectorAll('#invDetailsTbody .inv-detail-check:checked'));
        const selectedDetailIds = checkedBoxes.map(cb => parseInt(cb.dataset.id, 10)).filter(Boolean);
        if (!selectedDetailIds.length) {
            toastError('يرجى تحديد بند واحد على الأقل للفوترة.');
            return;
        }

        const ok = await confirmDialog(
            `سيتم إصدار فاتورة للعميل «${state.customer.customer_name}» من التوزيع «${state.distribution.code}» تشمل ${selectedDetailIds.length} بند محدد. متابعة؟`,
            { title: 'إصدار فاتورة', okText: 'إصدار', cancelText: 'إلغاء' }
        );
        if (!ok) return;

        if ($('btnIssue')) $('btnIssue').disabled = true;

        try {
            const payload = {
                customer_id:        state.customer.customer_id,
                distribution_ids:   [state.distribution.id],
                detail_ids:         selectedDetailIds,
                payment_method:     state.paymentMethod,
                payment_account_id: state.paymentMethod === 1 ? null : state.paymentAccountId,
            };

            const res = await api(ROUTES.issueInvoice, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });

            toastSuccess(res.message || 'تم إصدار الفاتورة.');
            if (res.invoice_number) {
                setTimeout(() => toastSuccess(`فاتورة البيع رقم: ${res.invoice_number}`), 500);
            }

            ensureDetailsTableHeader();
            state.customer         = null;
            state.details          = [];
            state.paymentAccountId = null;

            const accountInput = $('paymentAccountTrigger');
            if (accountInput) accountInput.value = '';

            if ($('selectedCustomerLabel')) $('selectedCustomerLabel').textContent = 'اختر عميلًا آخر';
            if ($('invDetailsTbody')) {
                $('invDetailsTbody').innerHTML = `
                    <tr><td colspan="8" class="text-center text-muted py-4">
                        تمت الفوترة. اختر عميلًا جديدًا لعرض تفاصيله.
                    </td></tr>`;
            }
            if ($('invItemsCount')) $('invItemsCount').textContent = 0;
            if ($('invQty'))        $('invQty').textContent = '—';
            if ($('invTotalSale'))  $('invTotalSale').textContent = '0.00';
            syncCheckAllState();

        } catch (e) {
            toastError('فشل إصدار الفاتورة: ' + e.message);
            updateSummaryAndIssueButton();
        }
    }

    // ============================================================
    // 7. الإصدار الجماعي: فاتورة مستقلة لكل عميل محدد
    // ============================================================
    let bulkModalInstance = null;

    $('btnBulkIssue')?.addEventListener('click', openBulkModal);

    function closeBulkModal() {
        const modalEl = $('bulkIssueModal');
        if (bulkModalInstance) bulkModalInstance.hide();
        else if (modalEl) {
            modalEl.style.display = 'none';
            modalEl.classList.remove('show');
            document.body.classList.remove('modal-open');
            document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
        }
    }

    document.querySelectorAll('#bulkIssueModal [data-bs-dismiss="modal"]').forEach(btn =>
        btn.addEventListener('click', closeBulkModal));

    async function openBulkModal() {
        if (!state.distribution) {
            toastError('اختر توزيعًا أولًا.');
            return;
        }
        const modalEl = $('bulkIssueModal');
        if (!modalEl) { toastError('مودال الإصدار الجماعي غير محمّل.'); return; }

        state.bulkResults = {};

        if ($('bulkIssueDistLabel')) {
            $('bulkIssueDistLabel').textContent = `التوزيع: ${state.distribution.code} — ${state.distribution.date || ''}`;
        }
        if ($('bulkCheckAll')) $('bulkCheckAll').checked = true;
        if ($('bulkCustomersTbody')) {
            $('bulkCustomersTbody').innerHTML = `
                <tr><td colspan="5" class="text-center text-muted py-4">
                    <span class="spinner-border spinner-border-sm me-1"></span> جارٍ التحميل...
                </td></tr>`;
        }
        updateBulkSelection();

        const Modal = await ensureBootstrap();
        if (Modal) {
            if (!bulkModalInstance) bulkModalInstance = new Modal(modalEl);
            bulkModalInstance.show();
        } else {
            modalEl.style.display = 'block';
            modalEl.classList.add('show');
            document.body.classList.add('modal-open');
        }

        try {
            const res = await api(ROUTES.distCustomers(state.distribution.id));
            state.bulkCustomers = Array.isArray(res?.data) ? res.data : [];
            renderBulkCustomers();
        } catch (e) {
            state.bulkCustomers = [];
            if ($('bulkCustomersTbody')) {
                $('bulkCustomersTbody').innerHTML = `
                    <tr><td colspan="5" class="text-center text-danger py-4">
                        فشل التحميل: ${escapeHtml(e.message)}
                    </td></tr>`;
            }
            updateBulkSelection();
        }
    }

    function renderBulkCustomers() {
        const tbody = $('bulkCustomersTbody');
        if (!tbody) return;
        tbody.innerHTML = '';

        if (!state.bulkCustomers.length) {
            tbody.innerHTML = `
                <tr><td colspan="5" class="text-center text-muted py-4">
                    لا يوجد عملاء بانتظار الفوترة في هذا التوزيع.
                </td></tr>`;
            updateBulkSelection();
            return;
        }

        state.bulkCustomers.forEach(c => {
            const cid = parseInt(c.customer_id, 10);
            const result = state.bulkResults[cid];
            const done = !!result?.success;

            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td class="text-center">
                    <input type="checkbox" class="form-check-input bulk-cust-check" data-id="${cid}" ${done ? 'disabled' : 'checked'}>
                </td>
                <td>
                    <div class="fw-semibold small">
                        ${escapeHtml(c.customer_name)}
                        ${c.customer_code ? `<span class="text-muted">(${escapeHtml(c.customer_code)})</span>` : ''}
                    </div>
                    ${c.customer_phone ? `<div class="text-muted small">${escapeHtml(c.customer_phone)}</div>` : ''}
                </td>
                <td class="text-center">${c.details_count ?? 0}</td>
                <td class="text-end text-success fw-semibold" dir="ltr">${fmt(c.total_sale)}</td>
                <td class="text-center small" data-result-cell="${cid}">${result ? bulkResultHtml(result) : '—'}</td>
            `;
            tbody.appendChild(tr);
        });

        tbody.querySelectorAll('.bulk-cust-check').forEach(cb =>
            cb.addEventListener('change', updateBulkSelection));

        updateBulkSelection();
    }

    function bulkResultHtml(r) {
        if (r.success) {
            return `<span class="badge bg-success-subtle text-success">${escapeHtml(r.invoice_number || 'تم')}</span>`;
        }
        return `
            <span class="badge bg-danger-subtle text-danger">فشل</span>
            <div class="text-danger" style="font-size:0.68rem;">${escapeHtml(r.message || '')}</div>
        `;
    }

    function renderBulkResults() {
        Object.values(state.bulkResults).forEach(r => {
            const cid = parseInt(r.customer_id, 10);
            const cell = document.querySelector(`#bulkCustomersTbody [data-result-cell="${cid}"]`);
            if (cell) cell.innerHTML = bulkResultHtml(r);

            if (r.success) {
                const cb = document.querySelector(`#bulkCustomersTbody .bulk-cust-check[data-id="${cid}"]`);
                if (cb) {
                    cb.checked = false;
                    cb.disabled = true;
                }
            }
        });
        updateBulkSelection();
    }

    function updateBulkSelection() {
        const boxes = Array.from(document.querySelectorAll('#bulkCustomersTbody .bulk-cust-check:not(:disabled)'));
        const checked = boxes.filter(cb => cb.checked).length;

        if ($('bulkSelectedCount')) $('bulkSelectedCount').textContent = checked;

        const checkAll = $('bulkCheckAll');
        if (checkAll) {
            checkAll.checked = boxes.length > 0 && checked === boxes.length;
            checkAll.indeterminate = checked > 0 && checked < boxes.length;
            checkAll.disabled = boxes.length === 0;
        }

        if ($('btnConfirmBulkIssue')) $('btnConfirmBulkIssue').disabled = checked === 0 || state.bulkBusy;
    }

    $('bulkCheckAll')?.addEventListener('change', (e) => {
        const checked = e.target.checked;
        document.querySelectorAll('#bulkCustomersTbody .bulk-cust-check:not(:disabled)').forEach(cb => {
            cb.checked = checked;
        });
        updateBulkSelection();
    });

    $('btnConfirmBulkIssue')?.addEventListener('click', confirmBulkIssue);

    async function confirmBulkIssue() {
        if (state.bulkBusy) return;
        if (!state.distribution) { toastError('اختر توزيعًا أولًا.'); return; }

        const ids = Array.from(document.querySelectorAll('#bulkCustomersTbody .bulk-cust-check:checked:not(:disabled)'))
            .map(cb => parseInt(cb.dataset.id, 10))
            .filter(Boolean);

        if (!ids.length) {
            toastError('حدد عميلًا واحدًا على الأقل.');
            return;
        }

        if (state.paymentMethod !== 1 && !state.paymentAccountId) {
            toastError('اختر حساب الدفع أولًا (نقدي/بنك / محفظة / صراف).');
            return;
        }

        const ok = await confirmDialog(
            `سيتم إصدار فاتورة بيع مستقلة لكل عميل من ${ids.length} عميل في التوزيع «${state.distribution.code}». متابعة؟`,
            { title: 'إصدار جماعي للفواتير', okText: 'إصدار', cancelText: 'إلغاء' }
        );
        if (!ok) return;

        state.bulkBusy = true;
        state.bulkResults = {};
        $('bulkIssueProgress')?.classList.remove('d-none');
        updateBulkSelection();

        try {
            const res = await api(ROUTES.issueBulkInvoices, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    distribution_ids:   [state.distribution.id],
                    customer_ids:       ids,
                    payment_method:     state.paymentMethod,
                    payment_account_id: state.paymentMethod === 1 ? null : state.paymentAccountId,
                }),
            });

            (res.results || []).forEach(r => {
                state.bulkResults[parseInt(r.customer_id, 10)] = r;
            });
            renderBulkResults();

            const s = res.summary || { issued: 0, failed: 0 };
            if (s.failed > 0) toastWarning(res.message || `تم إصدار ${s.issued} فاتورة وفشل ${s.failed}.`);
            else toastSuccess(res.message || `تم إصدار ${s.issued} فاتورة بنجاح.`);

            // مسح العميل الفردي المختار لأن صفوفه قد تغيّرت بالفوترة
            state.customer = null;
            state.details  = [];
            resetCustomerSection();
        } catch (e) {
            toastError('فشل الإصدار الجماعي: ' + e.message);
        } finally {
            state.bulkBusy = false;
            $('bulkIssueProgress')?.classList.add('d-none');
            updateBulkSelection();
        }
    }

    // ============================================================
    // التهيئة
    // ============================================================
    ensureDetailsTableHeader();
    updatePaymentAccountVisibility();
});
