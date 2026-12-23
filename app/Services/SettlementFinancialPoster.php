<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\DailySettlement;
use App\Models\DsrBankDeposit;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SettlementFinancialPoster
{
    /**
     * Post all staged DSR financial records (Bank, Cash, Credit, Cheques)
     * into live agency balances exactly once upon Central Agent approval.
     */
    public function post(DailySettlement $settlement): DailySettlement
    {
        return DB::transaction(function () use ($settlement) {
            $lockedSettlement = DailySettlement::whereKey($settlement->id)->lockForUpdate()->firstOrFail();

            if ($lockedSettlement->financial_posted_at !== null) {
                return $lockedSettlement;
            }

            if ($lockedSettlement->rep_id) {
                User::whereKey($lockedSettlement->rep_id)->lockForUpdate()->first();
            }

            $repId = (int) $lockedSettlement->rep_id;
            $date = $lockedSettlement->settlement_date->format('Y-m-d');
            $now = now();

            // 1. Collect all pending Sales belonging to this rep & date (or already linked)
            $pendingSales = Sale::where('ledger_status', 'PENDING_SETTLEMENT')
                ->where(function ($q) use ($lockedSettlement, $repId, $date) {
                    $q->where('daily_settlement_id', $lockedSettlement->id);
                    if ($repId > 0) {
                        $q->orWhere(function ($sub) use ($repId, $date) {
                            $sub->where('rep_id', $repId)
                                ->whereDate('sale_date', $date);
                        });
                    }
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // 2. Collect all pending SalePayments (daily sales + credit collections on this date)
            $daySaleIds = Sale::where('rep_id', $repId)
                ->whereDate('sale_date', $date)
                ->pluck('id')
                ->all();

            $pendingPayments = SalePayment::with('sale')
                ->where('ledger_status', 'PENDING_SETTLEMENT')
                ->where(function ($q) use ($lockedSettlement, $repId, $date, $daySaleIds) {
                    $q->where('daily_settlement_id', $lockedSettlement->id);
                    if ($daySaleIds !== []) {
                        $q->orWhereIn('sale_id', $daySaleIds);
                    }
                    if ($repId > 0) {
                        $q->orWhere(function ($sub) use ($repId, $date) {
                            $sub->where('collected_by', $repId)
                                ->whereDate('payment_date', $date);
                        });
                    }
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // 3. Collect all pending DsrBankDeposits for this settlement or rep/date
            $pendingDeposits = DsrBankDeposit::where('ledger_status', 'PENDING_SETTLEMENT')
                ->where(function ($q) use ($lockedSettlement, $repId, $date) {
                    $q->where('daily_settlement_id', $lockedSettlement->id);
                    if ($repId > 0) {
                        $q->orWhere(function ($sub) use ($repId, $date) {
                            $sub->where('rep_id', $repId)
                                ->whereNull('daily_settlement_id')
                                ->whereDate('deposit_date', $date);
                        });
                    }
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Lock all impacted BankAccount rows and Shop rows in ascending ID order
            $bankIds = collect()
                ->merge($pendingPayments->pluck('bank_account_id'))
                ->merge($pendingDeposits->pluck('bank_account_id'))
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $lockedBanks = $bankIds !== []
                ? BankAccount::whereIn('id', $bankIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            $shopIds = collect()
                ->merge($pendingSales->pluck('shop_id'))
                ->merge($pendingPayments->map(fn ($p) => $p->sale?->shop_id))
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $lockedShops = $shopIds !== []
                ? Shop::whereIn('id', $shopIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            // Lock any extra sales touched by credit collection payments
            $extraSaleIds = $pendingPayments->pluck('sale_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->diff($pendingSales->pluck('id')->map(fn ($id) => (int) $id))
                ->unique()
                ->sort()
                ->values()
                ->all();

            $lockedExtraSales = $extraSaleIds !== []
                ? Sale::whereIn('id', $extraSaleIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            $allLockedSales = $pendingSales->keyBy('id')->union($lockedExtraSales);

            // A. Post pending credit issued on sales & mark sales as POSTED
            foreach ($pendingSales as $sale) {
                if ($sale->status === 'COMPLETED' && $sale->shop_id && (float) $sale->due_amount > 0) {
                    $shop = $lockedShops->get((int) $sale->shop_id);
                    $shop?->increment('current_credit_balance', (float) $sale->due_amount);
                }

                $sale->daily_settlement_id = $sale->daily_settlement_id ?: $lockedSettlement->id;
                $sale->ledger_status = 'POSTED';
                $sale->posted_at = $now;
                $sale->save();
            }

            // B. Post pending SalePayments (bank transfers, credit collections, cash, cheques)
            foreach ($pendingPayments as $payment) {
                $sale = $allLockedSales->get((int) $payment->sale_id) ?? $payment->sale;
                $isActiveSale = $sale ? $sale->status !== 'CANCELLED' : true;

                if ($isActiveSale && $payment->status !== 'REJECTED' && (float) $payment->amount > 0) {
                    // Bank account inflow for ONLINE / BANK_TRANSFER / CARD / CHEQUE with bank_account_id
                    if (!empty($payment->bank_account_id) && $payment->payment_type !== 'CREDIT') {
                        $bank = $lockedBanks->get((int) $payment->bank_account_id);
                        $bank?->increment('current_balance', (float) $payment->amount);
                    }

                    // Apply pending DSR credit collections to invoice due & shop credit balance
                    if ($payment->notes === 'Credit collection' && $sale) {
                        $amt = (float) $payment->amount;
                        $newPaid = round((float) $sale->paid_amount + $amt, 2);
                        $newDue = max(0.0, round((float) $sale->due_amount - $amt, 2));
                        $sale->update([
                            'paid_amount' => min((float) $sale->total_amount, $newPaid),
                            'due_amount' => $newDue,
                        ]);

                        if ($sale->shop_id) {
                            $shop = $lockedShops->get((int) $sale->shop_id);
                            if ($shop) {
                                $newShopBalance = max(0.0, round((float) $shop->current_credit_balance - $amt, 2));
                                $shop->update(['current_credit_balance' => $newShopBalance]);
                            }
                        }
                    }
                }

                $payment->daily_settlement_id = $payment->daily_settlement_id ?: $lockedSettlement->id;
                $payment->ledger_status = 'POSTED';
                $payment->posted_at = $now;
                $payment->save();
            }

            // C. Post pending DSR Cash-to-Bank deposits
            foreach ($pendingDeposits as $deposit) {
                if ($deposit->status !== 'REJECTED' && !empty($deposit->bank_account_id) && (float) $deposit->amount > 0) {
                    $bank = $lockedBanks->get((int) $deposit->bank_account_id);
                    $bank?->increment('current_balance', (float) $deposit->amount);
                }

                $deposit->daily_settlement_id = $deposit->daily_settlement_id ?: $lockedSettlement->id;
                $deposit->ledger_status = 'POSTED';
                $deposit->posted_at = $now;
                $deposit->save();
            }

            // D. Link any other day records without settlement FK for complete audit traceability
            if ($repId > 0) {
                Sale::where('rep_id', $repId)
                    ->whereDate('sale_date', $date)
                    ->whereNull('daily_settlement_id')
                    ->update(['daily_settlement_id' => $lockedSettlement->id]);

                DsrBankDeposit::where('rep_id', $repId)
                    ->whereDate('deposit_date', $date)
                    ->whereNull('daily_settlement_id')
                    ->update(['daily_settlement_id' => $lockedSettlement->id]);
            }

            $lockedSettlement->financial_posted_at = $now;
            $lockedSettlement->save();

            return $lockedSettlement;
        });
    }
}
