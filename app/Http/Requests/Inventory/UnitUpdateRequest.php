<?php

namespace App\Http\Requests\Inventory;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * طلب تحديث وحدة قياس.
 */
class UnitUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        // شبكة أمان فقط — الصلاحيات المخططة (config/permissions.php) تُفعّل لاحقاً
        return true;
    }

    public function rules(): array
    {
        // route('unit') هنا نص خام (لا Implicit Binding لأن الـ Controller يستقبل $id)
        $unitId = (int) $this->route('unit');

        return [
            'UnitName' => [
                'required',
                'string',
                'max:255',
                Rule::unique('units', 'UnitName')->ignore($unitId, 'UnitID'),
            ],
            'conversion_factor' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            // نوع الوحدة إلزامي عند التحديث أيضاً — النافذة ترسله دائماً
            'unit_type' => ['required', 'string', 'in:' . implode(',', \App\Models\Inventory\Unit::TYPES)],
        ];
    }

    public function messages(): array
    {
        return [
            'UnitName.required' => 'اسم الوحدة مطلوب',
            'UnitName.unique'   => 'هذه الوحدة موجودة بالفعل',
            'unit_type.required' => 'نوع الوحدة مطلوب (وزن / عدّ / غير مصنفة)',
            'unit_type.in'       => 'نوع الوحدة غير صحيح — القيم المسموحة: weight / counting / unclassified',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => $validator->errors()->first('UnitName'),
                'errors'  => $validator->errors(),
            ], 422)
        );
    }
}
