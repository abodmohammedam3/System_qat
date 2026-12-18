/* =========================================================================
   النظام الموحّد للنوافذ المنبثقة (Unified Lookup System)
   ========================================================================= */

/* =========================================================================
   1) الإعدادات
   ========================================================================= */

/* ✅ تنسيق سعر الصرف بدون أصفار زائدة (موحّد عبر Utils) */
const lookupFormatRate = (v) =>
    (window.Utils && typeof Utils.formatRate === 'function')
        ? Utils.formatRate(v)
        : String(parseFloat(Number(v || 0).toFixed(6)));

const LookupConfigs = {

    supplier: {
        title: 'اختيار الرعوي',
        icon: 'bi-person-fill',
        columns: [
            { key: 'suplierID', label: 'الرقم', width: '70px', align: 'center' },
            { key: 'supName', label: 'اسم الرعوي', align: 'start' },
            { key: 'accountCode', label: 'الرقم المحاسبي', width: '130px', align: 'center' },
        ],
        cacheKey: 'suppliers',
        filter: (row, s) =>
            !s ||
            (row.supName || '').includes(s) ||
            (row.accountCode || '').includes(s),
    },

    customer: {
        title: 'اختيار العميل',
        icon: 'bi-person-badge-fill',
        columns: [
            { key: 'CustomersID', label: 'الرقم', width: '70px', align: 'center' },
            { key: 'CustomersName2', label: 'اسم العميل', align: 'start' },
            { key: 'accountCode', label: 'الرقم المحاسبي', width: '130px', align: 'center' },
        ],
        cacheKey: 'customers',
        filter: (row, s) =>
            !s ||
            (row.CustomersName2 || '').includes(s) ||
            (row.accountCode || '').includes(s),
    },

    currency: {
        title: 'اختيار العملة',
        icon: 'bi-currency-exchange',
        columns: [
            { key: 'coinsID', label: 'الرقم', width: '70px', align: 'center' },
            { key: 'coinsName', label: 'العملة', align: 'start' },
            { key: 'coinsCode', label: 'الرمز', width: '90px', align: 'center' },
            { key: 'coinsExchangeRate', label: 'سعر الصرف', width: '110px', align: 'center', format: lookupFormatRate, cellClass: 'rate-cell' },
        ],
        cacheKey: 'coins',
        filter: (row, s) =>
            !s ||
            (row.coinsName || '').includes(s) ||
            (row.coinsCode || '').includes(s),
    },

    warehouse: {
        title: 'اختيار المخزن',
        icon: 'bi-building',
        columns: [
            { key: 'StockID', label: 'الرقم', width: '70px', align: 'center' },
            { key: 'StockName', label: 'اسم المخزن', align: 'start' },
            { key: 'accountDisplay', label: 'الرقم المحاسبي', width: '130px', align: 'center' },
        ],
        cacheKey: 'warehouses',
        filter: (row, s) =>
            !s ||
            (row.StockName || '').includes(s) ||
            String(row.accountDisplay ?? '').includes(s),
    },

    item: {
        title: 'اختيار الصنف',
        icon: 'bi-box-seam',
        columns: [
            { key: 'itemID', label: 'الرقم', width: '70px', align: 'center' },
            { key: 'itemName2', label: 'الصنف', align: 'start' },
        ],
        cacheKey: 'items',
        filter: (row, s) =>
            !s || (row.itemName2 || '').includes(s),
    },

    type: {
        title: 'اختيار النوع',
        icon: 'bi-tags',
        columns: [
            { key: 'id', label: 'الرقم', width: '70px', align: 'center' },
            { key: 'name', label: 'النوع', align: 'start' },
        ],
        cacheKey: 'types',
        filter: (row, s) =>
            !s || (row.name || '').includes(s),
    },

    unit: {
        title: 'اختيار الوحدة',
        icon: 'bi-rulers',
        columns: [
            { key: 'UnitID', label: 'الرقم', width: '70px', align: 'center' },
            { key: 'UnitName', label: 'الوحدة', align: 'start' },
        ],
        cacheKey: 'units',
        filter: (row, s) =>
            !s || (row.UnitName || '').includes(s),
    },

    /* ✅ الصندوق — مع العملة وسعر الصرف + فلترة حسب العملة */
    box: {
        title: 'اختيار الصندوق',
        icon: 'bi-cash-stack',
        columns: [
            { key: 'accountCode', label: 'الرقم المحاسبي', width: '130px', align: 'center' },
            { key: 'boxName', label: 'اسم الصندوق', align: 'start' },
            { key: 'coinsName', label: 'العملة', width: '110px', align: 'center' },
            { key: 'coinsExchangeRate', label: 'سعر الصرف', width: '110px', align: 'center', format: lookupFormatRate, cellClass: 'rate-cell' },
        ],
        cacheKey: 'boxes',
        filterByCoin: true,
        filter: (row, s) =>
            !s ||
            (row.boxName || '').includes(s) ||
            (row.coinsName || '').includes(s) ||
            String(row.accountCode ?? '').includes(s),
    },

    /* ✅ البنك — مع العملة وسعر الصرف + فلترة حسب العملة */
    bank: {
        title: 'اختيار بنك / محفظة / صراف',
        icon: 'bi-bank',
        columns: [
            { key: 'accountCode', label: 'الرقم المحاسبي', width: '130px', align: 'center' },
            { key: 'bankName', label: 'اسم البنك', align: 'start' },
            { key: 'coinsName', label: 'العملة', width: '110px', align: 'center' },
            { key: 'coinsExchangeRate', label: 'سعر الصرف', width: '110px', align: 'center', format: lookupFormatRate, cellClass: 'rate-cell' },
        ],
        cacheKey: 'banks',
        filterByCoin: true,
        filter: (row, s) =>
            !s ||
            (row.bankName || '').includes(s) ||
            (row.coinsName || '').includes(s) ||
            String(row.accountCode ?? '').includes(s),
    },
};

