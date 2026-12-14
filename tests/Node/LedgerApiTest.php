<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

function ledgerKernel(): array
{
    [$kernel, $store] = KernelFactory::make('ledger');

    return [$kernel, $store];
}
function ledgerBody($response): array
{
    return json_decode($response->body, true);
}

test('ledger: balanced entries post, imbalance rejected, reversal works, trial balance holds', function () {
    [$kernel, $store] = ledgerKernel();

    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Treasurer","email":"treasurer@ledger.dev","password":"password123"}', 'ledger.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"Viewer","email":"viewer@ledger.dev","password":"password123","role":"user"}',
        'ledger.dev', [], null, $adminToken);
    $userToken = 'Bearer '.json_decode(
        $kernel->handle('POST', '/api/auth/login',
            '{"email":"viewer@ledger.dev","password":"password123"}', 'ledger.dev')->body, true)['token'];

    // Non-admin blocked
    expect($kernel->handle('GET', '/api/admin/ledger/accounts', '', 'ledger.dev', [], null, $userToken)->status)->toBe(403);

    // Chart of accounts
    foreach ([
        ['1000', 'Cash', 'asset'],
        ['1100', 'Loans Receivable', 'asset'],
        ['2000', 'Member Shares', 'equity'],
        ['3000', 'Interest Income', 'income'],
        ['4000', 'Loan Loss Expense', 'expense'],
    ] as [$code, $name, $type]) {
        expect($kernel->handle('POST', '/api/admin/ledger/accounts',
            json_encode(['code' => $code, 'name' => $name, 'type' => $type]),
            'ledger.dev', [], null, $adminToken)->status)->toBe(201);
    }

    // Disburse a $10,000 loan: DR Loans Receivable / CR Cash
    $entry = ledgerBody($kernel->handle('POST', '/api/admin/ledger/entries', json_encode([
        'memo' => 'Loan disbursement #1',
        'ref_type' => 'loan',
        'ref_id' => 'LN-001',
        'lines' => [
            ['account_code' => '1100', 'debit_cents' => 1000000],
            ['account_code' => '1000', 'credit_cents' => 1000000],
        ],
    ]), 'ledger.dev', [], null, $adminToken));
    expect($entry['id'])->toBeInt()->and($entry['lines'])->toHaveCount(2);

    // Imbalance rejected
    expect($kernel->handle('POST', '/api/admin/ledger/entries', json_encode([
        'memo' => 'bad',
        'lines' => [
            ['account_code' => '1100', 'debit_cents' => 100],
            ['account_code' => '1000', 'credit_cents' => 99],
        ],
    ]), 'ledger.dev', [], null, $adminToken)->status)->toBe(422);

    // Single-sided line rejected
    expect($kernel->handle('POST', '/api/admin/ledger/entries', json_encode([
        'memo' => 'bad2',
        'lines' => [
            ['account_code' => '1100', 'debit_cents' => 100, 'credit_cents' => 100],
            ['account_code' => '1000', 'credit_cents' => 100],
        ],
    ]), 'ledger.dev', [], null, $adminToken)->status)->toBe(422);

    // Interest payment received: DR Cash $500 / CR Interest Income $500
    ledgerBody($kernel->handle('POST', '/api/admin/ledger/entries', json_encode([
        'memo' => 'Interest payment LN-001',
        'ref_type' => 'loan_payment',
        'ref_id' => 'LN-001-P1',
        'lines' => [
            ['account_code' => '1000', 'debit_cents' => 50000],
            ['account_code' => '3000', 'credit_cents' => 50000],
        ],
    ]), 'ledger.dev', [], null, $adminToken));

    // Trial balance must balance
    $tb = ledgerBody($kernel->handle('GET', '/api/admin/ledger/trial-balance', '', 'ledger.dev', [], null, $adminToken));
    expect($tb['balanced'])->toBeTrue()
        ->and($tb['total_debits_cents'])->toBe($tb['total_credits_cents']);

    // Balances: Cash = -1000000+50000 debit-normal → -950000? cash debits 50000 credits 1000000 → -950000 (overdrawn, fine for test)
    // Loans Receivable = +1000000
    $lr = ledgerBody($kernel->handle('GET', '/api/admin/ledger/accounts/2/balance', '', 'ledger.dev', [], null, $adminToken));
    expect($lr['balance_cents'])->toBe(1000000);

    // Reverse the disbursement
    $rev = ledgerBody($kernel->handle('POST', "/api/admin/ledger/entries/{$entry['id']}/reverse",
        '{}', 'ledger.dev', [], null, $adminToken));
    expect($rev['reversing_entry_id'])->toBe($entry['id']);

    // After reversal LR balance = 0
    $lr2 = ledgerBody($kernel->handle('GET', '/api/admin/ledger/accounts/2/balance', '', 'ledger.dev', [], null, $adminToken));
    expect($lr2['balance_cents'])->toBe(0);

    // Entries by ref
    $byRef = ledgerBody($kernel->handle('GET', '/api/admin/ledger/entries', '',
        'ledger.dev', ['ref_type' => 'loan', 'ref_id' => 'LN-001'], null, $adminToken));
    expect($byRef['entries'])->toHaveCount(1);
});

test('amortization: exact-cent schedule sums to principal, zero-rate works', function () {
    [$kernel] = ledgerKernel();
    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Dir","email":"dir@fund.dev","password":"password123"}', 'ledger.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $bad = $kernel->handle('GET', '/api/admin/ledger/amortize', '', 'ledger.dev',
        ['principal_cents' => 0, 'apr_percent' => 5, 'term_months' => 12], null, $adminToken);
    expect($bad->status)->toBe(422);

    // $10,000 @ 6% APR, 12 months
    $r = ledgerBody($kernel->handle('GET', '/api/admin/ledger/amortize', '', 'ledger.dev',
        ['principal_cents' => 1000000, 'apr_percent' => 6, 'term_months' => 12], null, $adminToken));
    expect($r['schedule'])->toHaveCount(12)
        ->and($r['final_balance_cents'])->toBe(0)
        ->and($r['monthly_payment_cents'])->toBeGreaterThan(0);
    // Exactness: sum of principal portions == original principal
    $sumPrincipal = array_sum(array_column($r['schedule'], 'principal_cents'));
    $sumInterest = array_sum(array_column($r['schedule'], 'interest_cents'));
    expect($sumPrincipal)->toBe(1000000)
        ->and($r['total_interest_cents'])->toBe($sumInterest)
        ->and($r['total_paid_cents'])->toBe(1000000 + $sumInterest);
    // Payment consistency: every period's payment = principal + interest parts
    foreach ($r['schedule'] as $row) {
        expect($row['payment_cents'])->toBe($row['principal_cents'] + $row['interest_cents']);
    }

    // Zero APR: equal split, last period absorbs remainder
    $z = ledgerBody($kernel->handle('GET', '/api/admin/ledger/amortize', '', 'ledger.dev',
        ['principal_cents' => 100001, 'apr_percent' => 0, 'term_months' => 3], null, $adminToken));
    expect(array_sum(array_column($z['schedule'], 'principal_cents')))->toBe(100001)
        ->and(array_sum(array_column($z['schedule'], 'interest_cents')))->toBe(0);
});
