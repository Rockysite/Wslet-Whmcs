<?php

namespace Wslet\Whmcs;

/** The check that runs with the WHMCS cron and picks up whatever the return page and the webhook missed. */
final class Reconciler
{
    /** Half of what Wslet allows in one minute, the rest stays free for clients. */
    const MAX_PAYMENTS = 30;
    const MAX_SECONDS = 45;
    const KEEP_EVENTS_SECONDS = 2592000;

    public static function run(): void
    {
        $settings = Settings::load();
        if ($settings === null) {
            return;
        }
        Schema::ensure();
        PaymentStore::closeAbandoned(time() - 86400);
        PaymentStore::forgetEvents(time() - self::KEEP_EVENTS_SECONDS);

        $modes = $settings->testMode() ? [Settings::LIVE, Settings::TEST] : [Settings::LIVE];
        $ids = PaymentStore::due($modes, self::MAX_PAYMENTS);
        if ($ids === []) {
            return;
        }

        $recorder = new Recorder($settings);
        $started = time();
        foreach ($ids as $id) {
            if (time() - $started > self::MAX_SECONDS) {
                return;
            }
            try {
                $result = $recorder->sync(PaymentStore::find((int) $id));
            } catch (\Throwable $e) {
                Billing::log('Payment check failed', ['Row' => (int) $id, 'Reason' => $e->getMessage()]);
                continue;
            }
            if ($result === Recorder::RATE_LIMITED || $result === Recorder::UNREACHABLE) {
                return;
            }
        }
    }
}
