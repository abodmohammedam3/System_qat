/* ============================================================
   شاشة قيود اليومية — عرض فقط
   بدون أي HTML في JavaScript
   ============================================================ */

'use strict';

// ─────────────────────────────────────────────────────────────
//  الحالة العامة
// ─────────────────────────────────────────────────────────────
const State = {
    currentPage:  1,
    perPage:      10,
    totalRows:    0,
    lastPage:     1,
    searchTimer:  null,
    listAbort:    null,
    detailsAbort: null,
    cachedTotals: {
        debit:  0,
        credit: 0,
    },
    currentEntry: null,
};

// ─────────────────────────────────────────────────────────────
//  المسارات
// ─────────────────────────────────────────────────────────────
const API = {
    list: '/operation/accounting/journalEntries/list',
    show: (id) => `/operation/accounting/journalEntries/${id}/show`,
};

// ─────────────────────────────────────────────────────────────
//  عناصر الصفحة
// ─────────────────────────────────────────────────────────────
const El = {};

// ─────────────────────────────────────────────────────────────
//  أدوات — تنسيق موحّد عبر AppFormat (shared/utils.js)
// ─────────────────────────────────────────────────────────────
const formatMoney = (v) =>
    (window.AppFormat && typeof window.AppFormat.amount === 'function')
        ? window.AppFormat.amount(v)
        : Number(v || 0).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });

/* ✅ سعر الصرف بدون أصفار زائدة: 1.000000 → 1 ، 1.250000 → 1.25 */
const formatRate = (v) =>
    (window.AppFormat && typeof window.AppFormat.rate === 'function')
        ? window.AppFormat.rate(v)
        : String(parseFloat(Number(v || 0).toFixed(6)));

