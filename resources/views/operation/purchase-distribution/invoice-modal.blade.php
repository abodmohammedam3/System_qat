<div class="modal fade"
     id="invoicePickerModal"
     tabindex="-1"
     aria-labelledby="invoicePickerModalLabel"
     aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content border-0 shadow">

            <div class="modal-header bg-white border-0 py-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="bg-primary-subtle text-primary rounded-2 px-2 py-1">
                        <i class="bi bi-receipt"></i>
                    </span>
                    <h6 class="modal-title mb-0 fw-semibold" id="invoicePickerModalLabel">
                        اختيار فاتورة شراء
                    </h6>
                </div>
                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="إغلاق"></button>
            </div>

            <div class="modal-body">
                <div class="row g-2 mb-3 align-items-end">
                    <div class="col-sm-4">
                        <label for="invoiceFilterDate" class="form-label small text-muted mb-1">
                            <i class="bi bi-calendar-event me-1"></i> التاريخ
                        </label>
                        <input type="date"
                               class="form-control form-control-sm"
                               id="invoiceFilterDate">
                    </div>
                    <div class="col-sm-5">
                        <label for="invoiceFilterSupplier" class="form-label small text-muted mb-1">
                            <i class="bi bi-truck me-1"></i> اسم الرعوي
                        </label>
                        <input type="text"
                               class="form-control form-control-sm"
                               id="invoiceFilterSupplier"
                               placeholder="بحث تلقائي..."
                               autocomplete="off">
                    </div>
                    <div class="col-sm-3">
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary w-100"
                                id="invoiceClearBtn"
                                aria-label="تفريغ الفلاتر">
                            <i class="bi bi-x-circle me-1"></i> تفريغ
                        </button>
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
                     style="max-height:420px; overflow-y:auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr class="small text-muted">
                                <th style="width:45px" class="text-center">#</th>
                                <th class="fw-semibold">رقم الفاتورة</th>
                                <th class="fw-semibold text-center">التاريخ</th>
                                <th class="fw-semibold">الرعوي</th>
                                <th class="text-end fw-semibold" dir="ltr">الإجمالي</th>
                            </tr>
                        </thead>
                        <tbody id="invoiceTableBody"></tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>
</div>
