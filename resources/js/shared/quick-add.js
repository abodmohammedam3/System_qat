/**
 * الطلب 17: زر "+" بجانب اختيار الرعوي/العميل في شاشة الفاتورة.
 * - نافذة إضافة سريعة تستدعي نفس مسارات الإنشاء الحالية (بدون تكرار منطق الحساب).
 * - تحافظ على حالة الفاتورة (لا إعادة تحميل للصفحة).
 * - تضيف السجل الجديد إلى كاش الاختيار وتحدده تلقائياً في الفاتورة.
 */
(function () {
    'use strict';

    const state = {
        type: null,
        targetId: null,
        displayId: null,
        nextId: null,
        submitting: false,
        modal: null,
    };

    function csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.content || '';
    }

    function notify(message, type) {
        if (typeof window.showSystemToast === 'function') {
            window.showSystemToast(message, type);
        } else if (type === 'danger') {
            console.warn(message);
        }
    }

    function setError(message) {
        const box = document.getElementById('quickEntityError');
        if (!box) return;
        box.textContent = message || '';
        box.classList.toggle('d-none', !message);
    }

    function openModal(btn) {
        const modalEl = document.getElementById('quickEntityModal');
        if (!modalEl) return;

        state.type = btn.dataset.quickAdd === 'customer' ? 'customer' : 'supplier';
        state.targetId = btn.dataset.quickTarget || '';
        state.displayId = btn.dataset.quickDisplay || '';
        state.nextId = btn.dataset.quickNext || '';
        state.submitting = false;

        const isCustomer = state.type === 'customer';
        const title = document.getElementById('quickEntityTitle');
        const nameLabel = document.getElementById('quickEntityNameLabel');
        const addressLabel = document.getElementById('quickEntityAddressLabel');
        const nameInput = document.getElementById('quickEntityName');

        if (title) {
            title.innerHTML = isCustomer
                ? '<i class="bi bi-person-plus text-success me-2"></i> إضافة عميل جديد'
                : '<i class="bi bi-person-plus text-success me-2"></i> إضافة رعوي جديد';
        }
        if (nameLabel) nameLabel.textContent = isCustomer ? 'اسم العميل' : 'اسم الرعوي';
        if (addressLabel) addressLabel.innerHTML = isCustomer
            ? 'العنوان <span class="text-muted small">(اختياري)</span>'
            : 'المنطقة <span class="text-muted small">(اختياري)</span>';

        document.getElementById('quickEntityForm')?.reset();
        setError('');

        if (!state.modal && window.bootstrap && typeof window.bootstrap.Modal === 'function') {
            state.modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
        }
        if (state.modal) {
            state.modal.show();

            // التركيز على حقل الاسم بعد اكتمال ظهور النافذة (Bootstrap يسحب التركيز أثناء الحركة)
            if (modalEl && !modalEl.dataset.quickFocusBound) {
                modalEl.dataset.quickFocusBound = '1';
                modalEl.addEventListener('shown.bs.modal', () => {
                    document.getElementById('quickEntityName')?.focus();
                });
            }
        }
    }

    async function submitQuickEntity() {
        if (state.submitting || !state.type) return;

        const nameInput = document.getElementById('quickEntityName');
        const phoneInput = document.getElementById('quickEntityPhone');
        const addressInput = document.getElementById('quickEntityAddress');
        const saveBtn = document.getElementById('quickEntitySaveBtn');

        const name = (nameInput?.value || '').trim();
        const phone = (phoneInput?.value || '').trim();
        const address = (addressInput?.value || '').trim();

        if (!name) {
            setError(state.type === 'customer' ? 'اسم العميل مطلوب.' : 'اسم الرعوي مطلوب.');
            nameInput?.focus();
            return;
        }

        state.submitting = true;
        setError('');
        if (saveBtn) saveBtn.disabled = true;

        const isCustomer = state.type === 'customer';
        const url = isCustomer ? '/setting/customers' : '/setting/suppliers';
        const payload = isCustomer
            ? { CustomersName2: name, CusPhone: phone || null, CusAddress: address || null, is_active: true }
            : { supName: name, supPhone: phone || null, supArea: address || null, is_active: true };

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify(payload),
            });

            let data = {};
            try { data = await response.json(); } catch (_) { /* ignore */ }

            if (!response.ok || !data.success) {
                let message = data.message || 'تعذر حفظ السجل.';
                if (data.errors && typeof data.errors === 'object') {
                    const first = Object.values(data.errors)[0];
                    if (Array.isArray(first) && first.length) message = first[0];
                }
                setError(message);
                return;
            }

            const entity = isCustomer ? data.customer : data.supplier;
            if (!entity) {
                setError('لم تُرجع الاستجابة بيانات السجل الجديد.');
                return;
            }

            // اختيار السجل الجديد تلقائياً في رأس الفاتورة
            const idTarget = state.targetId ? document.getElementById(state.targetId) : null;
            const displayTarget = state.displayId ? document.getElementById(state.displayId) : null;
            const accountId = entity.accountID ?? '';
            const displayName = isCustomer ? (entity.CustomersName2 || name) : (entity.supName || name);

            if (idTarget) idTarget.value = accountId;
            if (displayTarget) {
                displayTarget.value = displayName;
                displayTarget.dataset.lookupSelected = '1';
                displayTarget.classList.remove('is-invalid');
            }

            // تحديث كاش الاختيار دون إعادة تحميل الصفحة أو فقدان بيانات الفاتورة
            const cacheKey = isCustomer ? 'customers' : 'suppliers';
            const lookupKey = state.type;
            if (window.lookupCache) {
                const list = Array.isArray(window.lookupCache[cacheKey]) ? window.lookupCache[cacheKey] : [];
                const row = isCustomer
                    ? {
                        CustomersID: entity.CustomersID,
                        CustomersName2: displayName,
                        CusPhone: entity.CusPhone || phone || null,
                        accountID: accountId,
                        accountCode: entity.accountCode || null,
                        is_active: 1,
                    }
                    : {
                        suplierID: entity.suplierID,
                        supName: displayName,
                        accountID: accountId,
                        accountCode: entity.accountCode || null,
                        is_active: 1,
                    };
                list.unshift(row);
                window.lookupCache[cacheKey] = list;
            }
            if (window.lookupLoadedFlags) {
                window.lookupLoadedFlags[lookupKey] = true;
            }

            if (state.modal) state.modal.hide();
            notify(isCustomer ? 'تم إضافة العميل واختياره.' : 'تم إضافة الرعوي واختياره.', 'success');

            if (state.nextId) {
                const next = document.getElementById(state.nextId);
                if (next) setTimeout(() => next.focus(), 280);
            }
        } catch (error) {
            setError('تعذر الاتصال بالخادم: ' + (error?.message || ''));
        } finally {
            state.submitting = false;
            if (saveBtn) saveBtn.disabled = false;
        }
    }

    document.addEventListener('click', (e) => {
        const btn = e.target.closest?.('[data-quick-add]');
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        openModal(btn);
    });

    document.addEventListener('click', (e) => {
        if (e.target && e.target.id === 'quickEntitySaveBtn') {
            e.preventDefault();
            submitQuickEntity();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && document.getElementById('quickEntityModal')?.classList.contains('show')
            && e.target && e.target.closest?.('#quickEntityForm')) {
            e.preventDefault();
            submitQuickEntity();
        }
    });
})();