function esc(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

async function parseJsonSafely(response) {
    const text = await response.text();
    if (!text) return {};
    try {
        return JSON.parse(text);
    } catch (_) {
        return {
            success: false,
            message: response.ok
                ? 'استجابة غير متوقعة من الخادم'
                : `حدث خطأ من الخادم (${response.status})`,
        };
    }
}

function toast(message, type = 'info') {
    if (typeof showSystemToast === 'function') {
        showSystemToast(message, type);
    } else {
        console.log(`[${type}] ${message}`);
    }
}

// ─────────────────────────────────────────────────────────────
//  تحميل القائمة
// ─────────────────────────────────────────────────────────────
async function loadList(page = 1) {
    State.listAbort?.abort();
    State.listAbort = new AbortController();

    const params = new URLSearchParams({
        page:      String(page),
        search:    El.searchInput?.value.trim() || '',
        date_from: El.dateFrom?.value || '',
        date_to:   El.dateTo?.value || '',
        doc_type:  El.docType?.value || '',
    });

    try {
        const response = await fetch(`${API.list}?${params.toString()}`, {
            headers: { 'Accept': 'application/json' },
            signal:  State.listAbort.signal,
        });

        const json = await parseJsonSafely(response);

        if (!response.ok || !json.success) {
            toast(json.message || 'فشل تحميل البيانات', 'danger');
            return;
        }

        State.currentPage = json.pagination?.current_page || 1;
        State.perPage     = json.pagination?.per_page     || State.perPage;
        State.lastPage    = json.pagination?.last_page    || 1;
        State.totalRows   = json.pagination?.total        || 0;

        State.cachedTotals.debit  = json.totals?.debit  || 0;
        State.cachedTotals.credit = json.totals?.credit || 0;

        renderTable(json.rows || []);
        renderTotals();
        renderPagination();
    } catch (error) {
        if (error.name === 'AbortError') return;

        console.error('فشل تحميل القيود:', error);
        toast('تعذّر تحميل البيانات', 'danger');
    }
}

// ─────────────────────────────────────────────────────────────
//  عرض الجدول — يستخدم <template> فقط
// ─────────────────────────────────────────────────────────────
function renderTable(rows) {
    El.tableBody?.querySelectorAll('tr:not(#jeNoDataRow)').forEach((r) => r.remove());

    if (!rows.length) {
        if (El.noDataRow) El.noDataRow.style.display = '';
        return;
    }

    if (El.noDataRow) El.noDataRow.style.display = 'none';

    const fragment = document.createDocumentFragment();
    rows.forEach((row, index) => {
        fragment.appendChild(buildRow(row, index));
    });

    El.tableBody?.appendChild(fragment);
}

function buildRow(row, index) {
    const clone = El.rowTemplate.content.cloneNode(true);
    const tr = clone.querySelector('tr');
    const startIndex = (State.currentPage - 1) * State.perPage + index + 1;

    tr.querySelector('.je-row-index').textContent      = startIndex;
    tr.querySelector('.je-row-no').textContent         = row.entryNo;
    tr.querySelector('.je-row-date').textContent       = row.entryDate;
    tr.querySelector('.je-row-doc-type').textContent   = row.docType || '—';
    tr.querySelector('.je-row-doc-number').textContent = row.docNumber || '—';
    tr.querySelector('.je-row-desc').textContent       = row.description || '—';
    tr.querySelector('.je-row-debit').textContent      = formatMoney(row.debit);
    tr.querySelector('.je-row-credit').textContent     = formatMoney(row.credit);
    tr.querySelector('.je-btn-show').dataset.id        = row.id;

    return tr;
}

// ─────────────────────────────────────────────────────────────
//  الإجماليات
// ─────────────────────────────────────────────────────────────
function renderTotals() {
    if (El.totalCount)  El.totalCount.textContent  = State.totalRows;
    if (El.totalDebit)  El.totalDebit.textContent  = formatMoney(State.cachedTotals.debit);
    if (El.totalCredit) El.totalCredit.textContent = formatMoney(State.cachedTotals.credit);
}

// ─────────────────────────────────────────────────────────────
//  الترقيم — يستخدم <template> فقط
// ─────────────────────────────────────────────────────────────
function renderPagination() {
    const container = El.pagination;
    if (!container) return;

    container.replaceChildren();

    if (State.lastPage <= 1) return;

    const start = (State.currentPage - 1) * State.perPage + 1;
    const end   = Math.min(State.currentPage * State.perPage, State.totalRows);

    const infoText = El.paginationInfoTemplate.content.cloneNode(true);
    infoText.querySelector('.pg-info').textContent = `عرض ${start} - ${end} من ${State.totalRows}`;

    const listClone = El.paginationListTemplate.content.cloneNode(true);
    const list      = listClone.querySelector('.pg-list');

    list.appendChild(buildPageButton(
        State.currentPage - 1,
        'prev',
        State.currentPage === 1
    ));

    for (let i = 1; i <= State.lastPage; i++) {
        if (
            i === 1 ||
            i === State.lastPage ||
            (i >= State.currentPage - 2 && i <= State.currentPage + 2)
        ) {
            list.appendChild(buildPageButton(i, 'number', false, i === State.currentPage));
        } else if (i === State.currentPage - 3 || i === State.currentPage + 3) {
            list.appendChild(buildPageButton(i, 'dots'));
        }
    }

    list.appendChild(buildPageButton(
        State.currentPage + 1,
        'next',
        State.currentPage === State.lastPage
    ));

    const wrapper = document.createDocumentFragment();
    wrapper.appendChild(infoText);
    wrapper.appendChild(listClone);
    container.appendChild(wrapper);

    container.querySelectorAll('.pg-btn[data-page]').forEach((btn) => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            const page = parseInt(btn.dataset.page, 10);

            if (Number.isNaN(page) || page < 1 || page > State.lastPage) return;
            if (page === State.currentPage) return;

            State.currentPage = page;
            loadList(page);
        });
    });
}

function buildPageButton(page, type, disabled = false, active = false) {
    const clone = El.paginationItemTemplate.content.cloneNode(true);
    const li    = clone.querySelector('.pg-item');
    const link  = clone.querySelector('.pg-btn');

    if (disabled) li.classList.add('disabled');
    if (active)   li.classList.add('active');

    if (type === 'number') {
        link.dataset.page = page;
        link.textContent  = page;
    } else if (type === 'dots') {
        li.classList.add('disabled');
        link.textContent = '...';
        link.removeAttribute('data-page');
    } else {
        link.dataset.page = page;
        const icon = clone.querySelector('.pg-icon');
        icon.classList.remove('bi-chevron-right', 'bi-chevron-left');
        icon.classList.add(type === 'prev' ? 'bi-chevron-right' : 'bi-chevron-left');
    }

    return clone;
}

