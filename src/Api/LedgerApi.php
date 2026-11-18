<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Double-entry general ledger (wildcard finance pillar).
 *
 * Immutable journal entries: every post must balance (Σdebits =
 * Σcredits) inside a single transaction; entries can never be edited
 * or deleted — corrections are reversing entries. Integer cents only,
 * no floats, so amortization math stays exact.
 *
 * Routes (all admin — the ledger is an operator surface):
 *   GET  /api/admin/ledger/accounts
 *   POST /api/admin/ledger/accounts            {code,name,type?,currency?}
 *   GET  /api/admin/ledger/entries[?ref_type&ref_id]
 *   GET  /api/admin/ledger/entries/{id}
 *   POST /api/admin/ledger/entries            {memo, ref_type?, ref_id?, lines:[{account_code|account_id, debit_cents|credit_cents, memo?}]}
 *   POST /api/admin/ledger/entries/{id}/reverse  {memo?}
 *   GET  /api/admin/ledger/trial-balance
 *   GET  /api/admin/ledger/accounts/{id}/balance
 */
final class LedgerApi
{
    private const ACCOUNT_TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    public function __construct(
        private readonly ContentStore $store,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $prefix = '/api/admin/ledger';
        if (! str_starts_with($path, $prefix)) {
            return $this->error('Not found.', 404);
        }
        $rest = substr($path, strlen($prefix));
        $rest = $rest === '' ? '/' : $rest;

        if ($actor === null || ! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
            return $this->error('Admin role required.', 403);
        }

        return match (true) {
            $rest === '/accounts' && $method === 'GET' => $this->ok(['accounts' => $this->store->ledgerAccounts()]),
            $rest === '/accounts' && $method === 'POST' => $this->createAccount($input),
            preg_match('#^/accounts/(\d+)/balance$#', $rest, $m) === 1 && $method === 'GET' => $this->ok($this->store->ledgerAccountBalance((int) $m[1])),
            $rest === '/entries' && $method === 'GET' => $this->ok([
                'entries' => $this->store->ledgerEntries(
                    isset($query['ref_type']) ? (string) $query['ref_type'] : null,
                    isset($query['ref_id']) ? (string) $query['ref_id'] : null,
                ),
            ]),
            $rest === '/entries' && $method === 'POST' => $this->postEntry($input, $actor),
            preg_match('#^/entries/(\d+)/reverse$#', $rest, $m) === 1 && $method === 'POST' => $this->reverse((int) $m[1], $input, $actor),
            preg_match('#^/entries/(\d+)$#', $rest, $m) === 1 && $method === 'GET' => $this->entryDetail((int) $m[1]),
            $rest === '/trial-balance' && $method === 'GET' => $this->ok($this->store->ledgerTrialBalance()),
            $rest === '/amortize' && $method === 'GET' => $this->amortize($query),
            default => $this->error('Not found.', 404),
        };
    }

    /**
     * Decimal-exact amortization preview — pure computation, no posting.
     * Integer-cent math throughout: monthly payment rounded half-up,
     * per-period interest rounded half-up, final period absorbs the
     * remainder so principal + interest always sum exactly to the
     * original principal. Query: principal_cents, apr_percent, term_months.
     */
    private function amortize(array $query): array
    {
        $principal = (int) ($query['principal_cents'] ?? 0);
        $apr = (float) ($query['apr_percent'] ?? -1);
        $months = (int) ($query['term_months'] ?? 0);
        if ($principal <= 0 || $apr < 0 || $months < 1 || $months > 600) {
            return $this->error('principal_cents>0, apr_percent>=0, 1<=term_months<=600 required.', 422);
        }

        $monthlyRate = $apr / 100 / 12;
        if ($monthlyRate == 0.0) {
            $payment = (int) ceil($principal / $months);
        } else {
            $factor = (1 + $monthlyRate) ** $months;
            $payment = (int) round($principal * $monthlyRate * $factor / ($factor - 1));
        }

        $balance = $principal;
        $schedule = [];
        $totalInterest = 0;
        for ($m = 1; $m <= $months; $m++) {
            $isLast = $m === $months;
            $interest = $isLast ? 0 : (int) round($balance * $monthlyRate);
            if ($isLast) {
                // Final payment: whatever remains of balance + accrued interest
                $interest = (int) round($balance * $monthlyRate);
                $principalPart = $balance;
                $paymentM = $principalPart + $interest;
            } else {
                $principalPart = min($payment - $interest, $balance);
                $paymentM = $principalPart + $interest;
            }
            $balance -= $principalPart;
            $totalInterest += $interest;
            $schedule[] = [
                'period' => $m,
                'payment_cents' => $paymentM,
                'principal_cents' => $principalPart,
                'interest_cents' => $interest,
                'balance_cents' => max(0, $balance),
            ];
        }

        return $this->ok([
            'principal_cents' => $principal,
            'apr_percent' => $apr,
            'term_months' => $months,
            'monthly_payment_cents' => $schedule[0]['payment_cents'],
            'total_interest_cents' => $totalInterest,
            'total_paid_cents' => $principal + $totalInterest,
            'final_balance_cents' => $schedule[$months - 1]['balance_cents'],
            'schedule' => $schedule,
        ]);
    }

    private function createAccount(array $input): array
    {
        $code = trim((string) ($input['code'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        $type = (string) ($input['type'] ?? 'asset');
        if ($code === '' || $name === '' || ! in_array($type, self::ACCOUNT_TYPES, true)) {
            return $this->error('code, name, and a valid type are required.', 422);
        }
        if ($this->store->ledgerAccountByCode($code) !== null) {
            return $this->error('Account code already exists.', 422);
        }
        $id = $this->store->createLedgerAccount(
            $code, $name, $type, (string) ($input['currency'] ?? 'CAD')
        );

        return $this->ok(['id' => $id], 201);
    }

    private function postEntry(array $input, ?array $actor): array
    {
        $memo = trim((string) ($input['memo'] ?? ''));
        $lines = $input['lines'] ?? null;
        if ($memo === '' || ! is_array($lines)) {
            return $this->error('memo and lines[] are required.', 422);
        }
        try {
            $id = $this->store->postLedgerEntry(
                $memo,
                $lines,
                isset($input['ref_type']) ? (string) $input['ref_type'] : null,
                isset($input['ref_id']) ? (string) $input['ref_id'] : null,
                $actor['user_id'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->ok($this->store->ledgerEntryWithLines($id), 201);
    }

    private function reverse(int $id, array $input, ?array $actor): array
    {
        try {
            $newId = $this->store->reverseLedgerEntry($id, $actor['user_id'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 404);
        }

        return $this->ok($this->store->ledgerEntryWithLines($newId), 201);
    }

    private function entryDetail(int $id): array
    {
        $entry = $this->store->ledgerEntryWithLines($id);
        if ($entry === null) {
            return $this->error('Entry not found.', 404);
        }

        return $this->ok($entry);
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /** @return array{status: int, body: mixed} */
    private function error(string $message, int $status): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
