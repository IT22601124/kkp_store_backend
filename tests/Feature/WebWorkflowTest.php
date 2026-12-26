<?php

namespace Tests\Feature;

use App\Models\AcceptedRequestItem;
use App\Models\BankAccount;
use App\Models\BankFundTransfer;
use App\Models\Branch;
use App\Models\Category;
use App\Models\DsrBankDeposit;
use App\Models\DsrProfile;
use App\Models\GoodsReceivedNote;
use App\Models\Item;
use App\Models\DailySettlement;
use App\Models\MonthlyTarget;
use App\Models\RepNotification;
use App\Models\RepStock;
use App\Models\Route;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WebWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $agent = User::factory()->create(['role' => 'AGENT']);
        $rep = User::factory()->create(['role' => 'DSR_REP']);
        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN']);
        $route = Route::create(['branch_id' => $branch->id, 'route_name' => 'Main route', 'route_code' => 'RT']);
        DsrProfile::create(['user_id' => $rep->id, 'rep_code' => 'REP1', 'branch_id' => $branch->id,
            'assigned_route_id' => $route->id, 'dsr_status' => 'ACTIVE']);
        $shop = Shop::create(['route_id' => $route->id, 'shop_code' => 'S1', 'shop_name' => 'Shop', 'created_by' => $rep->id]);
        $category = Category::create(['name' => 'Category', 'code' => 'CAT']);
        $item = Item::create(['name' => 'Item', 'code' => 'ITEM', 'category_id' => $category->id,
            'purchase_price' => 50, 'selling_price' => 100, 'status' => 'ACTIVE']);
        Sanctum::actingAs($agent);
        return compact('agent', 'rep', 'branch', 'route', 'shop', 'item');
    }

    private function account(string $number, float $balance = 0): BankAccount
    {
        return BankAccount::create(['bank_name' => 'Bank', 'account_name' => 'Agency', 'account_number' => $number,
            'currency' => 'LKR', 'is_active' => true, 'current_balance' => $balance]);
    }

    public function test_fund_transfer_conserves_money_and_is_idempotent(): void
    {
        $this->fixture();
        $from = $this->account('1', 500);
        $to = $this->account('2', 100);
        $payload = ['request_key' => (string) Str::uuid(), 'from_bank_account_id' => $from->id,
            'to_bank_account_id' => $to->id, 'amount' => 75];
        $this->postJson('/api/v1/fund-transfers', $payload)->assertCreated();
        $this->postJson('/api/v1/fund-transfers', $payload)->assertCreated();
        $this->assertEquals(425, $from->fresh()->current_balance);
        $this->assertEquals(175, $to->fresh()->current_balance);
        $this->assertDatabaseCount('bank_fund_transfers', 1);
        $this->deleteJson('/api/v1/bank-accounts/'.$to->id)->assertUnprocessable();
        $this->getJson('/api/v1/fund-transfers')->assertOk()->assertJsonCount(1, 'data');
        $payload['amount'] = 80;
        $this->postJson('/api/v1/fund-transfers', $payload)->assertUnprocessable();
        $payload['request_key'] = (string) Str::uuid();
        $payload['amount'] = 426;
        $this->postJson('/api/v1/fund-transfers', $payload)->assertUnprocessable();
        $this->assertEquals(425, $from->fresh()->current_balance);
    }

    public function test_deposit_verification_does_not_credit_twice_and_rejection_reverses_once(): void
    {
        $data = $this->fixture();
        $account = $this->account('1', 120);
        $deposit = DsrBankDeposit::create(['bank_account_id' => $account->id, 'rep_id' => $data['rep']->id,
            'deposit_date' => now(), 'amount' => 20, 'status' => 'CONFIRMED']);
        $this->getJson('/api/v1/bank-deposits')->assertOk()->assertJsonCount(1, 'data');
        $url = '/api/v1/bank-deposits/'.$deposit->id.'/status';
        $this->postJson($url, ['status' => 'VERIFIED'])->assertOk();
        $this->postJson($url, ['status' => 'VERIFIED'])->assertOk();
        $this->assertEquals(120, $account->fresh()->current_balance);
        $this->postJson($url, ['status' => 'REJECTED'])->assertOk();
        $this->postJson($url, ['status' => 'REJECTED'])->assertOk();
        $this->assertEquals(100, $account->fresh()->current_balance);
        $this->assertEquals($data['agent']->id, $deposit->fresh()->verified_by);
    }

    public function test_rejected_sale_bank_payment_restores_invoice_debt_once(): void
    {
        $data = $this->fixture();
        $account = $this->account('1', 100);
        $sale = Sale::create(['sale_code' => 'PAID', 'shop_id' => $data['shop']->id, 'rep_id' => $data['rep']->id,
            'total_amount' => 100, 'paid_amount' => 100, 'due_amount' => 0]);
        $payment = SalePayment::create(['sale_id' => $sale->id, 'payment_type' => 'ONLINE', 'bank_account_id' => $account->id,
            'amount' => 100, 'status' => 'PENDING']);
        $url = '/api/v1/bank-transfers/'.$payment->id.'/verify';
        $this->postJson($url, ['status' => 'REJECTED'])->assertOk();
        $this->postJson($url, ['status' => 'REJECTED'])->assertOk();
        $this->assertEquals(0, $account->fresh()->current_balance);
        $this->assertEquals(100, $sale->fresh()->due_amount);
        $this->assertEquals(100, $data['shop']->fresh()->current_credit_balance);
        $this->postJson($url, ['status' => 'VERIFIED'])->assertOk();
        $this->assertEquals(100, $account->fresh()->current_balance);
        $this->assertEquals(0, $sale->fresh()->due_amount);
        $this->assertEquals(0, $data['shop']->fresh()->current_credit_balance);
    }

    public function test_agent_cannot_replace_shop_debt_through_metadata_editing(): void
    {
        $data = $this->fixture();
        $data['shop']->update(['current_credit_balance' => 50]);
        $this->putJson('/api/shops/'.$data['shop']->id, ['current_credit_balance' => 0])->assertUnprocessable();
        $this->assertEquals(50, $data['shop']->fresh()->current_credit_balance);
    }

    public function test_payroll_lifecycle_and_server_calculated_amounts_persist(): void
    {
        $data = $this->fixture();
        $payload = ['referrer_id' => $data['rep']->id, 'pay_period' => '2026-10', 'basic_salary' => 1000,
            'bike_allowance' => 100, 'fuel_allowance' => 200, 'earned_commission' => 300, 'fuel_advances' => 50,
            'epf_etf_deduction' => 25, 'net_payable' => 999999];
        $response = $this->postJson('/api/payroll', $payload)->assertCreated()->assertJsonPath('data.net_payable', 1525);
        $id = $response->json('data.id');
        $this->postJson('/api/payroll', $payload)->assertUnprocessable();
        $this->putJson('/api/payroll/'.$id, ['payment_status' => 'DISBURSED'])->assertUnprocessable();
        $this->putJson('/api/payroll/'.$id, ['payment_status' => 'APPROVED'])->assertOk();
        $this->putJson('/api/payroll/'.$id, ['payment_status' => 'DISBURSED'])->assertOk();
        $this->getJson('/api/payroll/'.$id)->assertOk()->assertJsonPath('data.payment_status', 'DISBURSED');
        $this->deleteJson('/api/payroll/'.$id)->assertUnprocessable();
        $this->putJson('/api/payroll/'.$id, ['basic_salary' => 1])->assertUnprocessable();
    }

    public function test_grn_edit_delete_and_issued_stock_guards_are_transactional(): void
    {
        $data = $this->fixture();
        $payload = ['branch_id' => $data['branch']->id, 'supplier_invoice_no' => 'INV-1',
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 10, 'unit_price' => 50, 'batch_number' => 'B1']]];
        $id = $this->postJson('/api/grn', $payload)->assertCreated()->json('data.id');
        $this->assertEquals(10, Stock::first()->quantity);
        $this->putJson('/api/grn/'.$id, ['notes' => 'Saved note'])->assertOk()->assertJsonPath('data.total_value', 500);
        $this->assertEquals(10, Stock::first()->quantity);
        $payload['items'][0]['quantity_received'] = 12;
        $this->putJson('/api/grn/'.$id, $payload)->assertOk();
        $this->assertEquals(12, Stock::first()->quantity);
        Stock::first()->update(['quantity' => 3]);
        $this->deleteJson('/api/grn/'.$id)->assertUnprocessable();
        $this->assertDatabaseCount('goods_received_notes', 1);
        Stock::first()->update(['quantity' => 12]);
        $this->deleteJson('/api/grn/'.$id)->assertOk();
        $this->assertEquals(0, Stock::first()->quantity);
    }

    public function test_grn_payment_methods_and_bank_selection_persist(): void
    {
        $data = $this->fixture();
        $account = $this->account('GRN-BANK', 1000);
        $payload = ['branch_id' => $data['branch']->id, 'supplier_invoice_no' => 'PAYMENT-INV',
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 2, 'unit_price' => 50]]];

        foreach (['CASH', 'BANK', 'CHEQUE', 'CREDIT'] as $method) {
            $payment = ['payment_method' => $method, 'bank_account_id' => in_array($method, ['BANK', 'CHEQUE']) ? $account->id : null];
            $response = $this->postJson('/api/grn', $payload + $payment)->assertCreated()
                ->assertJsonPath('data.payment_method', $method)
                ->assertJsonPath('data.bank_account_id', $payment['bank_account_id']);
            $id = $response->json('data.id');
            $this->assertDatabaseHas('goods_received_notes', ['id' => $id] + $payment);
            $this->getJson('/api/grn/'.$id)->assertOk()->assertJsonPath('data.payment_method', $method);
            if (in_array($method, ['BANK', 'CHEQUE'])) {
                $response->assertJsonPath('data.bank_account.bank_name', 'Bank');
                $this->deleteJson('/api/v1/bank-accounts/'.$account->id)->assertUnprocessable();
                $account->update(['is_active' => false]);
                $this->putJson('/api/grn/'.$id, ['notes' => 'Retain existing account'])->assertOk()
                    ->assertJsonPath('data.bank_account_id', $account->id);
                $this->putJson('/api/grn/'.$id, ['payment_method' => 'CREDIT'])->assertOk()
                    ->assertJsonPath('data.bank_account_id', null);
                $account->update(['is_active' => true]);
            }
        }

        $account->update(['is_active' => true]);
        $this->putJson('/api/grn/'.$id, ['payment_method' => 'BANK'])->assertUnprocessable()
            ->assertJsonValidationErrors('bank_account_id');
        $this->putJson('/api/grn/'.$id, ['payment_method' => 'BANK', 'bank_account_id' => $account->id])
            ->assertOk()->assertJsonPath('data.bank_account_id', $account->id);
        $this->getJson('/api/grn')->assertOk()->assertJsonPath('data.0.bank_account.id', $account->id);
        $this->assertEquals(900, $account->fresh()->current_balance);
        $this->getJson('/api/v1/bank-accounts-summary')->assertOk()->assertJsonPath('data.grn_cash_payments', 100);
        $this->assertEquals(8, Stock::sum('quantity'));
    }

    public function test_grn_rejects_invalid_payment_details_before_recording_stock(): void
    {
        $data = $this->fixture();
        $account = $this->account('INACTIVE-GRN');
        $account->update(['is_active' => false]);
        $payload = ['branch_id' => $data['branch']->id, 'supplier_invoice_no' => 'INVALID-INV',
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 2, 'unit_price' => 50]]];
        foreach ([
            ['payment_method' => 'INVALID'],
            ['payment_method' => 'BANK'],
            ['payment_method' => 'CHEQUE'],
            ['payment_method' => 'BANK', 'bank_account_id' => 999999],
            ['payment_method' => 'BANK', 'bank_account_id' => $account->id],
            ['payment_method' => 'CASH', 'bank_account_id' => $account->id],
        ] as $payment) {
            $this->postJson('/api/grn', $payload + $payment)->assertUnprocessable();
        }
        $this->assertDatabaseCount('goods_received_notes', 0);
        $this->assertDatabaseCount('stocks', 0);
    }

    public function test_grn_bank_deductions_follow_amount_account_and_method_changes(): void
    {
        $data = $this->fixture();
        $commercial = $this->account('COMMERCIAL', 1000);
        $other = $this->account('OTHER', 500);
        $payload = ['branch_id' => $data['branch']->id, 'supplier_invoice_no' => 'COMMERCIAL-GRN',
            'payment_method' => 'BANK', 'bank_account_id' => $commercial->id,
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 2, 'unit_price' => 50.25, 'batch_number' => 'PAY-BATCH']]];
        $id = $this->postJson('/api/grn', $payload)->assertCreated()->json('data.id');
        $this->assertEquals(899.50, $commercial->fresh()->current_balance);
        $this->putJson('/api/grn/'.$id, ['notes' => 'No second charge'])->assertOk();
        $this->assertEquals(899.50, $commercial->fresh()->current_balance);
        $payload['items'][0]['quantity_received'] = 3;
        $this->putJson('/api/grn/'.$id, ['items' => $payload['items']])->assertOk();
        $this->assertEquals(849.25, $commercial->fresh()->current_balance);
        $this->putJson('/api/grn/'.$id, ['bank_account_id' => $other->id, 'payment_method' => 'CHEQUE'])->assertOk();
        $this->assertEquals(1000, $commercial->fresh()->current_balance);
        $this->assertEquals(349.25, $other->fresh()->current_balance);
        $this->putJson('/api/grn/'.$id, ['payment_method' => 'CASH'])->assertOk();
        $this->assertEquals(500, $other->fresh()->current_balance);
        $this->getJson('/api/v1/bank-accounts-summary')->assertOk()->assertJsonPath('data.grn_cash_payments', 150.75);
        $this->putJson('/api/grn/'.$id, ['payment_method' => 'CREDIT'])->assertOk();
        $this->getJson('/api/v1/bank-accounts-summary')->assertOk()->assertJsonPath('data.grn_cash_payments', 0);
        $this->putJson('/api/grn/'.$id, ['payment_method' => 'BANK', 'bank_account_id' => $commercial->id])->assertOk();
        $this->deleteJson('/api/grn/'.$id)->assertOk();
        $this->assertEquals(1000, $commercial->fresh()->current_balance);
        $this->assertDatabaseCount('grn_payment_postings', 0);
    }

    public function test_grn_payment_failures_roll_back_stock_and_bank_changes(): void
    {
        $data = $this->fixture();
        $account = $this->account('FUNDED', 100);
        $poor = $this->account('INSUFFICIENT', 25);
        $payload = ['branch_id' => $data['branch']->id, 'supplier_invoice_no' => 'FUNDED-GRN',
            'payment_method' => 'CHEQUE', 'bank_account_id' => $poor->id,
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 2, 'unit_price' => 50, 'batch_number' => 'FUNDED']]];
        $this->postJson('/api/grn', $payload)->assertUnprocessable()->assertJsonValidationErrors('bank_account_id');
        $this->assertDatabaseCount('stocks', 0);
        $this->assertDatabaseCount('goods_received_notes', 0);
        $this->assertDatabaseCount('grn_payment_postings', 0);
        $payload['bank_account_id'] = $account->id;
        $id = $this->postJson('/api/grn', $payload)->assertCreated()->json('data.id');
        $this->assertEquals(0, $account->fresh()->current_balance);
        $this->putJson('/api/grn/'.$id, ['bank_account_id' => $poor->id])->assertUnprocessable();
        $this->assertEquals(0, $account->fresh()->current_balance);
        $this->assertEquals(25, $poor->fresh()->current_balance);
        $payload['items'][0]['quantity_received'] = 3;
        $this->putJson('/api/grn/'.$id, ['items' => $payload['items']])->assertUnprocessable();
        $this->assertEquals(2, Stock::sum('quantity'));
        $this->assertEquals(100, GoodsReceivedNote::findOrFail($id)->total_value);
        Stock::first()->update(['quantity' => 1]);
        $this->deleteJson('/api/grn/'.$id)->assertUnprocessable();
        $this->assertEquals(0, $account->fresh()->current_balance);
        $this->assertDatabaseCount('grn_payment_postings', 1);
    }

    public function test_grn_payment_retries_do_not_duplicate_stock_or_bank_deductions(): void
    {
        $data = $this->fixture();
        $account = $this->account('RETRY', 500);
        $payload = ['request_key' => (string) Str::uuid(), 'branch_id' => $data['branch']->id,
            'supplier_invoice_no' => 'RETRY-GRN', 'payment_method' => 'BANK', 'bank_account_id' => $account->id,
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 2, 'unit_price' => 50]]];
        $id = $this->postJson('/api/grn', $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/grn', $payload)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertEquals(400, $account->fresh()->current_balance);
        $this->assertEquals(2, Stock::sum('quantity'));
        $this->assertDatabaseCount('goods_received_notes', 1);
        $this->assertDatabaseCount('grn_payment_postings', 1);
        $payload['supplier_invoice_no'] = 'DIFFERENT';
        $this->postJson('/api/grn', $payload)->assertUnprocessable()->assertJsonValidationErrors('request_key');
    }

    public function test_legacy_grn_deletion_does_not_refund_an_unposted_payment(): void
    {
        $data = $this->fixture();
        $account = $this->account('LEGACY', 500);
        $grn = GoodsReceivedNote::create(['grn_number' => 'LEGACY', 'branch_id' => $data['branch']->id,
            'supplier_invoice_no' => 'OLD', 'received_date' => now(), 'received_by' => 'Officer',
            'payment_method' => 'BANK', 'bank_account_id' => $account->id, 'total_value' => 100, 'status' => 'VERIFIED']);
        $this->deleteJson('/api/grn/'.$grn->id)->assertOk();
        $this->assertEquals(500, $account->fresh()->current_balance);
    }

    public function test_rep_damage_adjustment_and_return_use_the_mobile_stock_store(): void
    {
        $data = $this->fixture();
        $header = RepStock::create(['rep_id' => $data['rep']->id, 'status' => 'APPROVED', 'total_value' => 1000]);
        $line = AcceptedRequestItem::create(['rep_stock_id' => $header->id, 'item_id' => $data['item']->id,
            'batch_number' => 'B1', 'quantity' => 10]);
        $payload = ['target_type' => 'DSR_REP', 'branch_id' => $data['branch']->id, 'referrer_id' => $data['rep']->id,
            'item_id' => $data['item']->id, 'adjustment_type' => 'DEDUCT_DAMAGE', 'quantity_delta' => -3, 'reason' => 'Damaged'];
        $this->postJson('/api/stock-adjustments', $payload)->assertCreated();
        $this->assertEquals(7, $line->fresh()->quantity);
        $this->assertEquals(700, $header->fresh()->total_value);
        $payload['quantity_delta'] = -8;
        $this->postJson('/api/stock-adjustments', $payload)->assertUnprocessable();
        $payload['quantity_delta'] = -2;
        $payload['adjustment_type'] = 'RETURN_TO_WAREHOUSE';
        $this->postJson('/api/stock-adjustments', $payload)->assertCreated();
        $this->assertEquals(5, $line->fresh()->quantity);
        $this->assertDatabaseHas('stocks', ['batch_number' => 'B1', 'quantity' => 2, 'referrer_id' => null]);
        $this->assertDatabaseCount('rep_stock_adjustment_lines', 2);
        Sanctum::actingAs($data['rep']);
        $this->postJson('/api/v1/mobile/sales', ['shop_id' => $data['shop']->id,
            'items' => [['item_id' => $data['item']->id, 'quantity' => 6]]])->assertUnprocessable();
    }

    public function test_web_login_requires_exact_password_and_an_active_agent(): void
    {
        $agent = User::factory()->create(['role' => 'AGENT', 'password' => Hash::make('password')]);
        $this->postJson('/api/login', ['phone' => $agent->phone, 'password' => 'password123'])->assertUnauthorized();
        $this->postJson('/api/login', ['phone' => $agent->phone, 'password' => 'password'])->assertOk();
        $agent->update(['status' => 'INACTIVE']);
        $this->postJson('/api/login', ['phone' => $agent->phone, 'password' => 'password'])->assertForbidden();
    }

    public function test_agent_can_create_and_update_a_manual_end_of_day_dsr_sheet(): void
    {
        $data = $this->fixture();
        $repStock = RepStock::create(['rep_id' => $data['rep']->id, 'status' => 'APPROVED', 'total_value' => 1000]);
        $repStockItem = AcceptedRequestItem::create(['rep_stock_id' => $repStock->id, 'item_id' => $data['item']->id,
            'batch_number' => 'MANUAL-POS', 'quantity' => 10]);

        $this->postJson('/api/v1/sales/manual-route', ['sales' => [[
            'rep_id' => $data['rep']->id,
            'shop_id' => $data['shop']->id,
            'branch_id' => $data['branch']->id,
            'sale_date' => '2026-10-31 16:00:00',
            'payment_type' => 'CASH',
            'paid_amount' => 200,
            'items' => [['item_id' => $data['item']->id, 'quantity' => 2, 'unit_price' => 100]],
        ]]])->assertCreated();
        $this->assertEquals(8, $repStockItem->fresh()->quantity);

        $this->postJson('/api/v1/sales/manual-route', ['sales' => [
            ['rep_id' => $data['rep']->id, 'shop_id' => $data['shop']->id, 'branch_id' => $data['branch']->id,
                'sale_date' => '2026-10-31 16:30:00', 'payment_type' => 'CASH', 'paid_amount' => 100,
                'items' => [['item_id' => $data['item']->id, 'quantity' => 1, 'unit_price' => 100]]],
            ['rep_id' => $data['rep']->id, 'shop_id' => $data['shop']->id, 'branch_id' => $data['branch']->id,
                'sale_date' => '2026-10-31 16:31:00', 'payment_type' => 'CASH', 'paid_amount' => 999999,
                'items' => [['item_id' => $data['item']->id, 'quantity' => 99, 'unit_price' => 100]]],
        ]])->assertUnprocessable();
        $this->assertDatabaseCount('sales', 1);
        $this->assertEquals(8, $repStockItem->fresh()->quantity);

        $payload = [
            'manual_entry' => true,
            'rep_id' => $data['rep']->id,
            'date' => '2026-10-31',
            // These deliberately incorrect values must be ignored. The
            // settlement is rebuilt from the saved manual POS sale.
            'shops_visited_count' => 8,
            'total_sales_value' => 200,
            'total_cash_collected' => 200,
            'total_cheques_collected' => 1500,
            'total_online_collected' => 2000,
            'total_credit_issued' => 4000,
            'ending_shop_credit' => 4000,
            'cash_counted' => 4950,
            'notes' => 'Entered by agent because the DSR had no mobile phone.',
            'items' => [[
                'item_id' => $data['item']->id,
                'name' => 'Item',
                'sold_qty' => 2,
                'total_revenue' => 200,
            ]],
        ];

        $response = $this->postJson('/api/v1/daily-settlement', $payload)
            ->assertCreated()
            ->assertJsonPath('data.total_sales_value', '200.00');
        $id = $response->json('data.id');

        $this->assertDatabaseHas('daily_settlements', [
            'id' => $id,
            'rep_id' => $data['rep']->id,
            'entry_source' => 'MANUAL',
            'total_sales_value' => 200,
            'shops_visited_count' => 1,
            'total_cash_collected' => 200,
            'total_cheques_collected' => 0,
            'total_online_collected' => 0,
            'total_credit_issued' => 0,
            'ending_shop_credit' => 0,
        ]);
        $this->assertDatabaseHas('daily_settlement_items', [
            'daily_settlement_id' => $id,
            'item_id' => $data['item']->id,
            'item_name' => 'Item',
            'sold_quantity' => 2,
            'total_revenue' => 200,
        ]);

        $this->postJson('/api/v1/daily-settlement', array_merge($payload, [
            'total_sales_value' => 300,
            'notes' => 'Corrected manually after checking the paper sheet.',
        ]))->assertCreated();

        $this->assertDatabaseHas('daily_settlements', [
            'id' => $id,
            'total_sales_value' => 200,
            'entry_source' => 'MANUAL',
        ]);

        $this->postJson('/api/v1/daily-settlement', array_diff_key($payload, ['items' => true]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');
    }

    public function test_settlement_status_change_notifies_the_selected_dsr_once(): void
    {
        $data = $this->fixture();
        $data['rep']->update(['fcm_token' => 'settlement-status-device']);
        config(['services.firebase.credentials' => 'missing-test-credentials.json', 'services.firebase.server_key' => 'test-server-key']);
        Cache::forget('firebase_fcm_access_token');
        Http::fake(['fcm.googleapis.com/*' => Http::response(['success' => 1])]);

        $settlement = DailySettlement::create([
            'settlement_code' => 'SETTLE-NOTIFY-1',
            'rep_id' => $data['rep']->id,
            'settlement_date' => '2026-10-31',
            'shops_visited_count' => 1,
            'total_sales_value' => 240,
            'status' => 'SUBMITTED',
            'entry_source' => 'MANUAL',
        ]);

        $this->postJson('/api/v1/daily-settlements/'.$settlement->id.'/status', [
            'status' => 'APPROVED',
        ])->assertOk();

        $notification = RepNotification::where('user_id', $data['rep']->id)->firstOrFail();
        $this->assertDatabaseHas('notification_broadcasts', [
            'id' => $notification->broadcast_id,
            'title' => 'Daily settlement approved',
        ]);
        $this->assertDatabaseHas('notification_deliveries', [
            'broadcast_id' => $notification->broadcast_id,
            'status' => 'sent',
        ]);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/fcm/send')
            && $request['to'] === 'settlement-status-device');

        // Repeating the same status updates notes but does not notify again.
        $this->postJson('/api/v1/daily-settlements/'.$settlement->id.'/status', [
            'status' => 'APPROVED',
            'notes' => 'Reviewed.',
        ])->assertOk();
        $this->assertDatabaseCount('rep_notifications', 1);
        $this->assertDatabaseCount('notification_deliveries', 1);
    }

    public function test_web_logout_revokes_the_actual_bearer_token(): void
    {
        $agent = User::factory()->create(['role' => 'AGENT']);
        $token = $agent->createToken('web')->plainTextToken;
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_reps_cannot_call_financial_management_routes(): void
    {
        $data = $this->fixture();
        Sanctum::actingAs($data['rep']);
        $this->getJson('/api/v1/bank-deposits')->assertForbidden();
        $this->postJson('/api/v1/fund-transfers', [])->assertForbidden();
        $this->postJson('/api/payroll', [])->assertForbidden();
        $this->postJson('/api/grn', [])->assertForbidden();
    }

    public function test_warehouse_issuance_rejects_overselling_and_retries_keep_one_transfer(): void
    {
        $data = $this->fixture();
        $stock = Stock::create(['branch_id' => $data['branch']->id, 'item_id' => $data['item']->id, 'batch_number' => 'B1',
            'quantity' => 5, 'unit_price' => 100, 'unit_cost' => 50, 'total_value' => 500]);
        $payload = ['request_key' => (string) Str::uuid(), 'from_branch_id' => $data['branch']->id,
            'to_referrer_id' => $data['rep']->id, 'items' => [['item_id' => $data['item']->id, 'quantity' => 6]]];
        $this->postJson('/api/v1/rep-stocks/issue-stock', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('rep_stocks', 0);
        $this->assertDatabaseCount('stock_requests', 0);
        $payload['items'][0]['quantity'] = 4;
        $this->postJson('/api/v1/rep-stocks/issue-stock', $payload)->assertOk();
        $this->postJson('/api/v1/rep-stocks/issue-stock', $payload)->assertOk();
        $this->assertEquals(1, $stock->fresh()->quantity);
        $this->assertDatabaseCount('rep_stocks', 1);
        $this->assertDatabaseCount('stock_transfers', 1);
        $transfer = \App\Models\StockTransfer::first();
        $this->putJson('/api/stock-transfers/'.$transfer->id, ['total_value' => 1])->assertUnprocessable();
        $this->deleteJson('/api/stock-transfers/'.$transfer->id)->assertUnprocessable();
        $this->assertDatabaseHas('stock_request_items', ['stock_request_id' => $transfer->request_id, 'approved_quantity' => 4]);

        $this->assertDatabaseHas('accepted_request_items', ['item_id' => $data['item']->id, 'quantity' => 4, 'batch_number' => 'B1']);
    }

    public function test_settlement_totals_are_calculated_server_side_and_agent_can_select_rep(): void
    {
        $data = $this->fixture();
        Sale::create(['sale_code' => 'LIVE', 'rep_id' => $data['rep']->id, 'shop_id' => $data['shop']->id,
            'sale_date' => now(), 'status' => 'COMPLETED', 'payment_type' => 'CASH', 'total_amount' => 100, 'paid_amount' => 100]);
        $payload = ['rep_id' => $data['rep']->id, 'date' => now()->toDateString(), 'total_sales_value' => 999999, 'cash_counted' => 90];
        $this->postJson('/api/v1/daily-settlement', $payload)->assertCreated()->assertJsonPath('data.total_sales_value', '100.00');
        $this->getJson('/api/v1/daily-settlement?rep_id='.$data['rep']->id.'&date='.$payload['date'])
            ->assertOk()->assertJsonPath('data.total_sales_value', 100)->assertJsonPath('data.cash_counted', 90);
    }

    public function test_commission_configuration_is_persisted_and_validated(): void
    {
        $data = $this->fixture();
        $payload = ['itemRules' => [['itemId' => $data['item']->id, 'type' => 'PERCENTAGE', 'rateValue' => 2.5]], 'targetBonusAmount' => 500];
        $this->putJson('/api/payroll-settings', $payload)->assertOk();
        $this->getJson('/api/payroll-settings')->assertOk()->assertJsonPath('data.itemRules.0.rateValue', 2.5);
        $payload['itemRules'][0]['rateValue'] = 101;
        $this->putJson('/api/payroll-settings', $payload)->assertUnprocessable();
    }

    public function test_direct_deposit_retries_are_idempotent_and_balance_editing_is_blocked(): void
    {
        $this->fixture();
        $account = $this->account('1', 100);
        $payload = ['request_key' => (string) Str::uuid(), 'bank_account_id' => $account->id, 'amount' => 50];
        $this->postJson('/api/v1/bank-deposits', $payload)->assertCreated();
        $this->postJson('/api/v1/bank-deposits', $payload)->assertCreated();
        $this->assertEquals(150, $account->fresh()->current_balance);
        $this->assertDatabaseCount('dsr_bank_deposits', 1);
        $this->putJson('/api/v1/bank-accounts/'.$account->id, ['current_balance' => 999])->assertUnprocessable();
    }
    public function test_receipt_attachment_cannot_create_reclassify_or_recredit_payments(): void
    {
        $data = $this->fixture();
        $account = $this->account('1', 0);
        $sale = Sale::create(['sale_code' => 'RECEIPT', 'rep_id' => $data['rep']->id, 'shop_id' => $data['shop']->id,
            'status' => 'COMPLETED', 'total_amount' => 100, 'paid_amount' => 0, 'due_amount' => 100]);
        $this->postJson('/api/v1/mobile/sales/'.$sale->id.'/bank-slip', ['slip_image' => 'bank_slips/a.jpg'])->assertUnprocessable();
        $this->assertDatabaseCount('sale_payments', 0);
        $payment = SalePayment::create(['sale_id' => $sale->id, 'payment_type' => 'ONLINE', 'bank_account_id' => $account->id,
            'amount' => 100, 'status' => 'REJECTED']);
        $url = '/api/v1/mobile/payments/'.$payment->id.'/bank-slip';
        $this->postJson($url, ['slip_image' => 'bank_slips/a.jpg'])->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertEquals(0, $account->fresh()->current_balance);
        $this->postJson($url, ['slip_image' => 'bank_slips/a.jpg', 'amount' => 200])->assertUnprocessable();
        $payment->update(['payment_type' => 'CASH']);
        $this->postJson($url, ['slip_image' => 'bank_slips/a.jpg'])->assertUnprocessable();
        $this->assertEquals('CASH', $payment->fresh()->payment_type);
    }

    public function test_targets_validate_rep_period_and_exclude_cancelled_sales(): void
    {
        $data = $this->fixture();
        $this->postJson('/api/targets', [])->assertUnprocessable();
        $payload = ['referrer_id'=>$data['rep']->id,'target_month'=>'2026-10','target_amount'=>1000];
        $this->postJson('/api/targets', $payload)->assertCreated();
        Sale::create(['sale_code'=>'TARGET-CANCELLED','rep_id'=>$data['rep']->id,'sale_date'=>'2026-10-21','status'=>'CANCELLED','total_amount'=>100]);
        $this->getJson('/api/targets')->assertOk()->assertJsonPath('data.0.achieved_amount', 0);
        $payload['target_month']='October 2026';
        $this->postJson('/api/targets', $payload)->assertUnprocessable();
    }

    public function test_dsr_can_retrieve_their_monthly_target_for_mobile_home(): void
    {
        $data = $this->fixture();
        MonthlyTarget::create([
            'referrer_id' => $data['rep']->id,
            'target_month' => '2026-10',
            'target_amount' => 750000,
            'target_units' => 100,
            'status' => 'ACTIVE',
        ]);

        Sanctum::actingAs($data['rep']);
        $this->getJson('/api/v1/mobile/target?target_month=2026-10')
            ->assertOk()
            ->assertJsonPath('data.referrer_id', $data['rep']->id)
            ->assertJsonPath('data.target_amount', 750000)
            ->assertJsonPath('data.target_month', '2026-10')
            ->assertJsonPath('goals.has_target', true)
            ->assertJsonPath('goals.monthly_target_amount', 750000)
            ->assertJsonPath('goals.monthly_target_units', 100);
    }

    public function test_bank_accounts_and_treasury_summary_support_branch_assignment(): void
    {
        $data = $this->fixture();
        $branchA = $data['branch'];
        $branchB = Branch::create(['name' => 'North', 'code' => 'NORTH']);

        $accA = $this->postJson('/api/v1/bank-accounts', [
            'branch_id' => $branchA->id,
            'bank_name' => 'Bank A',
            'account_number' => 'BR-A-001',
            'account_name' => 'Branch A Account',
            'current_balance' => 1500,
        ])->assertCreated()->assertJsonPath('data.branch_id', $branchA->id)->json('data');

        $this->postJson('/api/v1/bank-accounts', [
            'branch_id' => $branchB->id,
            'bank_name' => 'Bank B',
            'account_number' => 'BR-B-001',
            'account_name' => 'Branch B Account',
            'current_balance' => 800,
        ])->assertCreated();

        $this->postJson('/api/v1/bank-accounts', [
            'bank_name' => 'Shared HO',
            'account_number' => 'HO-001',
            'account_name' => 'Head Office',
            'current_balance' => 400,
        ])->assertCreated()->assertJsonPath('data.branch_id', null);

        $this->getJson('/api/v1/bank-accounts?branch_id='.$branchA->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $accA['id']);

        $this->getJson('/api/v1/bank-accounts?branch_id=shared')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.account_number', 'HO-001');

        $this->postJson('/api/grn', [
            'branch_id' => $branchB->id,
            'supplier_invoice_no' => 'CASH-B',
            'payment_method' => 'CASH',
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 4, 'unit_price' => 50]],
        ])->assertCreated();

        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.total_balance', 2700)
            ->assertJsonPath('data.unassigned_bank_balance', 400)
            ->assertJsonPath('data.grn_cash_payments', 200)
            ->assertJsonPath('data.grn_cash_payments_by_branch.'.$branchB->id, 200)
            ->assertJsonPath('data.branch_summary.0.bank_balance', 1500)
            ->assertJsonPath('data.branch_summary.1.bank_balance', 800)
            ->assertJsonPath('data.branch_summary.1.grn_cash_payments', 200);

        $this->putJson('/api/v1/bank-accounts/'.$accA['id'], ['branch_id' => $branchB->id])
            ->assertOk()
            ->assertJsonPath('data.branch_id', $branchB->id);
    }

    public function test_grn_active_bank_accounts_and_validation_enforce_branch_scope(): void
    {
        $data = $this->fixture();
        $branchA = $data['branch'];
        $branchB = Branch::create(['name' => 'South', 'code' => 'SOUTH']);

        $accA = BankAccount::create([
            'branch_id' => $branchA->id,
            'bank_name' => 'Branch A Bank',
            'account_name' => 'Branch A',
            'account_number' => 'GRN-A-1',
            'currency' => 'LKR',
            'is_active' => true,
            'current_balance' => 1000,
        ]);
        $accB = BankAccount::create([
            'branch_id' => $branchB->id,
            'bank_name' => 'Branch B Bank',
            'account_name' => 'Branch B',
            'account_number' => 'GRN-B-1',
            'currency' => 'LKR',
            'is_active' => true,
            'current_balance' => 1000,
        ]);

        $this->getJson('/api/v1/bank-accounts/active?branch_id='.$branchA->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $accA->id);

        $this->getJson('/api/v1/bank-accounts/active?branch_id='.$branchB->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $accB->id);

        $this->postJson('/api/grn', [
            'branch_id' => $branchB->id,
            'supplier_invoice_no' => 'WRONG-BRANCH-BANK',
            'payment_method' => 'BANK',
            'bank_account_id' => $accA->id,
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 2, 'unit_price' => 50]],
        ])->assertUnprocessable()->assertJsonValidationErrors('bank_account_id');

        $this->postJson('/api/grn', [
            'branch_id' => $branchB->id,
            'supplier_invoice_no' => 'RIGHT-BRANCH-BANK',
            'payment_method' => 'BANK',
            'bank_account_id' => $accB->id,
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 2, 'unit_price' => 50]],
        ])->assertCreated()->assertJsonPath('data.bank_account_id', $accB->id);
    }

    public function test_rep_registration_and_update_support_two_phone_numbers(): void
    {
        $data = $this->fixture();

        $created = $this->postJson('/api/reps', [
            'name' => 'Two Phone Rep',
            'email' => 'twophone@example.com',
            'phone' => '0771112233',
            'secondary_phone' => '0712223344',
            'rep_code' => 'DSR-TWO',
            'branch_id' => $data['branch']->id,
            'assigned_route_id' => $data['route']->id,
        ])->assertCreated()
            ->assertJsonPath('data.phone', '0771112233')
            ->assertJsonPath('data.secondary_phone', '0712223344')
            ->json('data');

        $this->postJson('/api/reps', [
            'name' => 'Duplicate Secondary Rep',
            'email' => 'dupsec@example.com',
            'phone' => '0774445566',
            'secondary_phone' => '0774445566',
            'rep_code' => 'DSR-DUP',
            'branch_id' => $data['branch']->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('secondary_phone');

        $this->putJson('/api/reps/'.$created['id'], [
            'secondary_phone' => '0759998877',
        ])->assertOk()->assertJsonPath('data.secondary_phone', '0759998877');

        $this->putJson('/api/reps/'.$created['id'], [
            'secondary_phone' => '',
        ])->assertOk()->assertJsonPath('data.secondary_phone', null);
    }

    public function test_agent_can_manage_branch_admins_and_branch_admin_sees_only_their_branch(): void
    {
        $data = $this->fixture();
        $branchA = $data['branch'];
        $branchB = Branch::create(['name' => 'Branch B', 'code' => 'BRB']);
        $routeB = Route::create(['branch_id' => $branchB->id, 'route_name' => 'Route B', 'route_code' => 'RTB']);
        $repB = User::factory()->create(['role' => 'DSR_REP']);
        DsrProfile::create([
            'user_id' => $repB->id,
            'rep_code' => 'REPB',
            'branch_id' => $branchB->id,
            'assigned_route_id' => $routeB->id,
            'dsr_status' => 'ACTIVE',
        ]);
        $shopB = Shop::create(['route_id' => $routeB->id, 'shop_code' => 'SB1', 'shop_name' => 'Shop B', 'created_by' => $repB->id]);

        $bankA = BankAccount::create([
            'branch_id' => $branchA->id,
            'bank_name' => 'Bank A',
            'account_name' => 'Acct A',
            'account_number' => 'BA-1',
            'currency' => 'LKR',
            'is_active' => true,
            'current_balance' => 1000,
        ]);
        $bankB = BankAccount::create([
            'branch_id' => $branchB->id,
            'bank_name' => 'Bank B',
            'account_name' => 'Acct B',
            'account_number' => 'BB-1',
            'currency' => 'LKR',
            'is_active' => true,
            'current_balance' => 2500,
        ]);

        // Agent creates a Branch Admin for Branch B
        $createdAdmin = $this->postJson('/api/branch-admins', [
            'name' => 'Branch B Manager',
            'phone' => '0779990001',
            'branch_id' => $branchB->id,
            'password' => 'secret123',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'BRANCH_ADMIN')
            ->assertJsonPath('data.branch_id', $branchB->id)
            ->json('data');

        $this->getJson('/api/branch-admins')->assertOk()->assertJsonCount(1, 'data');

        // Agent can still see both branches, both reps, and both bank accounts
        $this->getJson('/api/branches')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/reps')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/bank-accounts')->assertOk()->assertJsonCount(2, 'data');

        // Branch Admin logs in via /api/login
        $loginResponse = $this->postJson('/api/login', [
            'phone' => '0779990001',
            'password' => 'secret123',
        ])->assertOk()
            ->assertJsonPath('data.user.role', 'BRANCH_ADMIN')
            ->assertJsonPath('data.user.branch_id', $branchB->id);
        $this->assertNotEmpty($loginResponse->json('data.token'));

        // Act as Branch B Admin
        $branchAdmin = User::findOrFail($createdAdmin['id']);
        Sanctum::actingAs($branchAdmin);

        // Read scopes: only Branch B data is returned
        $this->getJson('/api/branches')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $branchB->id);
        $this->getJson('/api/reps')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $repB->id);
        $this->getJson('/api/routes')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $routeB->id);
        $this->getJson('/api/shops')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shopB->id);
        $this->getJson('/api/v1/bank-accounts')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $bankB->id);
        $this->getJson('/api/v1/bank-accounts-summary')->assertOk()->assertJsonPath('data.total_balance', 2500);

        // Cross-branch & global-admin actions are blocked with 403
        $this->getJson('/api/branch-admins')->assertForbidden();
        $this->postJson('/api/branches', ['name' => 'New', 'code' => 'NEW'])->assertForbidden();
        $this->getJson('/api/branches/'.$branchA->id)->assertForbidden();
        $this->getJson('/api/reps/'.$data['rep']->id)->assertForbidden();
        $this->getJson('/api/v1/bank-accounts/'.$bankA->id)->assertForbidden();
        $this->postJson('/api/grn', [
            'branch_id' => $branchA->id,
            'supplier_invoice_no' => 'INV-X',
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 1, 'unit_price' => 50]],
        ])->assertForbidden();

        // Branch B GRN succeeds
        $this->postJson('/api/grn', [
            'branch_id' => $branchB->id,
            'supplier_invoice_no' => 'INV-B',
            'payment_method' => 'BANK',
            'bank_account_id' => $bankB->id,
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 2, 'unit_price' => 50]],
        ])->assertCreated();

        // Agent can update/deactivate the branch admin
        Sanctum::actingAs($data['agent']);
        $this->putJson('/api/branch-admins/'.$branchAdmin->id, ['status' => 'INACTIVE'])
            ->assertOk()->assertJsonPath('data.status', 'INACTIVE');
    }

    public function test_credit_shops_endpoint_filters_by_branch_route_and_rep_and_supports_settlement(): void
    {
        $data = $this->fixture();
        $branchA = $data['branch'];
        $routeA = $data['route'];
        $repA = $data['rep'];

        $branchB = Branch::create(['name' => 'Galle Branch', 'code' => 'GAL']);
        $routeB = Route::create(['branch_id' => $branchB->id, 'route_name' => 'Galle Coastal', 'route_code' => 'GC-1']);
        $repB = User::factory()->create(['role' => 'DSR_REP', 'name' => 'Rep Galle']);
        DsrProfile::create([
            'user_id' => $repB->id,
            'rep_code' => 'REPG',
            'branch_id' => $branchB->id,
            'assigned_route_id' => $routeB->id,
            'dsr_status' => 'ACTIVE',
        ]);

        $shopZero = Shop::create(['route_id' => $routeA->id, 'shop_code' => 'SZ', 'shop_name' => 'Paid Shop', 'current_credit_balance' => 0]);
        $shopA = Shop::create(['route_id' => $routeA->id, 'shop_code' => 'SA', 'shop_name' => 'Branch A Credit Shop', 'current_credit_balance' => 500, 'created_by' => $repA->id]);
        $shopB = Shop::create(['route_id' => $routeB->id, 'shop_code' => 'SB', 'shop_name' => 'Branch B Credit Shop', 'current_credit_balance' => 900, 'created_by' => $repB->id]);

        Sale::create(['sale_code' => 'CRD-A', 'shop_id' => $shopA->id, 'rep_id' => $repA->id, 'sale_date' => now(), 'payment_due_date' => '2026-12-05', 'total_amount' => 500, 'due_amount' => 500, 'payment_type' => 'CREDIT', 'status' => 'COMPLETED']);
        Sale::create(['sale_code' => 'CRD-B', 'shop_id' => $shopB->id, 'rep_id' => $repB->id, 'sale_date' => now(), 'payment_due_date' => '2026-12-08', 'total_amount' => 900, 'due_amount' => 900, 'payment_type' => 'CREDIT', 'status' => 'COMPLETED']);

        $this->getJson('/api/v1/shops/credit')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $shopB->id)
            ->assertJsonPath('data.0.branch_id', $branchB->id)
            ->assertJsonPath('data.0.rep_id', $repB->id)
            ->assertJsonPath('data.0.due_date', '2026-12-08');

        $this->getJson('/api/v1/shops/credit?branch_id='.$branchA->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shopA->id);
        $this->getJson('/api/v1/shops/credit?route_id='.$routeB->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shopB->id);
        $this->getJson('/api/v1/shops/credit?rep_id='.$repA->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shopA->id);

        $this->getJson('/api/v1/shops/'.$shopA->id.'/credit-sales')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sale_code', 'CRD-A');

        // Settle full balance of Shop A
        $this->postJson('/api/shops/'.$shopA->id.'/settle-credit', ['amount' => 500])
            ->assertOk()
            ->assertJsonPath('data.current_credit_balance', 0);

        $this->getJson('/api/v1/shops/credit')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $shopB->id);

        // Branch Admin for Branch B cannot inspect Shop A credit sales
        $branchAdminB = User::factory()->create(['role' => 'BRANCH_ADMIN', 'branch_id' => $branchB->id, 'status' => 'ACTIVE']);
        Sanctum::actingAs($branchAdminB);
        $this->getJson('/api/v1/shops/'.$shopA->id.'/credit-sales')->assertNotFound();
        $this->getJson('/api/v1/shops/credit')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shopB->id);
    }

    public function test_bank_account_summary_calculates_current_cash_in_hand_per_branch(): void
    {
        $data = $this->fixture();
        $branchA = $data['branch'];
        $branchB = Branch::create(['name' => 'Branch B', 'code' => 'BRB']);
        $routeB = Route::create(['branch_id' => $branchB->id, 'route_name' => 'Route B', 'route_code' => 'RTB']);
        $repB = User::factory()->create(['role' => 'DSR_REP']);
        DsrProfile::create([
            'user_id' => $repB->id,
            'rep_code' => 'REPB',
            'branch_id' => $branchB->id,
            'assigned_route_id' => $routeB->id,
            'dsr_status' => 'ACTIVE',
        ]);
        $shopB = Shop::create(['route_id' => $routeB->id, 'shop_code' => 'SB', 'shop_name' => 'Shop B', 'created_by' => $repB->id]);

        $bankA = BankAccount::create([
            'branch_id' => $branchA->id,
            'bank_name' => 'Bank A',
            'account_name' => 'Acct A',
            'account_number' => 'CA-1',
            'currency' => 'LKR',
            'is_active' => true,
            'current_balance' => 1000,
        ]);

        // Branch A: +600 cash sale, +150 cash credit collection, -200 cash GRN, -100 safe deposit to bank => 450
        $saleA = Sale::create([
            'sale_code' => 'CASH-A',
            'shop_id' => $data['shop']->id,
            'rep_id' => $data['rep']->id,
            'branch_id' => $branchA->id,
            'sale_date' => now(),
            'payment_type' => 'CASH',
            'status' => 'COMPLETED',
            'total_amount' => 600,
            'paid_amount' => 600,
            'due_amount' => 0,
        ]);
        SalePayment::create([
            'sale_id' => $saleA->id,
            'collected_by' => $data['rep']->id,
            'payment_type' => 'CASH',
            'amount' => 600,
            'payment_date' => now(),
            'status' => 'CONFIRMED',
        ]);

        $creditSaleA = Sale::create([
            'sale_code' => 'CRED-A',
            'shop_id' => $data['shop']->id,
            'rep_id' => $data['rep']->id,
            'branch_id' => $branchA->id,
            'sale_date' => now()->subDay(),
            'payment_type' => 'CREDIT',
            'status' => 'COMPLETED',
            'total_amount' => 150,
            'paid_amount' => 0,
            'due_amount' => 150,
        ]);
        $data['shop']->update(['current_credit_balance' => 150]);
        $this->postJson('/api/shops/'.$data['shop']->id.'/settle-credit', ['amount' => 150])->assertOk();

        $this->postJson('/api/grn', [
            'branch_id' => $branchA->id,
            'supplier_invoice_no' => 'CASH-GRN-A',
            'payment_method' => 'CASH',
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 4, 'unit_price' => 50]],
        ])->assertCreated();

        $this->postJson('/api/v1/bank-deposits', [
            'bank_account_id' => $bankA->id,
            'amount' => 100,
            'slip_reference' => 'SAFE-DEP-1',
        ])->assertCreated();

        // Branch B: +400 cash sale => 400
        $saleB = Sale::create([
            'sale_code' => 'CASH-B',
            'shop_id' => $shopB->id,
            'rep_id' => $repB->id,
            'branch_id' => $branchB->id,
            'sale_date' => now(),
            'payment_type' => 'CASH',
            'status' => 'COMPLETED',
            'total_amount' => 400,
            'paid_amount' => 400,
            'due_amount' => 0,
        ]);
        SalePayment::create([
            'sale_id' => $saleB->id,
            'collected_by' => $repB->id,
            'payment_type' => 'CASH',
            'amount' => 400,
            'payment_date' => now(),
            'status' => 'CONFIRMED',
        ]);

        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.current_cash_in_hand', 850)
            ->assertJsonPath('data.current_cash_in_hand_by_branch.'.$branchA->id, 450)
            ->assertJsonPath('data.current_cash_in_hand_by_branch.'.$branchB->id, 400)
            ->assertJsonPath('data.branch_summary.0.cash_sales_collected', 600)
            ->assertJsonPath('data.branch_summary.0.credit_cash_collected', 150)
            ->assertJsonPath('data.branch_summary.0.grn_cash_payments', 200)
            ->assertJsonPath('data.branch_summary.0.cash_deposited_to_bank', 100)
            ->assertJsonPath('data.branch_summary.0.current_cash_in_hand', 450)
            ->assertJsonPath('data.branch_summary.1.current_cash_in_hand', 400);

        $branchAdminA = User::factory()->create(['role' => 'BRANCH_ADMIN', 'branch_id' => $branchA->id, 'status' => 'ACTIVE']);
        Sanctum::actingAs($branchAdminA);
        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.current_cash_in_hand', 450)
            ->assertJsonCount(1, 'data.branch_summary');
    }

    public function test_branch_creation_and_update_persist_opening_cash_in_hand_in_summary(): void
    {
        $this->fixture();

        $created = $this->postJson('/api/branches', [
            'name' => 'Badulla Hub',
            'code' => 'BDL',
            'address' => 'Main Road',
            'opening_cash_in_hand' => 25000.50,
        ])->assertCreated()
            ->assertJsonPath('data.opening_cash_in_hand', '25000.50')
            ->json('data');

        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.current_cash_in_hand', 25000.5)
            ->assertJsonPath('data.current_cash_in_hand_by_branch.'.$created['id'], 25000.5)
            ->assertJsonPath('data.branch_summary.1.opening_cash_in_hand', 25000.5)
            ->assertJsonPath('data.branch_summary.1.current_cash_in_hand', 25000.5);

        $this->putJson('/api/branches/'.$created['id'], [
            'opening_cash_in_hand' => 30000,
        ])->assertOk()->assertJsonPath('data.opening_cash_in_hand', '30000.00');

        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.current_cash_in_hand_by_branch.'.$created['id'], 30000);
    }

    public function test_cash_deposit_with_source_branch_id_deducts_that_branch_cash_regardless_of_target_bank_branch(): void
    {
        $data = $this->fixture();
        $branchA = $data['branch'];
        $branchA->update(['opening_cash_in_hand' => 10000]);
        $sharedBank = BankAccount::create([
            'branch_id' => null,
            'bank_name' => 'Head Office BOC',
            'account_name' => 'Central Treasury',
            'account_number' => 'HO-999',
            'currency' => 'LKR',
            'is_active' => true,
            'current_balance' => 1000,
        ]);

        $this->postJson('/api/v1/bank-deposits', [
            'branch_id' => $branchA->id,
            'bank_account_id' => $sharedBank->id,
            'amount' => 3500,
            'slip_reference' => 'DEP-HO-1',
        ])->assertCreated()
            ->assertJsonPath('data.deposit.branch_id', $branchA->id)
            ->assertJsonPath('data.updated_balance', 4500);

        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.current_cash_in_hand_by_branch.'.$branchA->id, 6500)
            ->assertJsonPath('data.branch_summary.0.cash_deposited_to_bank', 3500)
            ->assertJsonPath('data.branch_summary.0.current_cash_in_hand', 6500);
    }

    public function test_branch_admin_multi_branch_assignment_and_isolation(): void
    {
        $data = $this->fixture();
        $branchA = $data['branch'];
        $branchB = Branch::create(['name' => 'Galle Hub', 'code' => 'GAL', 'opening_cash_in_hand' => 5000]);
        $branchC = Branch::create(['name' => 'Jaffna Hub', 'code' => 'JAF', 'opening_cash_in_hand' => 7000]);

        $created = $this->postJson('/api/v1/branch-admins', [
            'name' => 'Multi Branch Admin',
            'phone' => '0775551111',
            'password' => 'secret123',
            'branch_ids' => [$branchA->id, $branchB->id],
        ])->assertCreated()
            ->assertJsonPath('data.branch_id', $branchA->id)
            ->assertJsonPath('data.branch_ids.0', $branchA->id)
            ->assertJsonPath('data.branch_ids.1', $branchB->id)
            ->json('data');

        $admin = User::findOrFail($created['id']);

        // Update assignment to Branch B & C, dropping Branch A
        $this->putJson('/api/v1/branch-admins/'.$admin->id, [
            'branch_ids' => [$branchB->id, $branchC->id],
        ])->assertOk()
            ->assertJsonPath('data.branch_id', $branchB->id)
            ->assertJsonPath('data.branch_ids.0', $branchB->id)
            ->assertJsonPath('data.branch_ids.1', $branchC->id);

        // Re-assign Branch A & B for login & access tests
        $this->putJson('/api/v1/branch-admins/'.$admin->id, [
            'branch_ids' => [$branchA->id, $branchB->id],
        ])->assertOk();

        Sanctum::actingAs($admin->fresh());

        // Auth token check exposes all assigned branches
        $this->getJson('/api/check-token')
            ->assertOk()
            ->assertJsonCount(2, 'data.user.branches')
            ->assertJsonPath('data.user.branch_ids.0', $branchA->id)
            ->assertJsonPath('data.user.branch_ids.1', $branchB->id);

        // Branches listing sees A & B only, never C
        $visibleIds = collect($this->getJson('/api/branches')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($branchA->id, $visibleIds);
        $this->assertContains($branchB->id, $visibleIds);
        $this->assertNotContains($branchC->id, $visibleIds);

        // Route creation succeeds in both assigned branches and is forbidden in C
        $this->postJson('/api/routes', [
            'branch_id' => $branchB->id,
            'route_name' => 'Galle Town',
        ])->assertCreated()->assertJsonPath('data.branchId', $branchB->id);

        $this->postJson('/api/routes', [
            'branch_id' => $branchC->id,
            'route_name' => 'Jaffna Town',
        ])->assertForbidden();

        // Cash deposit allowed for assigned branch B and deducts branch B cash
        $bankB = BankAccount::create([
            'branch_id' => $branchB->id,
            'bank_name' => 'BOC Galle',
            'account_name' => 'Galle Branch',
            'account_number' => 'GAL-001',
            'currency' => 'LKR',
            'is_active' => true,
            'current_balance' => 1000,
        ]);
        $this->postJson('/api/v1/bank-deposits', [
            'branch_id' => $branchB->id,
            'bank_account_id' => $bankB->id,
            'amount' => 1200,
        ])->assertCreated()
            ->assertJsonPath('data.deposit.branch_id', $branchB->id)
            ->assertJsonPath('data.updated_balance', 2200);

        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.current_cash_in_hand_by_branch.'.$branchB->id, 3800);
    }

    public function test_branch_admin_section_permissions_persist_and_enforce_access(): void
    {
        $data = $this->fixture();
        $branch = $data['branch'];

        $created = $this->postJson('/api/v1/branch-admins', [
            'name' => 'Scoped Perm Admin',
            'phone' => '0778889999',
            'password' => 'secret123',
            'branch_ids' => [$branch->id],
            'permissions' => ['dashboard', 'dsr-audit'],
        ])->assertCreated()
            ->assertJsonPath('data.permissions.0', 'dashboard')
            ->assertJsonPath('data.permissions.1', 'dsr-audit')
            ->json('data');

        $admin = User::findOrFail($created['id']);
        Sanctum::actingAs($admin);

        // Allowed section reads/token check succeed
        $this->getJson('/api/check-token')
            ->assertOk()
            ->assertJsonPath('data.user.permissions.0', 'dashboard')
            ->assertJsonPath('data.user.permissions.1', 'dsr-audit');
        $this->getJson('/api/v1/daily-settlements')->assertOk();

        // Restricted sections (grn, payroll, cash-bank) are blocked
        $this->getJson('/api/grn')->assertForbidden();
        $this->getJson('/api/payroll')->assertForbidden();
        $this->postJson('/api/v1/bank-deposits', [
            'branch_id' => $branch->id,
            'bank_account_id' => 999,
            'amount' => 100,
        ])->assertForbidden();

        // Central Agent updates permissions to add cash-bank
        Sanctum::actingAs($data['agent']);
        $this->putJson('/api/v1/branch-admins/'.$admin->id, [
            'permissions' => ['dashboard', 'dsr-audit', 'cash-bank'],
        ])->assertOk()
            ->assertJsonCount(3, 'data.permissions');

        Sanctum::actingAs($admin->fresh());
        $this->getJson('/api/v1/bank-accounts')->assertOk();
        $this->getJson('/api/payroll')->assertForbidden();
    }

    public function test_only_central_agent_can_edit_grn(): void
    {
        $data = $this->fixture();
        $grnId = $this->postJson('/api/grn', [
            'branch_id' => $data['branch']->id,
            'supplier_invoice_no' => 'AGENT-EDIT-1',
            'items' => [['item_id' => $data['item']->id, 'quantity_received' => 5, 'unit_price' => 50]],
        ])->assertCreated()->json('data.id');

        $branchAdmin = User::create([
            'name' => 'Branch Officer',
            'email' => 'grnofficer@sundaram.lk',
            'phone' => '0770001122',
            'password' => Hash::make('secret123'),
            'role' => 'BRANCH_ADMIN',
            'branch_id' => $data['branch']->id,
            'permissions' => ['grn'],
            'status' => 'ACTIVE',
        ]);
        $branchAdmin->syncBranches([$data['branch']->id]);

        Sanctum::actingAs($branchAdmin);
        $this->putJson('/api/grn/'.$grnId, ['notes' => 'Branch admin attempt'])->assertForbidden();

        Sanctum::actingAs($data['agent']);
        $this->putJson('/api/grn/'.$grnId, ['notes' => 'Agent updated'])
            ->assertOk()
            ->assertJsonPath('data.notes', 'Agent updated');
    }

    public function test_payroll_additional_adjustments_with_descriptions_calculate_net_payable(): void
    {
        $data = $this->fixture();

        $response = $this->postJson('/api/payroll', [
            'referrer_id' => $data['rep']->id,
            'pay_period' => '2026-11',
            'basic_salary' => 40000,
            'bike_allowance' => 5000,
            'fuel_allowance' => 3000,
            'fuel_advances' => 1000,
            'epf_etf_deduction' => 2000,
            'adjustments' => [
                ['type' => 'INCREASE', 'description' => 'Attendance & Field Bonus', 'amount' => 4500.50],
                ['type' => 'DECREASE', 'description' => 'Shortage / Damage Recovery', 'amount' => 1500.25],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.additional_additions', 4500.5)
            ->assertJsonPath('data.additional_deductions', 1500.25)
            ->assertJsonPath('data.total_deductions', 4500.25)
            ->assertJsonPath('data.net_payable', 48000.25);

        $this->assertCount(2, $response->json('data.adjustments'));
        $this->assertSame('Attendance & Field Bonus', $response->json('data.adjustments.0.description'));
    }

    public function test_rep_advances_support_partial_and_full_recovery_and_draft_reversal(): void
    {
        $data = $this->fixture();

        $adv1 = $this->postJson('/api/rep-advances', [
            'referrer_id' => $data['rep']->id,
            'advance_date' => '2026-11-02',
            'amount' => 5000,
            'description' => 'Bike service advance',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'OUTSTANDING')
            ->assertJsonPath('data.remaining_amount', 5000)
            ->json('data.id');

        $adv2 = $this->postJson('/api/rep-advances', [
            'referrer_id' => $data['rep']->id,
            'advance_date' => '2026-11-10',
            'amount' => 3000,
            'description' => 'Personal cash advance',
        ])->assertCreated()->json('data.id');

        // Over-recovery (> 8000) rejected
        $this->postJson('/api/payroll', [
            'referrer_id' => $data['rep']->id,
            'pay_period' => '2026-11',
            'basic_salary' => 45000,
            'advance_recovery' => 9000,
        ])->assertUnprocessable();

        // Partial ("little payment") recovery of 6000 -> clears adv1 (5000) + 1000 of adv2
        $payroll1 = $this->postJson('/api/payroll', [
            'referrer_id' => $data['rep']->id,
            'pay_period' => '2026-11',
            'basic_salary' => 45000,
            'advance_recovery' => 6000,
        ])->assertCreated()
            ->assertJsonPath('data.advance_recovery', 6000)
            ->assertJsonPath('data.net_payable', 39000)
            ->json('data.id');

        $this->getJson('/api/rep-advances?referrer_id='.$data['rep']->id)
            ->assertOk()
            ->assertJsonPath('data.0.status', 'PARTIAL')
            ->assertJsonPath('data.0.remaining_amount', 2000)
            ->assertJsonPath('data.1.status', 'RECOVERED')
            ->assertJsonPath('data.1.remaining_amount', 0);

        // Cannot delete partially recovered advance
        $this->deleteJson('/api/rep-advances/'.$adv2)->assertUnprocessable();

        // Recover remaining 2000 (full balance) next month
        $payroll2 = $this->postJson('/api/payroll', [
            'referrer_id' => $data['rep']->id,
            'pay_period' => '2026-12',
            'basic_salary' => 45000,
            'advance_recovery' => 2000,
        ])->assertCreated()
            ->assertJsonPath('data.net_payable', 43000)
            ->json('data.id');

        $this->getJson('/api/rep-advances?referrer_id='.$data['rep']->id)
            ->assertOk()
            ->assertJsonPath('data.0.status', 'RECOVERED')
            ->assertJsonPath('data.0.remaining_amount', 0);

        // Deleting DRAFT payroll2 reverses the 2000 recovery back to PARTIAL
        $this->deleteJson('/api/payroll/'.$payroll2)->assertOk();
        $this->getJson('/api/rep-advances?referrer_id='.$data['rep']->id)
            ->assertOk()
            ->assertJsonPath('data.0.status', 'PARTIAL')
            ->assertJsonPath('data.0.remaining_amount', 2000);

        // Deleting DRAFT payroll1 restores both advances cleanly
        $this->deleteJson('/api/payroll/'.$payroll1)->assertOk();
        $this->deleteJson('/api/rep-advances/'.$adv1)->assertOk();
    }

    public function test_expenses_deduct_branch_cash_and_bank_balances_and_reverse_on_edit_or_delete(): void
    {
        $data = $this->fixture();
        $branch = $data['branch'];
        $branch->update(['opening_cash_in_hand' => 10000]);
        $bank = $this->account('EXP-BANK', 5000);

        // 1. CASH expense reduces branch current cash in hand
        $cashExpId = $this->postJson('/api/expenses', [
            'branch_id' => $branch->id,
            'category' => 'UTILITIES',
            'title' => 'Branch Electricity',
            'payment_method' => 'CASH',
            'amount' => 1250.50,
            'reference_no' => 'BILL-101',
        ])->assertCreated()
            ->assertJsonPath('data.payment_method', 'CASH')
            ->json('data.id');

        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.expense_cash_payments_by_branch.'.$branch->id, 1250.5)
            ->assertJsonPath('data.current_cash_in_hand_by_branch.'.$branch->id, 8749.5);

        // 2. BANK expense deducts bank balance and idempotent retry returns the same record
        $reqKey = (string) Str::uuid();
        $bankExpId = $this->postJson('/api/expenses', [
            'request_key' => $reqKey,
            'branch_id' => $branch->id,
            'category' => 'RENT',
            'title' => 'Hub Monthly Rent',
            'payment_method' => 'BANK',
            'bank_account_id' => $bank->id,
            'amount' => 2000,
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/expenses', [
            'request_key' => $reqKey,
            'branch_id' => $branch->id,
            'category' => 'RENT',
            'title' => 'Hub Monthly Rent',
            'payment_method' => 'BANK',
            'bank_account_id' => $bank->id,
            'amount' => 2000,
        ])->assertCreated()->assertJsonPath('data.id', $bankExpId);
        $this->assertEquals(3000, $bank->fresh()->current_balance);

        // 3. OTHER expense does not touch cash or bank
        $this->postJson('/api/expenses', [
            'branch_id' => $branch->id,
            'category' => 'MISC',
            'title' => 'Director Petty Card',
            'payment_method' => 'OTHER',
            'amount' => 450,
        ])->assertCreated();

        // 4. Editing CASH -> BANK and deleting reverses bank & cash cleanly
        $this->putJson('/api/expenses/'.$cashExpId, [
            'payment_method' => 'BANK',
            'bank_account_id' => $bank->id,
            'amount' => 1000,
        ])->assertOk();
        $this->assertEquals(2000, $bank->fresh()->current_balance);
        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.current_cash_in_hand_by_branch.'.$branch->id, 10000);

        $this->deleteJson('/api/expenses/'.$bankExpId)->assertOk();
        $this->assertEquals(4000, $bank->fresh()->current_balance);
    }

    public function test_branch_admin_payroll_and_advances_work_and_remain_isolated_from_branch_admins(): void
    {
        $data = $this->fixture();
        $branch = $data['branch'];

        $adminData = $this->postJson('/api/v1/branch-admins', [
            'name' => 'Kandy Branch Admin',
            'phone' => '0774443322',
            'password' => 'secret123',
            'branch_ids' => [$branch->id],
            'permissions' => ['dashboard', 'payroll'],
        ])->assertCreated()->json('data');

        $adminId = (int) $adminData['id'];

        // Central agent can issue salary advance to branch admin
        $advance = $this->postJson('/api/rep-advances', [
            'referrer_id' => $adminId,
            'advance_date' => '2026-12-02',
            'amount' => 10000,
            'description' => 'Festival advance',
        ])->assertCreated()
            ->assertJsonPath('data.referrer_id', $adminId)
            ->assertJsonPath('data.referrer.role', 'BRANCH_ADMIN')
            ->assertJsonPath('data.branch_id', $branch->id)
            ->json('data');

        // Central agent can generate payroll for branch admin with partial advance recovery
        $payroll = $this->postJson('/api/payroll', [
            'referrer_id' => $adminId,
            'pay_period' => '2026-12',
            'basic_salary' => 75000,
            'bike_allowance' => 0,
            'fuel_allowance' => 5000,
            'earned_commission' => 0,
            'advance_recovery' => 4000,
            'adjustments' => [
                ['type' => 'INCREASE', 'description' => 'Branch Target Bonus', 'amount' => 5000],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.referrer_id', $adminId)
            ->assertJsonPath('data.referrer.role', 'BRANCH_ADMIN')
            ->assertJsonPath('data.net_payable', 81000)
            ->json('data');

        $this->assertDatabaseHas('rep_advances', [
            'id' => $advance['id'],
            'recovered_amount' => 4000,
            'status' => 'PARTIAL',
        ]);

        // Logged-in Branch Admin cannot view or modify Branch Admin payrolls/advances
        Sanctum::actingAs(User::findOrFail($adminId));

        $payrollIds = collect($this->getJson('/api/payroll')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($payroll['id'], $payrollIds);

        $advanceIds = collect($this->getJson('/api/rep-advances')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($advance['id'], $advanceIds);

        $this->postJson('/api/payroll', [
            'referrer_id' => $adminId,
            'pay_period' => '2027-01',
            'basic_salary' => 90000,
        ])->assertForbidden();

        $this->putJson('/api/payroll/'.$payroll['id'], [
            'payment_status' => 'APPROVED',
        ])->assertForbidden();

        $this->postJson('/api/rep-advances', [
            'referrer_id' => $adminId,
            'amount' => 2000,
        ])->assertForbidden();
    }

    public function test_payroll_disbursement_deducts_cash_or_bank_or_other(): void
    {
        $data = $this->fixture();
        $branch = $data['branch'];
        $branch->update(['opening_cash_in_hand' => 50000]);
        $bank = $this->account('SAL-BANK', 30000);

        $adminId = (int) $this->postJson('/api/v1/branch-admins', [
            'name' => 'Galle Branch Admin',
            'phone' => '0779998877',
            'password' => 'secret123',
            'branch_ids' => [$branch->id],
        ])->assertCreated()->json('data.id');

        // 1. CASH disbursement reduces branch cash in hand
        $pCashId = $this->postJson('/api/payroll', [
            'referrer_id' => $data['rep']->id,
            'pay_period' => '2026-12',
            'basic_salary' => 15000,
        ])->assertCreated()->json('data.id');
        $this->putJson('/api/payroll/'.$pCashId, ['payment_status' => 'APPROVED'])->assertOk();
        $this->putJson('/api/payroll/'.$pCashId, [
            'payment_status' => 'DISBURSED',
            'payment_method' => 'CASH',
            'payment_branch_id' => $branch->id,
            'payment_reference' => 'CSH-001',
        ])->assertOk()
            ->assertJsonPath('data.payment_method', 'CASH')
            ->assertJsonPath('data.payment_branch_id', $branch->id);

        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.payroll_cash_payments_by_branch.'.$branch->id, 15000)
            ->assertJsonPath('data.current_cash_in_hand_by_branch.'.$branch->id, 35000);

        // 2. BANK disbursement deducts selected bank account balance and rejects insufficient funds
        $pTooBigId = $this->postJson('/api/payroll', [
            'referrer_id' => $data['rep']->id,
            'pay_period' => '2027-01',
            'basic_salary' => 45000,
        ])->assertCreated()->json('data.id');
        $this->putJson('/api/payroll/'.$pTooBigId, ['payment_status' => 'APPROVED'])->assertOk();
        $this->putJson('/api/payroll/'.$pTooBigId, [
            'payment_status' => 'DISBURSED',
            'payment_method' => 'BANK',
            'bank_account_id' => $bank->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('bank_account_id');
        $this->assertEquals(30000, $bank->fresh()->current_balance);

        $pBankId = $this->postJson('/api/payroll', [
            'referrer_id' => $adminId,
            'pay_period' => '2026-12',
            'basic_salary' => 20000,
        ])->assertCreated()->json('data.id');
        $this->putJson('/api/payroll/'.$pBankId, ['payment_status' => 'APPROVED'])->assertOk();
        $this->putJson('/api/payroll/'.$pBankId, [
            'payment_status' => 'DISBURSED',
            'payment_method' => 'BANK',
            'payment_branch_id' => $branch->id,
            'bank_account_id' => $bank->id,
            'payment_reference' => 'TXN-SAL-2',
        ])->assertOk()
            ->assertJsonPath('data.payment_method', 'BANK')
            ->assertJsonPath('data.bank_account_id', $bank->id);
        $this->assertEquals(10000, $bank->fresh()->current_balance);

        // Re-sending DISBURSED cannot double-deduct bank balance
        $this->putJson('/api/payroll/'.$pBankId, ['payment_status' => 'DISBURSED'])->assertOk();
        $this->assertEquals(10000, $bank->fresh()->current_balance);

        // 2b. Central admin can pay a branch rep from another branch / HQ bank account when payment_branch_id is null
        $hqBranch = Branch::create(['name' => 'Head Office', 'code' => 'HQ', 'location' => 'Colombo', 'status' => 'ACTIVE']);
        $hqBank = BankAccount::create([
            'branch_id' => $hqBranch->id,
            'bank_name' => 'HQ Salary Bank',
            'account_number' => 'HQ-900',
            'account_name' => 'HQ Payroll Account',
            'account_type' => 'CURRENT',
            'opening_balance' => 50000,
            'current_balance' => 50000,
            'currency' => 'LKR',
            'is_active' => true,
        ]);
        $pHqBankId = $this->postJson('/api/payroll', [
            'referrer_id' => $data['rep']->id,
            'pay_period' => '2027-02',
            'basic_salary' => 12000,
        ])->assertCreated()->json('data.id');
        $this->putJson('/api/payroll/'.$pHqBankId, ['payment_status' => 'APPROVED'])->assertOk();
        $this->putJson('/api/payroll/'.$pHqBankId, [
            'payment_status' => 'DISBURSED',
            'payment_method' => 'BANK',
            'payment_branch_id' => null,
            'bank_account_id' => $hqBank->id,
        ])->assertOk()
            ->assertJsonPath('data.bank_account_id', $hqBank->id)
            ->assertJsonPath('data.payment_branch_id', $hqBranch->id);
        $this->assertEquals(38000, $hqBank->fresh()->current_balance);

        // 3. OTHER disbursement leaves both cash and bank untouched
        $this->putJson('/api/payroll/'.$pTooBigId, [
            'payment_status' => 'DISBURSED',
            'payment_method' => 'OTHER',
        ])->assertOk()->assertJsonPath('data.payment_method', 'OTHER');
        $this->assertEquals(10000, $bank->fresh()->current_balance);
        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.current_cash_in_hand_by_branch.'.$branch->id, 35000);
    }

    public function test_daily_settlement_tracks_reviewer_name_and_role_on_approve_and_reject(): void
    {
        $data = $this->fixture();
        $branch = $data['branch'];
        $agent = $data['agent'];
        $rep = $data['rep'];

        $branchAdminData = $this->postJson('/api/v1/branch-admins', [
            'name' => 'Gampaha Supervisor',
            'phone' => '0771239876',
            'password' => 'secret123',
            'branch_ids' => [$branch->id],
            'permissions' => ['dsr-audit'],
        ])->assertCreated()->json('data');
        $branchAdmin = User::findOrFail($branchAdminData['id']);

        // Rep submits a daily settlement
        Sanctum::actingAs($rep);
        $settlementId = $this->postJson('/api/v1/daily-settlement', [
            'date' => '2026-12-05',
            'notes' => 'End of day sheet',
        ])->assertCreated()->json('data.id');

        // Branch admin rejects it -> audited_by, auditor, audited_by_name, audited_by_role are recorded
        Sanctum::actingAs($branchAdmin);
        $this->postJson('/api/v1/daily-settlements/'.$settlementId.'/status', [
            'status' => 'REJECTED',
            'notes' => 'Cash short by LKR 500',
        ])->assertOk()
            ->assertJsonPath('data.status', 'REJECTED')
            ->assertJsonPath('data.audited_by', $branchAdmin->id)
            ->assertJsonPath('data.audited_by_name', 'Gampaha Supervisor')
            ->assertJsonPath('data.audited_by_role', 'BRANCH_ADMIN');

        // Rep history & admin list both include the rejector details
        Sanctum::actingAs($rep);
        $this->getJson('/api/v1/mobile/daily-settlement/history')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'REJECTED')
            ->assertJsonPath('data.0.audited_by_name', 'Gampaha Supervisor')
            ->assertJsonPath('data.0.audited_by_role', 'BRANCH_ADMIN');

        // Rep resubmits -> clears old audit reviewer while status returns to SUBMITTED
        $this->postJson('/api/v1/daily-settlement', [
            'date' => '2026-12-05',
            'notes' => 'Fixed cash',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'SUBMITTED')
            ->assertJsonPath('data.audited_by', null);

        // Central Agent approves -> records agent as approver
        Sanctum::actingAs($agent);
        $this->postJson('/api/v1/daily-settlements/'.$settlementId.'/status', [
            'status' => 'APPROVED',
            'notes' => 'Verified ok',
        ])->assertOk()
            ->assertJsonPath('data.status', 'APPROVED')
            ->assertJsonPath('data.audited_by', $agent->id)
            ->assertJsonPath('data.audited_by_name', $agent->name)
            ->assertJsonPath('data.audited_by_role', $agent->role);

        $this->getJson('/api/v1/daily-settlements')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'APPROVED')
            ->assertJsonPath('data.0.audited_by_name', $agent->name)
            ->assertJsonPath('data.0.audited_by_role', $agent->role);

        // Branch admin approves a second settlement, then Central Agent performs final approval on it
        Sanctum::actingAs($rep);
        $secondId = $this->postJson('/api/v1/daily-settlement', [
            'date' => '2026-12-06',
            'notes' => 'Second sheet',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($branchAdmin);
        $this->postJson('/api/v1/daily-settlements/'.$secondId.'/status', [
            'status' => 'APPROVED',
            'notes' => 'Branch checked',
        ])->assertOk()
            ->assertJsonPath('data.audited_by', $branchAdmin->id)
            ->assertJsonPath('data.audited_by_role', 'BRANCH_ADMIN');

        Sanctum::actingAs($agent);
        $this->postJson('/api/v1/daily-settlements/'.$secondId.'/status', [
            'status' => 'APPROVED',
            'notes' => 'Central Agent final sign-off',
        ])->assertOk()
            ->assertJsonPath('data.status', 'APPROVED')
            ->assertJsonPath('data.audited_by', $agent->id)
            ->assertJsonPath('data.audited_by_name', $agent->name)
            ->assertJsonPath('data.audited_by_role', $agent->role)
            ->assertJsonPath('data.notes', 'Central Agent final sign-off');
    }

    public function test_system_activity_log_captures_model_changes_and_enforces_scoping(): void
    {
        $data = $this->fixture();
        $branchA = $data['branch'];
        $branchB = Branch::create(['name' => 'Matara Hub', 'code' => 'MAT', 'location' => 'Matara', 'status' => 'ACTIVE']);

        // Creating an item and updating it should automatically log CREATED and UPDATED entries
        $item = Item::create([
            'item_code' => 'ACT-1',
            'item_name' => 'Activity Test SIM',
            'unit' => 'pcs',
            'purchase_price' => 100,
            'selling_price' => 120,
            'agent_margin' => 20,
            'status' => 'ACTIVE',
        ]);
        $item->update(['selling_price' => 130]);

        $this->getJson('/api/v1/activity-logs?module=ITEM&search=ACT-1')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.action', 'UPDATED')
            ->assertJsonPath('data.0.changes.before.selling_price', '120.00')
            ->assertJsonPath('data.0.changes.after.selling_price', '130.00')
            ->assertJsonPath('data.1.action', 'CREATED');

        // Branch admin without activity-logs permission is forbidden; with permission sees only assigned branch/own actions
        $branchAdmin = User::create([
            'name' => 'Matara Supervisor',
            'phone' => '0775551234',
            'password' => 'secret123',
            'role' => 'BRANCH_ADMIN',
            'branch_id' => $branchB->id,
            'permissions' => ['dashboard'],
            'status' => 'ACTIVE',
        ]);
        $branchAdmin->branches()->sync([$branchB->id]);

        Sanctum::actingAs($branchAdmin);
        $this->getJson('/api/v1/activity-logs')->assertForbidden();

        $branchAdmin->update(['permissions' => ['dashboard', 'activity-logs']]);
        Expense::create([
            'expense_code' => 'EXP-A',
            'branch_id' => $branchA->id,
            'title' => 'Galle Fuel',
            'category' => 'Fuel',
            'amount' => 1500,
            'payment_method' => 'CASH',
            'expense_date' => '2026-12-19',
            'status' => 'RECORDED',
            'created_by' => $data['agent']->id,
        ]);
        Expense::create([
            'expense_code' => 'EXP-B',
            'branch_id' => $branchB->id,
            'title' => 'Matara Fuel',
            'category' => 'Fuel',
            'amount' => 2500,
            'payment_method' => 'CASH',
            'expense_date' => '2026-12-19',
            'status' => 'RECORDED',
            'created_by' => $branchAdmin->id,
        ]);

        $logs = $this->getJson('/api/v1/activity-logs?module=EXPENSE')->assertOk()->json('data');
        $this->assertCount(1, $logs);
        $this->assertSame('EXP-B', $logs[0]['subject_label']);
    }

    public function test_targets_support_per_item_monthly_targets_and_live_item_achievements(): void
    {
        $data = $this->fixture();
        $item2 = Item::create([
            'name' => 'Second Item',
            'code' => 'ITEM2',
            'category_id' => $data['item']->category_id,
            'purchase_price' => 120,
            'selling_price' => 250,
            'status' => 'ACTIVE',
        ]);

        $response = $this->postJson('/api/targets', [
            'referrer_id' => $data['rep']->id,
            'target_month' => '2026-12',
            'item_lines' => [
                ['item_id' => $data['item']->id, 'target_qty' => 20],
                ['item_id' => $item2->id, 'target_qty' => 10],
            ],
            'notes' => 'Per-item quota',
        ])->assertCreated();

        // 20 * 100 + 10 * 250 = 4500, total units = 30
        $response->assertJsonPath('data.target_units', 30)
            ->assertJsonPath('data.target_amount', 4500)
            ->assertJsonCount(2, 'data.item_lines');

        $completedSale = Sale::create([
            'sale_code' => 'TARGET-ITEM-1',
            'rep_id' => $data['rep']->id,
            'shop_id' => $data['shop']->id,
            'sale_date' => '2026-12-10',
            'status' => 'COMPLETED',
            'total_amount' => 1000,
        ]);
        \App\Models\SaleItem::create([
            'sale_id' => $completedSale->id,
            'item_id' => $data['item']->id,
            'quantity' => 5,
            'unit_price' => 100,
            'discount' => 0,
            'subtotal' => 500,
        ]);
        \App\Models\SaleItem::create([
            'sale_id' => $completedSale->id,
            'item_id' => $item2->id,
            'quantity' => 2,
            'unit_price' => 250,
            'discount' => 0,
            'subtotal' => 500,
        ]);

        $cancelledSale = Sale::create([
            'sale_code' => 'TARGET-ITEM-CANCELLED',
            'rep_id' => $data['rep']->id,
            'shop_id' => $data['shop']->id,
            'sale_date' => '2026-12-11',
            'status' => 'CANCELLED',
            'total_amount' => 500,
        ]);
        \App\Models\SaleItem::create([
            'sale_id' => $cancelledSale->id,
            'item_id' => $data['item']->id,
            'quantity' => 4,
            'unit_price' => 100,
            'discount' => 0,
            'subtotal' => 400,
        ]);

        $list = $this->getJson('/api/targets?month=2026-12')
            ->assertOk()
            ->assertJsonPath('data.0.achieved_units', 7)
            ->assertJsonPath('data.0.achieved_amount', 1000);
        $this->assertSame(5, $list->json('data.0.item_lines.0.achieved_qty'));
        $this->assertSame(2, $list->json('data.0.item_lines.1.achieved_qty'));

        Sanctum::actingAs($data['rep']);
        $this->getJson('/api/v1/mobile/target?target_month=2026-12')
            ->assertOk()
            ->assertJsonPath('goals.monthly_target_units', 30)
            ->assertJsonPath('goals.monthly_achieved_units', 7)
            ->assertJsonCount(2, 'goals.item_breakdown');
    }

    public function test_dsr_bank_cash_credit_and_cheque_are_staged_until_agent_approves_settlement(): void
    {
        $data = $this->fixture();
        $account = $this->account('GATE-1', 1000);
        $account->update(['branch_id' => $data['branch']->id]);

        $repStock = RepStock::create(['rep_id' => $data['rep']->id, 'status' => 'APPROVED', 'total_value' => 2000]);
        AcceptedRequestItem::create(['rep_stock_id' => $repStock->id, 'item_id' => $data['item']->id,
            'batch_number' => 'GATE-B1', 'quantity' => 20]);

        // Prior posted shop credit of 400
        Sale::create([
            'sale_code' => 'OLD-CREDIT-1',
            'rep_id' => $data['rep']->id,
            'shop_id' => $data['shop']->id,
            'branch_id' => $data['branch']->id,
            'sale_date' => now()->subDays(2),
            'payment_type' => 'CREDIT',
            'status' => 'COMPLETED',
            'ledger_status' => 'POSTED',
            'posted_at' => now()->subDays(2),
            'total_amount' => 400,
            'paid_amount' => 0,
            'due_amount' => 400,
        ]);
        $data['shop']->update(['current_credit_balance' => 400]);

        $branchAdmin = User::factory()->create([
            'role' => 'BRANCH_ADMIN',
            'branch_id' => $data['branch']->id,
            'status' => 'ACTIVE',
        ]);

        // DSR creates a split sale (300 cash, 250 bank transfer, 150 cheque, 200 credit = 900)
        $today = now()->format('Y-m-d');
        Sanctum::actingAs($data['rep']);
        $this->postJson('/api/v1/mobile/sales', [
            'shop_id' => $data['shop']->id,
            'sale_date' => $today,
            'payment_type' => 'SPLIT',
            'items' => [['item_id' => $data['item']->id, 'quantity' => 9, 'unit_price' => 100]],
            'payments' => [
                ['payment_type' => 'CASH', 'amount' => 300],
                ['payment_type' => 'ONLINE', 'amount' => 250, 'bank_account_id' => $account->id, 'reference_number' => 'TXN-250'],
                ['payment_type' => 'CHEQUE', 'amount' => 150, 'reference_number' => 'CHQ-150'],
                ['payment_type' => 'CREDIT', 'amount' => 200],
            ],
        ])->assertCreated();

        // DSR collects 100 against the older shop credit & deposits 150 cash into branch bank
        $this->postJson('/api/v1/mobile/shops/'.$data['shop']->id.'/settle-credit', ['amount' => 100])->assertOk();
        $this->postJson('/api/v1/mobile/cash-deposits', [
            'bank_account_id' => $account->id,
            'amount' => 150,
            'date' => $today,
            'slip_reference' => 'DSR-SLIP-150',
        ])->assertCreated();

        // Submit Daily DSR Settlement
        $settlementId = $this->postJson('/api/v1/mobile/daily-settlement', ['date' => $today])
            ->assertCreated()
            ->json('data.id');

        // BEFORE Agent approval: bank balance & shop credit must remain untouched, and live cash/cheques exclude pending amounts
        $this->assertEquals(1000, (float) $account->fresh()->current_balance);
        $this->assertEquals(400, (float) $data['shop']->fresh()->current_credit_balance);

        // Even after Branch Admin approval, amounts must stay staged until Central Agent approves
        Sanctum::actingAs($branchAdmin);
        $this->postJson('/api/v1/daily-settlements/'.$settlementId.'/status', ['status' => 'APPROVED'])
            ->assertOk()
            ->assertJsonPath('data.is_agent_approved', false)
            ->assertJsonPath('data.is_financial_posted', false);

        $this->assertEquals(1000, (float) $account->fresh()->current_balance);
        $this->assertEquals(400, (float) $data['shop']->fresh()->current_credit_balance);

        Sanctum::actingAs($data['agent']);
        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.current_cash_in_hand', 0)
            ->assertJsonPath('data.cheques_collected', 0)
            ->assertJsonPath('data.pending_settlement_totals.sheets_count', 1)
            ->assertJsonPath('data.pending_settlement_totals.cash', 300)
            ->assertJsonPath('data.pending_settlement_totals.credit_collected', 100)
            ->assertJsonPath('data.pending_settlement_totals.bank_deposits', 150)
            ->assertJsonPath('data.pending_settlement_totals.bank_transfers', 250)
            ->assertJsonPath('data.pending_settlement_totals.credit_issued', 200)
            ->assertJsonPath('data.pending_settlement_totals.cheques', 150);

        // Central Agent approves -> posts Bank (+250 + 150 = 1400), Shop Credit (+200 - 100 = 500), Cash (300 + 100 - 150 = 250), Cheques (150)
        $this->postJson('/api/v1/daily-settlements/'.$settlementId.'/status', ['status' => 'APPROVED'])
            ->assertOk()
            ->assertJsonPath('data.is_agent_approved', true)
            ->assertJsonPath('data.is_financial_posted', true);

        $this->assertEquals(1400, (float) $account->fresh()->current_balance);
        $this->assertEquals(500, (float) $data['shop']->fresh()->current_credit_balance);

        $this->getJson('/api/v1/bank-accounts-summary')
            ->assertOk()
            ->assertJsonPath('data.current_cash_in_hand', 250)
            ->assertJsonPath('data.cheques_collected', 150)
            ->assertJsonPath('data.pending_settlement_totals.sheets_count', 0);

        // Repeating Agent approval is strictly idempotent
        $this->postJson('/api/v1/daily-settlements/'.$settlementId.'/status', ['status' => 'APPROVED'])->assertOk();
        $this->assertEquals(1400, (float) $account->fresh()->current_balance);
        $this->assertEquals(500, (float) $data['shop']->fresh()->current_credit_balance);
    }

    public function test_branch_admin_granular_cash_bank_sub_permissions_enforce_display_and_action_routes(): void
    {
        $data = $this->fixture();
        $account1 = $this->account('SUB-1', 500);
        $account1->update(['branch_id' => $data['branch']->id]);
        $account2 = $this->account('SUB-2', 200);
        $account2->update(['branch_id' => $data['branch']->id]);

        $deposit = DsrBankDeposit::create([
            'bank_account_id' => $account1->id,
            'branch_id' => $data['branch']->id,
            'rep_id' => $data['rep']->id,
            'deposit_date' => now(),
            'amount' => 100,
            'status' => 'CONFIRMED',
        ]);

        // Give Branch Admin only cash-in-hand view inside cash-bank (no deposit, transfer, manage-accounts, bank-transfers, verify-slips)
        $created = $this->postJson('/api/v1/branch-admins', [
            'name' => 'Restricted Cash Officer',
            'phone' => '0779988776',
            'password' => 'secret123',
            'branch_ids' => [$data['branch']->id],
            'permissions' => ['dashboard', 'cash-bank', 'cash-bank:cash-in-hand'],
        ])->assertCreated()->json('data');

        $admin = User::findOrFail($created['id']);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/bank-accounts-summary')->assertOk();
        $this->getJson('/api/v1/bank-deposits')->assertForbidden();
        $this->getJson('/api/v1/bank-transfers')->assertForbidden();
        $this->postJson('/api/v1/bank-accounts', [
            'branch_id' => $data['branch']->id,
            'bank_name' => 'Blocked Bank',
            'account_number' => 'BLK-1',
            'account_name' => 'Blocked',
        ])->assertForbidden();
        $this->postJson('/api/v1/bank-deposits', [
            'bank_account_id' => $account1->id,
            'branch_id' => $data['branch']->id,
            'amount' => 50,
        ])->assertForbidden();
        $this->postJson('/api/v1/fund-transfers', [
            'request_key' => (string) Str::uuid(),
            'from_bank_account_id' => $account1->id,
            'to_bank_account_id' => $account2->id,
            'amount' => 50,
        ])->assertForbidden();
        $this->postJson('/api/v1/bank-deposits/'.$deposit->id.'/status', ['status' => 'VERIFIED'])->assertForbidden();

        // Grant bank-transfers + deposit only
        Sanctum::actingAs($data['agent']);
        $this->putJson('/api/v1/branch-admins/'.$admin->id, [
            'permissions' => ['dashboard', 'cash-bank', 'cash-bank:cash-in-hand', 'cash-bank:bank-transfers', 'cash-bank:deposit'],
        ])->assertOk();

        Sanctum::actingAs($admin->fresh());
        $this->getJson('/api/v1/bank-deposits')->assertOk();
        $this->postJson('/api/v1/bank-deposits', [
            'bank_account_id' => $account1->id,
            'branch_id' => $data['branch']->id,
            'amount' => 50,
        ])->assertCreated();
        $this->postJson('/api/v1/bank-accounts', [
            'branch_id' => $data['branch']->id,
            'bank_name' => 'Still Blocked',
            'account_number' => 'BLK-2',
            'account_name' => 'Still Blocked',
        ])->assertForbidden();
        $this->postJson('/api/v1/fund-transfers', [
            'request_key' => (string) Str::uuid(),
            'from_bank_account_id' => $account1->id,
            'to_bank_account_id' => $account2->id,
            'amount' => 50,
        ])->assertForbidden();
    }

    public function test_mobile_credit_shops_and_invoices_reflect_pending_dsr_credit_and_collections(): void
    {
        $data = $this->fixture();
        $today = now()->format('Y-m-d');

        $repStock = RepStock::create(['rep_id' => $data['rep']->id, 'status' => 'APPROVED', 'total_value' => 1000]);
        AcceptedRequestItem::create([
            'rep_stock_id' => $repStock->id,
            'item_id' => $data['item']->id,
            'batch_number' => 'CRD-B1',
            'quantity' => 10,
        ]);

        // Rep creates a credit sale (300) on a shop with 0 posted credit balance
        Sanctum::actingAs($data['rep']);
        $this->postJson('/api/v1/mobile/sales', [
            'shop_id' => $data['shop']->id,
            'sale_date' => $today,
            'payment_type' => 'CREDIT',
            'payment_due_date' => now()->addDays(7)->format('Y-m-d'),
            'items' => [['item_id' => $data['item']->id, 'quantity' => 3, 'unit_price' => 100]],
        ])->assertCreated();

        // DB posted column stays 0 until Central Agent approves settlement
        $this->assertEquals(0.0, (float) $data['shop']->fresh()->current_credit_balance);

        // Mobile credit shops endpoint MUST immediately show the shop with effective balance 300
        $this->getJson('/api/v1/mobile/shops/credit')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $data['shop']->id)
            ->assertJsonPath('data.0.current_credit_balance', 300)
            ->assertJsonPath('data.0.effective_credit_balance', 300)
            ->assertJsonPath('data.0.posted_credit_balance', 0)
            ->assertJsonPath('data.0.pending_credit_issued', 300)
            ->assertJsonPath('data.0.pending_credit_collected', 0);

        // Credit sales endpoint must show the active pending credit invoice
        $this->getJson('/api/v1/mobile/shops/'.$data['shop']->id.'/credit-sales')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.due_amount', 300)
            ->assertJsonPath('data.0.paid_amount', 0)
            ->assertJsonPath('data.0.pending_collected_amount', 0);

        // Cancelled sale on same shop must never leak into credit sales
        Sale::create([
            'sale_code' => 'CANCELLED-CRD',
            'rep_id' => $data['rep']->id,
            'shop_id' => $data['shop']->id,
            'branch_id' => $data['branch']->id,
            'sale_date' => $today,
            'payment_type' => 'CREDIT',
            'status' => 'CANCELLED',
            'total_amount' => 500,
            'paid_amount' => 0,
            'due_amount' => 500,
        ]);
        $this->getJson('/api/v1/mobile/shops/'.$data['shop']->id.'/credit-sales')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Rep collects partial credit (120) before settlement approval
        $this->postJson('/api/v1/mobile/shops/'.$data['shop']->id.'/settle-credit', ['amount' => 120])
            ->assertOk()
            ->assertJsonPath('data.current_credit_balance', 180)
            ->assertJsonPath('data.pending_credit_issued', 300)
            ->assertJsonPath('data.pending_credit_collected', 120);

        $this->getJson('/api/v1/mobile/shops/credit')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.current_credit_balance', 180);

        $this->getJson('/api/v1/mobile/shops/'.$data['shop']->id.'/credit-sales')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.due_amount', 180)
            ->assertJsonPath('data.0.paid_amount', 120)
            ->assertJsonPath('data.0.pending_collected_amount', 120);

        // Rep collects remaining 180 -> shop disappears from credit list and credit sales
        $this->postJson('/api/v1/mobile/shops/'.$data['shop']->id.'/settle-credit', ['amount' => 180])
            ->assertOk()
            ->assertJsonPath('data.current_credit_balance', 0);

        $this->getJson('/api/v1/mobile/shops/credit')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/v1/mobile/shops/'.$data['shop']->id.'/credit-sales')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Over-collecting beyond remaining balance is rejected
        $this->postJson('/api/v1/mobile/shops/'.$data['shop']->id.'/settle-credit', ['amount' => 1])
            ->assertUnprocessable();

        // After settlement submission & Central Agent approval, DB balance stays 0 with no double-posting
        $settlementId = $this->postJson('/api/v1/mobile/daily-settlement', ['date' => $today])
            ->assertCreated()
            ->json('data.id');

        Sanctum::actingAs($data['agent']);
        $this->postJson('/api/v1/daily-settlements/'.$settlementId.'/status', ['status' => 'APPROVED'])
            ->assertOk()
            ->assertJsonPath('data.is_financial_posted', true);

        $this->assertEquals(0.0, (float) $data['shop']->fresh()->current_credit_balance);
        Sanctum::actingAs($data['rep']);
        $this->getJson('/api/v1/mobile/shops/credit')->assertOk()->assertJsonCount(0, 'data');
    }

}
