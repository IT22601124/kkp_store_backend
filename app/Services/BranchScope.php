<?php

namespace App\Services;

use App\Models\User;

class BranchScope
{
    /** Return the assigned branch IDs for BRANCH_ADMIN users, or null for unrestricted roles.
     *  @return list<int>|null
     */
    public static function branchIds(?User $user): ?array
    {
        if (!$user || !$user->isBranchAdmin()) {
            return null;
        }

        return $user->assignedBranchIds();
    }

    /** Return the primary assigned branch ID for BRANCH_ADMIN users, or null for unrestricted roles. */
    public static function branchId(?User $user): ?int
    {
        $scoped = self::branchIds($user);

        return $scoped[0] ?? null;
    }

    /** Abort with 403 unless the user is a central AGENT or SYSTEM_ADMIN. */
    public static function requireGlobalAdmin(?User $user, string $message = 'Only central agent accounts can perform this action.'): void
    {
        abort_unless($user && $user->isGlobalAdmin(), 403, $message);
    }

    /** Abort with 403 when a BRANCH_ADMIN targets an unassigned branch. */
    public static function ensureBranch(?User $user, mixed $branchId, string $message = 'You can only access records for your assigned branch.'): void
    {
        $scoped = self::branchIds($user);
        if ($scoped !== null && !in_array((int) $branchId, $scoped, true)) {
            abort(403, $message);
        }
    }

    /** Resolve effective branch IDs when an optional branch filter is supplied.
     *  @return list<int>|null null means unrestricted across all branches.
     */
    public static function filterBranchIds(?User $user, mixed $requestedBranchId = null): ?array
    {
        $scoped = self::branchIds($user);
        $requested = $requestedBranchId !== null && $requestedBranchId !== '' ? (int) $requestedBranchId : null;

        if ($requested !== null && $requested > 0) {
            self::ensureBranch($user, $requested);

            return [$requested];
        }

        return $scoped;
    }

    /** Ensure a target rep belongs to one of the BRANCH_ADMIN's assigned branches. */
    public static function ensureRep(?User $user, int $repId): User
    {
        $rep = User::with('dsrProfile')->findOrFail($repId);
        $scoped = self::branchIds($user);
        if ($scoped !== null && !in_array((int) $rep->dsrProfile?->branch_id, $scoped, true)) {
            abort(403, 'You can only access representatives in your assigned branch.');
        }

        return $rep;
    }
}