/* =========================================================================
   2) خريطة النقاط (Lazy Loading)
   ========================================================================= */

const lookupEndpointMap = {
    supplier:     '/setting/suppliers/search?active_only=1',
    customer:     '/setting/customers/search?active_only=1',
    currency:     '/setting/accounting/coins/list?active_only=1',
    warehouse:    '/setting/inventory/warehouses/list',
    item:         '/setting/inventory/items/search?active_only=1',
    type:         '/setting/inventory/types/list?full=1&active_only=1',
    unit:         '/setting/inventory/units/list?full=1&active_only=1',
    box:          '/setting/accounting/boxes/list?active_only=1',
    bank:         '/setting/accounting/banks/list?active_only=1',
};

/* =========================================================================
   3) الكاش
   ========================================================================= */

const lookupCache = {
    suppliers:  [],
    customers:  [],
    coins:      [],
    warehouses: [],
    items:      [],
    types:      [],
    units:      [],
    boxes:      [],
    banks:      [],
};

const lookupLoadedFlags = {};
const lookupAborts = {};

/* =========================================================================
   4) الحالة
   ========================================================================= */

const LOOKUP_MAX_RENDER = 300;

let lookupModalInstance = null;
let activeLookupKey = null;
let activeLookupTarget = null;
let lookupJustOpened = false;
let lookupRowSelected = false;
let lookupKeyDownHandled = false;
let lookupLastClosedAt = 0;
let lookupSearchTimer = null;

/* =========================================================================
   5) الصفحات المستثناة من التحميل المسبق
   ========================================================================= */

const lookupSkipPreloadPages = [
    'openingBalances',
    'journalEntries',
];

function lookupShouldSkipPreload() {
    const currentPath = window.location.pathname;
    return lookupSkipPreloadPages.some(page => currentPath.includes(page));
}

/* =========================================================================
   6) أدوات مساعدة
   ========================================================================= */

function lookupNormalize(data) {
    if (Array.isArray(data)) return data;
    if (data && Array.isArray(data.data)) return data.data;
    return [];
}

/* =========================================================================
   7) Lazy Loading
   ========================================================================= */

