<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DsrProfile;
use App\Models\Route;
use App\Models\Shop;
use App\Models\ShopCreditLimitRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShopCreditLimitRequestTest extends TestCase
{
    use RefreshDatabase;

    private function seedActors(): array
    {
        $branchA = Branch::create(['name' => 'Branch A', 'code' => 'BRA', 'status' => 'ACTIVE']);
        $branchB = Branch::create(['name' => 'Branch B', 'code' => 'BRB', 'status' => 'ACTIVE']);

        $admin = User::factory()->create(['role' => 'AGENT', 'status' => 'ACTIVE']);
        $branchAdminA = User::factory()->create([
            'role' => 'BRANCH_ADMIN',
            'branch_id' => $branchA->id,
            'status' => 'ACTIVE',
        ]);
        $branchAdminB = User::factory()->create([
            'role' => 'BRANCH_ADMIN',
            'branch_id' => $branchB->id,
            'status' => 'ACTIVE',
        ]);

        $routeA = Route::create([
            'branch_id' => $branchA->id,
            'route_name' => 'Route Alpha',
            'route_code' => 'RT-A',
            'status' => 'ACTIVE',
        ]);

        $rep = User::factory()->create(['role' => 'DSR_REP', 'status' => 'ACTIVE']);
        DsrProfile::create([
            'user_id' => $rep->id,
            'branch_id' => $branchA->id,
            'assigned_route_id' => $routeA->id,
            'rep_code' => 'DSR-101',
            'status' => 'ACTIVE',
        ]);

        return compact('branchA', 'branchB', 'admin', 'branchAdminA', 'branchAdminB', 'routeA', 'rep');
    }

    public function test_rep_cannot_set_or_edit_credit_limit_directly_on_shop_create_or_update(): void
    {
        $actors = $this->seedActors();
        Sanctum::actingAs($actors['rep']);

        // Creating a shop with a non-zero credit limit must be rejected for DSR_REP.
        $this->postJson('/api/v1/mobile/shops', [
            'shop_name' => 'Blocked Credit Shop',
            'owner_name' => 'Kamal',
            'phone' => '0771112222',
            'address' => 'Main Rd',
            'route_id' => $actors['routeA']->id,
            'credit_limit' => 50000,
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['credit_limit']);

        // Creating a shop without credit_limit succeeds and defaults to 0.
        $createRes = $this->postJson('/api/v1/mobile/shops', [
            'shop_name' => 'New Outlet',
            'owner_name' => 'Nimal',
            'phone' => '0773334444',
            'address' => 'Station Rd',
            'route_id' => $actors['routeA']->id,
        ])->assertStatus(201);

        $shopId = $createRes->json('data.id');
        $this->assertEquals(0.0, (float) $createRes->json('data.credit_limit'));

        // Updating shop details while attempting to modify credit_limit must be rejected.
        $this->putJson("/api/v1/mobile/shops/{$shopId}", [
            'shop_name' => 'New Outlet Renamed',
            'credit_limit' => 75000,
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['credit_limit']);

        // Updating other details without changing credit_limit succeeds and preserves limit.
        $this->putJson("/api/v1/mobile/shops/{$shopId}", [
            'shop_name' => 'New Outlet Renamed',
            'phone' => '0779998888',
        ])->assertStatus(200)
          ->assertJsonPath('data.shop_name', 'New Outlet Renamed');

        $this->assertEquals(0.0, (float) Shop::findOrFail($shopId)->credit_limit);
    }

    public function test_rep_requests_credit_limit_and_admin_approves_or_rejects(): void
    {
        $actors = $this->seedActors();
        $shop = Shop::create([
            'route_id' => $actors['routeA']->id,
            'shop_code' => 'SHP-REQ-01',
            'shop_name' => 'Lanka Stores',
            'owner_name' => 'Sunil',
            'phone' => '0771234567',
            'address' => 'Town Center',
            'credit_limit' => 10000,
            'current_credit_balance' => 0,
            'status' => 'GOOD',
            'created_by' => $actors['rep']->id,
        ]);

        // 1. Rep submits credit limit request
        Sanctum::actingAs($actors['rep']);

        // Same limit rejected
        $this->postJson("/api/v1/mobile/shops/{$shop->id}/credit-limit-requests", [
            'requested_credit_limit' => 10000,
            'reason' => 'No change',
        ])->assertStatus(422);

        // Valid request created
        $reqRes = $this->postJson("/api/v1/mobile/shops/{$shop->id}/credit-limit-requests", [
            'requested_credit_limit' => 50000,
            'reason' => 'High weekly order volume',
        ])->assertStatus(201);

        $requestId = $reqRes->json('data.id');
        $this->assertEquals('PENDING', $reqRes->json('data.status'));
        $this->assertEquals(10000.0, (float) $shop->fresh()->credit_limit);

        // Duplicate pending request blocked
        $this->postJson("/api/v1/mobile/shops/{$shop->id}/credit-limit-requests", [
            'requested_credit_limit' => 60000,
        ])->assertStatus(422);

        // Rep cannot approve their own request
        $this->postJson("/api/v1/credit-limit-requests/{$requestId}/approve")
            ->assertStatus(403);

        // 2. Branch admin from another branch cannot approve
        Sanctum::actingAs($actors['branchAdminB']);
        $this->postJson("/api/v1/credit-limit-requests/{$requestId}/approve")
            ->assertStatus(403);

        // 3. Central admin rejects first request
        Sanctum::actingAs($actors['admin']);
        $this->postJson("/api/v1/credit-limit-requests/{$requestId}/reject", [
            'review_notes' => 'Too high for initial tier',
        ])->assertStatus(200)
          ->assertJsonPath('data.request.status', 'REJECTED');

        $this->assertEquals(10000.0, (float) $shop->fresh()->credit_limit);

        // 4. Rep submits a revised request and Branch Admin A approves it
        Sanctum::actingAs($actors['rep']);
        $req2Id = $this->postJson("/api/v1/mobile/shops/{$shop->id}/credit-limit-requests", [
            'requested_credit_limit' => 35000,
            'reason' => 'Revised limit after discussion',
        ])->assertStatus(201)->json('data.id');

        Sanctum::actingAs($actors['branchAdminA']);
        $approveRes = $this->postJson("/api/v1/credit-limit-requests/{$req2Id}/approve", [
            'review_notes' => 'Approved for Branch A',
        ])->assertStatus(200);

        $this->assertEquals('APPROVED', $approveRes->json('data.request.status'));
        $this->assertEquals(35000.0, (float) $approveRes->json('data.shop.credit_limit'));
        $this->assertEquals(35000.0, (float) $shop->fresh()->credit_limit);
        $this->assertEquals(
            'APPROVED',
            ShopCreditLimitRequest::findOrFail($req2Id)->status
        );

        // Double approval blocked
        $this->postJson("/api/v1/credit-limit-requests/{$req2Id}/approve")
            ->assertStatus(422);
    }
}
