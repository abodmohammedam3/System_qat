// منطق شاشة التوزيع — دوال نقية بلا DOM (قابلة للاختبار عبر node --test)

const num = (v) => { const n = parseFloat(v); return isNaN(n) ? 0 : n; };

// نص خيار النوع: الاسم + رمز النوع
export function typeLabel(type) {
    if (!type) return '';
    const name = type.name || '';
    const code = type.code !== undefined && type.code !== null ? String(type.code).trim() : '';
    return code ? `${name} (${code})` : name;
}

// الصف التالي لعميل مختلف عن صاحب الصف المحدد
export function nextOtherCustomerRow(rows, rowId) {
    const list = Array.isArray(rows) ? rows : [];
    const idx = list.findIndex(r => r.rowId === rowId);
    if (idx === -1) return null;
    const sourceCustomer = String(list[idx].customerId);
    for (let i = idx + 1; i < list.length; i++) {
        if (String(list[i].customerId) !== sourceCustomer) return list[i];
    }
    return null;
}

// نسخ إعدادات الصف (النوع/الوحدة/الوزن/السعر) إلى صف عميل آخر دون المساس بكميته
export function copyRowSettings(source, target) {
    return {
        ...target,
        typeId: source.typeId,
        unitId: source.unitId,
        unitWeightGrams: source.unitWeightGrams,
        price: source.price,
        priceManuallyEdited: source.priceManuallyEdited,
        invalidConversion: false,
        _costWarned: false,
    };
}

// هل يحمل الصف كمية موزعة فعلية؟ (الصفوف بلا كمية تُهمل)
export function hasAllocationData(row) {
    return !!row && num(row.quantity) > 0;
}

// نتيجة تأكيد اختيار العملاء في النافذة المنبثقة:
// يبقى ترتيب المختارين السابقين، يُضاف الجديد في الآخر، ويُحذف غير المحدد
export function participantsAfterPicker(participants, selectedCustomers) {
    const list = Array.isArray(participants) ? participants : [];
    const selected = Array.isArray(selectedCustomers) ? selectedCustomers : [];
    const selectedIds = new Set(selected.map(c => String(c.id)));
    const existingIds = new Set(list.map(c => String(c.id)));

    const kept = list.filter(c => selectedIds.has(String(c.id)));
    const added = selected.filter(c => !existingIds.has(String(c.id)));
    const removedIds = list.filter(c => !selectedIds.has(String(c.id))).map(c => c.id);
    const addedIds = added.map(c => c.id);

    return { participants: [...kept, ...added], addedIds, removedIds };
}

// العملاء المشاركون الذين ليس لهم صف بعد في الصنف الهدف
export function carryTargetIds(participants, targetRows) {
    const rows = Array.isArray(targetRows) ? targetRows : [];
    const present = new Set(rows.map(r => String(r.customerId)));
    return (participants || []).map(c => c.id).filter(id => !present.has(String(id)));
}
