<?php

namespace Wslet\Whmcs;

/** Checks a delivery from Wslet and passes the payment on to the recorder. */
final class Webhook
{
    const TOLERANCE_SECONDS = 300;

    private $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * @param string $body the request body exactly as it was received
     *
     * @return int the HTTP status to answer with
     */
    public function handle(string $id, string $timestamp, string $signatures, string $body): int
    {
        $mode = $this->signedMode($id, $timestamp, $signatures, $body);
        if ($mode === '') {
            return 401;
        }

        $event = json_decode($body, true);
        if (!is_array($event) || !isset($event['type'], $event['livemode'], $event['data']) || !is_array($event['data'])) {
            return 400;
        }
        if ($event['livemode'] !== ($mode === Settings::LIVE)) {
            return 400;
        }
        if (PaymentStore::eventSeen($id)) {
            return 200;
        }

        $type = (string) $event['type'];
        $key = $type === 'refund.recorded' ? 'payment' : 'id';
        $payId = isset($event['data'][$key]) && is_string($event['data'][$key]) ? $event['data'][$key] : '';
        $row = $payId === '' ? null : PaymentStore::findByPayId($payId);

        if ($row === null) {
            if (isset($event['data']['metadata']['test_event'])) {
                Billing::log('Test webhook received', ['Event' => $id]);
            }
        } elseif ($row->mode !== $mode) {
            return 400;
        } elseif (!$this->follow($row, $type)) {
            return 503;
        }

        PaymentStore::rememberEvent($id, $type);

        return 200;
    }

    /** False when the event has to be delivered again. */
    private function follow($row, string $type): bool
    {
        switch ($type) {
            case 'payment.paid':
            case 'payment.expired':
            case 'payment.canceled':
            case 'payment.received_after_expiry':
                $result = (new Recorder($this->settings))->sync($row);

                return !in_array($result, [Recorder::BUSY, Recorder::UNREACHABLE, Recorder::RATE_LIMITED, Recorder::REFUSED], true);

            case 'payment.underpaid':
                Billing::log('Smaller amount received', Recorder::details($row));

                return true;

            case 'payment.overpaid':
                Billing::log('Larger amount received', Recorder::details($row));

                return true;

            case 'refund.recorded':
                Billing::log('Refund recorded in Wslet', Recorder::details($row));

                return true;
        }

        return true;
    }

    /** The mode whose secret signed this delivery, or an empty string. */
    private function signedMode(string $id, string $timestamp, string $signatures, string $body): string
    {
        if ($id === ''
            || strlen($id) > 191
            || preg_match('/\A[\x21-\x7e]+\z/', $id) !== 1
            || preg_match('/\A\d{1,12}\z/', $timestamp) !== 1
            || abs(time() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return '';
        }

        foreach ([Settings::LIVE, Settings::TEST] as $mode) {
            $secret = $this->settings->webhookSecret($mode);
            $key = $secret === '' ? false : base64_decode(substr($secret, 6), true);
            if ($key === false || $key === '') {
                continue;
            }
            $expected = 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));
            foreach (explode(' ', $signatures) as $signature) {
                if (hash_equals($expected, $signature)) {
                    return $mode;
                }
            }
        }

        return '';
    }
}
