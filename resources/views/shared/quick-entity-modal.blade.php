{{-- نافذة الإضافة السريعة لعميل أو مورد من داخل الفاتورة (الطلب 17) --}}
<div class="modal fade" id="quickEntityModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius:14px;">
            <div class="modal-header bg-light border-0" style="border-radius:14px 14px 0 0;">
                <h5 class="modal-title fw-bold" id="quickEntityTitle">
                    <i class="bi bi-person-plus text-success me-2"></i> إضافة سريعة
                </h5>
                <button type="button" class="btn-close" style="margin-right:auto;margin-left:0;" data-bs-dismiss="modal" aria-label="إغلاق"></button>
            </div>
            <div class="modal-body">
                <div id="quickEntityError" class="alert alert-danger py-2 small d-none" role="alert"></div>
                <form id="quickEntityForm" autocomplete="off">
                    <div class="mb-3">
                        <label for="quickEntityName" class="form-label" id="quickEntityNameLabel">الاسم</label>
                        <input type="text" class="form-control" id="quickEntityName" required maxlength="255">
                    </div>
                    <div class="mb-3">
                        <label for="quickEntityPhone" class="form-label">رقم الهاتف <span class="text-muted small">(اختياري)</span></label>
                        <input type="text" class="form-control" id="quickEntityPhone" maxlength="50">
                    </div>
                    <div class="mb-3">
                        <label for="quickEntityAddress" class="form-label" id="quickEntityAddressLabel">العنوان <span class="text-muted small">(اختياري)</span></label>
                        <input type="text" class="form-control" id="quickEntityAddress" maxlength="500">
                    </div>
                </form>
            </div>
            <div class="modal-footer bg-white border-0">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">إلغاء</button>
                <button type="button" class="btn btn-success" id="quickEntitySaveBtn">
                    <i class="bi bi-check2-circle me-1"></i> حفظ واختيار
                </button>
            </div>
        </div>
    </div>
</div>