async function lookupEnsureLoaded(key) {
    if (lookupLoadedFlags[key]) return;

    const url = lookupEndpointMap[key];
    if (!url) return;

    const cacheKey = LookupConfigs[key]?.cacheKey;
    if (!cacheKey) return;

    if (lookupAborts[key]) lookupAborts[key].abort();
    lookupAborts[key] = new AbortController();

    try {
        const res = await fetch(url, {
            headers: { 'Accept': 'application/json' },
            signal: lookupAborts[key].signal,
        });

        if (!res.ok) {
            lookupCache[cacheKey] = [];
            lookupLoadedFlags[key] = true;
            return;
        }

        const json = await res.json();
        lookupCache[cacheKey] = lookupNormalize(json);
        lookupLoadedFlags[key] = true;

    } catch (e) {
        if (e.name === 'AbortError') return;
        console.warn(`lookup load failed: ${key}`, e);
        lookupCache[cacheKey] = [];
        lookupLoadedFlags[key] = true;
    } finally {
        delete lookupAborts[key];
    }
}

/* =========================================================================
   8) التهيئة
   ========================================================================= */

document.addEventListener('DOMContentLoaded', () => {

    const modalEl = document.getElementById('unifiedLookupModal');
    if (!modalEl) return;

    lookupModalInstance = new bootstrap.Modal(modalEl);

    modalEl.addEventListener('shown.bs.modal', () => {
        setTimeout(lookupFocusFirstRow, 60);
    });

    modalEl.addEventListener('hidden.bs.modal', () => {
        const shouldReturnFocus = !lookupRowSelected;
        const target = activeLookupTarget;

        lookupLastClosedAt = Date.now();

        lookupRowSelected = false;
        activeLookupTarget = null;
        activeLookupKey = null;

        if (shouldReturnFocus && target && document.body.contains(target)) {
            setTimeout(() => {
                target.focus();
                if (typeof target.setSelectionRange === 'function') {
                    try {
                        const len = (target.value || '').length;
                        target.setSelectionRange(len, len);
                    } catch (_) { /* بعض الحقول لا تدعمها */ }
                }
            }, 60);
        }
    });

    lookupSetupFocusTrap(modalEl);

    if (!lookupShouldSkipPreload()) {
        const runPreload = () => lookupEnsureLoaded('unit');

        if (typeof requestIdleCallback === 'function') {
            requestIdleCallback(runPreload, { timeout: 2500 });
        } else {
            setTimeout(runPreload, 1200);
        }
    }
});

/* =========================================================================
   9) Event Delegation — blur

   ✅ القاعدة: لا يُفتح المودال إلا بـ Enter / Tab / دبل كلك (انظر 9.b و9.c)،
   ولا يُعاد فتحه قهراً عند مجرّد مغادرة الحقل بأي طريقة أخرى.
   حالة النقل القسري: قيمة مكتوبة يدوياً لم تُختَر من المودال
   (data-lookup-selected غائب) → العودة للحقل + فتح المودال فقط
   إذا كان الانتقال إلى حقل نصي عادي (لا حقل lookup آخر، لا زر، لا أيقونة).
   ========================================================================= */

document.addEventListener('blur', (e) => {
    const target = e.target;
    if (!target || !target.dataset || !target.dataset.lookup) return;

    const value = (target.value || '').trim();
    if (value === '') return;

    /* ✅ القيمة اختيرت من المودال بالفعل → لا شيء */
    if (target.dataset.lookupSelected === '1') return;

    /* ✅ حركة لوحة المفاتيح/الفتح المبرمج عولجت في 9.b — لا تكرار */
    if (lookupKeyDownHandled) return;
    if (lookupJustOpened) return;
    if (document.querySelector('.modal.show')) return;
    if (Date.now() - lookupLastClosedAt < 400) return;

    const next = e.relatedTarget;

    /* ✅ الانتقال إلى حقل lookup آخر = انتقال طبيعي بين الحقول → اسمح */
    if (next && next.dataset && next.dataset.lookup) return;

    /* ✅ لا relatedTarget (نقر خارج الصفحة / انتقال غير معروف) → اسمح */
    if (!next) return;

    const tag = next.tagName;
    const isButtonLike =
        tag === 'BUTTON' ||
        tag === 'A' ||
        (tag === 'INPUT' && (next.type === 'submit' || next.type === 'button' || next.type === 'reset')) ||
        (next.closest && (
            next.closest('.modal') ||
            next.closest('.offcanvas') ||
            next.closest('.sidebar') ||
            next.closest('.navbar') ||
            next.closest('.btn-group')
        ));

    if (isButtonLike) return;

    /* ✅ قيمة يدوية غير مختارة + انتقال لحقل نصي → أعِد التركيز وافتح المودال */
    setTimeout(() => {
        if (document.querySelector('.modal.show')) return;
        if (document.activeElement && document.activeElement !== target) {
            try { target.focus(); } catch (_) { /* ignore */ }
        }
        openLookup(target.dataset.lookup, target);
    }, 150);
}, true);

