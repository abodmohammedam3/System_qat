// شاشة الأقفالات (المرحلة 5) — قائمة الفترات، إقفال، إعادة فتح.
(function () {
    const form = document.getElementById('fiscalCloseForm');
    const tbody = document.getElementById('fiscalClosingsBody');
    const refreshBtn = document.getElementById('fcRefreshBtn');
    const closeBtn = document.getElementById('fcCloseBtn');

    if (!tbody) return;

    const baseUrl = (document.body.dataset.baseUrl || '').replace(/\/$/, '');
    const closingsUrl = `${baseUrl}/settings/system/closings`;

    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    const escapeHtml = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[c]));

    const notify = (msg, ok = true) => {
        if (window.toastr) {
            ok ? window.toastr.success(msg) : window.toastr.error(msg);
        } else if (!ok) {
            window.alert(msg);
        }
    };

    const renderRows = (rows) => {
        if (!rows || !rows.length) {
            tbody.innerHTML = '<tr><td colspan="10" class="text-center text-muted py-3">لا توجد فترات مقفلة.</td></tr>';
            return;
        }
        tbody.innerHTML = rows.map((r) => {
            const closed = r.status === 'closed';
            const badge = closed
                ? '<span class="badge bg-danger">مقفلة</span>'
                : '<span class="badge bg-secondary">معاد فتحها</span>';
            const action = closed
                ? `<button type="button" class="btn btn-sm btn-outline-warning js-reopen" data-id="${r.id}">
                       <i class="bi bi-unlock"></i> إعادة فتح
                   </button>`
                : '—';
            return `<tr>
                <td>${r.id}</td>
                <td>${escapeHtml(r.type_label)}</td>
                <td>${escapeHtml(r.period_start)}</td>
                <td>${escapeHtml(r.period_end)}</td>
                <td>${badge}</td>
                <td>${escapeHtml(r.closed_at || '—')}</td>
                <td>${r.carry_entry_id ? '#' + r.carry_entry_id : '—'}</td>
                <td>${r.opening_entry_id ? '#' + r.opening_entry_id : '—'}</td>
                <td>${escapeHtml(r.notes || '—')}</td>
                <td>${action}</td>
            </tr>`;
        }).join('');
    };

    const load = async () => {
        try {
            const res = await fetch(closingsUrl, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            const json = await res.json();
            if (!res.ok || !json.ok) throw new Error(json.message || 'تعذّر تحميل الأقفالات.');
            renderRows(json.data || []);
        } catch (e) {
            tbody.innerHTML = `<tr><td colspan="10" class="text-center text-danger py-3">${escapeHtml(e.message)}</td></tr>`;
        }
    };

    if (form) {
        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            if (!window.confirm('تأكيد إقفال الفترة؟ لن يُسمح بترحيل أي قيد داخلها بعد الآن.')) return;

            const fd = new FormData(form);
            closeBtn.disabled = true;
            try {
                const res = await fetch(`${closingsUrl}/close`, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf(),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        type: fd.get('type'),
                        period_start: fd.get('period_start'),
                        period_end: fd.get('period_end'),
                        notes: fd.get('notes') || null,
                    }),
                });
                const json = await res.json();
                if (!res.ok || !json.ok) throw new Error(json.message || 'فشل الإقفال.');
                notify(json.message || 'تم الإقفال.');
                form.reset();
                await load();
            } catch (e) {
                notify(e.message, false);
            } finally {
                closeBtn.disabled = false;
            }
        });
    }

    tbody.addEventListener('click', async (ev) => {
        const btn = ev.target.closest('.js-reopen');
        if (!btn) return;
        const id = btn.dataset.id;
        if (!window.confirm('تأكيد إعادة فتح الفترة؟ سيُسمح بالترحيل داخلها وتحذف قيود الإقفال/الافتتاح المرتبطة.')) return;

        btn.disabled = true;
        try {
            const res = await fetch(`${closingsUrl}/${id}/reopen`, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({}),
            });
            const json = await res.json();
            if (!res.ok || !json.ok) throw new Error(json.message || 'فشل إعادة الفتح.');
            notify(json.message || 'تمت إعادة الفتح.');
            await load();
        } catch (e) {
            notify(e.message, false);
        } finally {
            btn.disabled = false;
        }
    });

    if (refreshBtn) refreshBtn.addEventListener('click', load);

    load();
})();
