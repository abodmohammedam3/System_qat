<div class="modal fade"
     id="distributionPickerModal"
     tabindex="-1"
     aria-labelledby="distributionPickerModalLabel"
     aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content border-0 shadow">

            <div class="modal-header bg-white border-0 py-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="bg-primary-subtle text-primary rounded-2 px-2 py-1">
                        <i class="bi bi-diagram-3"></i>
                    </span>
                    <h6 class="modal-title mb-0 fw-semibold" id="distributionPickerModalLabel">
                        اختيار توزيع للفوترة
                    </h6>
                </div>
                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="إغلاق"></button>
            </div>

            <div class="modal-body">

                {{-- بحث --}}
                <div class="input-group input-group-sm mb-3">
                    <span class="input-group-text bg-white">
                        <i class="bi bi-search text-muted"></i>
                    </span>
                    <input type="text"
                           id="distSearchInput"
                           class="form-control"
                           placeholder="ابحث برقم التوزيع أو التاريخ..."
                           aria-label="بحث برقم التوزيع أو التاريخ"
                           autocomplete="off">
                    <button type="button"
                            class="btn btn-outline-secondary"
                            id="distSearchClearBtn"
                            title="مسح"
                            aria-label="مسح البحث">
                        <i class="bi bi-x-lg"></i>
                    </button>
                </div>

                {{-- حالات --}}
                <div id="distLoading" class="text-center py-4 d-none">
                    <div class="spinner-border spinner-border-sm text-primary" role="status"></div>
                    <span class="small ms-2 text-muted">جارٍ التحميل...</span>
                </div>

                <div id="distEmpty" class="alert alert-warning border-0 py-2 px-3 small mb-2 d-none">
                    <i class="bi bi-info-circle me-1"></i> لا توجد توزيعات غير مفوترة.
                </div>

                <div id="distError" class="alert alert-danger border-0 py-2 px-3 small mb-2 d-none"></div>

                {{-- جدول --}}
                <div class="table-responsive border rounded-3"
                     style="max-height:420px; overflow-y:auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr class="small text-muted">
                                <th style="width:45px" class="text-center">#</th>
                                <th class="fw-semibold">رقم التوزيع</th>
                                <th class="fw-semibold text-center">التاريخ</th>
                                <th class="text-center fw-semibold">صفوف</th>
                                <th class="text-center fw-semibold">عملاء</th>
                                <th class="text-end fw-semibold" dir="ltr">إجمالي البيع</th>
                            </tr>
                        </thead>
                        <tbody id="distTbodyForInvoice"></tbody>
                    </table>
                </div>

            </div>

        </div>
    </div>
</div>