/* =========================================================================
   9.b) ✅ لوحة المفاتيح: Enter أو Tab على حقل data-lookup يفتح المودال
   ========================================================================= */

document.addEventListener('keydown', (e) => {
    const target = e.target;
    if (!target || !target.dataset || !target.dataset.lookup) return;
    if (target.disabled) return;

    if (e.key !== 'Enter' && e.key !== 'Tab') return;

    e.preventDefault();
    lookupKeyDownHandled = true;

    openLookup(target.dataset.lookup, target).finally(() => {
        /* يُرفع بعد دورة الحدث كي لا يعالجه blur بنفس السبب */
        setTimeout(() => { lookupKeyDownHandled = false; }, 0);
    });
}, true);

/* =========================================================================
   9.c) ✅ دبل كلك على حقل data-lookup يفتح المودال (لا نقر واحد)
   ========================================================================= */

document.addEventListener('dblclick', (e) => {
    const target = e.target;
    if (!target || !target.dataset || !target.dataset.lookup) return;
    if (target.disabled) return;

    if (document.querySelector('.modal.show')) return;
    if (Date.now() - lookupLastClosedAt < 300) return;

    openLookup(target.dataset.lookup, target);
}, true);

/* =========================================================================
   9.d) ✅ أي كتابة يدوية تُبطل علامة «مختار من المودال»
   ========================================================================= */

document.addEventListener('input', (e) => {
    const target = e.target;
    if (!target || !target.dataset || !target.dataset.lookup) return;

    delete target.dataset.lookupSelected;
}, true);

/* =========================================================================
   10) فتح النافذة
   ========================================================================= */

async function openLookup(key, target) {
    if (document.querySelector('.modal.show')) return;

    const config = LookupConfigs[key];
    if (!config) {
        console.warn(`Lookup config not found: ${key}`);
        return;
    }

    if (!lookupModalInstance) {
        console.warn('Lookup modal غير موجود في الصفحة');
        return;
    }

    activeLookupKey = key;
    activeLookupTarget = target;
    lookupRowSelected = false;

    /* ✅ انتقال البرمجي/أي فتح = مبرَّر — لا يعالجه blur */
    lookupJustOpened = true;
    setTimeout(() => { lookupJustOpened = false; }, 0);

    const titleEl = document.getElementById('unifiedLookupTitle');
    if (titleEl) {
        titleEl.innerHTML =
            `<i class="bi ${config.icon || 'bi-search'} text-primary me-2"></i> ${config.title}`;
    }

    lookupRenderHeader(config);

    const searchInput = document.getElementById('unifiedLookupSearch');
    if (searchInput) {
        searchInput.value = target?.value || '';
    }

    if (!lookupLoadedFlags[key]) {
        lookupRenderLoading(config);
    } else {
        lookupFilterAndRender();
    }

    lookupModalInstance.show();

    if (!lookupLoadedFlags[key]) {
        await lookupEnsureLoaded(key);

        if (activeLookupKey === key) {
            lookupFilterAndRender();
        }
    }
}

/* =========================================================================
   11) عرض الجدول
   ========================================================================= */

function lookupRenderHeader(config) {
    const colgroup = document.getElementById('unifiedLookupColgroup');
    if (colgroup) {
        colgroup.replaceChildren();
        config.columns.forEach(col => {
            const colEl = document.createElement('col');
            if (col.width) colEl.style.width = col.width;
            colgroup.appendChild(colEl);
        });
    }

    const tr = document.getElementById('unifiedLookupHeader');
    if (!tr) return;
    tr.replaceChildren();

    config.columns.forEach(col => {
        const th = document.createElement('th');
        th.textContent = col.label;

        th.className = col.align === 'center' ? 'text-center'
            : col.align === 'end' ? 'text-end'
                : 'text-start';

        tr.appendChild(th);
    });
}

