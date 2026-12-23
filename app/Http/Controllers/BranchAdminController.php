<?php

namespace App\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Models\User;
use App\Services\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            ->with(['branch:id,name,code', 'branches:id,name,code'])
            ->orderByDesc('id');

        if ($request->filled('branch_id') && is_numeric($request->query('branch_id'))) {
            $branchId = (int) $request->query('branch_id');
            $query->where(function ($sub) use ($branchId) {
                $sub->where('branch_id', $branchId)
                    ->orWhereHas('branches', fn ($branches) => $branches->where('branches.id', $branchId));
            });
        }

        return $this->successResponse($query->get(), 'Branch admins retrieved successfully');
    }

    private function normalizeBranchInputs(Request $request): void
    {
        $merge = [];
        if (!$request->has('branch_id') && $request->has('branchId')) {
            $merge['branch_id'] = $request->input('branchId');
        }
        if (!$request->has('branch_ids') && $request->has('branchIds')) {
            $merge['branch_ids'] = $request->input('branchIds');
        }
        if ($merge !== []) {
            $request->merge($merge);
        }
    }

    /** @return list<int> */
    private function extractBranchIds(array $validated): array
    {
        $raw = $validated['branch_ids'] ?? (isset($validated['branch_id']) ? [$validated['branch_id']] : []);

        return array_values(array_unique(array_filter(
            array_map('intval', $raw),
            fn (int $id): bool => $id > 0
        )));
    }

    /** @return list<string>|null */
    private function normalizePermissions(?array $permissions): ?array
    {
        if ($permissions === null) {
            return null;
        }

        $allowed = User::allPermissionKeys();
        return array_values(array_unique(array_filter(
            array_map('strval', $permissions),
            fn (string $section): bool => in_array($section, $allowed, true)
        )));
    }

    public function store(Request $request)
    {
        BranchScope::requireGlobalAdmin($request->user());
        $this->normalizeBranchInputs($request);

        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'phone' => 'required|string|max:50|unique:users,phone',
                'email' => 'nullable|email|max:255|unique:users,email',
                'branch_id' => 'required_without:branch_ids|integer|exists:branches,id',
                'branch_ids' => 'required_without:branch_id|array|min:1',
                'branch_ids.*' => 'integer|exists:branches,id',
                'permissions' => 'nullable|array',
                'permissions.*' => ['string', Rule::in(User::allPermissionKeys())],
                'password' => 'required|string|min:6',
                'status' => 'nullable|in:ACTIVE,INACTIVE',
            ]);

            $branchIds = $this->extractBranchIds($validated);
            $hasPermissions = array_key_exists('permissions', $validated);
            $permissions = $hasPermissions ? $this->normalizePermissions($validated['permissions']) : null;

            $email = isset($validated['email']) && trim((string) $validated['email']) !== ''
                ? trim((string) $validated['email'])
                : ('branchadmin.' . preg_replace('/[^0-9a-z]/i', '', $validated['phone']) . '@sundaram.lk');

            if (User::where('email', $email)->exists()) {
                $email = 'branchadmin.' . preg_replace('/[^0-9a-z]/i', '', $validated['phone']) . '.' . bin2hex(random_bytes(2)) . '@sundaram.lk';
            }

            $admin = DB::transaction(function () use ($validated, $email, $branchIds, $permissions): User {
                $admin = User::create([
                    'name' => trim($validated['name']),
                    'phone' => trim($validated['phone']),
                    'email' => $email,
                    'password' => Hash::make($validated['password']),
                    'role' => 'BRANCH_ADMIN',
                    'branch_id' => $branchIds[0],
                    'permissions' => $permissions,
                    'status' => $validated['status'] ?? 'ACTIVE',
                ]);
                $admin->syncBranches($branchIds);

                return $admin;
            });

            return $this->successResponse(
                $admin->fresh()->load(['branch:id,name,code', 'branches:id,name,code']),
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

        $this->normalizeBranchInputs($request);

        try {
            $validated = $request->validate([
                'name' => 'sometimes|required|string|max:255',
                'phone' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('users', 'phone')->ignore($admin->id)],
                'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($admin->id)],
                'branch_id' => 'sometimes|required|integer|exists:branches,id',
                'branch_ids' => 'sometimes|required|array|min:1',
                'branch_ids.*' => 'integer|exists:branches,id',
                'permissions' => 'nullable|array',
                'permissions.*' => ['string', Rule::in(User::allPermissionKeys())],
                'password' => 'nullable|string|min:6',
                'status' => 'sometimes|in:ACTIVE,INACTIVE',
            ]);

            $updates = array_intersect_key($validated, array_flip(['name', 'phone', 'status']));
            if (array_key_exists('permissions', $validated)) {
                $updates['permissions'] = $this->normalizePermissions($validated['permissions']);
            }
            if (array_key_exists('email', $validated) && trim((string) $validated['email']) !== '') {
                $updates['email'] = trim((string) $validated['email']);
            }
            if ($request->filled('password')) {
                $updates['password'] = Hash::make($request->input('password'));
            }

            $branchIds = (isset($validated['branch_ids']) || isset($validated['branch_id']))
                ? $this->extractBranchIds($validated)
                : null;

            DB::transaction(function () use ($admin, $updates, $branchIds): void {
                if ($updates !== []) {
                    $admin->update($updates);
                }
                if ($branchIds !== null) {
                    $admin->syncBranches($branchIds);
                }
            });

            return $this->successResponse(
                $admin->fresh()->load(['branch:id,name,code', 'branches:id,name,code']),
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
