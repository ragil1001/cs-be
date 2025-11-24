<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MobileAuthController extends Controller
{
    public function login(Request $request)
    {
        try {
            $validated = $request->validate([
                'username' => 'required|string',
                'password' => 'required|string',
                'device_name' => 'nullable|string',
                'device_id' => 'nullable|string',
                'fcm_token' => 'nullable|string'
            ]);

            $employee = Employee::where('username', $validated['username'])
                ->whereNull('deleted_at')
                ->first();

            if (!$employee) {
                return response()->json([
                    'success' => false,
                    'message' => 'Username tidak ditemukan',
                    'error_code' => 'USER_NOT_FOUND'
                ], 404);
            }

            if ($employee->status !== 'aktif') {
                return response()->json([
                    'success' => false,
                    'message' => 'Akun Anda tidak aktif. Silakan hubungi admin.',
                    'error_code' => 'USER_INACTIVE'
                ], 403);
            }

            if (!Hash::check($validated['password'], $employee->password)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Password salah',
                    'error_code' => 'INVALID_PASSWORD'
                ], 401);
            }

            $currentProject = $employee->employeeProjects()
                ->with('project:id,name,status')
                ->where('status', 'aktif')
                ->first();

            if (!$currentProject || !$currentProject->project) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda belum ditugaskan ke project manapun. Silakan hubungi admin.',
                    'error_code' => 'NO_PROJECT_ASSIGNED'
                ], 403);
            }

            if ($currentProject->project->status !== 'aktif') {
                return response()->json([
                    'success' => false,
                    'message' => 'Project Anda sudah tidak aktif. Silakan hubungi admin.',
                    'error_code' => 'PROJECT_INACTIVE'
                ], 403);
            }

            $deviceName = $validated['device_name'] ?? 'mobile-device';

            $employee->tokens()->where('name', 'LIKE', 'mobile-%')->delete();

            $token = $employee->createToken(
                'mobile-' . $deviceName,
                ['mobile:access'],
                null
            );

            if (!empty($validated['fcm_token'])) {
                $employee->update(['fcm_token' => $validated['fcm_token']]);
            }

            DB::table('sys.mobile_sessions')->updateOrInsert(
                [
                    'employee_id' => $employee->id,
                    'device_id' => $validated['device_id'] ?? null
                ],
                [
                    'device_name' => $deviceName,
                    'fcm_token' => $validated['fcm_token'] ?? null,
                    'last_login_at' => now(),
                    'updated_at' => now()
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Login berhasil',
                'data' => [
                    'user' => [
                        'id' => $employee->id,
                        'nik' => $employee->nik,
                        'name' => $employee->name,
                        'phone' => $employee->phone,
                        'gender' => $employee->gender,
                        'birth_place' => $employee->birth_place,
                        'birth_date' => $employee->birth_date->format('Y-m-d'),
                        'join_date' => $employee->join_date->format('Y-m-d'),
                        'status' => $employee->status
                    ],
                    'project' => [
                        'id' => $currentProject->project->id,
                        'name' => $currentProject->project->name,
                        'assigned_at' => $currentProject->assigned_at->toISOString()
                    ],
                    'token' => $token->plainTextToken,
                    'token_type' => 'Bearer'
                ]
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Data yang dikirim tidak valid',
                'error_code' => 'VALIDATION_ERROR',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan pada server. Silakan coba lagi.',
                'error_code' => 'SERVER_ERROR',
                'debug' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    public function logout(Request $request)
    {
        try {
            $employee = $request->user();

            if ($employee) {
                $employee->currentAccessToken()->delete();

                DB::table('sys.mobile_sessions')
                    ->where('employee_id', $employee->id)
                    ->update([
                        'last_logout_at' => now(),
                        'updated_at' => now()
                    ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Logout berhasil'
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat logout',
                'error_code' => 'LOGOUT_ERROR',
                'debug' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    public function me(Request $request)
    {
        try {
            $employee = $request->user();

            if (!$employee) {
                return response()->json([
                    'success' => false,
                    'message' => 'Token tidak valid',
                    'error_code' => 'INVALID_TOKEN'
                ], 401);
            }

            if ($employee->status !== 'aktif') {
                return response()->json([
                    'success' => false,
                    'message' => 'Akun Anda sudah tidak aktif',
                    'error_code' => 'USER_INACTIVE'
                ], 403);
            }

            $currentProject = $employee->employeeProjects()
                ->with('project:id,name,status')
                ->where('status', 'aktif')
                ->first();

            return response()->json([
                'success' => true,
                'data' => [
                    'user' => [
                        'id' => $employee->id,
                        'nik' => $employee->nik,
                        'name' => $employee->name,
                        'phone' => $employee->phone,
                        'gender' => $employee->gender,
                        'birth_place' => $employee->birth_place,
                        'birth_date' => $employee->birth_date->format('Y-m-d'),
                        'join_date' => $employee->join_date->format('Y-m-d'),
                        'status' => $employee->status
                    ],
                    'project' => $currentProject ? [
                        'id' => $currentProject->project->id,
                        'name' => $currentProject->project->name,
                        'status' => $currentProject->project->status,
                        'assigned_at' => $currentProject->assigned_at->toISOString()
                    ] : null
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan pada server',
                'error_code' => 'SERVER_ERROR',
                'debug' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    public function changePassword(Request $request)
    {
        try {
            $validated = $request->validate([
                'current_password' => 'required|string',
                'new_password' => 'required|string|min:8|confirmed'
            ]);

            $employee = $request->user();

            if (!$employee) {
                return response()->json([
                    'success' => false,
                    'message' => 'Token tidak valid',
                    'error_code' => 'INVALID_TOKEN'
                ], 401);
            }

            if (!Hash::check($validated['current_password'], $employee->password)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Password lama salah',
                    'error_code' => 'INVALID_CURRENT_PASSWORD'
                ], 401);
            }

            $employee->update([
                'password' => Hash::make($validated['new_password'])
            ]);

            $employee->tokens()->delete();

            return response()->json([
                'success' => true,
                'message' => 'Password berhasil diubah. Silakan login kembali.'
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Data yang dikirim tidak valid',
                'error_code' => 'VALIDATION_ERROR',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan pada server',
                'error_code' => 'SERVER_ERROR',
                'debug' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    public function updateFcmToken(Request $request)
    {
        try {
            $validated = $request->validate([
                'fcm_token' => 'required|string'
            ]);

            $employee = $request->user();

            if (!$employee) {
                return response()->json([
                    'success' => false,
                    'message' => 'Token tidak valid',
                    'error_code' => 'INVALID_TOKEN'
                ], 401);
            }

            $employee->update(['fcm_token' => $validated['fcm_token']]);

            DB::table('sys.mobile_sessions')
                ->where('employee_id', $employee->id)
                ->update([
                    'fcm_token' => $validated['fcm_token'],
                    'updated_at' => now()
                ]);

            return response()->json([
                'success' => true,
                'message' => 'FCM token berhasil diperbarui'
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Data yang dikirim tidak valid',
                'error_code' => 'VALIDATION_ERROR',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan pada server',
                'error_code' => 'SERVER_ERROR',
                'debug' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    public function checkStatus(Request $request)
    {
        try {
            $employee = $request->user();

            if (!$employee) {
                return response()->json([
                    'success' => false,
                    'message' => 'Token tidak valid',
                    'error_code' => 'INVALID_TOKEN',
                    'should_logout' => true
                ], 401);
            }

            if ($employee->status !== 'aktif') {
                $employee->tokens()->delete();

                return response()->json([
                    'success' => false,
                    'message' => 'Akun Anda sudah tidak aktif',
                    'error_code' => 'USER_INACTIVE',
                    'should_logout' => true
                ], 403);
            }

            $currentProject = $employee->employeeProjects()
                ->with('project:id,name,status')
                ->where('status', 'aktif')
                ->first();

            if (!$currentProject) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda belum ditugaskan ke project',
                    'error_code' => 'NO_PROJECT_ASSIGNED',
                    'should_logout' => false
                ], 403);
            }

            if ($currentProject->project->status !== 'aktif') {
                return response()->json([
                    'success' => false,
                    'message' => 'Project Anda sudah tidak aktif',
                    'error_code' => 'PROJECT_INACTIVE',
                    'should_logout' => false
                ], 403);
            }

            return response()->json([
                'success' => true,
                'message' => 'Status aktif',
                'data' => [
                    'user_status' => $employee->status,
                    'project_status' => $currentProject->project->status,
                    'is_active' => true
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan pada server',
                'error_code' => 'SERVER_ERROR',
                'debug' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }
}
