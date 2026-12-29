<?php

namespace Wslet\Whmcs;

/**
 * The one way a payment gets onto an invoice. The return page, the webhook
 * and the cron all call sync(): it asks Wslet for the payment, and only the
 * answer to that request decides.
 */
final class Recorder
{
    const RECORDED = 'recorded';
    const PENDING = 'pending';
    const EXPIRED = 'expired';
    const CLOSED = 'closed';
    const REVIEW = 'review';
    const BUSY = 'busy';
    const UNREACHABLE = 'unreachable';
    const RATE_LIMITED = 'rate_limited';
    const REFUSED = 'refused';
    const SKIPPED = 'skipped';

    /** An expired payment can still turn paid for one hour. */
    const REVIVAL_SECONDS = 3900;
    /** After that a late transfer can show up for seven days. */
    const LATE_SECONDS = 691200;
    /** A payment Wslet refuses to show is still tried for this long, so a corrected key brings it back. */
    const REFUSED_SECONDS = 2592000;
    /** A recording older than this, with no process behind it, is taken over. */
    const STALE_CLAIM_SECONDS = 900;

    private $settings;
    private $url;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
        $this->url = Settings::apiUrl();
    }

    public function client(string $mode): ApiClient
    {
        return new ApiClient($this->url, $this->settings->apiKey($mode));
    }

    /** Reads the payment from Wslet and acts on what it says. */
    public function sync($row): string
    {
        if ($row->state === PaymentStore::RECORDED) {
            return self::RECORDED;
        }
        if ($row->mode === Settings::TEST && !$this->settings->testMode()) {
            PaymentStore::update((int) $row->id, ['next_check_at' => time() + 3600]);

            return self::SKIPPED;
        }
        if ($this->settings->apiKey($row->mode) === '') {
            PaymentStore::update((int) $row->id, ['next_check_at' => time() + 3600]);
            $this->refused($row, 'The ' . $row->mode . ' API key is missing in the gateway settings.');

            return self::REFUSED;
        }

        $response = $this->client($row->mode)->payment((string) $row->pay_id);
        if (!$response->ok()) {
            return $this->notAnswered($row, $response);
        }

        return $this->apply($row, $response->body());
    }

    /** Cancels a payment nobody should pay any more, then acts on the result. */
    public function cancel($row): string
    {
        $response = $this->client($row->mode)->cancelPayment((string) $row->pay_id);
        if ($response->ok()) {
            return $this->apply($row, $response->body());
        }

        return $this->sync($row);
    }

    private function apply($row, array $payment): string
    {
        $status = isset($payment['status']) && is_string($payment['status']) ? $payment['status'] : '';
        PaymentStore::update((int) $row->id, [
            'remote_status' => substr($status, 0, 32),
            'checked_at' => time(),
        ]);

        switch ($status) {
            case 'paid':
                return $this->paid($row, $payment);

            case 'pending':
                PaymentStore::update((int) $row->id, ['next_check_at' => 0]);

                return self::PENDING;

            case 'expired':
                $age = time() - (int) $row->expires_at;
                if ($age > self::LATE_SECONDS) {
                    PaymentStore::move((int) $row->id, [PaymentStore::OPEN], ['state' => PaymentStore::CLOSED]);

                    return self::CLOSED;
                }
                PaymentStore::update((int) $row->id, ['next_check_at' => $age > self::REVIVAL_SECONDS ? time() + 43200 : 0]);

                return self::EXPIRED;

            case 'canceled':
                PaymentStore::move((int) $row->id, [PaymentStore::OPEN], ['state' => PaymentStore::CLOSED]);

                return self::CLOSED;

            case 'received_after_expiry':
                return $this->review(
                    $row,
                    [PaymentStore::OPEN, PaymentStore::CLOSED],
                    'late',
                    'Money received late',
                    'Money was received for invoice ' . $row->invoice_id . ' after payment ' . $row->pay_id . ' had expired. Open the payment in Wslet and choose what to do with it. If you accept it, add it to the invoice with ' . $row->pay_id . ' as the transaction ID.'
                );
        }

        PaymentStore::update((int) $row->id, ['next_check_at' => time() + 3600]);

        return self::PENDING;
    }

    private function paid($row, array $payment): string
    {
        $lock = Lock::acquire('record', (int) $row->invoice_id, 5);
        if ($lock === null) {
            return self::BUSY;
        }
        try {
            return $this->record((int) $row->id, $payment);
        } finally {
            $lock->release();
        }
    }

    /**
     * Runs under the invoice lock. The row is claimed first, then WHMCS is
     * searched for the transaction, and only then is the payment added.
     */
    private function record(int $id, array $payment): string
    {
        $row = PaymentStore::find($id);
        if ($row->state === PaymentStore::RECORDED) {
            return self::RECORDED;
        }

        $token = bin2hex(random_bytes(16));
        if ($row->state === PaymentStore::RECORDING) {
            if (Billing::hasTransaction($row->pay_id)) {
                return $this->markRecorded($row, (string) $row->claim_token, 'WHMCS stopped while it was adding the payment.');
            }
            if ((int) $row->claimed_at > time() - self::STALE_CLAIM_SECONDS) {
                return self::BUSY;
            }
            if (!PaymentStore::takeOver($id, (string) $row->claim_token, $token)) {
                return self::BUSY;
            }
        } else {
            $from = [PaymentStore::OPEN, PaymentStore::CLOSED];
            if ($row->state === PaymentStore::REVIEW && $row->notice === 'late') {
                $from[] = PaymentStore::REVIEW;
            }
            $claim = ['state' => PaymentStore::RECORDING, 'claim_token' => $token, 'claimed_at' => time(), 'next_check_at' => 0];
            if (!PaymentStore::move($id, $from, $claim)) {
                return $row->state === PaymentStore::REVIEW ? self::REVIEW : self::BUSY;
            }
        }

        if (Billing::hasTransaction($row->pay_id)) {
            return $this->markRecorded($row, $token);
        }

        $difference = $this->difference($row, $payment);
        if ($difference !== '') {
            return $this->reviewClaimed(
                $row,
                $token,
                'mismatch',
                'Payment does not match',
                'Payment ' . $row->pay_id . ' is paid at Wslet but its ' . $difference . ' is not what invoice ' . $row->invoice_id . ' asked for. Nothing was added to the invoice. If you add it by hand, use ' . $row->pay_id . ' as the transaction ID.'
            );
        }

        try {
            $invoice = Billing::invoice((int) $row->invoice_id);
            $obstacle = $this->obstacle($row, $invoice);
            if ($obstacle !== '') {
                return $this->reviewClaimed(
                    $row,
                    $token,
                    'not_added',
                    'Payment not added',
                    'Payment ' . $row->pay_id . ' (' . $row->invoice_amount . ' ' . $row->invoice_currency . ') was received for invoice ' . $row->invoice_id . ', but ' . $obstacle . '. Nothing was added. Refund the client, or add the payment by hand with ' . $row->pay_id . ' as the transaction ID.'
                );
            }

            if (!PaymentStore::holds($id, $token) || Billing::hasTransaction($row->pay_id)) {
                return self::BUSY;
            }
            Billing::addPayment((int) $row->invoice_id, $row->pay_id, $row->invoice_amount);
        } catch (\Throwable $e) {
            if (Billing::hasTransaction($row->pay_id)) {
                return $this->markRecorded($row, $token, $e->getMessage());
            }

            return $this->letGo($row, $token, $e->getMessage());
        }

        if (!Billing::hasTransaction($row->pay_id)) {
            return $this->letGo($row, $token, 'WHMCS did not save the transaction.');
        }

        return $this->markRecorded($row, $token);
    }

    /** @param string $interruption why WHMCS may not have finished the invoice, empty when it did */
    private function markRecorded($row, string $token, string $interruption = ''): string
    {
        if (!PaymentStore::finish((int) $row->id, $token, ['state' => PaymentStore::RECORDED, 'recorded_at' => time()])) {
            return self::RECORDED;
        }
        Billing::log($row->mode === Settings::TEST ? 'Successful (test mode)' : 'Successful', self::details($row));
        if ($interruption !== '') {
            Billing::alert(
                'Check the invoice',
                self::details($row) + ['Reason' => $interruption],
                'Payment ' . $row->pay_id . ' is on invoice ' . $row->invoice_id . ', but WHMCS was interrupted while adding it. Check that the invoice is paid and its services are active.',
                Billing::invoiceOwner((int) $row->invoice_id)
            );
        } elseif ($this->settings->acceptsOrders()) {
            Orders::acceptPaid((int) $row->invoice_id);
        }

        return self::RECORDED;
    }

    /** Gives the payment back so the next check tries again. */
    private function letGo($row, string $token, string $reason): string
    {
        $released = PaymentStore::finish((int) $row->id, $token, ['state' => PaymentStore::OPEN, 'next_check_at' => 0]);
        if ($released && PaymentStore::noticeOnce((int) $row->id, 'not_saved')) {
            Billing::alert(
                'Payment not saved yet',
                self::details($row) + ['Reason' => $reason],
                'Payment ' . $row->pay_id . ' for invoice ' . $row->invoice_id . ' is paid, but WHMCS could not save it. The next cron run tries again.'
            );
        }

        return self::BUSY;
    }

    /** What stops a confirmed payment from going onto its invoice, or an empty string. */
    private function obstacle($row, $invoice): string
    {
        if ($invoice === null) {
            return 'the invoice no longer exists';
        }
        if (!in_array($invoice['status'], ['Unpaid', 'Payment Pending', 'Collections'], true)) {
            return 'the invoice is ' . $invoice['status'];
        }
        if ($invoice['currency'] !== $row->invoice_currency) {
            return 'the currency of the client is now ' . $invoice['currency'];
        }

        return '';
    }

    /** The first value of the paid payment that is not what this module asked for, or an empty string. */
    private function difference($row, array $payment): string
    {
        $metadata = isset($payment['metadata']) && is_array($payment['metadata']) ? $payment['metadata'] : [];
        $expected = [
            'id' => [$row->pay_id, $payment['id'] ?? null],
            'mode' => [$row->mode === Settings::LIVE, $payment['livemode'] ?? null],
            'amount' => [(int) $row->amount, $payment['amount'] ?? null],
            'amount due' => [(int) $row->amount_due, $payment['amount_due'] ?? null],
            'received amount' => [(int) $row->amount_due, $payment['amount_received'] ?? null],
            'refunded amount' => [0, $payment['refunded_amount'] ?? null],
            'currency' => [$row->currency, $payment['currency'] ?? null],
            'reference' => [$row->merchant_reference, $payment['merchant_reference'] ?? null],
            'invoice number' => [(string) $row->invoice_id, $metadata['whmcs_invoice_id'] ?? null],
        ];
        foreach ($expected as $name => $pair) {
            if ($pair[0] !== $pair[1]) {
                return $name;
            }
        }

        return '';
    }

    private function review($row, array $from, string $code, string $result, string $message): string
    {
        if (PaymentStore::move((int) $row->id, $from, ['state' => PaymentStore::REVIEW, 'claim_token' => null, 'notice' => $code])) {
            Billing::alert($result, self::details($row), $message, Billing::invoiceOwner((int) $row->invoice_id));
        }

        return self::REVIEW;
    }

    /** The same, for a payment this process has claimed. */
    private function reviewClaimed($row, string $token, string $code, string $result, string $message): string
    {
        if (PaymentStore::finish((int) $row->id, $token, ['state' => PaymentStore::REVIEW, 'notice' => $code])) {
            Billing::alert($result, self::details($row), $message, Billing::invoiceOwner((int) $row->invoice_id));
        }

        return self::REVIEW;
    }

    private function notAnswered($row, ApiResponse $response): string
    {
        $values = ['checked_at' => time()];
        $result = self::UNREACHABLE;

        if ($response->status() === 429) {
            $result = self::RATE_LIMITED;
        } elseif (!$response->isInconclusive()) {
            $age = time() - (int) $row->expires_at;
            $values['next_check_at'] = time() + ($age > self::LATE_SECONDS ? 43200 : 1800);
            $result = self::REFUSED;
            $this->refused($row, $response->describe());
            if ($age > self::REFUSED_SECONDS) {
                PaymentStore::move((int) $row->id, [PaymentStore::OPEN], ['state' => PaymentStore::CLOSED]);
            }
        }
        PaymentStore::update((int) $row->id, $values);

        return $result;
    }

    /** One log line per payment, and one email a day however many payments are affected. */
    private function refused($row, string $reason): void
    {
        if (PaymentStore::noticeOnce((int) $row->id, 'refused')) {
            Billing::log('Payment cannot be checked', self::details($row) + ['Reason' => $reason]);
        }
        if (PaymentStore::firstTime('refused_' . $row->mode . '_' . gmdate('Ymd'), '1')) {
            Billing::alert(
                'Payments cannot be checked',
                self::details($row) + ['Reason' => $reason],
                'Wslet does not show the payments of this site, so paid invoices may stay unpaid. Check the ' . $row->mode . ' API key in the gateway settings. Reason: ' . $reason
            );
        }
    }

    public static function details($row): array
    {
        return [
            'Invoice' => (int) $row->invoice_id,
            'Payment' => (string) $row->pay_id,
            'Mode' => (string) $row->mode,
            'Invoice amount' => $row->invoice_amount . ' ' . $row->invoice_currency,
            'Amount in minor units' => $row->amount . ' ' . $row->currency,
            'Rate' => (string) $row->rate,
        ];
    }
}
