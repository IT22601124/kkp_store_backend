<?php

namespace App\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Models\User;
use App\Services\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class BranchAdminController extends Controller
{
    use ApiResponse;

    public function index(Request $request)
    {
        BranchScope::requireGlobalAdmin($request->user());

        $query = User::where('role', 'BRANCH_ADMIN')
            ->with('branch:id,name,code')
            ->orderByDesc('id');

        if ($request->filled('branch_id') && is_numeric($request->query('branch_id'))) {
            $query->where('branch_id', (int) $request->query('branch_id'));
        }

        return $this->successResponse($query->get(), 'Branch admins retrieved successfully');
    }

    public function store(Request $request)
    {
        BranchScope::requireGlobalAdmin($request->user());

        if (!$request->has('branch_id') && $request->has('branchId')) {
            $request->merge(['branch_id' => $request->input('branchId')]);
        }

        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'phone' => 'required|string|max:50|unique:users,phone',
                'email' => 'nullable|email|max:255|unique:users,email',
                'branch_id' => 'required|integer|exists:branches,id',
                'password' => 'required|string|min:6',
                'status' => 'nullable|in:ACTIVE,INACTIVE',
            ]);

            $email = isset($validated['email']) && trim((string) $validated['email']) !== ''
                ? trim((string) $validated['email'])
                : ('branchadmin.' . preg_replace('/[^0-9a-z]/i', '', $validated['phone']) . '@sundaram.lk');

            if (User::where('email', $email)->exists()) {
                $email = 'branchadmin.' . preg_replace('/[^0-9a-z]/i', '', $validated['phone']) . '.' . bin2hex(random_bytes(2)) . '@sundaram.lk';
            }

            $admin = User::create([
                'name' => trim($validated['name']),
                'phone' => trim($validated['phone']),
                'email' => $email,
                'password' => Hash::make($validated['password']),
                'role' => 'BRANCH_ADMIN',
                'branch_id' => (int) $validated['branch_id'],
                'status' => $validated['status'] ?? 'ACTIVE',
            ]);

            return $this->successResponse(
                $admin->load('branch:id,name,code'),
                'Branch admin created successfully',
                201
            );
        } catch (ValidationException $ve) {
            return $this->errorResponse('Validation failed', 422, $ve->errors());
        } catch (Throwable $th) {
            return $this->errorResponse('Failed to create branch admin', 500, $th->getMessage());
        }
    }

    public function update(Request $request, int $id)
    {
        BranchScope::requireGlobalAdmin($request->user());

        $admin = User::where('role', 'BRANCH_ADMIN')->find($id);
        if (!$admin) {
            return $this->errorResponse('Branch admin not found', 404);
        }

        if (!$request->has('branch_id') && $request->has('branchId')) {
            $request->merge(['branch_id' => $request->input('branchId')]);
        }

        try {
            $validated = $request->validate([
                'name' => 'sometimes|required|string|max:255',
                'phone' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('users', 'phone')->ignore($admin->id)],
                'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($admin->id)],
                'branch_id' => 'sometimes|required|integer|exists:branches,id',
                'password' => 'nullable|string|min:6',
                'status' => 'sometimes|in:ACTIVE,INACTIVE',
            ]);

            $updates = array_intersect_key($validated, array_flip(['name', 'phone', 'branch_id', 'status']));
            if (array_key_exists('email', $validated) && trim((string) $validated['email']) !== '') {
                $updates['email'] = trim((string) $validated['email']);
            }
            if ($request->filled('password')) {
                $updates['password'] = Hash::make($request->input('password'));
            }

            $admin->update($updates);

            return $this->successResponse(
                $admin->fresh()->load('branch:id,name,code'),
                'Branch admin updated successfully'
            );
        } catch (ValidationException $ve) {
            return $this->errorResponse('Validation failed', 422, $ve->errors());
        } catch (Throwable $th) {
            return $this->errorResponse('Failed to update branch admin', 500, $th->getMessage());
        }
    }

    public function destroy(Request $request, int $id)
    {
        BranchScope::requireGlobalAdmin($request->user());

        $admin = User::where('role', 'BRANCH_ADMIN')->find($id);
        if (!$admin) {
            return $this->errorResponse('Branch admin not found', 404);
        }

        $admin->tokens()->delete();
        $admin->delete();

        return $this->successResponse(null, 'Branch admin deleted successfully');
    }
}
