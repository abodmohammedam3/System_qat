{{-- ═══════════════════════════════════════════════════════════
     مودال اختيار الحساب الموحد
     ═══════════════════════════════════════════════════════════ --}}
<div class="modal fade"
     id="AccountPickerModal"
     tabindex="-1"
     aria-labelledby="AccountPickerTitle"
     aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">

            <!-- رأس المودال -->
            <div class="modal-header">
                <h5 class="modal-title" id="AccountPickerTitle">
                    اختيار الحساب
                </h5>

                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="إغلاق">
                </button>
            </div>

            <!-- جسم المودال -->
            <div class="modal-body">

                <!-- التبويبات -->
                <ul class="nav nav-tabs mb-3"
                    id="AccountPickerTabs"
                    role="tablist">

                    <!-- العملاء -->
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active"
                                data-type="customer"
                                type="button"
                                role="tab"
                                aria-selected="true">
                            <i class="bi bi-people me-1"></i>
                            العملاء
                        </button>
                    </li>

                    <!-- الرعية -->
                    <li class="nav-item" role="presentation">
                        <button class="nav-link"
                                data-type="supplier"
                                type="button"
                                role="tab"
                                aria-selected="false">
                            <i class="bi bi-truck me-1"></i>
                            الرعية
                        </button>
                    </li>

                    <!-- المصروفات -->
                    <li class="nav-item" role="presentation">
                        <button class="nav-link"
                                data-type="expense"
                                type="button"
                                role="tab"
                                aria-selected="false">
                            <i class="bi bi-wallet2 me-1"></i>
                            المصروفات
                        </button>
                    </li>

                    <!-- البنوك / المحافظ / الصراف -->
                    <li class="nav-item" role="presentation">
                        <button class="nav-link"
                                data-type="bank"
                                type="button"
                                role="tab"
                                aria-selected="false">
                            <i class="bi bi-bank me-1"></i>
                            البنوك / المحافظ / الصراف
                        </button>
                    </li>

                    <!-- الصناديق -->
                    <li class="nav-item" role="presentation">
                        <button class="nav-link"
                                data-type="cash"
                                type="button"
                                role="tab"
                                aria-selected="false">
                            <i class="bi bi-cash-stack me-1"></i>
                            الصناديق
                        </button>
                    </li>

                </ul>

                <!-- البحث -->
                <div class="row g-2 mb-3">

                    <div class="col-9 col-sm-10">
                        <input type="text"
                               class="form-control"
                               id="AccountPickerSearch"
                               placeholder="ابحث بالكود أو الاسم..."
                               autocomplete="off"
                               autofocus>
                    </div>

                    <div class="col-3 col-sm-2">
                        <button type="button"
                                class="btn btn-outline-secondary w-100"
                                id="AccountPickerClearBtn"
                                aria-label="تفريغ البحث">
                            <i class="bi bi-x-lg me-1"></i>
                            تفريغ
                        </button>
                    </div>

                </div>

                <!-- جدول النتائج -->
                <div class="table-responsive border rounded-3"
                     style="max-height: 400px; overflow-y: auto;">

                    <table class="table table-bordered table-hover align-middle mb-0">

                        <thead class="table-light sticky-top">

                            <tr class="text-center">

                                <th style="width: 15%;">
                                    الكود
                                </th>

                                <th>
                                    الاسم
                                </th>

                                <!-- يظهر للمصروفات فقط -->
                                <th style="width: 25%;"
                                    id="AccountPickerColParent"
                                    class="d-none">
                                    الحساب الأب
                                </th>

                                <!-- الهاتف / العملة -->
                                <th style="width: 18%;"
                                    id="AccountPickerColExtra">
                                    معلومة إضافية
                                </th>

                                <!-- الرصيد -->
                                <th style="width: 18%;"
                                    id="AccountPickerColBalance">
                                    الرصيد
                                </th>

                            </tr>

                        </thead>

                        <tbody id="AccountPickerResults">

                            <tr>
                                <td colspan="5"
                                    class="text-center text-muted py-4">
                                    ابدأ البحث
                                </td>
                            </tr>

                        </tbody>

                    </table>

                </div>

            </div>

        </div>
    </div>
</div>
