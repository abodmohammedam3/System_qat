/**
 * وحدة الاختصارات العامة (مستقلة عن أي شاشة)
 *
 *  F1  : عرض نافذة دليل الاختصارات
 *  F4  : تركيز أول حقل بحث ظاهر
 *  Enter: داخل الحقول الرقمية ينتقل للحقل التالي (في numeric-input.js)
 *  Esc  : إغلاق أعلى نافذة منبثقة مفتوحة
 */
(function () {
    'use strict';

    const SEARCH_SELECTOR = [
        'input[type="search"]',
        'input[id*="Search"]',
        'input[id*="search"]',
        'input[placeholder*="بحث"]',
        'input[placeholder*="ابحث"]',
    ].join(', ');

    const SHORTCUTS = [
        { key: 'F1', desc: 'عرض دليل الاختصارات' },
        { key: 'F4', desc: 'الانتقال إلى حقل البحث في الشاشة الحالية' },
        { key: 'Enter', desc: 'تنفيذ البحث في حقل البحث / الانتقال للحقل التالي داخل الجداول الرقمية' },
        { key: 'Esc', desc: 'إغلاق النافذة المنبثقة المفتوحة' },
    ];

    function visible(el) {
        return el && el.offsetParent !== null && !el.disabled && !el.readOnly;
    }

    function focusSearch() {
        const candidates = Array.from(document.querySelectorAll(SEARCH_SELECTOR)).filter(visible);
        const target = candidates.find(el => el.closest('.modal.show')) || candidates[0];
        if (target) {
            target.focus();
            if (typeof target.select === 'function') {
                try { target.select(); } catch (e) { /* تجاهل */ }
            }
        }
    }

    function closeTopModal() {
        const open = Array.from(document.querySelectorAll('.modal.show'));
        const top = open[open.length - 1];
        if (!top) return;
        const instance = window.bootstrap?.Modal?.getInstance(top);
        if (instance) instance.hide();
        else top.querySelector('[data-bs-dismiss="modal"]')?.click();
    }

    function showHelp() {
        let modalEl = document.getElementById('appShortcutsModal');
        if (!modalEl) {
            modalEl = document.createElement('div');
            modalEl.className = 'modal fade';
            modalEl.id = 'appShortcutsModal';
            modalEl.tabIndex = -1;
            modalEl.innerHTML = `
                <div class="modal-dialog modal-dialog-centered modal-sm">
                    <div class="modal-content">
                        <div class="modal-header py-2">
                            <h6 class="modal-title"><i class="bi bi-keyboard me-1"></i> اختصارات لوحة المفاتيح</h6>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="إغلاق"></button>
                        </div>
                        <div class="modal-body p-0">
                            <table class="table table-sm align-middle mb-0">
                                <tbody>
                                    ${SHORTCUTS.map(s => `
                                        <tr>
                                            <td class="text-center" style="width:90px">
                                                <kbd>${s.key}</kbd>
                                            </td>
                                            <td class="small">${s.desc}</td>
                                        </tr>`).join('')}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>`;
            document.body.appendChild(modalEl);
        }
        const Modal = window.bootstrap?.Modal;
        if (Modal) Modal.getOrCreateInstance(modalEl).show();
        else modalEl.classList.add('show');
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'F1') {
            e.preventDefault();
            showHelp();
            return;
        }
        if (e.key === 'F4') {
            e.preventDefault();
            focusSearch();
            return;
        }
        if (e.key === 'Escape') {
            closeTopModal();
        }
    });

    window.AppShortcuts = {
        shortcuts: SHORTCUTS,
        focusSearch,
        showHelp,
        closeTopModal,
    };
})();
