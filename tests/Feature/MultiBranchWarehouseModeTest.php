<?php

namespace Tests\Feature;

use App\Models\Configuration;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\WarehouseContextService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MultiBranchWarehouseModeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Ensure permissions & roles exist in test transaction
        foreach (['sales.switch_warehouse', 'sales.mix_warehouses'] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }
        Role::findOrCreate('Admin', 'web');
        Role::findOrCreate('Vendedor', 'web');
    }

    public function test_when_disabled_legacy_behavior_is_completely_preserved(): void
    {
        $whMain = Warehouse::create(['name' => 'SEDE PRINCIPAL TEST', 'is_active' => 1]);
        $wh2 = Warehouse::create(['name' => 'SEDE 2 TEST', 'is_active' => 1]);

        $config = Configuration::first() ?? Configuration::create(['business_name' => 'Test']);
        $config->update([
            'default_warehouse_id' => $whMain->id,
            'multi_branch_warehouse_mode' => false,
        ]);

        $seller = User::factory()->create(['warehouse_id' => $wh2->id]);
        $seller->assignRole('Vendedor');
        $seller->givePermissionTo(['sales.switch_warehouse', 'sales.mix_warehouses']);

        $svc = app(WarehouseContextService::class);

        $this->assertFalse($svc->isEnabled($config));
        $this->assertFalse($svc->isLockedToBranch($seller, $config));
        $this->assertNull($svc->lockedWarehouseId($seller, $config));
        $this->assertEquals($whMain->id, $svc->effectiveDefaultWarehouseId($seller, $config));
        $this->assertTrue($svc->canSwitchWarehouse($seller, $config));
        $this->assertTrue($svc->canMixWarehouses($seller, $config));
    }

    public function test_when_enabled_branch_user_is_locked_to_own_warehouse(): void
    {
        $whMain = Warehouse::create(['name' => 'SEDE 1 TEST', 'is_active' => 1]);
        $wh2 = Warehouse::create(['name' => 'SEDE 2 TEST', 'is_active' => 1]);

        $config = Configuration::first() ?? Configuration::create(['business_name' => 'Test']);
        $config->update([
            'default_warehouse_id' => $whMain->id,
            'multi_branch_warehouse_mode' => true,
        ]);

        $seller = User::factory()->create(['warehouse_id' => $wh2->id]);
        $seller->assignRole('Vendedor');
        // Even if the role had switch/mix permissions, multi-branch mode locks the branch user
        $seller->givePermissionTo(['sales.switch_warehouse', 'sales.mix_warehouses']);

        $svc = app(WarehouseContextService::class);

        $this->assertTrue($svc->isEnabled($config));
        $this->assertTrue($svc->isLockedToBranch($seller, $config));
        $this->assertEquals($wh2->id, $svc->lockedWarehouseId($seller, $config));
        $this->assertEquals($wh2->id, $svc->effectiveDefaultWarehouseId($seller, $config));
        $this->assertFalse($svc->canSwitchWarehouse($seller, $config));
        $this->assertFalse($svc->canMixWarehouses($seller, $config));
    }

    public function test_when_enabled_admin_keeps_full_access_to_all_branches(): void
    {
        $whMain = Warehouse::create(['name' => 'SEDE 1 ADMIN TEST', 'is_active' => 1]);
        $wh3 = Warehouse::create(['name' => 'SEDE 3 ADMIN TEST', 'is_active' => 1]);

        $config = Configuration::first() ?? Configuration::create(['business_name' => 'Test']);
        $config->update([
            'default_warehouse_id' => $whMain->id,
            'multi_branch_warehouse_mode' => true,
        ]);

        $admin = User::factory()->create(['warehouse_id' => $wh3->id]);
        $admin->assignRole('Admin');
        $admin->givePermissionTo(['sales.switch_warehouse', 'sales.mix_warehouses']);

        $svc = app(WarehouseContextService::class);

        $this->assertTrue($svc->isGlobalAdmin($admin));
        $this->assertFalse($svc->isLockedToBranch($admin, $config));
        $this->assertNull($svc->lockedWarehouseId($admin, $config));
        $this->assertEquals($wh3->id, $svc->effectiveDefaultWarehouseId($admin, $config));
        $this->assertTrue($svc->canSwitchWarehouse($admin, $config));
        $this->assertTrue($svc->canMixWarehouses($admin, $config));
    }

    public function test_branch_user_ids_scales_to_any_number_of_branches(): void
    {
        $whA = Warehouse::create(['name' => 'SEDE A', 'is_active' => 1]);
        $whB = Warehouse::create(['name' => 'SEDE B', 'is_active' => 1]);
        $whC = Warehouse::create(['name' => 'SEDE C', 'is_active' => 1]);

        $uA1 = User::factory()->create(['warehouse_id' => $whA->id]);
        $uA2 = User::factory()->create(['warehouse_id' => $whA->id]);
        $uB1 = User::factory()->create(['warehouse_id' => $whB->id]);
        $uC1 = User::factory()->create(['warehouse_id' => $whC->id]);

        $svc = app(WarehouseContextService::class);

        $idsA = $svc->branchUserIds($whA->id);
        $this->assertContains($uA1->id, $idsA);
        $this->assertContains($uA2->id, $idsA);
        $this->assertNotContains($uB1->id, $idsA);
        $this->assertNotContains($uC1->id, $idsA);
    }
}
