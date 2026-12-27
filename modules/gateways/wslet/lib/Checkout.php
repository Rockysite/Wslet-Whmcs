<?php

namespace Wslet\Whmcs;

/** Turns a click on the pay button into the address of a Wslet payment page. */
final class Checkout
{
    const TOKEN_SECONDS = 86400;
    /** New payments one invoice can start in ten minutes. */
    const MAX_ATTEMPTS = 10;
    /** How far the clocks of this server and of Wslet may be apart. */
    const CLOCK_DIFFERENCE = 300;
    /** Wslet remembers an idempotency key for 24 hours. */
    const REPLAY_SECONDS = 82800;

    private $settings;
    private $recorder;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
        $this->recorder = new Recorder($settings);
    }

    /** Ties the pay form to one invoice and one client. */
    public static function token(Settings $settings, int $invoiceId, int $clientId, int $time): string
    {
        $key = hash_hmac('sha256', 'wslet-pay-form', $settings->apiKey($settings->mode()));

        return $time . '.' . hash_hmac('sha256', $invoiceId . '|' . $clientId . '|' . $time, $key);
    }

    public static function tokenIsValid(Settings $settings, string $token, int $invoiceId, int $clientId): bool
    {
        if (preg_match('/\A(\d{1,12})\.[0-9a-f]{64}\z/', $token, $parts) !== 1) {
            return false;
        }
        $time = (int) $parts[1];
        $age = time() - $time;

        return $settings->apiKey($settings->mode()) !== ''
            && $age >= -60
            && $age <= self::TOKEN_SECONDS
            && hash_equals(self::token($settings, $invoiceId, $clientId, $time), $token);
    }

    /**
     * The payment page to send the client to, or null when the invoice turned
     * out to be paid already.
     *
     * @param bool $startNew the client saw that the last payment expired and asked for a new one
     *
     * @return string|null
     */
    public function start(int $invoiceId, int $clientId, bool $startNew)
    {
        $mode = $this->settings->mode();
        if ($this->settings->apiKey($mode) === '') {
            throw new Problem(Problem::UNAVAILABLE, 'The ' . $mode . ' API key is missing or is not a ' . $mode . ' key.');
        }
        if (!$this->settings->allowsClient($clientId)) {
            throw new Problem(Problem::UNAVAILABLE, 'Test mode is on and client ' . $clientId . ' is not in the list of test clients.');
        }

        $lock = Lock::acquire('start', $invoiceId, 10);
        if ($lock === null) {
            throw new Problem(Problem::BUSY, 'Another payment of invoice ' . $invoiceId . ' was being created at the same moment.');
        }
        try {
            return $this->open($invoiceId, $clientId, $mode, $startNew);
        } finally {
            $lock->release();
        }
    }

    private function open(int $invoiceId, int $clientId, string $mode, bool $startNew)
    {
        $invoice = Billing::invoice($invoiceId);
        if ($invoice === null || $invoice['client_id'] !== $clientId) {
            throw new Problem(Problem::UNAVAILABLE, 'Invoice ' . $invoiceId . ' does not belong to client ' . $clientId . '.');
        }
        if ($invoice['status'] === 'Paid') {
            return null;
        }
        if ($invoice['status'] !== 'Unpaid' || $invoice['gateway'] !== Settings::MODULE || (float) $invoice['balance'] <= 0) {
            throw new Problem(Problem::UNAVAILABLE, 'Invoice ' . $invoiceId . ' cannot be paid with Wslet in its present state.');
        }

        $this->checkReviews($invoiceId, $mode);

        $row = PaymentStore::current($invoiceId, $mode);
        if ($row !== null && $row->state === PaymentStore::RECORDING) {
            if ($this->recorder->sync($row) === Recorder::RECORDED) {
                return null;
            }
            throw new Problem(Problem::BUSY, 'Payment ' . $row->pay_id . ' is being added to invoice ' . $invoiceId . '.');
        }
        if ($row !== null && $row->state === PaymentStore::CREATING) {
            $row = (int) $row->created_at > time() - self::REPLAY_SECONDS ? $this->send($row) : $this->abandon($row);
        }
        if ($row !== null) {
            $result = $this->reuse($row, $invoice, $startNew);
            if ($result !== '') {
                return $result === Recorder::RECORDED ? null : $result;
            }
        }

        if (PaymentStore::countSince($invoiceId, time() - 600) >= self::MAX_ATTEMPTS) {
            throw new Problem(Problem::BUSY, 'Too many payments were started for invoice ' . $invoiceId . ' in ten minutes.');
        }

        return $this->pageOf($this->send($this->prepare($invoice, $mode)));
    }

    /**
     * Decides what an earlier payment means for this click.
     *
     * @return string its page, Recorder::RECORDED, or '' when a new payment is needed
     */
    private function reuse($row, array $invoice, bool $startNew): string
    {
        $sameAmount = $row->invoice_amount === $invoice['balance']
            && $row->invoice_currency === $invoice['currency']
            && $row->currency === $this->settings->storeCurrency();
        $timeLeft = (int) $row->expires_at - time();

        if ($sameAmount && $timeLeft > 0 && !PaymentStore::claimCheck((int) $row->id, 3)) {
            return $this->pageOf($row);
        }
        $status = $this->recorder->sync($row);
        if ($status === Recorder::PENDING) {
            if ($sameAmount && $timeLeft > -self::CLOCK_DIFFERENCE) {
                return $this->pageOf($row);
            }
            if ($timeLeft <= 0) {
                throw new Problem(Problem::SUPPORT, 'Payment ' . $row->pay_id . ' of invoice ' . $row->invoice_id . ' is held in Wslet for a check. Open it there before the client pays again.');
            }
            if (!$startNew) {
                throw new Problem(Problem::CHANGED, '');
            }
            $status = $this->recorder->cancel($row);
        }
        if ($status === Recorder::EXPIRED && !$startNew && $timeLeft > -Recorder::REVIVAL_SECONDS) {
            throw new Problem(Problem::EXPIRED, '');
        }

        switch ($status) {
            case Recorder::RECORDED:
                return Recorder::RECORDED;

            case Recorder::CLOSED:
            case Recorder::EXPIRED:
                return '';

            case Recorder::REFUSED:
                throw new Problem(Problem::SUPPORT, 'Wslet does not show payment ' . $row->pay_id . ' of invoice ' . $row->invoice_id . ' to this API key, so no second one was created.');

            case Recorder::REVIEW:
                throw new Problem(Problem::SUPPORT, 'Payment ' . $row->pay_id . ' of invoice ' . $row->invoice_id . ' waits for a decision.');

            case Recorder::BUSY:
                throw new Problem(Problem::BUSY, 'Payment ' . $row->pay_id . ' is being added to invoice ' . $row->invoice_id . '.');
        }

        throw new Problem(Problem::UNAVAILABLE, 'Payment ' . $row->pay_id . ' of invoice ' . $row->invoice_id . ' could not be checked, so no second one was created.');
    }

    /**
     * A payment that waits for a decision blocks a new one. It is let go once
     * an admin added it to the invoice, or once Wslet says that a late payment
     * was refunded or that its money was not for it.
     */
    private function checkReviews(int $invoiceId, string $mode): void
    {
        foreach (PaymentStore::inReview($invoiceId, $mode) as $row) {
            if (Billing::hasTransaction($row->pay_id)) {
                PaymentStore::move((int) $row->id, [PaymentStore::REVIEW], ['state' => PaymentStore::RECORDED, 'recorded_at' => time()]);
                continue;
            }
            if ($row->notice === 'late') {
                $payment = $this->recorder->client($mode)->payment((string) $row->pay_id)->body();
                if (in_array($payment['late_resolution'] ?? null, ['refunded', 'unlinked'], true)) {
                    PaymentStore::move((int) $row->id, [PaymentStore::REVIEW], ['state' => PaymentStore::CLOSED]);
                    continue;
                }
            }
            throw new Problem(Problem::SUPPORT, 'Payment ' . $row->pay_id . ' of invoice ' . $invoiceId . ' waits for a decision.');
        }
    }

    /** Converts the balance once and saves the complete request before it is sent. */
    private function prepare(array $invoice, string $mode)
    {
        $storeCurrency = $this->settings->storeCurrency();
        $conversion = $this->recorder->client($mode)->convert($invoice['balance'], $invoice['currency'], $storeCurrency);
        if (!$conversion->ok()) {
            throw new Problem(Problem::UNAVAILABLE, 'The amount could not be converted from ' . $invoice['currency'] . ' to ' . $storeCurrency . '. ' . $conversion->describe());
        }
        $rate = $conversion->body();
        $amount = $rate['converted_amount_minor'] ?? null;
        if (!is_int($amount) || $amount <= 0 || ($rate['from'] ?? null) !== $invoice['currency'] || ($rate['to'] ?? null) !== $storeCurrency) {
            throw new Problem(Problem::UNAVAILABLE, 'The conversion answer from Wslet could not be read.');
        }

        $recorded = PaymentStore::countRecorded($invoice['id'], $mode);
        $reference = 'WHMCS-' . $invoice['id'] . '-' . PaymentStore::installId() . ($recorded > 0 ? '-' . ($recorded + 1) : '');
        $returnUrl = Settings::fileUrl('return.php');
        $body = json_encode([
            'amount' => $amount,
            'currency' => $storeCurrency,
            'merchant_reference' => $reference,
            'description' => 'Invoice #' . $invoice['number'],
            'success_url' => $returnUrl,
            'cancel_url' => $returnUrl,
            'metadata' => ['whmcs_invoice_id' => (string) $invoice['id']],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return PaymentStore::find(PaymentStore::insert([
            'invoice_id' => $invoice['id'],
            'mode' => $mode,
            'state' => PaymentStore::CREATING,
            'invoice_amount' => $invoice['balance'],
            'invoice_currency' => $invoice['currency'],
            'amount' => $amount,
            'currency' => $storeCurrency,
            'rate' => substr((string) ($rate['rate'] ?? ''), 0, 64),
            'rate_source' => substr((string) ($rate['rate_source'] ?? ''), 0, 255),
            'merchant_reference' => $reference,
            'idempotency_key' => 'whmcs-' . bin2hex(random_bytes(16)),
            'request_body' => $body,
        ]));
    }

    /**
     * Sends the saved request. A repeat sends the same bytes with the same
     * key, so Wslet answers with the first payment and never makes a second.
     */
    private function send($row)
    {
        $response = $this->recorder->client($row->mode)->createPayment($row->request_body, $row->idempotency_key);
        if ($response->ok()) {
            return $this->accept($row, $response->body());
        }
        if ($response->isInconclusive()) {
            throw new Problem(
                $response->errorCode() === 'idempotency_key_in_use' ? Problem::BUSY : Problem::UNAVAILABLE,
                'The payment of invoice ' . $row->invoice_id . ' was not confirmed as created. ' . $response->describe()
            );
        }

        $this->abandon($row);
        $code = $response->errorCode();
        if ($code === 'merchant_reference_exists') {
            throw new Problem(Problem::BUSY, 'Wslet has an open payment for reference ' . $row->merchant_reference . ' that this site has no record of. It can be replaced after it expires.');
        }
        if ($code === 'reference_already_paid' || $code === 'reference_has_late_payment') {
            throw new Problem(Problem::SUPPORT, 'Wslet already received money for reference ' . $row->merchant_reference . '. Check it in Wslet before the client pays again. ' . $response->describe());
        }

        throw new Problem(
            $code === 'amount_too_small' ? Problem::TOO_SMALL : Problem::UNAVAILABLE,
            'The payment of invoice ' . $row->invoice_id . ' was refused. ' . $response->describe()
        );
    }

    private function accept($row, array $payment)
    {
        $payId = $payment['id'] ?? '';
        $url = $payment['checkout_url'] ?? '';
        $valid = is_string($payId) && preg_match('/\Apay_[A-Za-z0-9]{8,60}\z/', $payId) === 1
            && is_string($url) && $this->isWsletPage($url)
            && ($payment['amount'] ?? null) === (int) $row->amount
            && ($payment['currency'] ?? null) === $row->currency
            && is_int($payment['amount_due'] ?? null)
            && is_int($payment['expires_at'] ?? null)
            && ($payment['livemode'] ?? null) === ($row->mode === Settings::LIVE);
        if (!$valid) {
            $this->abandon($row);
            throw new Problem(Problem::UNAVAILABLE, 'The payment answer from Wslet could not be read.');
        }

        PaymentStore::update((int) $row->id, [
            'state' => PaymentStore::OPEN,
            'pay_id' => $payId,
            'remote_status' => 'pending',
            'amount_due' => $payment['amount_due'],
            'checkout_url' => $url,
            'expires_at' => $payment['expires_at'],
        ]);

        return PaymentStore::find((int) $row->id);
    }

    private function abandon($row)
    {
        PaymentStore::move((int) $row->id, [PaymentStore::CREATING], ['state' => PaymentStore::CLOSED]);

        return null;
    }

    private function pageOf($row): string
    {
        if (!$this->isWsletPage((string) $row->checkout_url)) {
            throw new Problem(Problem::UNAVAILABLE, 'The payment page address is not on the Wslet site.');
        }

        return $row->checkout_url;
    }

    private function isWsletPage(string $url): bool
    {
        $page = parse_url($url);
        $api = parse_url(Settings::apiUrl());

        return is_array($page)
            && ($page['scheme'] ?? '') === 'https'
            && !isset($page['user'])
            && strtolower($page['host'] ?? '') === strtolower($api['host'])
            && ($page['port'] ?? 443) === ($api['port'] ?? 443);
    }
}
