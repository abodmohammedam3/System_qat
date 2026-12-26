/**
 * مكوّن الإدخال الرقمي الموحّد (يعمل عبر التفويض على مستوى الصفحة)
 *
 * القواعد:
 *  - عند التركيز على حقل رقمي قيمته صفر (0 / 0.00 / 0.000000) تُفرغ القيمة
 *    حتى لا تُكتب فوق الصفر وتنتج قيمة خاطئة مثل "0100".
 *  - عند التركيز تُحدَّد كل القيمة (select) لتستبدلها الكتابة.
 *  - عند الخروج: إزالة الأصفار البادئة (0012 → 12) وتنسيق بسيط بلا تغيير القيمة.
 *  - Enter ينقل للحقل التالي في نفس الجدول/النموذج.
 */
(function () {
    'use strict';

    const NUMERIC_SELECTOR =
        'input[inputmode="decimal"], input[inputmode="numeric"], input[type="number"]';

    const ZERO_RE = /^-?0+(\.0+)?$/;

    function isNumeric(el) {
        return el && el.matches && el.matches(NUMERIC_SELECTOR) && !el.disabled && !el.readOnly;
    }

    function onFocus(e) {
        const el = e.target;
        if (!isNumeric(el)) return;
        const val = String(el.value ?? '').trim();
        if (val === '' || ZERO_RE.test(val)) {
            el.value = '';
            // إشعار المستمعين الآخرين أن الحقل أصبح فارغًا
            el.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (typeof el.select === 'function') {
            try { el.select(); } catch (err) { /* تجاهل */ }
        }
    }

    function onBlur(e) {
        const el = e.target;
        if (!isNumeric(el)) return;
        let val = String(el.value ?? '').trim();
        if (val === '') return;
        // إزالة الأصفار البادئة: 0012 → 12 ، 0.5 تبقى كما هي
        if (/^0+\d/.test(val)) {
            val = val.replace(/^0+/, '');
        }
        // "12." → "12" و ".5" → "0.5"
        if (val.startsWith('.')) val = '0' + val;
        if (val.endsWith('.')) val = val.slice(0, -1);
        if (val !== String(el.value ?? '').trim()) {
            el.value = val;
            el.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    function onKeyDown(e) {
        if (e.key !== 'Enter') return;
        const el = e.target;
        if (!isNumeric(el)) return;
        e.preventDefault();
        const scope = el.closest('table') || el.closest('form') || document;
        const fields = Array.from(scope.querySelectorAll(NUMERIC_SELECTOR + ', input:not([type="hidden"]):not([disabled]), select:not([disabled])'))
            .filter(f => f.offsetParent !== null && !f.readOnly);
        const idx = fields.indexOf(el);
        const next = fields.slice(idx + 1).find(f => f.tagName !== 'BUTTON');
        if (next) {
            next.focus();
            if (typeof next.select === 'function' && next.tagName === 'INPUT') next.select();
        } else {
            el.blur();
        }
    }

    document.addEventListener('focusin', onFocus);
    document.addEventListener('focusout', onBlur);
    document.addEventListener('keydown', onKeyDown);

    window.AppNumericInput = {
        isNumeric,
        normalize(value) {
            let val = String(value ?? '').trim();
            if (val === '') return '';
            if (/^0+\d/.test(val)) val = val.replace(/^0+/, '');
            if (val.startsWith('.')) val = '0' + val;
            if (val.endsWith('.')) val = val.slice(0, -1);
            return val;
        },
        isZero(value) {
            return ZERO_RE.test(String(value ?? '').trim());
        },
    };
})();
