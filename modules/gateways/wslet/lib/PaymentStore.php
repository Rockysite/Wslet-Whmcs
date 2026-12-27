<?php

namespace Wslet\Whmcs;

use WHMCS\Database\Capsule;

/** The module's own record of every payment it asked Wslet to create. */
final class PaymentStore
{
    /** Saved, the create request has no final answer yet. */
    const CREATING = 'creating';
    /** Created at Wslet and still followed. */
    const OPEN = 'open';
    /** One process is adding the payment to the invoice now. */
    const RECORDING = 'recording';
    /** The payment is on the invoice. */
    const RECORDED = 'recorded';
    /** Money may have been received, a person has to decide. */
    const REVIEW = 'review';
    /** Finished without a payment. */
    const CLOSED = 'closed';

    public static function insert(array $values): int
    {
        return (int) self::table()->insertGetId($values + ['created_at' => time()]);
    }

    public static function find(int $id)
    {
        return self::table()->where('id', $id)->first();
    }

    public static function findByPayId(string $payId)
    {
        return self::table()->where('pay_id', $payId)->first();
    }

    /** The newest payment of an invoice that still blocks a new one. */
    public static function current(int $invoiceId, string $mode)
    {
        return self::table()
            ->where('invoice_id', $invoiceId)
            ->where('mode', $mode)
            ->whereIn('state', [self::CREATING, self::OPEN, self::RECORDING])
            ->orderBy('id', 'desc')
            ->first();
    }

    /** Payments of an invoice that wait for a decision. */
    public static function inReview(int $invoiceId, string $mode): array
    {
        return self::table()
            ->where('invoice_id', $invoiceId)
            ->where('mode', $mode)
            ->where('state', self::REVIEW)
            ->orderBy('id')
            ->get()
            ->all();
    }

    public static function countSince(int $invoiceId, int $since): int
    {
        return (int) self::table()->where('invoice_id', $invoiceId)->where('created_at', '>=', $since)->count();
    }

    public static function countRecorded(int $invoiceId, string $mode): int
    {
        return (int) self::table()
            ->where('invoice_id', $invoiceId)
            ->where('mode', $mode)
            ->where('state', self::RECORDED)
            ->count();
    }

    public static function update(int $id, array $values): void
    {
        self::table()->where('id', $id)->update($values);
    }

    /** Changes a row only while it is in one of the given states. True when this call changed it. */
    public static function move(int $id, array $from, array $values): bool
    {
        return self::table()->where('id', $id)->whereIn('state', $from)->update($values) === 1;
    }

    /** Ends a recording, only for the process that holds its claim. */
    public static function finish(int $id, string $token, array $values): bool
    {
        return self::table()
            ->where('id', $id)
            ->where('state', self::RECORDING)
            ->where('claim_token', $token)
            ->update($values + ['claim_token' => null]) === 1;
    }

    public static function holds(int $id, string $token): bool
    {
        return self::table()
            ->where('id', $id)
            ->where('state', self::RECORDING)
            ->where('claim_token', $token)
            ->exists();
    }

    /** True for one caller at a time, so repeated page loads do not turn into repeated API requests. */
    public static function claimCheck(int $id, int $seconds): bool
    {
        return self::table()
            ->where('id', $id)
            ->where('checked_at', '<=', time() - $seconds)
            ->update(['checked_at' => time()]) === 1;
    }

    /** Takes over a recording that another process left behind. */
    public static function takeOver(int $id, string $oldToken, string $newToken): bool
    {
        return self::table()
            ->where('id', $id)
            ->where('state', self::RECORDING)
            ->where('claim_token', $oldToken)
            ->update(['claim_token' => $newToken, 'claimed_at' => time()]) === 1;
    }

    /** Keeps a notice code on the row. True only the first time, so the admin is told once. A row in review keeps its own. */
    public static function noticeOnce(int $id, string $code): bool
    {
        return self::table()
            ->where('id', $id)
            ->where('state', '<>', self::REVIEW)
            ->where(function ($query) use ($code) {
                $query->whereNull('notice')->orWhere('notice', '<>', $code);
            })
            ->update(['notice' => $code]) === 1;
    }

    /** Ids of the payments the cron has to look at, the longest waiting first. */
    public static function due(array $modes, int $limit): array
    {
        return self::table()
            ->whereIn('state', [self::OPEN, self::RECORDING])
            ->whereIn('mode', $modes)
            ->whereNotNull('pay_id')
            ->where('next_check_at', '<=', time())
            ->orderBy('checked_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();
    }

    /** Create requests whose answer never came. No client ever saw their payment page. */
    public static function closeAbandoned(int $olderThan): void
    {
        self::table()
            ->where('state', self::CREATING)
            ->where('created_at', '<', $olderThan)
            ->update(['state' => self::CLOSED]);
    }

    public static function eventSeen(string $eventId): bool
    {
        return Capsule::table(Schema::EVENTS)->where('event_id', $eventId)->exists();
    }

    public static function rememberEvent(string $eventId, string $type): void
    {
        try {
            Capsule::table(Schema::EVENTS)->insert([
                'event_id' => $eventId,
                'type' => substr($type, 0, 64),
                'created_at' => time(),
            ]);
        } catch (\Throwable $e) {
            if (!self::eventSeen($eventId)) {
                throw $e;
            }
        }
    }

    public static function forgetEvents(int $olderThan): void
    {
        Capsule::table(Schema::EVENTS)->where('created_at', '<', $olderThan)->delete();
    }

    /** A short random name for this installation, kept in the references sent to Wslet. */
    public static function installId(): string
    {
        self::firstTime('install_id', substr(bin2hex(random_bytes(4)), 0, 6));

        return (string) Capsule::table(Schema::META)->where('name', 'install_id')->value('value');
    }

    /** True only for the first caller that saves this name. */
    public static function firstTime(string $name, string $value): bool
    {
        return Capsule::connection()->affectingStatement(
            'INSERT IGNORE INTO `' . Schema::META . '` (`name`, `value`) VALUES (?, ?)',
            [$name, $value]
        ) === 1;
    }

    private static function table()
    {
        return Capsule::table(Schema::PAYMENTS);
    }
}
