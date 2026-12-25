<div class="modal fade"
     id="invoicePickerModal"
     tabindex="-1"
     aria-labelledby="invoicePickerModalLabel"
     aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content border-0 shadow">

            <div class="modal-header bg-white border-0 py-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="bg-primary-subtle text-primary rounded-2 px-2 py-1">
                        <i class="bi bi-receipt"></i>
                    </span>
                    <h6 class="modal-title mb-0 fw-semibold" id="invoicePickerModalLabel">
                        اختيار فواتير الشراء
                    </h6>
                </div>
                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="إغلاق"></button>
            </div>

            <div class="modal-body">

                {{-- فلاتر: الفترة والرقم والمورد --}}
                <div class="row g-2 mb-2 align-items-end">
                    <div class="col-sm-3 col-lg-2">
                        <label for="invoiceFilterDateFrom" class="form-label small text-muted mb-1">
                            <i class="bi bi-calendar-event me-1"></i> من تاريخ
                        </label>
                        <input type="date" class="form-control form-control-sm" id="invoiceFilterDateFrom">
                    </div>
                    <div class="col-sm-3 col-lg-2">
                        <label for="invoiceFilterDateTo" class="form-label small text-muted mb-1">
                            <i class="bi bi-calendar-event me-1"></i> إلى تاريخ
                        </label>
                        <input type="date" class="form-control form-control-sm" id="invoiceFilterDateTo">
                    </div>
                    <div class="col-sm-3 col-lg-2">
                        <label for="invoiceFilterNumber" class="form-label small text-muted mb-1">
                            <i class="bi bi-hash me-1"></i> رقم الفاتورة
                        </label>
                        <input type="text" class="form-control form-control-sm" id="invoiceFilterNumber"
                               placeholder="رقم الفاتورة..." autocomplete="off">
                    </div>
                    <div class="col-sm-3 col-lg-3">
                        <label for="invoiceFilterSupplier" class="form-label small text-muted mb-1">
                            <i class="bi bi-truck me-1"></i> اسم المورد
                        </label>
                        <input type="text" class="form-control form-control-sm" id="invoiceFilterSupplier"
                               placeholder="بحث تلقائي..." autocomplete="off">
                    </div>
                </div>

                {{-- فلاتر: المستودع والحالة + تفريغ --}}
                <div class="row g-2 mb-3 align-items-end">
                    <div class="col-sm-4 col-lg-3">
                        <label for="invoiceFilterWarehouse" class="form-label small text-muted mb-1">
                            <i class="bi bi-boxes me-1"></i> المستودع
                        </label>
                        <select class="form-select form-select-sm" id="invoiceFilterWarehouse">
                            <option value="">كل المستودعات</option>
                            @foreach(($warehouses ?? []) as $w)
                                <option value="{{ $w->StockID }}">{{ $w->StockName }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-4 col-lg-3">
                        <label for="invoiceFilterStatus" class="form-label small text-muted mb-1">
                            <i class="bi bi-check2-circle me-1"></i> حالة الفاتورة
                        </label>
                        <select class="form-select form-select-sm" id="invoiceFilterStatus">
                            <option value="posted" selected>المرحّلة فقط</option>
                            <option value="draft">غير المرحّلة</option>
                            <option value="all">الكل</option>
                        </select>
                    </div>
                    <div class="col-sm-4 col-lg-2">
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary w-100"
                                id="invoiceClearBtn"
                                aria-label="تفريغ الفلاتر">
                            <i class="bi bi-x-circle me-1"></i> تفريغ
                        </button>
                    </div>
                </div>

                {{-- شريط التحديد الجماعي --}}
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-primary" id="invoiceSelectAllBtn">
                            <i class="bi bi-check2-square me-1"></i> تحديد جميع المؤهلين
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="invoiceClearSelectionBtn">
                            <i class="bi bi-x-square me-1"></i> إلغاء التحديد
                        </button>
                    </div>
                    <div id="invoiceSelectionSummary" class="small text-muted">
                        لم يتم تحديد أي فاتورة.
                    </div>
                </div>

                <div id="invoiceLoading" class="text-center py-4 d-none">
                    <div class="spinner-border spinner-border-sm text-primary" role="status"></div>
                    <span class="small ms-2 text-muted">جارٍ التحميل...</span>
                </div>

                <div id="invoiceEmpty" class="alert alert-warning border-0 py-2 px-3 small mb-2 d-none">
                    <i class="bi bi-info-circle me-1"></i> لا توجد فواتير مطابقة.
                </div>

                <div id="invoiceError" class="alert alert-danger border-0 py-2 px-3 small mb-2 d-none"></div>

                <div class="table-responsive rounded-3 border"
                     id="invoiceTableWrapper"
                     style="max-height:360px; overflow-y:auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr class="small text-muted">
                                <th style="width:40px" class="text-center">
                                    <i class="bi bi-check2-square"></i>
                                </th>
                                <th style="width:40px" class="text-center">#</th>
                                <th class="fw-semibold">رقم الفاتورة</th>
                                <th class="fw-semibold text-center">التاريخ</th>
                                <th class="fw-semibold">المورد</th>
                                <th class="fw-semibold">المستودع</th>
                                <th class="fw-semibold text-center">العملة</th>
                                <th class="text-end fw-semibold" dir="ltr">الإجمالي</th>
                                <th class="text-end fw-semibold" dir="ltr">المتاح</th>
                                <th class="fw-semibold text-center">الحالة</th>
                            </tr>
                        </thead>
                        <tbody id="invoiceTableBody"></tbody>
                    </table>
                </div>
            </div>

            <div class="modal-footer bg-white border-0 py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">
                    إغلاق
                </button>
                <button type="button" class="btn btn-sm btn-primary" id="invoiceAddSelectedBtn" disabled>
                    <i class="bi bi-plus-circle me-1"></i> إضافة المحدد (0)
                </button>
            </div>

        </div>
    </div>
</div>
