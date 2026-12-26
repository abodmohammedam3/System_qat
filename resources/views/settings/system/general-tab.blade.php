<div class="tab-pane fade {{ ($activeTab ?? 'backup') === 'general' ? 'show active' : '' }}" id="tab-general" role="tabpanel">
    <div class="card shadow-sm border-0">
        <div class="card-header bg-white py-3">
            <h6 class="mb-0 fw-bold">
                <i class="bi bi-sliders me-1 text-primary"></i>
                السياسات المحاسبية العامة
            </h6>
        </div>
        <div class="card-body">
            <div class="form-check form-switch mb-3">
                <input class="form-check-input"
                       type="checkbox"
                       role="switch"
                       id="settingAllowOverdraft"
                       {{ !empty($allowOverdraft) ? 'checked' : '' }}>
                <label class="form-check-label fw-semibold" for="settingAllowOverdraft">
                    السماح بالسحب على المكشوف من الصناديق والبنوك
                </label>
                <div class="form-text text-muted">
                    عند التعطيل (الوضع الافتراضي)، يمنع النظام أي فاتورة شراء نقدية أو سند صرف أو مرتجع بيع نقدي يتجاوز الرصيد المتاح ويعيد استجابة 422.
                </div>
            </div>

            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-primary btn-sm" id="btnSaveGeneralSettings">
                    <i class="bi bi-check2-circle me-1"></i>
                    حفظ السياسة
                </button>
                <a href="{{ route('reports.index') }}" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-exclamation-triangle me-1"></i>
                    عرض تقرير جرد الحسابات السالبة
                </a>
                <span class="small ms-2" id="generalSettingsStatus"></span>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const btn = document.getElementById('btnSaveGeneralSettings');
    const toggle = document.getElementById('settingAllowOverdraft');
    const status = document.getElementById('generalSettingsStatus');
    if (!btn || !toggle) return;

    btn.addEventListener('click', async function () {
        btn.disabled = true;
        if (status) { status.className = 'small ms-2 text-muted'; status.textContent = 'جارٍ الحفظ...'; }
        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await fetch('/settings/system/general', {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({ allow_overdraft: !!toggle.checked }),
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.message || 'تعذر حفظ الإعداد');
            }
            if (status) { status.className = 'small ms-2 text-success'; status.textContent = data.message || 'تم الحفظ.'; }
        } catch (err) {
            if (status) { status.className = 'small ms-2 text-danger'; status.textContent = err.message; }
        } finally {
            btn.disabled = false;
        }
    });
})();
</script>

