<!-- ========================================= -->
    <!-- ملخص الحسابات -->
    <!-- ========================================= -->

    <div class="row g-3 mb-4">

        <!-- المبيعات -->

        <div class="col-12 col-md-4">

            <div class="card">

                <div class="card-body">

                    <h6 class="text-muted">
                        إجمالي المبيعات
                        <span class="badge text-bg-light border ms-1 dashboard-currency-code">{{ $systemCurrencyCode ?? '' }}</span>
                    </h6>

                    <h4
                        id="dashboardSalesTotal"
                        class="mb-0">

                        —

                    </h4>

                </div>

            </div>

        </div>


        <!-- المشتريات -->

        <div class="col-12 col-md-4">

            <div class="card">

                <div class="card-body">

                    <h6 class="text-muted">
                        إجمالي المشتريات
                        <span class="badge text-bg-light border ms-1 dashboard-currency-code">{{ $systemCurrencyCode ?? '' }}</span>
                    </h6>

                    <h4
                        id="dashboardPurchaseTotal"
                        class="mb-0">

                        —

                    </h4>

                </div>

            </div>

        </div>


        <!-- حركة المخزون -->

        <div class="col-12 col-md-4">

            <div class="card">

                <div class="card-body">

                    <h6 class="text-muted">
                        حركات المخزون
                    </h6>

                    <h4
                        id="dashboardStockMovementsCount"
                        class="mb-0">

                        —

                    </h4>

                </div>

            </div>

        </div>

    </div>