// ─────────────────────────────────────────────────────────────
//  عرض تفاصيل قيد — يستخدم <template>
// ─────────────────────────────────────────────────────────────
async function showEntryDetails(id) {
    if (!id) return;

    State.detailsAbort?.abort();
    State.detailsAbort = new AbortController();

    try {
        const response = await fetch(API.show(id), {
            headers: { 'Accept': 'application/json' },
            signal:  State.detailsAbort.signal,
        });
        const json = await parseJsonSafely(response);

        if (!response.ok || !json.success || !json.entry) {
            toast(json.message || 'فشل جلب التفاصيل', 'danger');
            return;
        }

        State.currentEntry = json.entry;
        renderDetails(json.entry);
        bootstrap.Modal.getOrCreateInstance(El.detailsModal).show();
    } catch (error) {
        if (error.name === 'AbortError') return;

        console.error(error);
        toast('تعذّر جلب التفاصيل', 'danger');
    }
}

function renderDetails(entry) {
    El.detailsNo.textContent      = `#${entry.entryNo}`;
    El.detailsDate.textContent    = entry.entryDate;
    El.detailsDocType.textContent = entry.docType || '—';
    El.detailsDocNo.textContent   = entry.docNumber || '—';
    El.detailsTotal.textContent   = formatMoney(entry.totalAmount);
    El.detailsDesc.textContent    = entry.description || '—';

    El.detailsBody.replaceChildren();

    const fragment = document.createDocumentFragment();
    let totalDebit       = 0;
    let totalCredit      = 0;
    let totalLocalDebit  = 0;
    let totalLocalCredit = 0;

    (entry.lines || []).forEach((line, i) => {
        const clone = El.detailsRowTemplate.content.cloneNode(true);

        const debit       = Number(line.debit)       || 0;
        const credit      = Number(line.credit)      || 0;
        const localDebit  = Number(line.localDebit)  || 0;
        const localCredit = Number(line.localCredit) || 0;

        clone.querySelector('.je-line-index').textContent        = i + 1;
        clone.querySelector('.je-line-code').textContent         = line.accountCode || '';
        clone.querySelector('.je-line-name').textContent         = line.accountName || '';
        clone.querySelector('.je-line-currency').textContent     = line.currencyCode || '—';
        clone.querySelector('.je-line-rate').textContent         = formatRate(line.exchangRate);
        clone.querySelector('.je-line-debit').textContent        = formatMoney(debit);
        clone.querySelector('.je-line-credit').textContent       = formatMoney(credit);
        clone.querySelector('.je-line-local-debit').textContent  = formatMoney(localDebit);
        clone.querySelector('.je-line-local-credit').textContent = formatMoney(localCredit);
        clone.querySelector('.je-line-notes').textContent        = line.description || '';

        totalDebit       += debit;
        totalCredit      += credit;
        totalLocalDebit  += localDebit;
        totalLocalCredit += localCredit;

        fragment.appendChild(clone);
    });

    El.detailsBody.appendChild(fragment);

    El.detailsFooter.replaceChildren();
    const footerClone = El.detailsFooterTemplate.content.cloneNode(true);

    footerClone.querySelector('.je-foot-debit').textContent        = formatMoney(totalDebit);
    footerClone.querySelector('.je-foot-credit').textContent       = formatMoney(totalCredit);
    footerClone.querySelector('.je-foot-local-debit').textContent  = formatMoney(totalLocalDebit);
    footerClone.querySelector('.je-foot-local-credit').textContent = formatMoney(totalLocalCredit);

    El.detailsFooter.appendChild(footerClone);
}

// ─────────────────────────────────────────────────────────────
//  الطباعة
// ─────────────────────────────────────────────────────────────
function printCurrentList() {
    const rows = collectCurrentRows();

    if (!rows.length) {
        toast('لا توجد بيانات للطباعة', 'warning');
        return;
    }

    openPrintWindow(buildPrintHTML(rows));
}

function collectCurrentRows() {
    const rows = [];

    El.tableBody?.querySelectorAll('tr:not(#jeNoDataRow)').forEach((tr) => {
        rows.push({
            index:       tr.querySelector('.je-row-index')?.textContent || '',
            entryNo:     tr.querySelector('.je-row-no')?.textContent || '',
            entryDate:   tr.querySelector('.je-row-date')?.textContent || '',
            docType:     tr.querySelector('.je-row-doc-type')?.textContent || '',
            docNumber:   tr.querySelector('.je-row-doc-number')?.textContent || '',
            description: tr.querySelector('.je-row-desc')?.textContent || '',
            debit:       tr.querySelector('.je-row-debit')?.textContent || '',
            credit:      tr.querySelector('.je-row-credit')?.textContent || '',
        });
    });

    return rows;
}

