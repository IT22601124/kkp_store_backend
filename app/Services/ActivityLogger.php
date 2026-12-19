<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ActivityLogger
{
    private static bool $writing = false;

    private const IGNORED_MODELS = [
        ActivityLog::class,
        \Laravel\Sanctum\PersonalAccessToken::class,
        \App\Models\NotificationDelivery::class,
        \App\Models\RepNotification::class,
        \App\Models\ShopGpsLocation::class,
        \App\Models\SaleItem::class,
        \App\Models\GrnItem::class,
        \App\Models\StockTransferItem::class,
        \App\Models\StockRequestItem::class,
        \App\Models\AcceptedRequestItem::class,
        \App\Models\DailySettlementItem::class,
        \App\Models\RepAdvanceRecovery::class,
        \App\Models\StockMovement::class,
    ];

    private const REDACTED_KEYS = [
        'password',
        'remember_token',
        'fcm_token',
        'request_key',
        'token',
        'created_at',
        'updated_at',
    ];

    private const MODULE_MAP = [
        'User' => 'STAFF',
        'DsrProfile' => 'STAFF',
        'Branch' => 'BRANCH',
        'Route' => 'ROUTE',
        'Category' => 'ITEM',
        'Item' => 'ITEM',
        'GoodsReceivedNote' => 'GRN',
        'Stock' => 'STOCK',
        'StockTransfer' => 'STOCK',
        'BranchStockTransfer' => 'STOCK',
        'StockRequest' => 'STOCK',
        'RepStock' => 'STOCK',
        'StockAdjustment' => 'STOCK',
        'Sale' => 'SALE',
        'SalePayment' => 'BANK',
        'DsrBankDeposit' => 'BANK',
        'BankAccount' => 'BANK',
        'BankFundTransfer' => 'BANK',
        'DailySettlement' => 'SETTLEMENT',
        'DsrTrip' => 'SETTLEMENT',
        'Shop' => 'SHOP',
        'ShopCreditLimitRequest' => 'SHOP',
        'Expense' => 'EXPENSE',
        'SalaryPayroll' => 'PAYROLL',
        'RepAdvance' => 'PAYROLL',
        'MonthlyTarget' => 'TARGET',
        'NotificationBroadcast' => 'NOTIFICATION',
    ];

    public static function handleModelEvent(string $event, Model $model): void
    {
        if (self::$writing) {
            return;
        }

        foreach (self::IGNORED_MODELS as $ignored) {
            if ($model instanceof $ignored) {
                return;
            }
        }

        if ($event === 'updated') {
            $changed = array_diff_key($model->getChanges(), array_flip(self::REDACTED_KEYS));
            if ($changed === []) {
                return;
            }
        }

        $action = self::resolveAction($event, $model);
        $subjectType = class_basename($model);
        $module = self::MODULE_MAP[$subjectType] ?? 'SYSTEM';
        $subjectId = is_numeric($model->getKey()) ? (int) $model->getKey() : null;
        $subjectLabel = self::resolveSubjectLabel($model, $subjectType, $subjectId);
        $changes = self::buildChanges($event, $model);
        $branchId = self::resolveBranchId($model);

        $actor = self::resolveActor($model);
        $actorName = $actor?->name;
        $actorRole = $actor?->role;

        $description = self::buildDescription($actorName, $actorRole, $action, $subjectType, $subjectLabel, $changes);

        self::record([
            'actor_id' => $actor?->id,
            'actor_name' => $actorName,
            'actor_role' => $actorRole,
            'branch_id' => $branchId,
            'module' => $module,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'subject_label' => $subjectLabel,
            'description' => $description,
            'changes' => $changes,
        ]);
    }

    public static function logAuth(User $actor, string $action, string $description, ?Request $request = null): void
    {
        $branchId = $actor->branch_id
            ?? ($actor->relationLoaded('dsrProfile') ? $actor->dsrProfile?->branch_id : null)
            ?? (method_exists($actor, 'assignedBranchIds') ? ($actor->assignedBranchIds()[0] ?? null) : null);

        self::record([
            'actor_id' => $actor->id,
            'actor_name' => $actor->name,
            'actor_role' => $actor->role,
            'branch_id' => $branchId ? (int) $branchId : null,
            'module' => 'AUTH',
            'action' => strtoupper($action),
            'subject_type' => 'User',
            'subject_id' => (int) $actor->id,
            'subject_label' => $actor->name . ($actor->phone ? " ({$actor->phone})" : ''),
            'description' => $description,
            'changes' => null,
        ], $request);
    }

    public static function record(array $attributes, ?Request $requestOverride = null): void
    {
        if (self::$writing) {
            return;
        }

        self::$writing = true;
        try {
            if (!Schema::hasTable('activity_logs')) {
                return;
            }

            $req = $requestOverride ?? (app()->bound('request') ? request() : null);
            $method = $req ? strtoupper((string) $req->method()) : (app()->runningInConsole() ? 'CLI' : null);
            $path = $req ? substr('/' . ltrim((string) $req->path(), '/'), 0, 255) : null;
            $ip = $req ? $req->ip() : null;
            $ua = $req && $req->userAgent() ? substr((string) $req->userAgent(), 0, 255) : null;

            ActivityLog::create([
                'actor_id' => $attributes['actor_id'] ?? null,
                'actor_name' => $attributes['actor_name'] ?? null,
                'actor_role' => $attributes['actor_role'] ?? null,
                'branch_id' => $attributes['branch_id'] ?? null,
                'module' => substr((string) ($attributes['module'] ?? 'SYSTEM'), 0, 60),
                'action' => substr((string) ($attributes['action'] ?? 'UPDATED'), 0, 60),
                'subject_type' => isset($attributes['subject_type']) ? substr((string) $attributes['subject_type'], 0, 120) : null,
                'subject_id' => $attributes['subject_id'] ?? null,
                'subject_label' => isset($attributes['subject_label']) ? substr((string) $attributes['subject_label'], 0, 255) : null,
                'description' => substr((string) ($attributes['description'] ?? 'System activity recorded'), 0, 500),
                'changes' => $attributes['changes'] ?? null,
                'method' => $method ? substr($method, 0, 10) : null,
                'path' => $path,
                'ip_address' => $ip ? substr((string) $ip, 0, 45) : null,
                'user_agent' => $ua,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('ActivityLogger failed silently: ' . $e->getMessage());
        } finally {
            self::$writing = false;
        }
    }

    private static function resolveActor(Model $model): ?User
    {
        $user = Auth::user() ?? Auth::guard('sanctum')->user();
        if ($user instanceof User) {
            return $user;
        }
        if ($model instanceof User && app()->runningInConsole() === false) {
            return $model;
        }
        return null;
    }

    private static function resolveAction(string $event, Model $model): string
    {
        if ($event === 'created') {
            return 'CREATED';
        }
        if ($event === 'deleted') {
            return 'DELETED';
        }

        if ($model->wasChanged('payment_status')) {
            $next = strtoupper((string) $model->getAttribute('payment_status'));
            if (in_array($next, ['APPROVED', 'DISBURSED'], true)) {
                return $next;
            }
        }

        if ($model->wasChanged('status')) {
            $next = strtoupper((string) $model->getAttribute('status'));
            if (in_array($next, ['APPROVED', 'REJECTED', 'VERIFIED', 'CANCELLED', 'COMPLETED'], true)) {
                return $next;
            }
        }

        return 'UPDATED';
    }

    private static function resolveBranchId(Model $model): ?int
    {
        foreach (['payment_branch_id', 'branch_id', 'from_branch_id', 'to_branch_id'] as $col) {
            $val = $model->getAttribute($col);
            if ($val !== null && $val !== '' && is_numeric($val)) {
                return (int) $val;
            }
        }

        if ($model instanceof \App\Models\Branch && is_numeric($model->getKey())) {
            return (int) $model->getKey();
        }

        $actor = Auth::user() ?? Auth::guard('sanctum')->user();
        if ($actor instanceof User) {
            if ($actor->branch_id) {
                return (int) $actor->branch_id;
            }
            if ($actor->relationLoaded('dsrProfile') && $actor->dsrProfile?->branch_id) {
                return (int) $actor->dsrProfile->branch_id;
            }
        }

        return null;
    }

    private static function resolveSubjectLabel(Model $model, string $type, ?int $id): string
    {
        foreach ([
            'settlement_code',
            'grn_number',
            'sale_code',
            'expense_code',
            'transfer_code',
            'request_code',
            'adjustment_code',
            'shop_name',
            'item_name',
            'route_name',
            'bank_name',
            'title',
            'name',
            'code',
            'slip_reference',
            'pay_period',
        ] as $field) {
            $val = $model->getAttribute($field);
            if (is_string($val) && trim($val) !== '') {
                return trim($val);
            }
        }

        return $id !== null ? "{$type} #{$id}" : $type;
    }

    private static function sanitizeValue(mixed $val): mixed
    {
        if (is_string($val)) {
            if (strlen($val) > 280) {
                return substr($val, 0, 280) . '…';
            }
            return $val;
        }
        if (is_array($val)) {
            $out = [];
            foreach ($val as $k => $v) {
                if (in_array((string) $k, self::REDACTED_KEYS, true)) {
                    continue;
                }
                $out[$k] = self::sanitizeValue($v);
            }
            return $out;
        }
        return $val;
    }

    private static function sanitizeArray(array $data): array
    {
        $cleaned = [];
        foreach ($data as $key => $val) {
            if (in_array((string) $key, self::REDACTED_KEYS, true)) {
                continue;
            }
            $cleaned[$key] = self::sanitizeValue($val);
        }
        return $cleaned;
    }

    private static function buildChanges(string $event, Model $model): ?array
    {
        if ($event === 'updated') {
            $after = self::sanitizeArray($model->getChanges());
            if ($after === []) {
                return null;
            }
            $before = [];
            foreach (array_keys($after) as $field) {
                $before[$field] = self::sanitizeValue($model->getOriginal($field));
            }
            return ['before' => $before, 'after' => $after];
        }

        if ($event === 'created' || $event === 'deleted') {
            $attrs = self::sanitizeArray($model->getAttributes());
            return $attrs !== [] ? ['attributes' => $attrs] : null;
        }

        return null;
    }

    private static function buildDescription(
        ?string $actorName,
        ?string $actorRole,
        string $action,
        string $subjectType,
        string $subjectLabel,
        ?array $changes
    ): string {
        $who = $actorName ? ($actorRole ? "{$actorName} ({$actorRole})" : $actorName) : 'System';
        $verb = match ($action) {
            'CREATED' => 'created',
            'UPDATED' => 'updated',
            'DELETED' => 'deleted',
            'APPROVED' => 'approved',
            'REJECTED' => 'rejected',
            'DISBURSED' => 'disbursed',
            'VERIFIED' => 'verified',
            'CANCELLED' => 'cancelled',
            'COMPLETED' => 'completed',
            default => strtolower($action),
        };
        $readableType = trim((string) preg_replace('/([a-z])([A-Z])/', '$1 $2', $subjectType));
        $base = "{$who} {$verb} {$readableType} ({$subjectLabel})";

        if ($subjectType === 'SalaryPayroll' && $action === 'DISBURSED' && !empty($changes['after']['payment_method'])) {
            $base .= ' via ' . $changes['after']['payment_method'];
        }

        return $base;
    }
}
