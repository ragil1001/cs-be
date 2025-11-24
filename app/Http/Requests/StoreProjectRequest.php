<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreProjectRequest extends FormRequest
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
            'shifts' => 'required|array|min:1',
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
            'shifts.required' => 'Minimal satu shift harus diisi',
            'shifts.min' => 'Minimal satu shift harus diisi',
            'shifts.*.shift_code.required' => 'Kode shift wajib diisi',
            'shifts.*.shift_code.max' => 'Kode shift maksimal 20 karakter',
            'shifts.*.start_time.required' => 'Jam mulai shift wajib diisi',
            'shifts.*.end_time.required' => 'Jam selesai shift wajib diisi',
            'shifts.*.start_time.date_format' => 'Format jam mulai harus HH:mm',
            'shifts.*.end_time.date_format' => 'Format jam selesai harus HH:mm',
        ];
    }
}
