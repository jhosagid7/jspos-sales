<?php

namespace App\Services;

use App\Models\Configuration;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Auth;

class WarehouseContextService
{
    /**
     * Roles that always keep global multi-branch visibility even when
     * multi_branch_warehouse_mode is enabled.
     */
    private const GLOBAL_ROLES = [
        'admin',
        'super admin',
        'superadmin',
        'administrador',
        'gerente',
    ];

    public function getConfig(?Configuration $config = null): ?Configuration
    {
        return $config ?? Configuration::first();
    }

    public function isEnabled(?Configuration $config = null): bool
    {
        $cfg = $this->getConfig($config);
        return (bool) ($cfg?->multi_branch_warehouse_mode ?? false);
    }

    public function isGlobalAdmin(?User $user = null): bool
    {
        $user = $user ?? Auth::user();
        if (!$user) {
            return false;
        }

        if (method_exists($user, 'getRoleNames')) {
            foreach ($user->getRoleNames() as $roleName) {
                if (in_array(mb_strtolower(trim((string) $roleName)), self::GLOBAL_ROLES, true)) {
                    return true;
                }
            }
        }

        if (!empty($user->profile) && in_array(mb_strtolower(trim((string) $user->profile)), self::GLOBAL_ROLES, true)) {
            return true;
        }

        return false;
    }

    /**
     * True when multi-branch mode is ON and the current user is a branch-scoped
     * non-admin user with an assigned warehouse.
     */
    public function isLockedToBranch(?User $user = null, ?Configuration $config = null): bool
    {
        if (!$this->isEnabled($config)) {
            return false;
        }

        $user = $user ?? Auth::user();
        if (!$user || empty($user->warehouse_id)) {
            return false;
        }

        return !$this->isGlobalAdmin($user);
    }

    /**
     * Returns the enforced warehouse_id if the user is locked to a branch, or null.
     */
    public function lockedWarehouseId(?User $user = null, ?Configuration $config = null): ?int
    {
        $user = $user ?? Auth::user();
        if (!$this->isLockedToBranch($user, $config)) {
            return null;
        }

        return (int) $user->warehouse_id;
    }

    /**
     * Effective default warehouse for the user:
     * - When multi-branch mode is ON and user has a warehouse_id: returns user's warehouse_id.
     * - Otherwise: preserves legacy behavior (user->warehouse_id if set? No, falls back to config->default_warehouse_id).
     */
    public function effectiveDefaultWarehouseId(?User $user = null, ?Configuration $config = null): ?int
    {
        $cfg = $this->getConfig($config);
        $user = $user ?? Auth::user();

        if ($this->isEnabled($cfg) && $user && !empty($user->warehouse_id)) {
            return (int) $user->warehouse_id;
        }

        if ($cfg && !empty($cfg->default_warehouse_id)) {
            return (int) $cfg->default_warehouse_id;
        }

        $firstId = Warehouse::where('is_active', 1)->value('id');
        return $firstId ? (int) $firstId : null;
    }

    public function canSwitchWarehouse(?User $user = null, ?Configuration $config = null): bool
    {
        $user = $user ?? Auth::user();
        if (!$user) {
            return false;
        }

        if ($this->isLockedToBranch($user, $config)) {
            return false;
        }

        return $user->can('sales.switch_warehouse');
    }

    public function canMixWarehouses(?User $user = null, ?Configuration $config = null): bool
    {
        $user = $user ?? Auth::user();
        if (!$user) {
            return false;
        }

        if ($this->isLockedToBranch($user, $config)) {
            return false;
        }

        return $user->can('sales.mix_warehouses');
    }

    /**
     * Returns all user IDs belonging to the given branch/warehouse.
     *
     * @return array<int>
     */
    public function branchUserIds(int $warehouseId): array
    {
        return User::where('warehouse_id', $warehouseId)->pluck('id')->all();
    }
}
