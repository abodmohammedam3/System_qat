{{-- ═══════════════════════════════════════════════════════════
     نوافذ أرصدة المخزون:
       - sortingFromBalanceModal (فرز / تحويل وحدات)
       - pricingEditModal        (تعديل التسعير)
     ═══════════════════════════════════════════════════════════ --}}


{{-- ===================================================== --}}
{{-- نافذة الفرز / تحويل الوحدات                         --}}
{{-- ===================================================== --}}
<div class="modal fade" id="sortingFromBalanceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">

            <div class="modal-header bg-light">
                <h5 class="modal-title fw-bold">
                    <i class="bi bi-scissors text-primary me-2"></i>
                    فرز / تحويل وحدات
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="إغلاق"></button>
            </div>

            <div class="modal-body">

                {{-- معلومات الصنف والرصيد --}}
                <div class="alert alert-info py-2 mb-3">
                    <div class="d-flex justify-content-between">
                        <span><strong>الصنف:</strong> <span id="sortingItemName">—</span></span>
                        <span><strong>النوع:</strong> <span id="sortingTypeName">—</span></span>
                    </div>
                    <div class="d-flex justify-content-between mt-1">
                        <span><strong>المخزن:</strong> <span id="sortingWarehouseName">—</span></span>
                        <span><strong>الكمية المتاحة:</strong> <span id="sortingAvailable">0</span> <span id="sortingAvailableUnit"></span></span>
                    </div>
                    <div class="d-flex justify-content-between mt-1">
                        <span><strong>المورد:</strong> <span id="sortingSupplierName">—</span></span>
                        <span><strong>تكلفة الوحدة:</strong> <span id="sortingUnitCost">0</span></span>
                    </div>
                </div>

                {{-- وحدات المصدر والناتج --}}
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label" for="sortingFromUnit">وحدة المصدر <span class="text-danger">*</span></label>
                        <select id="sortingFromUnit" class="form-select"></select>
                        <div class="form-text">تُخصم الكمية من هذه الوحدة.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="sortingToUnit">وحدة الناتج <span class="text-danger">*</span></label>
                        <select id="sortingToUnit" class="form-select"></select>
                        <div class="form-text">تُضاف الوحدات الناتجة بهذه الوحدة.</div>
                    </div>
                </div>

                {{-- وزن/مقدار الوحدة الواحدة --}}
                <div class="row g-3 mb-3 d-none" id="sortingPieceWeightWrap">
                    <div class="col-md-6">
                        <label class="form-label" for="sortingPieceWeight">
                            مقدار الوحدة الناتجة (وزن الوحدة الواحدة) <span class="text-danger">*</span>
                        </label>
                        <input
                            type="text"
                            inputmode="decimal"
                            class="form-control"
                            id="sortingPieceWeight"
                            placeholder="مثال: 400"
                        >
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="sortingPieceWeightUnit">وحدة قياس المقدار <span class="text-danger">*</span></label>
                        <select id="sortingPieceWeightUnit" class="form-select"></select>
                        <div class="form-text">400 جرام = 0.4 كيلو — القيمتان متكافئتان.</div>
                    </div>
                </div>

                {{-- كمية المصدر المراد فرزها --}}
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="sortingInputQty">كمية المصدر المراد فرزها <span class="text-danger">*</span></label>
                        <input
                            type="text"
                            inputmode="decimal"
                            class="form-control"
                            id="sortingInputQty"
                        >
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="sortingOutputQty">عدد الوحدات الكاملة الناتجة</label>
                        <input
                            type="text"
                            class="form-control bg-light fw-bold text-success text-center"
                            id="sortingOutputQty"
                            readonly
                            tabindex="-1"
                            dir="ltr"
                        >
                        <div class="form-text">يحسبه النظام من مقدار الوحدة — وحدات كاملة فقط.</div>
                    </div>
                </div>

                {{-- نتيجة الحساب --}}
                <div class="alert alert-success mt-3 py-2 mb-2">
                    <div class="d-flex justify-content-between">
                        <span>إجمالي كمية المصدر المستخدمة:</span>
                        <strong><span id="sortingUsedSource">0</span> <span id="sortingUsedUnitLabel"></span></strong>
                    </div>
                    <div class="d-flex justify-content-between mt-1">
                        <span>الكمية المتبقية في المصدر (لم تدخل الفرز):</span>
                        <strong><span id="sortingRemainingSource">0</span> <span id="sortingRemainingUnitLabel"></span></strong>
                    </div>
                    <div class="text-muted small mt-1" id="sortingRemainingHint"></div>
                    <hr class="my-2">
                    <div class="d-flex justify-content-between">
                        <span>تكلفة الوحدة الناتجة:</span>
                        <strong id="sortingResultUnitCost">0.00</strong>
                    </div>
                    <div class="d-flex justify-content-between mt-1">
                        <span>القيمة الإجمالية:</span>
                        <strong id="sortingResultTotal">0.00</strong>
                    </div>
                </div>

                <div class="alert alert-warning py-2 d-none" id="sortingCalcNotice"></div>

                {{-- الأسعار --}}
                <div class="row g-3 mt-2">
                    <div class="col-md-4">
                        <label class="form-label" for="sortingSalePrice">سعر البيع للوحدة الناتجة</label>
                        <input type="text" inputmode="decimal" class="form-control" id="sortingSalePrice">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="sortingMinPrice">الحد الأدنى</label>
                        <input type="text" inputmode="decimal" class="form-control" id="sortingMinPrice">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="sortingMaxPrice">الحد الأعلى</label>
                        <input type="text" inputmode="decimal" class="form-control" id="sortingMaxPrice">
                    </div>
                </div>

            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                <button type="button" class="btn btn-primary" id="btnSaveSorting" onclick="saveSortingFromBalance()">
                    <i class="bi bi-check-lg"></i>
                    تنفيذ الفرز
                </button>
            </div>

        </div>
    </div>