function lookupRenderLoading(config) {
    const tbody = document.getElementById('unifiedLookupBody');
    if (!tbody) return;

    tbody.replaceChildren();

    const tr = document.createElement('tr');
    const td = document.createElement('td');
    td.colSpan = config.columns.length;
    td.className = 'lookup-loading';
    td.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> جاري التحميل...';
    tr.appendChild(td);
    tbody.appendChild(tr);
}

function lookupRenderRows(rows, config) {
    const tbody = document.getElementById('unifiedLookupBody');
    if (!tbody) return;

    tbody.replaceChildren();

    const total = rows.length;

    if (!total) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = config.columns.length;
        td.className = 'lookup-empty';
        td.textContent = 'لا توجد نتائج';
        tr.appendChild(td);
        tbody.appendChild(tr);
        return;
    }

    const visible = total > LOOKUP_MAX_RENDER
        ? rows.slice(0, LOOKUP_MAX_RENDER)
        : rows;

    const fragment = document.createDocumentFragment();

    visible.forEach(row => {
        const tr = document.createElement('tr');
        tr.className = 'lookup-row';
        tr.tabIndex = 0;

        config.columns.forEach(col => {
            const td = document.createElement('td');
            const raw = row[col.key] ?? '';

            /* ✅ تنسيق خاص بالعمود (مثال: سعر الصرف بدون أصفار زائدة) */
            td.textContent = (typeof col.format === 'function')
                ? col.format(raw, row)
                : raw;

            td.className = col.align === 'center' ? 'text-center'
                : col.align === 'end' ? 'text-end'
                    : 'text-start';

            /* ✅ صنف إضافي اختياري للخلية (مثال: rate-cell) */
            if (col.cellClass) td.classList.add(col.cellClass);

            tr.appendChild(td);
        });

        // ✅ الاختيار بالنقر فقط
        tr.addEventListener('click', () => lookupSelectRow(row));

        fragment.appendChild(tr);
    });

    tbody.appendChild(fragment);

    if (total > LOOKUP_MAX_RENDER) {
        const hintTr = document.createElement('tr');
        const hintTd = document.createElement('td');
        hintTd.colSpan = config.columns.length;
        hintTd.className = 'text-center text-muted py-2 small';
        hintTd.textContent = `يتم عرض ${LOOKUP_MAX_RENDER} من ${total} — اكتب للبحث`;
        hintTr.appendChild(hintTd);
        tbody.appendChild(hintTr);
    }
}

function lookupFilterAndRender() {
    const config = LookupConfigs[activeLookupKey];
    if (!config) return;

    const search = (document.getElementById('unifiedLookupSearch')?.value || '').trim();
    let source = lookupCache[config.cacheKey] || [];

    // ✅ فلترة حسب العملة النشطة — فقط عند وجود عملة فعلية
    let coinFilterNote = '';

    if (config.filterByCoin && typeof window.lookupGetActiveCoinId === 'function') {
        const activeCoinId = String(window.lookupGetActiveCoinId() ?? '').trim();

        if (activeCoinId !== '') {
            const matches = source.filter(row => String(row.coinsID) === activeCoinId);
            const coinName = (lookupCache.coins || [])
                .find(c => String(c.coinsID) === activeCoinId)?.coinsName || '';

            /* ✅ إن لم يوجد أي مطابق (فراغ/تعارض) لا نُفرّغ القائمة تمامًا —
               نُظهر كل الصناديق/البنوك مع تمييز غير المطابق */
            if (matches.length > 0) {
                source = matches;
                coinFilterNote = coinName
                    ? `مفلترة حسب عملة: ${coinName}`
                    : '';
            } else {
                coinFilterNote = 'لا توجد عناصر بعملة الفاتورة — تُعرض كل العملات';
            }
        }
    }

    const filtered = !search
        ? source
        : source.filter(row => config.filter(row, search));

    lookupRenderCoinNote(coinFilterNote);
    lookupRenderRows(filtered, config);
}

