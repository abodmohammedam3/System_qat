{{-- ═══════════════════
     نافذة اختيار فاتورة شراء — خاص بمركز التقارير
     نفس نمط مودال اختيار الحسابات (بحث محلي + جدول) — مستقل عن النظام الموحّد.
     المصدر: sources()['purchaseInvoices'] — invoice_number فريد.
     ═══════════════════ --}}

<div class="modal fade" id="rcInvoicePickerModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable"
         style="max-width: 900px;">
        <div class="modal-content" style="height: 75vh;">

            {{-- الرأس --}}
            <div class="modal-header position-relative">
                <h5 class="modal-title" id="rcInvPickerTitle">
                    <i class="bi bi-receipt text-primary me-2"></i>
                    اختيار فاتورة شراء
                </h5>
                <button type="button"
                        class="btn-close position-absolute top-0 end-0 m-3"
                        data-bs-dismiss="modal">
                </button>
            </div>

            {{-- الجسم --}}
            <div class="modal-body d-flex flex-column overflow-hidden">

                {{-- شريط البحث (بحث محلي — بلا شبكة) --}}
                <div class="input-group mb-3">
                    <span class="input-group-text">
                        <i class="bi bi-search"></i>
                    </span>

                    <input type="text"
                           id="rcInvPickerSearch"
                           class="form-control"
                           placeholder="ابحث برقم الفاتورة أو اسم المورد..."
                           autocomplete="off">

                    <button type="button"
                            class="btn btn-outline-secondary"
                            id="rcInvPickerClear"
                            title="مسح البحث">
                        <i class="bi bi-x-lg"></i>
                    </button>
                </div>

                {{-- جدول الفواتير --}}
                <div class="table-responsive flex-grow-1 overflow-auto border rounded">
                    <table class="table table-hover mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th width="220">رقم الفاتورة</th>
                                <th>الفاتورة — المورد (التاريخ)</th>
                            </tr>
                        </thead>
                        <tbody id="rcInvPickerBody"></tbody>
                    </table>
                </div>

                {{-- لا توجد نتائج --}}
                <div class="text-center text-muted py-3"
                     id="rcInvPickerEmpty"
                     style="display: none;">
                    لا توجد نتائج
                </div>

            </div>

        </div>
    </div>

    <template id="rcInvPickerRowTemplate">
        <tr style="cursor: pointer;">
            <td class="rc-picker-code"></td>
            <td class="rc-picker-name"></td>
        </tr>
    </template>

</div>