</div>


{{-- ===================================================== --}}
{{-- نافذة تعديل التسعير (سعر البيع + الحد الأعلى فقط)    --}}
{{-- ===================================================== --}}
<div class="modal fade" id="pricingEditModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">

            <div class="modal-header bg-light">
                <h5 class="modal-title fw-bold">
                    <i class="bi bi-pencil text-info me-2"></i>
                    تعديل التسعير
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="إغلاق"></button>
            </div>

            <div class="modal-body">

                <div class="alert alert-info py-2 mb-3 small">
                    <div class="d-flex justify-content-between">
                        <span><strong>الصنف:</strong> <span id="pricingItemName">—</span></span>
                    </div>
                    <div class="d-flex justify-content-between mt-1">
                        <span><strong>المخزن:</strong> <span id="pricingWarehouseName">—</span></span>
                    </div>
                    <div class="d-flex justify-content-between mt-1">
                        <span><strong>التكلفة:</strong> <span id="pricingUnitCost">0</span></span>
                        <span><strong>الحد الأدنى:</strong> <span id="pricingMinPrice">0</span></span>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">سعر البيع</label>
                    <input type="text" inputmode="decimal" class="form-control" id="pricingSalePrice">
                </div>

                <div class="mb-2">
                    <label class="form-label">الحد الأعلى</label>
                    <input type="text" inputmode="decimal" class="form-control" id="pricingMaxPrice">
                </div>

                <div class="form-text">
                    يُسمح بتعديل سعر البيع والحد الأعلى فقط — الحد الأدنى يُحدَّد من فاتورة الشراء.
                </div>

            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                {{-- ✅ حذف الصنف — عبر ItemController::destroy بحماية ItemService (منع الحذف إن كان مستخدماً) --}}
                <button type="button" class="btn btn-outline-danger me-auto" id="btnDeleteItemFromPricing" onclick="deleteItemFromPricingModal()">
                    <i class="bi bi-trash3"></i>
                    حذف الصنف
                </button>
                <button type="button" class="btn btn-info" id="btnSavePricing" onclick="savePricingEdit()">
                    <i class="bi bi-check-lg"></i>
                    حفظ
                </button>
            </div>

        </div>
    </div>
</div>