/** ✅ مؤشر صغير تحت عنوان المودال يوضح فلترة العملة */
function lookupRenderCoinNote(note) {
    const el = document.getElementById('unifiedLookupCoinNote');
    if (!el) return;

    el.textContent = note || '';
    el.classList.toggle('d-none', !note);
}

/* =========================================================================
   12) البحث داخل النافذة
   ========================================================================= */

function lookupSearchInput() {
    clearTimeout(lookupSearchTimer);
    lookupSearchTimer = setTimeout(() => {
        lookupFilterAndRender();
    }, 200);
}

/* =========================================================================
   13) التركيز
   ========================================================================= */

function lookupFocusFirstRow() {
    const first = document.querySelector('#unifiedLookupBody .lookup-row');
    if (first) first.focus();
}

/* =========================================================================
   14) اختيار صف — بالنقر فقط
   ========================================================================= */

function lookupSelectRow(row) {
    if (!row || !activeLookupTarget) return;

    lookupRowSelected = true;

    const target = activeLookupTarget;
    const config = LookupConfigs[activeLookupKey];

    /* ✅ تعليم الحقل بالاكتيار: يمنع إعادة الفتح القسرية عند blur */
    target.dataset.lookupSelected = '1';

    const idField = target.dataset.lookupIdField;
    const targetId = target.dataset.lookupTarget;
    const display = target.dataset.lookupDisplayField;
    const nextId = target.dataset.lookupNext;

    if (targetId && idField) {
        const idEl = document.getElementById(targetId);
        if (idEl) idEl.value = row[idField] ?? '';
    }

    if (display) {
        target.value = row[display] ?? '';
    } else {
        const displayCol = config.columns[1]?.key;
        target.value = displayCol ? (row[displayCol] ?? '') : '';
    }

    if (lookupModalInstance) lookupModalInstance.hide();

    if (typeof config.onSelect === 'function') {
        config.onSelect(row, target);
    }

    if (nextId) {
        setTimeout(() => {
            const next = document.getElementById(nextId);
            if (next) next.focus();
        }, 280);
    }
}

/* =========================================================================
   15) Focus Trap
   ========================================================================= */

function lookupSetupFocusTrap(modalEl) {
    if (!modalEl) return;

    modalEl.addEventListener('keydown', (e) => {
        /* ✅ Tab داخل حقل data-lookup (قبل الفتح) يجب أن يفتح المودال — لا يُدخل في trap
       (يلتقطه المستمع 9.b على document في مرحلة capture قبل هذا المستمع) */
    if (e.target && e.target.dataset && e.target.dataset.lookup) return;

    if (e.key !== 'Tab') return;
        if (!modalEl.classList.contains('show')) return;

        const searchInput = document.getElementById('unifiedLookupSearch');
        const rows = Array.from(
            modalEl.querySelectorAll('#unifiedLookupBody .lookup-row')
        );

        const focusables = [];
        if (searchInput) focusables.push(searchInput);
        rows.forEach(r => focusables.push(r));

        if (focusables.length === 0) return;

        const current = document.activeElement;
        const idx = focusables.indexOf(current);

        e.preventDefault();
        e.stopPropagation();

        if (idx === -1) {
            focusables[0].focus();
            return;
        }

        if (e.shiftKey) {
            const prevIdx = idx === 0 ? focusables.length - 1 : idx - 1;
            focusables[prevIdx].focus();
        } else {
            const nextIdx = idx === focusables.length - 1 ? 0 : idx + 1;
            focusables[nextIdx].focus();
        }
    }, true);
}

/* =========================================================================
   16) تصدير الدوال
   ========================================================================= */

window.openLookup = openLookup;
window.lookupSearchInput = lookupSearchInput;
window.lookupCache = lookupCache;
window.LookupConfigs = LookupConfigs;
window.lookupEnsureLoaded = lookupEnsureLoaded;
window.lookupLoadedFlags = lookupLoadedFlags;
window.lookupEndpointMap = lookupEndpointMap;