function buildPrintHTML(rows) {
    const now = new Date().toLocaleString('ar-YE', {
        year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit',
    });

    const totalDebit  = El.totalDebit?.textContent || '0.00';
    const totalCredit = El.totalCredit?.textContent || '0.00';

    const rowsPerPage = 20;
    const pages       = chunkArray(rows, rowsPerPage);

    const pagesHTML = pages.map((pageRows, pageIndex) => {
        const isLastPage = pageIndex === pages.length - 1;
        const startIndex = pageIndex * rowsPerPage;

        const tableRows = pageRows.map((r, i) => `
            <tr>
                <td>${startIndex + i + 1}</td>
                <td>${esc(r.entryNo)}</td>
                <td>${esc(r.entryDate)}</td>
                <td>${esc(r.docType)}</td>
                <td>${esc(r.docNumber)}</td>
                <td class="text-start">${esc(r.description)}</td>
                <td class="amount">${esc(r.debit)}</td>
                <td class="amount">${esc(r.credit)}</td>
            </tr>
        `).join('');

        return `
            <div class="page">
                <div class="header">
                    <h1>قيود اليومية</h1>
                    <div class="meta">
                        <div>التاريخ: ${esc(now)}</div>
                        <div>صفحة ${pageIndex + 1} من ${pages.length}</div>
                    </div>
                </div>

                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>رقم القيد</th>
                            <th>التاريخ</th>
                            <th>نوع المستند</th>
                            <th>رقم المستند</th>
                            <th>البيان</th>
                            <th>مدين</th>
                            <th>دائن</th>
                        </tr>
                    </thead>
                    <tbody>${tableRows}</tbody>
                    ${isLastPage ? `
                        <tfoot>
                            <tr>
                                <td colspan="6" class="text-start">الإجماليات:</td>
                                <td class="amount">${esc(totalDebit)}</td>
                                <td class="amount">${esc(totalCredit)}</td>
                            </tr>
                        </tfoot>
                    ` : ''}
                </table>
            </div>
        `;
    }).join('');

    return `<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>قيود اليومية</title>
    <style>
        @page { size: A4 portrait; margin: 8mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, sans-serif; direction: rtl; margin: 0; padding: 0; }
        .page { padding: 10px; page-break-after: always; }
        .page:last-child { page-break-after: auto; }
        .header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #0d6efd; padding-bottom: 6px; margin-bottom: 8px; }
        .header h1 { font-size: 1rem; margin: 0; color: #0d6efd; }
        .header .meta { font-size: 0.68rem; color: #6c757d; text-align: left; }
        table { width: 100%; border-collapse: collapse; font-size: 0.72rem; }
        th, td { border: 1px solid #dee2e6; padding: 4px 5px; text-align: center; }
        th { background: #e7f1ff; color: #0d6efd; }
        td.amount { font-weight: 600; text-align: right; direction: ltr; font-family: 'Consolas', monospace; }
        td.text-start { text-align: right; }
        tfoot td { background: #e7f1ff; font-weight: 700; color: #0d6efd; }
        @media print { .page { padding: 0; } }
    </style>
</head>
<body>
    ${pagesHTML}
    <script>
        window.onload = function () {
            setTimeout(function () { window.print(); }, 400);
        };
    <\/script>
</body>
</html>`;
}

function openPrintWindow(html) {
    const win = window.open('', '_blank', 'width=1000,height=800');
    if (!win) {
        toast('تم منع النافذة المنبثقة. الرجاء السماح بها.', 'danger');
        return;
    }
    win.document.open();
    win.document.write(html);
    win.document.close();
}

function chunkArray(arr, size) {
    const chunks = [];
    for (let i = 0; i < arr.length; i += size) {
        chunks.push(arr.slice(i, i + size));
    }
    return chunks;
}

// ─────────────────────────────────────────────────────────────
//  طباعة القيد الفردي
// ─────────────────────────────────────────────────────────────
function printCurrentEntry() {
    const entry = State.currentEntry;

    if (!entry || !Array.isArray(entry.lines) || !entry.lines.length) {
        toast('لا توجد بيانات لطباعة القيد', 'warning');
        return;
    }

    openPrintWindow(buildEntryPrintHTML(entry));
}

