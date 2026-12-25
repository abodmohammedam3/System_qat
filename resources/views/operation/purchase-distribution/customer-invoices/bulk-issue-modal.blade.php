{{-- مودال الإصدار الجماعي: فاتورة مستقلة لكل عميل محدد --}}
<div class="modal fade" id="bulkIssueModal" tabindex="-1" aria-labelledby="bulkIssueTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">

            <div class="modal-header bg-white border-0 py-3">
                <div>
                    <h6 class="modal-title fw-semibold" id="bulkIssueTitle">
                        <i class="bi bi-collection text-success me-1"></i>
                        إصدار جماعي لفواتير العملاء
                    </h6>
                    <div class="text-muted small" id="bulkIssueDistLabel">—</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="إغلاق"></button>
            </div>

            <div class="modal-body">
                <div class="alert alert-info py-2 small">
                    <i class="bi bi-info-circle me-1"></i>
                    لكل عميل محدد تُصدر فاتورة بيع مستقلة. إذا تعذّر إصدار فاتورة عميل ما يُسجَّل ذلك في عمود النتيجة، ولا يتوقف إصدار بقية العملاء.
                </div>

                <div class="table-responsive border rounded-3" style="max-height:320px; overflow-y:auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr class="small text-muted">
                                <th style="width:40px" class="text-center">
                                    <input type="checkbox"
                                           class="form-check-input"
                                           id="bulkCheckAll"
                                           checked
                                           title="تحديد الكل"
                                           aria-label="تحديد الكل">
                                </th>
                                <th>العميل</th>
                                <th class="text-center">عدد الصفوف</th>
                                <th class="text-end" dir="ltr">إجمالي البيع</th>
                                <th class="text-center">النتيجة</th>
                            </tr>
                        </thead>
                        <tbody id="bulkCustomersTbody"></tbody>
                    </table>
                </div>

                <div id="bulkIssueProgress" class="text-muted small mt-2 d-none">
                    <span class="spinner-border spinner-border-sm me-1"></span>
                    جارٍ إصدار الفواتير...
                </div>
            </div>

            <div class="modal-footer bg-white border-0 d-flex justify-content-between flex-wrap gap-2">
                <span class="text-muted small">
                    المحدد: <span class="fw-bold text-primary" id="bulkSelectedCount">0</span>
                </span>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">إغلاق</button>
                    <button type="button" class="btn btn-success" id="btnConfirmBulkIssue" disabled>
                        <i class="bi bi-receipt me-1"></i> إصدار الفواتير
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
