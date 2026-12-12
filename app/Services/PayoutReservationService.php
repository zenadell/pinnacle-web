<?php

namespace App\Services;

use App\Models\Payout;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use DomainException;

class PayoutReservationService
{
    /**
     * Atomically reserve a user's wallet balance for a pending payout.
     * Repeated submissions cannot deduct the same payout twice.
     */
    public function reserve(string $transactionId, int $userId, array $attributes = []): Payout
    {
        return DB::transaction(function () use ($transactionId, $userId, $attributes) {
            $payout = Payout::where('trx_id', $transactionId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $payout->status !== 0) {
                throw new DomainException('This payout request was already submitted. Check your withdrawal history.');
            }

            $wallet = $payout->wallet_type ?: 'balance';
            if (!in_array($wallet, ['balance', 'interest_balance'], true)) {
                throw new InvalidArgumentException('The selected wallet is unavailable.');
            }

            $amount = (float) $payout->net_amount_in_base_currency;
            if (!is_finite($amount) || $amount <= 0) {
                throw new InvalidArgumentException('The payout amount is invalid.');
            }

            $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();
            if ((float) $user->{$wallet} < $amount) {
                throw new DomainException('Insufficient balance.');
            }

            $user->{$wallet} = (float) $user->{$wallet} - $amount;
            $user->save();

            $payout->fill($attributes);
            $payout->status = 1;
            $payout->save();

            return $payout->fresh(['user', 'method']);
        }, 3);
    }

    public function failAndRefund(string $transactionId, int $userId, string $reason): Payout
    {
        return DB::transaction(function () use ($transactionId, $userId, $reason) {
            $payout = Payout::where('trx_id', $transactionId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $payout->status === 3) {
                return $payout->fresh(['user', 'method']);
            }
            if ((int) $payout->status === 2) {
                // A late failure callback must never refund a payout already
                // confirmed as paid.
                return $payout->fresh(['user', 'method']);
            }

            // Status 6 is the legacy provider-failure state; earlier webhooks did
            // not return the reserved balance when setting it.
            if (!in_array((int) $payout->status, [1, 6], true)) {
                throw new DomainException('This payout is no longer awaiting provider processing.');
            }

            $wallet = $payout->wallet_type ?: 'balance';
            if (!in_array($wallet, ['balance', 'interest_balance'], true)) {
                throw new InvalidArgumentException('The payout wallet is invalid.');
            }

            $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $user->{$wallet} = (float) $user->{$wallet} + (float) $payout->net_amount_in_base_currency;
            $user->save();

            $payout->last_error = $reason;
            $payout->feedback = $reason;
            $payout->status = 3;
            $payout->save();

            return $payout->fresh(['user', 'method']);
        }, 3);
    }

    public function complete(int $payoutId): Payout
    {
        return DB::transaction(function () use ($payoutId) {
            $payout = Payout::whereKey($payoutId)->lockForUpdate()->firstOrFail();
            if ((int) $payout->status === 2) {
                return $payout->fresh(['user', 'method']);
            }
            if ((int) $payout->status !== 1) {
                throw new DomainException('This payout is not awaiting completion.');
            }

            if (!$payout->transactional()->exists()) {
                $transaction = new Transaction();
                $transaction->user_id = $payout->user_id;
                $transaction->amount = $payout->amount_in_base_currency;
                $transaction->charge = $payout->charge_in_base_currency;
                $transaction->trx_type = '-';
                $transaction->trx_id = $payout->trx_id;
                $transaction->remarks = 'Withdraw ' . optional($payout->method)->name;
                $payout->transactional()->save($transaction);
            }

            $payout->status = 2;
            $payout->save();
            return $payout->fresh(['user', 'method']);
        }, 3);
    }
}
