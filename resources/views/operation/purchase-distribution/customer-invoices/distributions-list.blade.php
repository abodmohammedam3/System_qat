{{-- بطاقة جدول تفاصيل توزيعات العميل (8 أعمدة متوافقة مع customer-invoices.js) --}}
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 py-2">
        <h6 class="mb-0 fw-semibold small">
            <i class="bi bi-list-check text-primary me-1"></i> تفاصيل توزيعات العميل في هذا التوزيع
        </h6>
    </div>
    <div class="card-body pt-2">
        <div class="table-responsive border rounded-3" style="max-height:400px; overflow-y:auto;">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light sticky-top">
                    <tr class="small text-muted">
                        <th style="width:38px" class="text-center">
                            <input type="checkbox"
                                   class="form-check-input"
                                   id="checkAllInvDetails"
                                   checked
                                   title="تحديد الكل"
                                   aria-label="تحديد الكل">
                        </th>
                        <th class="fw-semibold">الصنف</th>
                        <th class="fw-semibold">النوع</th>
                        <th class="fw-semibold">الرمز</th>
                        <th class="text-end fw-semibold" dir="ltr">الكمية</th>
                        <th class="text-center fw-semibold">الوحدة</th>
                        <th class="text-end fw-semibold" dir="ltr">سعر البيع</th>
                        <th class="text-end fw-semibold" dir="ltr">الإجمالي</th>
                    </tr>
                </thead>
                <tbody id="invDetailsTbody">
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">
                            اختر توزيعًا ثم عميلًا لعرض التفاصيل.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>
