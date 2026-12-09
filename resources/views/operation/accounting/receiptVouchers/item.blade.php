<!-- =========================================================
     بيانات سند القبض
     العميل = دائن
     حساب القبض = مدين
     ========================================================= -->

<div class="card mb-3">

    <div class="card-body">

        <form id="receiptVoucherForm"
              novalidate>

            <input type="hidden"
                   id="ReceiptVoucherNumber"
                   name="voucherNumber"
                   value="">

            <input type="hidden"
                   id="ReceiptVoucherDate"
                   name="voucherDate"
                   value="">


            <div class="row g-3 mb-3">

                <!-- الحساب الدائن / العميل -->

                <div class="col-md-6">

                    <label for="CreditAccountName"
                           class="form-label">

                        الحساب الدائن
                        <span class="text-danger">*</span>

                    </label>

                    <input type="hidden"
                           id="CreditAccountID"
                           name="creditAccountID">

                    <input type="text"
                           class="form-control"
                           id="CreditAccountName"
                           name="creditAccountName"
                           placeholder="اضغط لاختيار العميل..."
                           autocomplete="off"
                           readonly
                           style="cursor: pointer;">

                    <div class="invalid-feedback">
                        يرجى اختيار الحساب الدائن.
                    </div>

                </div>


                <!-- طريقة القبض -->

                <div class="col-md-3">

                    <label for="PaymentMethod"
                           class="form-label">

                        طريقة القبض
                        <span class="text-danger">*</span>

                    </label>

                    <select class="form-select"
                            id="PaymentMethod"
                            name="paymentMethod">

                        <option value="">
                            اختر طريقة القبض
                        </option>

                        <!-- ✅ 2 = نقدي -->
                        <option value="2">
                            نقد
                        </option>

                        <!-- ✅ 3 = بنك -->
                        <option value="3">
                            تحويل بنكي / محفظة / صراف
                        </option>

                    </select>

                    <div class="invalid-feedback">
                        يرجى اختيار طريقة القبض.
                    </div>

                </div>


                <!-- الحساب المدين / الصندوق أو البنك -->

                <div class="col-md-3 d-none"
                     id="debitAccountContainer">

                    <label for="DebitAccountName"
                           class="form-label">

                        <span id="debitAccountLabel">
                            حساب القبض
                        </span>

                        <span class="text-danger">*</span>

                    </label>

                    <input type="hidden"
                           id="DebitAccountID"
                           name="debitAccountID">

                    <input type="text"
                           class="form-control"
                           id="DebitAccountName"
                           name="debitAccountName"
                           placeholder="اضغط لاختيار حساب القبض..."
                           autocomplete="off"
                           readonly
                           style="cursor: pointer;">

                    <div class="invalid-feedback">
                        يرجى اختيار الحساب المدين.
                    </div>

                </div>

            </div>


            <div class="row g-3 mb-3">

                <!-- العملة -->

                <div class="col-md-3">

                    <label for="CoinsID"
                           class="form-label">

                        العملة
                        <span class="text-danger">*</span>

                    </label>

                    <select class="form-select"
                            id="CoinsID"
                            name="coinsID">

                        <option value="">
                            اختر العملة
                        </option>

                    </select>

                    <div class="invalid-feedback">
                        يرجى اختيار العملة.
                    </div>

                </div>


                <!-- سعر الصرف -->

                <div class="col-md-3">

                    <label for="ExchangeRate"
                           class="form-label">

                        سعر الصرف

                    </label>

                    <input type="text"
                           inputmode="decimal"
                           class="form-control"
                           id="ExchangeRate"
                           name="exchangeRate"
                           placeholder="1"
                           readonly
                           tabindex="-1"
                           style="background-color: var(--bs-tertiary-bg); cursor: not-allowed;">

                </div>


                <!-- المبلغ -->

                <div class="col-md-3">

                    <label for="Amount"
                           class="form-label">

                        المبلغ
                        <span class="text-danger">*</span>

                    </label>

                    <input type="text"
                           inputmode="decimal"
                           class="form-control"
                           id="Amount"
                           name="amount"
                           placeholder="0.00"
                           required
                           oninput="updateSummary()">

                    <div class="invalid-feedback">
                        المبلغ مطلوب وقيمته يجب أن تكون أكبر من صفر.
                    </div>

                </div>

            </div>


            <div class="row g-3">

                <div class="col-12">

                    <label for="Notes"
                           class="form-label">

                        البيان / الملاحظات

                    </label>

                    <input type="text"
                           class="form-control"
                           id="Notes"
                           name="notes"
                           placeholder="سبب القبض أو وصف العملية">

                </div>

            </div>

        </form>

    </div>

</div>

<!-- =========================================================
     الملخص
     ========================================================= -->

<div class="row g-3">


    <!-- المبلغ كتابة -->

    <div class="col-md-8">

        <div class="card h-100">

            <div class="card-body d-flex flex-column justify-content-between">

                <div>

                    <label class="form-label"
                           for="AmountWords">

                        المبلغ كتابة

                    </label>

                    <input type="text"
                           class="form-control amount-words"
                           id="AmountWords"
                           name="amountWords"
                           readonly>

                </div>

                <div class="d-flex justify-content-start align-items-center mt-3 pt-2 border-top small text-muted">

                    <div>
                        <span class="me-1">الحالة:</span>
                        <span class="badge bg-secondary" id="VoucherStatusBadge">مسودة</span>
                    </div>

                </div>

            </div>

        </div>

    </div>


    <!-- الرصيد -->

    <div class="col-md-4">

        <div class="card h-100 summary-card">

            <div class="card-body d-flex flex-column justify-content-center">

                <div class="d-flex justify-content-between">

                    <span class="text-muted">
                        الرصيد السابق:
                    </span>

                    <strong class="total-amount"
                            id="SummaryPrevious">

                        0.00

                    </strong>

                </div>


                <div class="d-flex justify-content-between border-top pt-2 mt-2">

                    <span class="text-muted">
                        المبلغ المقبوض:
                    </span>

                    <span class="text-success fw-bold"
                          id="SummaryPaid">

                        0.00

                    </span>

                </div>


                <div class="d-flex justify-content-between border-top pt-2 mt-2">

                    <span class="text-muted">
                        الرصيد الحالي:
                    </span>

                    <span class="text-success fw-bold"
                          id="SummaryRemain">

                        0.00

                    </span>

                </div>

            </div>

        </div>

    </div>

</div>

