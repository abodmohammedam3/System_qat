<div class="tab-pane fade {{ ($activeTab ?? 'backup') === 'closings' ? 'show active' : '' }}" id="tab-closings" role="tabpanel">

    <div class="card mb-3">
        <div class="card-header">
            <i class="bi bi-lock"></i>
            إقفال فترة جديدة
            <small class="text-muted ms-2">الأقفال قفل زمني فقط ولا يحذف أي بيانات</small>
        </div>
        <div class="card-body">
            <form id="fiscalCloseForm" class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="form-label" for="fcType">نوع الفترة</label>
                    <select id="fcType" name="type" class="form-select" required>
                        <option value="day">يومي</option>
                        <option value="week">أسبوعي</option>
                        <option value="month">شهري</option>
                        <option value="year">سنوي</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="fcStart">من تاريخ</label>
                    <input type="date" id="fcStart" name="period_start" class="form-control" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="fcEnd">إلى تاريخ</label>
                    <input type="date" id="fcEnd" name="period_end" class="form-control" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="fcNotes">ملاحظات</label>
                    <input type="text" id="fcNotes" name="notes" class="form-control" maxlength="1000">
                </div>
                <div class="col-md-3">
                    <button type="submit" id="fcCloseBtn" class="btn btn-danger w-100">
                        <i class="bi bi-lock-fill"></i>
                        إقفال الفترة
                    </button>
                </div>
            </form>
            <div class="small text-muted mt-2">
                الإقفال السنوي يُنشئ قيد إغلاق أرباح/خسائر إلى الأرباح المحتجزة ثم قيدًا افتتاحيًا للسنة التالية.
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span><i class="bi bi-list-check"></i> الفترات المقفلة</span>
            <button type="button" id="fcRefreshBtn" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-arrow-clockwise"></i> تحديث
            </button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-striped mb-0 align-middle" id="fiscalClosingsTable">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>النوع</th>
                            <th>من</th>
                            <th>إلى</th>
                            <th>الحالة</th>
                            <th>أُقفلت</th>
                            <th>قيد الإقفال</th>
                            <th>القيد الافتتاحي</th>
                            <th>ملاحظات</th>
                            <th>إجراء</th>
                        </tr>
                    </thead>
                    <tbody id="fiscalClosingsBody">
                        <tr><td colspan="10" class="text-center text-muted py-3">جارٍ التحميل…</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

</div>
