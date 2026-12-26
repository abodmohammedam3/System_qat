import test from 'node:test';
import assert from 'node:assert/strict';

import {
    typeLabel,
    nextOtherCustomerRow,
    copyRowSettings,
    hasAllocationData,
    participantsAfterPicker,
    carryTargetIds,
} from '../../resources/js/pages/purchase-distribution-logic.js';

test('typeLabel يعرض اسم النوع مع رمزه', () => {
    assert.equal(typeLabel({ id: 1, name: 'عود احمر', code: '5ا' }), 'عود احمر (5ا)');
    assert.equal(typeLabel({ id: 2, name: 'نوع بلا رمز', code: '' }), 'نوع بلا رمز');
    assert.equal(typeLabel({ id: 3, name: 'نوع', code: null }), 'نوع');
});

test('نسخ الإعدادات ينتقل للصف التالي لعميل آخر فقط ولا ينشئ صفًا جديدًا', () => {
    const rows = [
        { rowId: 'r1', customerId: 10, typeId: 5, unitId: 2, unitWeightGrams: 3, price: 100, priceManuallyEdited: true, quantity: 7, quantityBase: 7 },
        { rowId: 'r2', customerId: 10, typeId: null, unitId: 2, unitWeightGrams: '', price: 100, priceManuallyEdited: false, quantity: '', quantityBase: 0 },
        { rowId: 'r3', customerId: 11, typeId: null, unitId: 2, unitWeightGrams: '', price: 100, priceManuallyEdited: false, quantity: '', quantityBase: 0 },
    ];
    const target = nextOtherCustomerRow(rows, 'r1');
    assert.equal(target.rowId, 'r3');
    assert.equal(target.customerId, 11);

    const copied = copyRowSettings(rows[0], target);
    assert.equal(copied.rowId, 'r3');
    assert.equal(copied.customerId, 11);
    assert.equal(copied.typeId, 5);
    assert.equal(copied.unitWeightGrams, 3);
    assert.equal(copied.price, 100);
    assert.equal(copied.quantity, '');
    assert.equal(rows.length, 3);
});

test('لا يوجد صف لعميل آخر بعد الصف الأخير', () => {
    const rows = [
        { rowId: 'r1', customerId: 10 },
        { rowId: 'r2', customerId: 10 },
    ];
    assert.equal(nextOtherCustomerRow(rows, 'r1'), null);
    assert.equal(nextOtherCustomerRow(rows, 'r2'), null);
    assert.equal(nextOtherCustomerRow(rows, 'missing'), null);
});

test('الصفوف بلا كمية تُعتبر بلا بيانات وتُهمل', () => {
    assert.equal(hasAllocationData({ quantity: 0 }), false);
    assert.equal(hasAllocationData({ quantity: '' }), false);
    assert.equal(hasAllocationData({ quantity: null }), false);
    assert.equal(hasAllocationData({ quantity: 2.5 }), true);
});

test('تأكيد الاختيار يضيف الجديد ويحذف غير المحدد ويحافظ على ترتيب القديم', () => {
    const participants = [
        { id: 1, name: 'عميل 1' },
        { id: 2, name: 'عميل 2' },
    ];
    const result = participantsAfterPicker(participants, [
        { id: 2, name: 'عميل 2' },
        { id: 3, name: 'عميل 3' },
    ]);
    assert.deepEqual(result.participants.map(c => c.id), [2, 3]);
    assert.deepEqual(result.addedIds, [3]);
    assert.deepEqual(result.removedIds, [1]);
});

test('إلغاء تحديد الكل يحذف كل المشاركين', () => {
    const participants = [{ id: 1 }, { id: 2 }];
    const result = participantsAfterPicker(participants, []);
    assert.deepEqual(result.participants, []);
    assert.deepEqual(result.removedIds, [1, 2]);
    assert.deepEqual(result.addedIds, []);
});

test('المشاركون بلا صف في الصنف الهدف هم فقط من يُنقل إليهم', () => {
    const participants = [{ id: 1 }, { id: 2 }, { id: 3 }];
    const targetRows = [{ customerId: 1, rowId: 'a' }, { customerId: 3, rowId: 'b' }];
    assert.deepEqual(carryTargetIds(participants, targetRows), [2]);
    assert.deepEqual(carryTargetIds(participants, []), [1, 2, 3]);
});
