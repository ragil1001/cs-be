<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'shifts' => 'required|array|min:1',
            'shifts.*.id' => 'nullable|integer',
            'shifts.*.shift_code' => 'required|string|max:20',
            'shifts.*.start_time' => 'required|date_format:H:i',
            'shifts.*.end_time' => 'required|date_format:H:i',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Nama project wajib diisi',
            'start_date.required' => 'Tanggal mulai wajib diisi',
            'end_date.after_or_equal' => 'Tanggal selesai harus setelah atau sama dengan tanggal mulai',
            'shifts.required' => 'Minimal satu shift harus diisi',
            'shifts.min' => 'Minimal satu shift harus diisi',
            'shifts.*.id.exists' => 'ID shift tidak valid',
            'shifts.*.shift_code.required' => 'Kode shift wajib diisi',
            'shifts.*.shift_code.max' => 'Kode shift maksimal 20 karakter',
            'shifts.*.start_time.required' => 'Jam mulai shift wajib diisi',
            'shifts.*.end_time.required' => 'Jam selesai shift wajib diisi',
            'shifts.*.start_time.date_format' => 'Format jam mulai harus HH:mm',
            'shifts.*.end_time.date_format' => 'Format jam selesai harus HH:mm',
        ];
    }
}