function buildEntryPrintHTML(entry) {
    const now = new Date().toLocaleString('ar-YE', {
        year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit',
    });

    let totalDebit       = 0;
    let totalCredit      = 0;
    let totalLocalDebit  = 0;
    let totalLocalCredit = 0;

    const linesHTML = entry.lines.map((line, i) => {
        const debit       = Number(line.debit)       || 0;
        const credit      = Number(line.credit)      || 0;
        const localDebit  = Number(line.localDebit)  || 0;
        const localCredit = Number(line.localCredit) || 0;

        totalDebit       += debit;
        totalCredit      += credit;
        totalLocalDebit  += localDebit;
        totalLocalCredit += localCredit;

        return `
            <tr>
                <td>${i + 1}</td>
                <td>${esc(line.accountCode || '')}</td>
                <td class="text-start">${esc(line.accountName || '')}</td>
                <td>${esc(line.currencyCode || '—')}</td>
                <td>${esc(formatRate(line.exchangRate))}</td>
                <td class="amount">${esc(formatMoney(debit))}</td>
                <td class="amount">${esc(formatMoney(credit))}</td>
                <td class="amount">${esc(formatMoney(localDebit))}</td>
                <td class="amount">${esc(formatMoney(localCredit))}</td>
                <td class="text-start">${esc(line.description || '')}</td>
            </tr>
        `;
    }).join('');

    return `<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>قيد رقم ${esc(entry.entryNo)}</title>
    <style>
        @page { size: A4 landscape; margin: 8mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, sans-serif; direction: rtl; margin: 0; padding: 0; }
        .header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #0d6efd; padding-bottom: 6px; margin-bottom: 8px; }
        .header h1 { font-size: 1rem; margin: 0; color: #0d6efd; }
        .header .meta { font-size: 0.7rem; color: #6c757d; text-align: left; }
        .entry-meta { display: flex; gap: 24px; font-size: 0.78rem; margin-bottom: 10px; }
        .entry-meta span b { color: #0d6efd; }
        table { width: 100%; border-collapse: collapse; font-size: 0.72rem; }
        th, td { border: 1px solid #dee2e6; padding: 4px 5px; text-align: center; }
        th { background: #e7f1ff; color: #0d6efd; }
        td.amount { font-weight: 600; text-align: right; direction: ltr; font-family: 'Consolas', monospace; }
        td.text-start { text-align: right; }
        tfoot td { background: #e7f1ff; font-weight: 700; color: #0d6efd; }
    </style>
</head>
<body>
    <div class="header">
        <h1>قيود اليومية — تفاصيل القيد</h1>
        <div class="meta">التاريخ: ${esc(now)}</div>
    </div>

    <div class="entry-meta">
        <span>رقم القيد: <b>#${esc(entry.entryNo)}</b></span>
        <span>التاريخ: <b>${esc(entry.entryDate || '—')}</b></span>
        <span>نوع المستند: <b>${esc(entry.docType || '—')}</b></span>
        <span>رقم المستند: <b>${esc(entry.docNumber || '—')}</b></span>
    </div>

    <div class="entry-meta"><span>البيان: <b>${esc(entry.description || '—')}</b></span></div>

    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>رمز الحساب</th>
                <th>اسم الحساب</th>
                <th>العملة</th>
                <th>سعر الصرف</th>
                <th>مدين</th>
                <th>دائن</th>
                <th>مدين (محلي)</th>
                <th>دائن (محلي)</th>
                <th>ملاحظات</th>
            </tr>
        </thead>
        <tbody>${linesHTML}</tbody>
        <tfoot>
            <tr>
                <td colspan="5" class="text-start">الإجماليات:</td>
                <td class="amount">${esc(formatMoney(totalDebit))}</td>
                <td class="amount">${esc(formatMoney(totalCredit))}</td>
                <td class="amount">${esc(formatMoney(totalLocalDebit))}</td>
                <td class="amount">${esc(formatMoney(totalLocalCredit))}</td>
                <td></td>
            </tr>
        </tfoot>
    </table>

    <script>
        window.onload = function () {
            setTimeout(function () { window.print(); }, 400);
        };
    <\/script>
</body>
</html>`;
}

// ─────────────────────────────────────────────────────────────
//  الفلاتر
// ─────────────────────────────────────────────────────────────
function toggleClearSearchBtn() {
    if (!El.clearSearch || !El.searchInput) return;
    El.clearSearch.classList.toggle('d-none', !El.searchInput.value.trim());
}

