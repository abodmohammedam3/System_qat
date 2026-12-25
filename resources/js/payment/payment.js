/**
 * ═══════════════════════════════════════════════════════════
 * صفحة سند الصرف
 * ═══════════════════════════════════════════════════════════
 */

import '../receipt/accountPicker.js';

if (
    window.AccountPicker &&
    typeof window.AccountPicker.setUrl === 'function'
) {
    window.AccountPicker.setUrl(
        '/operation/accounting/paymentVouchers/picker'
    );
}

function initPaymentVoucherPage() {

    console.log('🚀 بدء تهيئة صفحة سند الصرف');

    const API = '/operation/accounting/paymentVouchers';

    function toast(message, type = 'info') {
        if (typeof showSystemToast === 'function') {
            showSystemToast(message, type);
        } else {
            console.log(`[${type}] ${message}`);
        }
    }

    function toastInfo(message)    { toast(message, 'info'); }
    function toastSuccess(message) { toast(message, 'success'); }
    function toastWarning(message) { toast(message, 'warning'); }
    function toastError(message)   { toast(message, 'danger'); }

    if (typeof Modals !== 'undefined' && Modals.initAll) {
        Modals.initAll();
    }

    const state = new StateManager('payment-voucher');

    let saveInProgress = false;
    let lastSaveTime = 0;
    const MIN_SAVE_INTERVAL = 1500;

    let beneficiaryBalanceInfo = null;
    let currentBalanceInfo = null;
    let originalPaymentAccountID = null;
    let originalPaymentLocalAmount = 0;
    let currentVoucherIsPosted = false;

    function unwrap(json) {
        if (!json || typeof json !== 'object') return {};
        if (
            json.data &&
            typeof json.data === 'object' &&
            !Array.isArray(json.data)
        ) {
            return json.data;
        }
        return json;
    }

    function pickArray(obj, ...keys) {
        for (const k of keys) {
            const v = obj?.[k];
            if (Array.isArray(v)) return v;
        }
        return [];
    }

    function handleApiError(data, fallback = 'حدث خطأ غير متوقع.') {
        if (!data || typeof data !== 'object') return fallback;

        const errors = data.errors || {};
        for (const field in errors) {
            const val = errors[field];
            const msg = Array.isArray(val) ? val[0] : val;
            if (msg && String(msg).trim() !== '') {
                return String(msg).trim();
            }
        }

        if (data.message && String(data.message).trim() !== '') {
            return String(data.message).trim();
        }

        return fallback;
    }

    async function parseJsonSafely(response) {
        const text = await response.text();
        if (!text) return {};
        try {
            return JSON.parse(text);
        } catch (err) {
            return {
                success: false,
                message: response.ok
                    ? 'استجابة غير متوقعة من الخادم.'
                    : `حدث خطأ من الخادم (${response.status}).`,
            };
        }
    }

    function clearPaymentAccountSelection() {
        const paymentID = document.getElementById('PaymentAccountID');
        const paymentName = document.getElementById('PaymentAccountName');

        if (paymentID) {
            paymentID.value = '';
            delete paymentID.dataset.currencyLocked;
        }
        if (paymentName) {
            paymentName.value = '';
        }

        currentBalanceInfo = null;
        originalPaymentLocalAmount = 0;
    }

    // ═══════════════════════════════════════════════════════════
    // LOCK EXCHANGE RATE
    // ═══════════════════════════════════════════════════════════

    function lockExchangeRate() {
        const exchangeEl = document.getElementById('ExchangeRate');
        if (!exchangeEl) return;

        exchangeEl.readOnly = true;
        exchangeEl.tabIndex = -1;
        exchangeEl.style.cursor = 'not-allowed';
        exchangeEl.style.backgroundColor = 'var(--bs-tertiary-bg)';
    }

    lockExchangeRate();

    // ═══════════════════════════════════════════════════════════
    // STATE
    // ═══════════════════════════════════════════════════════════

    state.setFields([
        'PaymentVoucherNumber',
        'PaymentVoucherDate',
        'BeneficiaryAccountName',
        'PaymentAccountName',
        'Amount',
        'CoinsID',
        'ExchangeRate',
        'PaymentMethod',
        'Notes',
    ]);

    state.setButtons({
        add:     'btnNewPaymentVoucher',
        save:    'btnSavePaymentVoucher',
        saveNew: 'btnSaveAndNewPaymentVoucher',
        cancel:  'btnCancelPaymentVoucher',
        edit:    'btnEditPaymentVoucher',
        print:   'btnPrintPaymentVoucher',
        search:  'btnSearchPaymentVoucher',
    });

    state.onModeChange(function (mode) {
        toggleFormDisabled(mode === 'view');
        updateDisplay();
        lockExchangeRate();

        const hasData = !!document.getElementById('PaymentVoucherNumber')?.dataset.id;
        updateActionButtons(mode, currentVoucherIsPosted, hasData);

        updateSummary();
    });

    // ═══════════════════════════════════════════════════════════
    // ACTION BUTTONS
    // ═══════════════════════════════════════════════════════════

    function updateActionButtons(mode, isPosted, hasData) {

        const isView = (mode === 'view');

        const saveBtn    = document.getElementById('btnSavePaymentVoucher');
        const saveNewBtn = document.getElementById('btnSaveAndNewPaymentVoucher');
        const cancelBtn  = document.getElementById('btnCancelPaymentVoucher');

        if (isView) {
            if (saveBtn)    saveBtn.disabled = true;
            if (saveNewBtn) saveNewBtn.disabled = true;
            if (cancelBtn)  cancelBtn.classList.add('d-none');
        } else {
            if (saveBtn)    saveBtn.disabled = false;
            if (saveNewBtn) saveNewBtn.disabled = false;
            if (cancelBtn)  cancelBtn.classList.remove('d-none');
        }

        const newBtn = document.getElementById('btnNewPaymentVoucher');
        if (newBtn) newBtn.disabled = !isView;

        const searchBtn = document.getElementById('btnSearchPaymentVoucher');
        if (searchBtn) searchBtn.disabled = !isView || hasData;

        const editBtn = document.getElementById('btnEditPaymentVoucher');
        if (editBtn) {
            editBtn.disabled = !hasData || isPosted || !isView;
            editBtn.classList.toggle('d-none', isPosted);
        }

        const postBtn = document.getElementById('btnPostPaymentVoucher');
        if (postBtn) {
            const show = hasData && !isPosted;
            postBtn.classList.toggle('d-none', !show);
            postBtn.disabled = !hasData || isPosted || !isView;
        }

        const unpostBtn = document.getElementById('btnUnpostPaymentVoucher');
        if (unpostBtn) {
            const show = hasData && isPosted;
            unpostBtn.classList.toggle('d-none', !show);
            unpostBtn.disabled = !hasData || !isPosted || !isView;
        }

        const printBtn = document.getElementById('btnPrintPaymentVoucher');
        if (printBtn) printBtn.disabled = !hasData;
    }

    // ═══════════════════════════════════════════════════════════
    // تحميل العملات ورقم السند
    // ═══════════════════════════════════════════════════════════

    async function loadCurrencies() {
        try {
            const response = await fetch(
                `${API}/currencies`,
                { headers: { 'Accept': 'application/json' } }
            );
            const data = await parseJsonSafely(response);

            if (!response.ok || !data.success) return;

            const payload = unwrap(data);
            const rows = pickArray(payload, 'currencies', 'rows');

            const select = document.getElementById('CoinsID');
            if (!select) return;

            select.innerHTML = '<option value="">اختر العملة</option>';

            rows.forEach(c => {
                const option = document.createElement('option');
                option.value = c.id;
                option.textContent = `${c.code} - ${c.name}`;
                option.dataset.rate = c.exchangeRate ?? 1;
                select.appendChild(option);
            });
        } catch (error) {
            console.error('❌ خطأ في تحميل العملات:', error);
        }
    }

    async function loadNextVoucherNumber() {
        try {
            const response = await fetch(
                `${API}/next-number`,
                { headers: { 'Accept': 'application/json' } }
            );
            const data = await parseJsonSafely(response);

            const payload = unwrap(data);
            const nextNumber = payload.nextNumber || payload.voucherNumber || data.nextNumber;

            if (response.ok && data.success && nextNumber) {
                const numberEl = document.getElementById('PaymentVoucherNumber');
                if (numberEl) numberEl.value = nextNumber;

                updateDisplay();
                return nextNumber;
            }
        } catch (error) {
            console.error('❌ خطأ في جلب رقم السند:', error);
        }
        return null;
    }

    document.getElementById('CoinsID')?.addEventListener('change', function () {
        const selectedOption = this.options[this.selectedIndex];
        const rate = parseFloat(selectedOption?.dataset?.rate) || 1;

        const exchangeRateEl = document.getElementById('ExchangeRate');
        if (exchangeRateEl) exchangeRateEl.value = rate;

        const paymentAccountID = document.getElementById('PaymentAccountID');

        if (this.value && paymentAccountID && paymentAccountID.value) {
            clearPaymentAccountSelection();
        }

        if (
            state.mode !== 'view' &&
            !paymentAccountID?.dataset?.currencyLocked
        ) {
            this.disabled = false;
            this.classList.remove('bg-body-secondary');
            delete this.dataset.locked;
        }

        updateSummary();
    });

    loadCurrencies();

    // ═══════════════════════════════════════════════════════════
    // حساب المستفيد
    // ═══════════════════════════════════════════════════════════

    document.getElementById('BeneficiaryAccountName')?.addEventListener('click', function (e) {
        e.preventDefault();

        if (state.mode === 'view' || saveInProgress) return;

        if (typeof window.AccountPicker === 'undefined') {
            toastError('مودال اختيار الحسابات غير محمّل');
            return;
        }

        window.AccountPicker.open(
            'supplier',
            function (account) {
                document.getElementById('BeneficiaryAccountID').value = account.id;
                document.getElementById('BeneficiaryAccountName').value =
                    account.code + ' - ' + account.name;

                beneficiaryBalanceInfo = {
                    id: account.id,
                    name: account.name,
                    balance: parseFloat(account.balance) || 0,
                    nature: (account.nature !== null && account.nature !== undefined)
                        ? parseInt(account.nature, 10)
                        : 0,
                };

                updateSummary();
            },
            { allowedTypes: ['supplier', 'customer', 'expense'] }
        );
    });

    // ═══════════════════════════════════════════════════════════
    // حساب الصرف — الصندوق / البنك
    // ═══════════════════════════════════════════════════════════

    document.getElementById('PaymentAccountName')?.addEventListener('click', function (e) {
        e.preventDefault();

        if (state.mode === 'view' || saveInProgress) return;

        if (typeof window.AccountPicker === 'undefined') {
            toastError('مودال اختيار الحسابات غير محمّل');
            return;
        }

        const paymentMethod = document.getElementById('PaymentMethod').value;
        const methodInt = parseInt(paymentMethod, 10) || 2;
        const type = methodInt === 3 ? 'bank' : 'cash';

        const currentCoinsID = document.getElementById('CoinsID').value || null;

        window.AccountPicker.open(
            type,
            function (account) {
                document.getElementById('PaymentAccountID').value = account.id;
                document.getElementById('PaymentAccountName').value =
                    account.code + ' - ' + account.name;

                currentBalanceInfo = {
                    id: account.id,
                    name: account.name,
                    // الرصيد الأصلي بعملة الصندوق/البنك
                    balance: parseFloat(account.balance) || 0,
                    // الرصيد بعملة النظام — للمقارنة مع المبلغ المحلي
                    base_balance: parseFloat(
                        account.base_balance !== undefined && account.base_balance !== null
                            ? account.base_balance
                            : account.balance
                    ) || 0,
                    currency_code: account.currency_code || null,
                };

                const paymentAccountID = document.getElementById('PaymentAccountID');

                if (account.currency_id) {
                    const coinsSelect = document.getElementById('CoinsID');

                    const exists = Array.from(coinsSelect.options).some(
                        o => String(o.value) === String(account.currency_id)
                    );

                    if (!exists) {
                        const opt = document.createElement('option');
                        opt.value = account.currency_id;
                        opt.textContent = account.currency_code || '';
                        opt.dataset.rate = account.exchange_rate || 1;
                        coinsSelect.appendChild(opt);
                    }

                    coinsSelect.value = account.currency_id;
                    coinsSelect.disabled = true;
                    coinsSelect.classList.add('bg-body-secondary');
                    coinsSelect.dataset.locked = '1';

                    const exchangeEl = document.getElementById('ExchangeRate');
                    if (exchangeEl) exchangeEl.value = account.exchange_rate || 1;

                    lockExchangeRate();

                    if (paymentAccountID) {
                        paymentAccountID.dataset.currencyLocked = '1';
                    }

                    updateSummary();

                    toastInfo('تم قفل العملة على: ' + (account.currency_code || ''));
                } else if (paymentAccountID) {
                    delete paymentAccountID.dataset.currencyLocked;
                }
            },
            { coinsID: currentCoinsID, allowedTypes: [type] }
        );
    });

    // ═══════════════════════════════════════════════════════════
    // طريقة الصرف — change
    // ═══════════════════════════════════════════════════════════

    document.getElementById('PaymentMethod')?.addEventListener('change', function () {
        const methodInt = parseInt(this.value, 10) || 0;

        const paymentContainer = document.getElementById('paymentAccountContainer');
        const paymentLabel = document.getElementById('paymentAccountLabel');

        clearPaymentAccountSelection();

        if (!paymentContainer) return;

        if (methodInt === 2 || methodInt === 3) {
            paymentContainer.classList.remove('d-none');
            if (paymentLabel) {
                paymentLabel.textContent = methodInt === 2
                    ? 'حساب الصندوق'
                    : 'حساب البنك / المحفظة / الصراف';
            }
        } else {
            paymentContainer.classList.add('d-none');
        }

        const coinsSelect = document.getElementById('CoinsID');
        if (coinsSelect && state.mode !== 'view') {
            coinsSelect.disabled = false;
            coinsSelect.classList.remove('bg-body-secondary');
            delete coinsSelect.dataset.locked;
        }
    });

    // ═══════════════════════════════════════════════════════════
    // تعطيل النموذج
    // ═══════════════════════════════════════════════════════════

    function toggleFormDisabled(disabled) {
        const paymentID = document.getElementById('PaymentAccountID');
        const coinsSelect = document.getElementById('CoinsID');

        ['Amount', 'PaymentMethod', 'Notes'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.disabled = disabled;
        });

        if (coinsSelect) {
            const isCurrencyLocked = Boolean(paymentID?.dataset?.currencyLocked);
            coinsSelect.disabled = disabled || isCurrencyLocked;
        }

        ['BeneficiaryAccountName', 'PaymentAccountName'].forEach(id => {
            const el = document.getElementById(id);
            if (!el) return;

            el.classList.toggle('bg-body-secondary', disabled);
            el.style.cursor = disabled ? 'not-allowed' : 'pointer';
        });

        lockExchangeRate();
    }

    // ═══════════════════════════════════════════════════════════
    // SUMMARY
    // ═══════════════════════════════════════════════════════════

    window.updateSummary = function () {

        const amount = parseFloat(document.getElementById('Amount')?.value) || 0;
        const rate = parseFloat(document.getElementById('ExchangeRate')?.value) || 1;
        const paid = amount * rate;

        /* ═══ التفقيط ═══ */
        const coinsSelect = document.getElementById('CoinsID');
        const selectedOption = coinsSelect?.options[coinsSelect.selectedIndex];
        const currencyName =
            selectedOption?.textContent?.split(' - ')[1]?.trim() || '';

        const amountWordsEl = document.getElementById('AmountWords');
        if (amountWordsEl) {
            if (amount <= 0 || isNaN(amount)) {
                amountWordsEl.value = '';
            } else if (typeof Utils !== 'undefined' && Utils.numberToWords) {
                amountWordsEl.value = Utils.numberToWords(amount, currencyName);
            }
        }

        /* ═══ الرصيد ═══ */
        const prevBalance = beneficiaryBalanceInfo?.balance || 0;
        const nature = parseInt(beneficiaryBalanceInfo?.nature ?? 0, 10);

        const remain = nature === 1
            ? prevBalance - paid
            : prevBalance + paid;

        const summaryPrevious = document.getElementById('SummaryPrevious');
        const summaryPaid     = document.getElementById('SummaryPaid');
        const summaryRemain   = document.getElementById('SummaryRemain');

        if (summaryPrevious) summaryPrevious.textContent = prevBalance.toFixed(2);
        if (summaryPaid)     summaryPaid.textContent     = paid.toFixed(2);
        if (summaryRemain)   summaryRemain.textContent   = remain.toFixed(2);
    };

    // ═══════════════════════════════════════════════════════════
    // DISPLAY & STATUS / AUDIT INFO
    // ═══════════════════════════════════════════════════════════

    function updateDisplay() {
        const num  = document.getElementById('PaymentVoucherNumber')?.value || '';
        const date = document.getElementById('PaymentVoucherDate')?.value   || '';

        const displayNum  = document.getElementById('PaymentVoucherNumberDisplay');
        const displayDate = document.getElementById('PaymentVoucherDateDisplay');

        if (displayNum) {
            displayNum.textContent = num ? 'رقم السند: ' + num : 'رقم السند: --';
        }

        if (displayDate) {
            displayDate.innerHTML = date
                ? '<i class="bi bi-calendar3 me-1"></i> ' + date
                : '<i class="bi bi-calendar3 me-1"></i> --';
        }
    }

    function updateVoucherMetaDisplay(voucher = null) {
        const badgeEl = document.getElementById('VoucherStatusBadge');
        const auditBox = document.getElementById('VoucherAuditInfo');
        const createdByEl = document.getElementById('VoucherCreatedBy');
        const postedByWrapper = document.getElementById('VoucherPostedByWrapper');
        const postedByEl = document.getElementById('VoucherPostedBy');

        const voucherId = voucher ? (voucher.paymentID || voucher.id) : null;
        const isPosted = voucher ? Boolean(voucher.isPosted) : Boolean(currentVoucherIsPosted);

        if (badgeEl) {
            if (!voucherId) {
                badgeEl.textContent = 'مسودة';
                badgeEl.className = 'badge bg-secondary';
            } else if (isPosted) {
                badgeEl.textContent = 'مرحّل';
                badgeEl.className = 'badge bg-success';
            } else {
                badgeEl.textContent = 'مسودة';
                badgeEl.className = 'badge bg-warning text-dark';
            }
        }

        if (auditBox) {
            if (!voucherId) {
                auditBox.classList.add('d-none');
                if (createdByEl) createdByEl.textContent = '—';
                if (postedByEl) postedByEl.textContent = '—';
                if (postedByWrapper) postedByWrapper.classList.add('d-none');
                return;
            }

            auditBox.classList.remove('d-none');

            if (createdByEl) {
                createdByEl.textContent = voucher.createdByName
                    || (voucher.createdBy ? `#${voucher.createdBy}` : '—');
            }

            if (postedByWrapper && postedByEl) {
                if (isPosted && (voucher.postedByName || voucher.postedBy)) {
                    postedByEl.textContent = voucher.postedByName || `#${voucher.postedBy}`;
                    postedByWrapper.classList.remove('d-none');
                } else {
                    postedByEl.textContent = '—';
                    postedByWrapper.classList.add('d-none');
                }
            }
        }
    }

    // ═══════════════════════════════════════════════════════════
    // ORIGINAL DATA
    // ═══════════════════════════════════════════════════════════

    let originalVoucherData = null;

    function captureVoucherData() {
        return {
            beneficiaryAccountID: document.getElementById('BeneficiaryAccountID').value.trim(),
            paymentAccountID:     document.getElementById('PaymentAccountID').value.trim(),
            coinsID:              document.getElementById('CoinsID').value.trim(),
            amount:               parseFloat(document.getElementById('Amount').value) || 0,
            exchangeRate:         parseFloat(document.getElementById('ExchangeRate').value) || 1,
            paymentMethod:        document.getElementById('PaymentMethod').value || '',
            notes:                document.getElementById('Notes').value.trim(),
            voucherDate:          document.getElementById('PaymentVoucherDate').value || '',
        };
    }

    function hasChanges() {
        if (!originalVoucherData) return true;

        return JSON.stringify(captureVoucherData())
            !== JSON.stringify(originalVoucherData);
    }

    function hasAnyInput() {
        return ['BeneficiaryAccountID', 'PaymentAccountID', 'Amount', 'Notes']
            .some(id => {
                const el = document.getElementById(id);
                if (!el) return false;
                const val = (el.value ?? '').toString().trim();
                return val !== '';
            });
    }

    // ═══════════════════════════════════════════════════════════
    // CLEAR
    // ═══════════════════════════════════════════════════════════

    function clearForm() {
        [
            'PaymentVoucherNumber',
            'PaymentVoucherDate',
            'BeneficiaryAccountID',
            'BeneficiaryAccountName',
            'PaymentAccountID',
            'PaymentAccountName',
            'Amount',
            'CoinsID',
            'ExchangeRate',
            'PaymentMethod',
            'Notes',
        ].forEach(id => {
            const el = document.getElementById(id);
            if (!el) return;

            if (el.tagName === 'SELECT') {
                el.selectedIndex = 0;
            } else {
                el.value = '';
            }
        });

        document.getElementById('paymentAccountContainer')?.classList.add('d-none');

        const amountWords = document.getElementById('AmountWords');
        if (amountWords) amountWords.value = '';

        ['SummaryPrevious', 'SummaryPaid', 'SummaryRemain'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.textContent = '0.00';
        });

        const coinsSelect = document.getElementById('CoinsID');
        if (coinsSelect) {
            coinsSelect.disabled = false;
            coinsSelect.classList.remove('bg-body-secondary');
            delete coinsSelect.dataset.locked;
        }

        const paymentAccountID = document.getElementById('PaymentAccountID');
        if (paymentAccountID) delete paymentAccountID.dataset.currencyLocked;

        lockExchangeRate();

        const numEl = document.getElementById('PaymentVoucherNumber');
        if (numEl) numEl.dataset.id = '';

        beneficiaryBalanceInfo = null;
        currentBalanceInfo = null;
        originalPaymentAccountID = null;
        originalPaymentLocalAmount = 0;
        originalVoucherData = null;
        currentVoucherIsPosted = false;

        state.setMode('view');
        updateActionButtons('view', false, false);
        updateDisplay();
        updateVoucherMetaDisplay(null);
    }

    // ═══════════════════════════════════════════════════════════
    // NEW
    // ═══════════════════════════════════════════════════════════

    window.resetVoucher = async function () {
        if (saveInProgress) return;

        const hasUnsavedChanges =
            state.mode === 'edit' ||
            (state.mode === 'add' && hasChanges() && originalVoucherData !== null);

        if (hasUnsavedChanges) {
            const msg = 'لديك تغييرات غير محفوظة. هل تريد تجاهلها والبدء بسند جديد؟';

            const ok = typeof window.appConfirm === 'function'
                ? await window.appConfirm(msg, {
                    title: 'تغييرات غير محفوظة',
                    okText: 'تجاهل والبدء',
                    danger: true,
                })
                : confirm(msg);

            if (!ok) return;
        }

        clearForm();

        document.getElementById('PaymentVoucherDate').value =
            new Date().toISOString().slice(0, 10);

        await loadNextVoucherNumber();

        currentVoucherIsPosted = false;

        state.setMode('add');
        updateActionButtons('add', false, false);
        updateDisplay();
        updateVoucherMetaDisplay(null);
        lockExchangeRate();

        toastInfo('يمكنك الآن إدخال بيانات سند الصرف');

        setTimeout(() => document.getElementById('PaymentMethod')?.focus(), 300);
    };

    // ═══════════════════════════════════════════════════════════
    // VALIDATE
    // ═══════════════════════════════════════════════════════════

    function validateForm() {
        const errors = [];

        const beneficiaryAccountID = document.getElementById('BeneficiaryAccountID').value.trim();
        const paymentAccountID     = document.getElementById('PaymentAccountID').value.trim();
        const amount               = parseFloat(document.getElementById('Amount').value) || 0;
        const coinsID              = document.getElementById('CoinsID').value.trim();
        const exchangeRate         = parseFloat(document.getElementById('ExchangeRate').value) || 0;
        const paymentMethod        = document.getElementById('PaymentMethod').value;

        if (!beneficiaryAccountID) errors.push('يرجى اختيار حساب المستفيد.');
        if (!paymentMethod)        errors.push('يرجى اختيار طريقة الصرف.');
        if (!paymentAccountID)     errors.push('يرجى اختيار حساب الصرف.');

        if (beneficiaryAccountID && paymentAccountID && beneficiaryAccountID === paymentAccountID) {
            errors.push('لا يمكن أن يكون حساب المستفيد هو نفسه حساب الصرف.');
        }

        if (amount <= 0 || isNaN(amount)) {
            errors.push('المبلغ يجب أن يكون أكبر من صفر.');
        }

        if (!coinsID) errors.push('يرجى اختيار العملة.');

        if (exchangeRate <= 0 || isNaN(exchangeRate)) {
            errors.push('سعر الصرف يجب أن يكون أكبر من صفر.');
        }

        if (currentBalanceInfo) {
            const localAmount = amount * exchangeRate;
            // المقارنة دائماً بعملة النظام (base_balance)
            let available =
                currentBalanceInfo.base_balance !== undefined &&
                currentBalanceInfo.base_balance !== null
                    ? currentBalanceInfo.base_balance
                    : currentBalanceInfo.balance;

            if (
                state.mode === 'edit' &&
                originalPaymentAccountID &&
                String(originalPaymentAccountID) === String(paymentAccountID)
            ) {
                available += originalPaymentLocalAmount;
            }

            if (localAmount > available) {
                errors.push(
                    `رصيد ${currentBalanceInfo.name} غير كافٍ. المتاح: ${available.toFixed(2)} | المطلوب: ${localAmount.toFixed(2)}`
                );
            }
        }

        return errors.length > 0 ? errors : null;
    }

    // ═══════════════════════════════════════════════════════════
    // SAVE
    // ═══════════════════════════════════════════════════════════

    window.saveVoucher = async function () {
        if (saveInProgress) return false;

        const now = Date.now();
        if (now - lastSaveTime < MIN_SAVE_INTERVAL) return false;

        const isEdit = state.mode === 'edit';

        if (isEdit && !hasChanges()) {
            toastError('لم تُجرِ أي تعديل على السند.');
            return false;
        }

        const errors = validateForm();
        if (errors) {
            toastError(errors[0]);
            return false;
        }

        saveInProgress = true;
        lastSaveTime = now;

        const saveBtn = document.getElementById('btnSavePaymentVoucher');
        const originalSaveText = saveBtn ? saveBtn.innerHTML : '';

        if (saveBtn) {
            saveBtn.innerHTML =
                '<span class="spinner-border spinner-border-sm me-2"></span> جاري الحفظ...';
        }

        const id = document.getElementById('PaymentVoucherNumber').dataset.id;

        const payload = {
            voucherNumber:      document.getElementById('PaymentVoucherNumber').value.trim() || null,
            beneficiaryAccountID: document.getElementById('BeneficiaryAccountID').value.trim(),
            paymentAccountID:     document.getElementById('PaymentAccountID').value.trim(),
            coinsID:              document.getElementById('CoinsID').value.trim(),
            amount:               parseFloat(document.getElementById('Amount').value) || 0,
            exchangeRate:         parseFloat(document.getElementById('ExchangeRate').value) || 1,
            paymentMethod:        parseInt(document.getElementById('PaymentMethod').value, 10) || null,
            notes:                document.getElementById('Notes').value.trim() || null,
            voucherDate:          document.getElementById('PaymentVoucherDate').value || null,
        };

        try {
            const url = isEdit ? `${API}/${id}` : API;
            const method = isEdit ? 'PUT' : 'POST';

            const response = await fetch(url, {
                method: method,
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    'Accept': 'application/json',
                },
                body: JSON.stringify(payload),
            });

            const data = await parseJsonSafely(response);

            if (!response.ok || !data.success) {
                toastError(handleApiError(data));
                return false;
            }

            const inner = unwrap(data);
            const voucher = inner.voucher || {};
            const newId = voucher.paymentID || inner.voucherID || data.voucherID || id;
            const newNumber = voucher.voucherNumber || inner.voucherNumber || data.voucherNumber;
            const newIsPosted = !!(inner.isPosted ?? voucher.isPosted ?? data.isPosted);

            toastSuccess(isEdit ? 'تم تعديل السند بنجاح.' : 'تم حفظ السند بنجاح.');

            if (newId) {
                document.getElementById('PaymentVoucherNumber').dataset.id = newId;
            }

            if (newNumber) {
                document.getElementById('PaymentVoucherNumber').value = newNumber;
            }

            currentVoucherIsPosted = newIsPosted;

            state.setMode('view');
            updateActionButtons('view', currentVoucherIsPosted, !!newId);
            updateDisplay();

            if (!isEdit && newId) {
                saveInProgress = false;
                await loadVoucher(newId);
                return true;
            }

            updateSummary();
            originalVoucherData = null;

            return true;

        } catch (error) {
            console.error('❌ خطأ في الحفظ:', error);
            toastError('فشل الاتصال بالخادم. يرجى المحاولة مرة أخرى.');
            return false;

        } finally {
            saveInProgress = false;

            if (state.mode !== 'view') {
                ['btnSavePaymentVoucher', 'btnSaveAndNewPaymentVoucher']
                    .forEach(btnId => {
                        const btn = document.getElementById(btnId);
                        if (btn) btn.disabled = false;
                    });
            }

            if (saveBtn) saveBtn.innerHTML = originalSaveText;
        }
    };

    // ═══════════════════════════════════════════════════════════
    // SAVE + NEW
    // ═══════════════════════════════════════════════════════════

    window.saveAndNewVoucher = async function () {
        if (saveInProgress) return;

        const saved = await saveVoucher();

        if (saved === true) {
            await resetVoucher();
        }
    };

    // ═══════════════════════════════════════════════════════════
    // EDIT
    // ═══════════════════════════════════════════════════════════

    window.editVoucher = function () {
        if (saveInProgress) return;

        const id = document.getElementById('PaymentVoucherNumber').dataset.id;

        if (!id) {
            toastError('لا يوجد سند محدد للتعديل.');
            return;
        }

        if (currentVoucherIsPosted) {
            toastError('لا يمكن التعديل لأن السند مُرحّل. ألغِ الترحيل أولاً.');
            return;
        }

        originalVoucherData = captureVoucherData();
        originalPaymentAccountID = document.getElementById('PaymentAccountID').value.trim();

        state.setMode('edit');
        updateActionButtons('edit', false, true);

        toastInfo('يمكنك الآن تعديل بيانات سند الصرف');
    };

    // ═══════════════════════════════════════════════════════════
    // CANCEL
    // ═══════════════════════════════════════════════════════════

    window.cancelVoucher = async function () {
        if (saveInProgress) return;

        const ok = typeof window.appConfirm === 'function'
            ? await window.appConfirm('هل أنت متأكد من إلغاء العملية؟', {
                title: 'إلغاء العملية',
                okText: 'نعم، إلغاء',
                danger: true,
            })
            : confirm('هل أنت متأكد من إلغاء العملية؟');

        if (!ok) return;

        clearForm();
        loadNextVoucherNumber();

        toastInfo('تم إلغاء العملية');
    };

    // ═══════════════════════════════════════════════════════════
    // PRINT
    // ═══════════════════════════════════════════════════════════

    window.printVoucher = function () {
        const voucherId = document.getElementById('PaymentVoucherNumber').dataset.id;

        if (!voucherId) {
            toastError('لا يمكن الطباعة لأنه لا يوجد سند محفوظ. يرجى حفظ السند أولاً.');
            return;
        }

        const printUrl = `${API}/${voucherId}/print`;

        window.open(printUrl, '_blank', 'width=900,height=700');
    };

    // ═══════════════════════════════════════════════════════════
    // POST — ترحيل
    // ═══════════════════════════════════════════════════════════

    window.postVoucher = async function () {
        if (saveInProgress) return;

        const id = document.getElementById('PaymentVoucherNumber').dataset.id;
        if (!id) { toastError('لا يوجد سند محدد.'); return; }

        const msg = 'هل تريد ترحيل هذا السند؟\nسيتم إنشاء القيد المحاسبي.';

        const ok = typeof window.appConfirm === 'function'
            ? await window.appConfirm(msg, { title: 'ترحيل السند', okText: 'ترحيل' })
            : confirm(msg);

        if (!ok) return;

        saveInProgress = true;

        try {
            const response = await fetch(
                `${API}/${id}/post`,
                {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                }
            );

            const data = await parseJsonSafely(response);

            if (!response.ok || !data.success) {
                toastError(handleApiError(data, 'فشل ترحيل السند.'));
                return;
            }

            toastSuccess(data.message || 'تم ترحيل السند بنجاح.');

            saveInProgress = false;
            await loadVoucher(id);

        } catch (error) {
            console.error('❌ خطأ في الترحيل:', error);
            toastError('فشل الاتصال بالخادم.');
        } finally {
            saveInProgress = false;
        }
    };

    // ═══════════════════════════════════════════════════════════
    // UNPOST — إلغاء الترحيل
    // ═══════════════════════════════════════════════════════════

    window.unpostVoucher = async function () {
        if (saveInProgress) return;

        const id = document.getElementById('PaymentVoucherNumber').dataset.id;
        if (!id) { toastError('لا يوجد سند محدد.'); return; }

        const msg = 'هل تريد إلغاء ترحيل هذا السند؟\nسيتم حذف القيد المحاسبي.';

        const ok = typeof window.appConfirm === 'function'
            ? await window.appConfirm(msg, {
                title: 'إلغاء الترحيل',
                okText: 'إلغاء الترحيل',
                danger: true,
            })
            : confirm(msg);

        if (!ok) return;

        saveInProgress = true;

        try {
            const response = await fetch(
                `${API}/${id}/unpost`,
                {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                }
            );

            const data = await parseJsonSafely(response);

            if (!response.ok || !data.success) {
                toastError(handleApiError(data, 'فشل إلغاء الترحيل.'));
                return;
            }

            toastSuccess(data.message || 'تم إلغاء الترحيل بنجاح.');

            saveInProgress = false;
            await loadVoucher(id);

        } catch (error) {
            console.error('❌ خطأ في إلغاء الترحيل:', error);
            toastError('فشل الاتصال بالخادم.');
        } finally {
            saveInProgress = false;
        }
    };

    // ═══════════════════════════════════════════════════════════
    // SEARCH
    // ═══════════════════════════════════════════════════════════

    window.searchVoucher = function () {
        if (saveInProgress) return;
        openSearchModal();
    };

    let searchModal = null;
    let searchTimeout = null;

    function openSearchModal() {
        const modalEl = document.getElementById('PaymentVoucherSearchModal');

        if (!searchModal) {
            searchModal = new bootstrap.Modal(modalEl);
        }

        document.getElementById('PaymentVoucherSearchInput').value = '';

        document.getElementById('PaymentVoucherSearchResults').innerHTML =
            '<tr><td colspan="9" class="text-center text-muted py-4">جاري التحميل...</td></tr>';

        searchModal.show();

        setTimeout(() => {
            document.getElementById('PaymentVoucherSearchInput')?.focus();
            performSearch();
        }, 300);
    }

    // ═══════════════════════════════════════════════════════════
    // PERFORM SEARCH
    // ═══════════════════════════════════════════════════════════

    async function performSearch() {
        const search = document.getElementById('PaymentVoucherSearchInput').value.trim();
        const tbody = document.getElementById('PaymentVoucherSearchResults');

        tbody.innerHTML =
            '<tr><td colspan="9" class="text-center text-muted py-4">جاري البحث...</td></tr>';

        try {
            const response = await fetch(
                `${API}/list?search=${encodeURIComponent(search)}`,
                { headers: { 'Accept': 'application/json' } }
            );

            const data = await parseJsonSafely(response);
            const payload = unwrap(data);
            const rows = pickArray(payload, 'rows', 'data');

            tbody.innerHTML = '';

            if (!response.ok || !data.success || rows.length === 0) {
                tbody.innerHTML =
                    '<tr><td colspan="9" class="text-center text-muted py-4">لا توجد نتائج</td></tr>';
                return;
            }

            rows.forEach(row => {
                const tr = document.createElement('tr');
                tr.style.cursor = 'pointer';

                const voucherId = row.paymentID || row.id;

                const paymentMethodText = {
                    2: 'نقد',
                    3: 'تحويل بنكي / محفظة / صراف',
                }[row.paymentMethod] || row.paymentMethodText || '—';

                const statusBadge = row.isPosted
                    ? '<span class="badge bg-success">مرحّل</span>'
                    : '<span class="badge bg-secondary">مسودة</span>';

                tr.innerHTML = `
                    <td class="text-center fw-bold">
                        ${row.voucherNumber}
                    </td>

                    <td class="text-center">
                        ${row.voucherDate}
                    </td>

                    <td>
                        ${row.beneficiaryAccountCode || ''}
                        ${row.beneficiaryAccountCode ? ' - ' : ''}
                        ${row.beneficiaryAccountName || row.beneficiaryName || ''}
                    </td>

                    <td>
                        ${row.paymentAccountCode || ''}
                        ${row.paymentAccountCode ? ' - ' : ''}
                        ${row.paymentAccountName || ''}
                    </td>

                    <td class="text-center text-danger fw-bold">
                        ${parseFloat(row.amount || 0).toFixed(2)}
                    </td>

                    <td class="text-center">
                        ${row.currencyCode || '—'}
                    </td>

                    <td class="text-center">
                        ${paymentMethodText}
                    </td>

                    <td class="text-center">
                        ${statusBadge}
                    </td>

                    <td class="text-center text-nowrap"
                        data-actions-cell></td>
                `;

                const tdActions = tr.querySelector('[data-actions-cell]');
                tdActions.addEventListener('click', e => e.stopPropagation());

                if (row.isPosted) {
                    const btnUnpost = document.createElement('button');
                    btnUnpost.type = 'button';
                    btnUnpost.className = 'btn btn-sm btn-outline-warning me-1';
                    btnUnpost.innerHTML = '<i class="bi bi-arrow-counterclockwise"></i>';
                    btnUnpost.title = 'إلغاء الترحيل';
                    btnUnpost.addEventListener('click', async e => {
                        e.stopPropagation();
                        await quickUnpost(voucherId);
                    });
                    tdActions.appendChild(btnUnpost);
                } else {
                    const btnPost = document.createElement('button');
                    btnPost.type = 'button';
                    btnPost.className = 'btn btn-sm btn-outline-success me-1';
                    btnPost.innerHTML = '<i class="bi bi-check2-circle"></i>';
                    btnPost.title = 'ترحيل';
                    btnPost.addEventListener('click', async e => {
                        e.stopPropagation();
                        await quickPost(voucherId);
                    });
                    tdActions.appendChild(btnPost);
                }

                const btnDelete = document.createElement('button');
                btnDelete.type = 'button';
                btnDelete.className = 'btn btn-sm btn-outline-danger';
                btnDelete.innerHTML = '<i class="bi bi-trash"></i>';
                btnDelete.title = 'حذف السند نهائياً';
                btnDelete.addEventListener('click', async e => {
                    e.stopPropagation();
                    await deletePaymentVoucher(voucherId, row.voucherNumber);
                });
                tdActions.appendChild(btnDelete);

                tr.addEventListener('click', () => {
                    loadVoucher(voucherId);
                    searchModal.hide();
                });

                tbody.appendChild(tr);
            });

        } catch (error) {
            console.error('❌ خطأ في البحث:', error);
            tbody.innerHTML =
                '<tr><td colspan="9" class="text-center text-danger py-4">فشل الاتصال بالخادم</td></tr>';
        }
    }

    // ═══════════════════════════════════════════════════════════
    // DELETE
    // ═══════════════════════════════════════════════════════════

    async function deletePaymentVoucher(id, voucherNumber) {
        const label = voucherNumber ? 'رقم ' + voucherNumber : '#' + id;

        const msg = 'هل أنت متأكد من حذف السند ' + label + '؟\nلا يمكن التراجع عن هذه العملية.';

        const ok = typeof window.appConfirm === 'function'
            ? await window.appConfirm(msg, {
                title: 'حذف سند صرف',
                okText: 'حذف نهائي',
                danger: true,
            })
            : confirm(msg);

        if (!ok) return;

        try {
            const response = await fetch(
                `${API}/${id}`,
                {
                    method: 'DELETE',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                }
            );

            const data = await parseJsonSafely(response);

            if (!response.ok || !data.success) {
                toastError(handleApiError(data, 'فشل حذف السند.'));
                return;
            }

            toastSuccess('تم حذف السند بنجاح.');

            const currentID = document.getElementById('PaymentVoucherNumber').dataset.id;

            if (currentID && String(currentID) === String(id)) {
                clearForm();
                loadNextVoucherNumber();
            }

            performSearch();

        } catch (error) {
            console.error('❌ خطأ في الحذف:', error);
            toastError('فشل الاتصال بالخادم. يرجى المحاولة مرة أخرى.');
        }
    }

    // ═══════════════════════════════════════════════════════════
    // QUICK POST / UNPOST
    // ═══════════════════════════════════════════════════════════

    async function syncLoadedVoucherIfMatches(id) {
        const currentID = document.getElementById('PaymentVoucherNumber')?.dataset.id;
        if (currentID && String(currentID) === String(id) && state.mode === 'view') {
            await loadVoucher(id);
        }
    }

    async function quickPost(id) {
        const msg = 'هل تريد ترحيل هذا السند؟';

        const ok = typeof window.appConfirm === 'function'
            ? await window.appConfirm(msg, { title: 'ترحيل', okText: 'ترحيل' })
            : confirm(msg);

        if (!ok) return;

        try {
            const r = await fetch(
                `${API}/${id}/post`,
                {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                }
            );
            const d = await parseJsonSafely(r);

            if (!r.ok || !d.success) { toastError(handleApiError(d, 'فشل.')); return; }
            toastSuccess(d.message || 'تم الترحيل.');
            await performSearch();
            await syncLoadedVoucherIfMatches(id);
        } catch (e) {
            console.error(e);
            toastError('فشل الاتصال.');
        }
    }

    async function quickUnpost(id) {
        const msg = 'هل تريد إلغاء ترحيل هذا السند؟';

        const ok = typeof window.appConfirm === 'function'
            ? await window.appConfirm(msg, {
                title: 'إلغاء الترحيل',
                okText: 'إلغاء الترحيل',
                danger: true,
            })
            : confirm(msg);

        if (!ok) return;

        try {
            const r = await fetch(
                `${API}/${id}/unpost`,
                {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                }
            );
            const d = await parseJsonSafely(r);

            if (!r.ok || !d.success) { toastError(handleApiError(d, 'فشل.')); return; }
            toastSuccess(d.message || 'تم إلغاء الترحيل.');
            await performSearch();
            await syncLoadedVoucherIfMatches(id);
        } catch (e) {
            console.error(e);
            toastError('فشل الاتصال.');
        }
    }

    // ═══════════════════════════════════════════════════════════
    // LOAD VOUCHER
    // ═══════════════════════════════════════════════════════════

    async function loadVoucher(id) {
        if (saveInProgress) return;

        try {
            const response = await fetch(
                `${API}/${id}`,
                { headers: { 'Accept': 'application/json' } }
            );

            const data = await parseJsonSafely(response);
            const payload = unwrap(data);
            const v = payload.voucher || data.voucher;
            const balance = payload.balance || {};

            if (!response.ok || !data.success || !v) {
                toastError(handleApiError(data, 'فشل تحميل السند.'));
                return;
            }

            document.getElementById('PaymentVoucherNumber').value = v.voucherNumber;
            document.getElementById('PaymentVoucherNumber').dataset.id = v.paymentID || v.id;
            document.getElementById('PaymentVoucherDate').value = v.voucherDate;

            document.getElementById('BeneficiaryAccountID').value = v.beneficiaryAccountID;
            document.getElementById('BeneficiaryAccountName').value =
                (v.beneficiaryAccountCode || '') +
                ' - ' +
                (v.beneficiaryAccountName || v.beneficiaryName || '');

            beneficiaryBalanceInfo = {
                id: v.beneficiaryAccountID,
                name: v.beneficiaryAccountName || v.beneficiaryName,
                balance: parseFloat(balance.beneficiary?.before ?? v.beneficiaryBalanceBefore) || 0,
                nature: parseInt(balance.beneficiary?.nature ?? v.beneficiaryNature ?? 0, 10),
            };

            document.getElementById('PaymentMethod').value =
                v.paymentMethod ? String(v.paymentMethod) : '';

            if (v.paymentMethod) {
                document.getElementById('PaymentMethod')
                    .dispatchEvent(new Event('change'));
            }

            document.getElementById('PaymentAccountID').value = v.paymentAccountID;
            document.getElementById('PaymentAccountName').value =
                (v.paymentAccountCode || '') +
                ' - ' +
                (v.paymentAccountName || '');

            currentBalanceInfo = {
                id: v.paymentAccountID,
                name: v.paymentAccountName,
                balance: parseFloat(balance.payment?.before ?? v.paymentBalanceBefore) || 0,
                base_balance: parseFloat(balance.payment?.before ?? v.paymentBalanceBefore) || 0,
            };

            originalPaymentAccountID = v.paymentAccountID;
            originalPaymentLocalAmount = parseFloat(v.localAmount) || 0;

            document.getElementById('Amount').value = v.amount;
            document.getElementById('CoinsID').value = v.currencyID || v.coinsID;
            document.getElementById('ExchangeRate').value = v.exchangeRate;
            document.getElementById('Notes').value = v.notes || '';

            const coinsSelect = document.getElementById('CoinsID');
            if (coinsSelect) {
                coinsSelect.disabled = true;
                coinsSelect.classList.add('bg-body-secondary');
            }

            lockExchangeRate();

            currentVoucherIsPosted = !!v.isPosted;

            updateSummary();
            updateDisplay();
            updateVoucherMetaDisplay(v);

            state.setMode('view');
            updateActionButtons('view', currentVoucherIsPosted, true);

            toastSuccess('تم تحميل السند');

        } catch (error) {
            console.error('❌ خطأ:', error);
            toastError('فشل تحميل السند.');
        }
    }

    // ═══════════════════════════════════════════════════════════
    // EVENTS
    // ═══════════════════════════════════════════════════════════

    document.getElementById('Amount')
        ?.addEventListener('input', updateSummary);

    document.getElementById('PaymentVoucherSearchInput')
        ?.addEventListener('input', function () {
            clearTimeout(searchTimeout);
            searchTimeout = setTimeout(performSearch, 300);
        });

    document.getElementById('PaymentVoucherClearBtn')
        ?.addEventListener('click', function () {
            document.getElementById('PaymentVoucherSearchInput').value = '';
            document.getElementById('PaymentVoucherSearchInput').focus();
            performSearch();
        });

    document.getElementById('PaymentVoucherSearchInput')
        ?.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                performSearch();
            }
        });

    document.getElementById('btnNewPaymentVoucher')
        ?.addEventListener('click', resetVoucher);

    document.getElementById('btnSavePaymentVoucher')
        ?.addEventListener('click', saveVoucher);

    document.getElementById('btnSaveAndNewPaymentVoucher')
        ?.addEventListener('click', saveAndNewVoucher);

    document.getElementById('btnEditPaymentVoucher')
        ?.addEventListener('click', editVoucher);

    document.getElementById('btnCancelPaymentVoucher')
        ?.addEventListener('click', cancelVoucher);

    document.getElementById('btnPrintPaymentVoucher')
        ?.addEventListener('click', printVoucher);

    document.getElementById('btnSearchPaymentVoucher')
        ?.addEventListener('click', searchVoucher);

    document.getElementById('btnPostPaymentVoucher')
        ?.addEventListener('click', postVoucher);

    document.getElementById('btnUnpostPaymentVoucher')
        ?.addEventListener('click', unpostVoucher);

    // ═══════════════════════════════════════════════════════════
    // INITIALIZE
    // ═══════════════════════════════════════════════════════════

    clearForm();
    loadNextVoucherNumber();

    window.NavigationGuard?.register(() => {
        if (saveInProgress) return false;
        if (state.mode === 'view') return false;

        if (state.mode === 'add' && !originalVoucherData) return hasAnyInput();

        return hasChanges();
    });

    console.log('✅ تم تهيئة صفحة سند الصرف بنجاح');
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initPaymentVoucherPage);
} else {
    initPaymentVoucherPage();
}
