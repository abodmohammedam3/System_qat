<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="jeTable">
            <thead class="table-light">
                <tr>
                    <th width="50" class="text-center">#</th>
                    <th width="105" class="text-center">رقم القيد</th>
                    <th width="115" class="text-center">التاريخ</th>
                    <th width="140">نوع المستند</th>
                    <th width="130">رقم المستند</th>
                    <th>البيان</th>
                    <th width="130" class="text-end">مدين</th>
                    <th width="130" class="text-end">دائن</th>
                    <th width="80" class="text-center">تفاصيل</th>
                </tr>
            </thead>
            <tbody id="jeTableBody">
                <tr id="jeNoDataRow">
                    <td colspan="9" class="text-center text-muted py-4">
                        لا توجد قيود
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    {{-- الترقيم --}}
    <div id="jePagination" class="p-3 border-top"></div>
</div>

{{-- ═══════════════════════════════════════════════════════ --}}
{{--  قالب صف الجدول                                        --}}
{{-- ═══════════════════════════════════════════════════════ --}}
<template id="jeRowTemplate">
    <tr>
        <td class="je-row-index text-center"></td>
        <td class="je-row-no fw-bold text-primary text-center"></td>
        <td class="je-row-date text-center"></td>
        <td class="je-row-doc-type"></td>
        <td class="je-row-doc-number"></td>
        <td class="je-row-desc"></td>
        <td class="je-row-debit text-end" dir="ltr"></td>
        <td class="je-row-credit text-end" dir="ltr"></td>
        <td class="text-center">
            <button type="button"
                    class="btn btn-sm btn-outline-primary je-btn-show"
                    title="عرض التفاصيل"
                    aria-label="عرض تفاصيل القيد">
                <i class="bi bi-eye"></i>
            </button>
        </td>
    </tr>
</template>

{{-- ═══════════════════════════════════════════════════════ --}}
{{--  قوالب الترقيم                                        --}}
{{-- ═══════════════════════════════════════════════════════ --}}

<template id="jePaginationInfoTemplate">
    <small class="text-muted pg-info"></small>
</template>

<template id="jePaginationListTemplate">
    <nav aria-label="ترقيم القيود اليومية">
        <ul class="pagination pagination-sm mb-0 pg-list"></ul>
    </nav>
</template>

<template id="jePaginationItemTemplate">
    <li class="page-item pg-item">
        <a class="page-link pg-btn" href="#">
            <i class="pg-icon"></i>
        </a>
    </li>
</template>
