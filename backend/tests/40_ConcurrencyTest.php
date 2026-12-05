<?php
declare(strict_types=1);

/**
 * Payments posted at the same moment on different accounts (two cashiers) must all succeed with distinct, consecutive
 * payment numbers. Guards the locking read in DocumentNumber: with a plain read, a transaction that took its snapshot
 * before waiting for the institute lock reused a number and failed with a duplicate-key conflict.
 */
return [
    'simultaneous payments on different accounts get distinct consecutive numbers' => function (TestContext $t): void {
        $t->ensureFeeStructure();
        $accounts = [];
        for ($i = 0; $i < 6; $i++) {
            [, $enrollmentId] = $t->admit();
            $accounts[] = $t->feeAccount($enrollmentId);
        }
        $client = $t->as('admin_full');
        $multi = curl_multi_init();
        $handles = [];
        foreach ($accounts as $i => $account) {
            $handle = $client->postHandle($t->institute() . "/fee-accounts/{$account['account']['id']}/payments",
                $t->paymentBody($account, '250.00', sprintf('RB2-%04d', $i + 1)));
            curl_multi_add_handle($multi, $handle);
            $handles[] = $handle;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) curl_multi_select($multi);
        } while ($running && $status === CURLM_OK);

        $numbers = [];
        foreach ($handles as $handle) {
            $response = ApiClient::decode($handle, (string) curl_multi_getcontent($handle));
            $body = $t->status($response, 201, 'simultaneous payment');
            $numbers[] = (int) substr($body['payment_number'], 4);
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);
        sort($numbers);
        $t->same(range($numbers[0], $numbers[0] + 5), $numbers, 'six distinct consecutive numbers');
    },
];
