<?php

namespace App\Services;

use App\Models\User;

class BranchScope
{
    /** Return the assigned branch ID for BRANCH_ADMIN users, or null for unrestricted roles. */
    public static function branchId(?User $user): ?int
    {
        if (!$user || !$user->isBranchAdmin()) {
            return null;
        }

        return (int) $user->branch_id;
    }

    /** Abort with 403 unless the user is a central AGENT or SYSTEM_ADMIN. */
    public static function requireGlobalAdmin(?User $user, string $message = 'Only central agent accounts can perform this action.'): void
    {
        abort_unless($user && $user->isGlobalAdmin(), 403, $message);
    }

    /** Abort with 403 when a BRANCH_ADMIN targets a different branch. */
    public static function ensureBranch(?User $user, mixed $branchId, string $message = 'You can only access records for your assigned branch.'): void
    {
        $scoped = self::branchId($user);
        if ($scoped !== null && (int) $branchId !== $scoped) {
            abort(403, $message);
        }
    }

    /** Ensure a target rep belongs to the BRANCH_ADMIN's assigned branch. */
    public static function ensureRep(?User $user, int $repId): User
    {
        $rep = User::with('dsrProfile')->findOrFail($repId);
        $scoped = self::branchId($user);
        if ($scoped !== null && (int) $rep->dsrProfile?->branch_id !== $scoped) {
            abort(403, 'You can only access representatives in your assigned branch.');
        }

        return $rep;
    }
}