function applyFilters() {
    clearTimeout(State.searchTimer);
    toggleClearSearchBtn();
    State.currentPage = 1;
    loadList(1);
}

function resetFilters() {
    clearTimeout(State.searchTimer);
    if (El.searchInput) El.searchInput.value = '';
    if (El.dateFrom)    El.dateFrom.value = '';
    if (El.dateTo)      El.dateTo.value = '';
    if (El.docType)     El.docType.value = '';

    toggleClearSearchBtn();
    State.currentPage = 1;
    loadList(1);
}

// ─────────────────────────────────────────────────────────────
//  التهيئة
// ─────────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    cacheElements();
    bindGlobalEvents();
    toggleClearSearchBtn();
    loadList();
});

function cacheElements() {
    El.tableBody              = document.getElementById('jeTableBody');
    El.rowTemplate            = document.getElementById('jeRowTemplate');
    El.noDataRow              = document.getElementById('jeNoDataRow');
    El.pagination             = document.getElementById('jePagination');

    El.paginationInfoTemplate = document.getElementById('jePaginationInfoTemplate');
    El.paginationListTemplate = document.getElementById('jePaginationListTemplate');
    El.paginationItemTemplate = document.getElementById('jePaginationItemTemplate');

    El.searchInput            = document.getElementById('jeSearch');
    El.clearSearch            = document.getElementById('jeClearSearch');
    El.dateFrom               = document.getElementById('jeDateFrom');
    El.dateTo                 = document.getElementById('jeDateTo');
    El.docType                = document.getElementById('jeDocType');
    El.btnApplyFilters        = document.getElementById('jeBtnApply');
    El.btnResetFilters        = document.getElementById('jeBtnReset');

    El.btnPrint               = document.getElementById('btnPrintJournalEntries');

    El.totalCount             = document.getElementById('jeTotalCount');
    El.totalDebit             = document.getElementById('jeTotalDebit');
    El.totalCredit            = document.getElementById('jeTotalCredit');

    El.detailsModal           = document.getElementById('jeDetailsModal');
    El.detailsNo              = document.getElementById('jeDetailsNo');
    El.detailsDate            = document.getElementById('jeDetailsDate');
    El.detailsDocType         = document.getElementById('jeDetailsDocType');
    El.detailsDocNo           = document.getElementById('jeDetailsDocNo');
    El.detailsTotal           = document.getElementById('jeDetailsTotal');
    El.detailsDesc            = document.getElementById('jeDetailsDesc');
    El.detailsBody            = document.getElementById('jeDetailsBody');
    El.detailsFooter          = document.getElementById('jeDetailsFooter');
    El.detailsRowTemplate     = document.getElementById('jeDetailsRowTemplate');
    El.detailsFooterTemplate  = document.getElementById('jeDetailsFooterTemplate');
    El.btnPrintDetails        = document.getElementById('jeBtnPrintDetails');
}

function bindGlobalEvents() {
    El.btnPrint?.addEventListener('click', printCurrentList);
    El.btnApplyFilters?.addEventListener('click', applyFilters);
    El.btnResetFilters?.addEventListener('click', resetFilters);

    El.clearSearch?.addEventListener('click', () => {
        if (!El.searchInput) return;
        El.searchInput.value = '';
        El.searchInput.focus();
        applyFilters();
    });

    El.searchInput?.addEventListener('input', () => {
        toggleClearSearchBtn();
        clearTimeout(State.searchTimer);
        State.searchTimer = setTimeout(applyFilters, 400);
    });

    El.searchInput?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            applyFilters();
        }
    });

    El.dateFrom?.addEventListener('change', applyFilters);
    El.dateTo?.addEventListener('change', applyFilters);
    El.docType?.addEventListener('change', applyFilters);

    El.tableBody?.addEventListener('click', (e) => {
        const btn = e.target.closest('.je-btn-show');
        if (btn) {
            showEntryDetails(btn.dataset.id);
        }
    });

    El.btnPrintDetails?.addEventListener('click', printCurrentEntry);
}

/* ═══════════════════════════════════════════════════════════
   تصدير للـ HTML (احتياطي)
   ═══════════════════════════════════════════════════════════ */
window.printCurrentList = printCurrentList;
window.loadList = loadList;
window.applyFilters = applyFilters;
window.resetFilters = resetFilters;
window.showEntryDetails = showEntryDetails;
window.printCurrentEntry = printCurrentEntry;
