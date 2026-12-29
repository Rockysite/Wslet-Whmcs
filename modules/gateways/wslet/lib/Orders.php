<?php

namespace Wslet\Whmcs;

use WHMCS\Database\Capsule;

/** Accepts the orders of a paid invoice, for merchants who turned it on. */
final class Orders
{
    /** The payment is already recorded here, so nothing in this step may fail it. */
    public static function acceptPaid(int $invoiceId): void
    {
        try {
            $invoices = Capsule::table('tblinvoiceitems')
                ->where('invoiceid', $invoiceId)
                ->where('type', 'Invoice')
                ->pluck('relid')
                ->all();
            $invoices[] = $invoiceId;

            $orders = Capsule::table('tblorders')
                ->join('tblinvoices', 'tblinvoices.id', '=', 'tblorders.invoiceid')
                ->whereIn('tblorders.invoiceid', $invoices)
                ->where('tblorders.status', 'Pending')
                ->where('tblinvoices.status', 'Paid')
                ->orderBy('tblorders.id')
                ->get(['tblorders.id', 'tblorders.userid']);
        } catch (\Throwable $e) {
            Billing::log('Orders not accepted', ['Invoice' => $invoiceId, 'Reason' => $e->getMessage()]);

            return;
        }

        foreach ($orders as $order) {
            try {
                $message = self::accept((int) $order->id);
            } catch (\Throwable $e) {
                $message = 'was not accepted. ' . $e->getMessage();
            }
            logActivity('Wslet: order ' . $order->id . ' ' . $message, (int) $order->userid);
        }
    }

    private static function accept(int $orderId): string
    {
        $pending = self::pendingItem($orderId);
        if ($pending !== '') {
            return 'is paid but stays pending, because this item is not active yet: ' . $pending . '. Check it, then accept the order.';
        }

        $result = localAPI('AcceptOrder', [
            'orderid' => $orderId,
            'autosetup' => false,
            'sendregistrar' => false,
            'sendemail' => false,
        ]);
        if (!isset($result['result']) || $result['result'] !== 'success') {
            throw new \RuntimeException(isset($result['message']) ? (string) $result['message'] : 'WHMCS gave no reason.');
        }

        return 'was accepted, its invoice is paid.';
    }

    /** The first item WHMCS has not set up yet, or an empty string. */
    private static function pendingItem(int $orderId): string
    {
        $found = localAPI('GetOrders', ['id' => $orderId]);
        if (!isset($found['result'], $found['orders']['order'][0]) || $found['result'] !== 'success') {
            throw new \RuntimeException('WHMCS did not return the order.');
        }

        $order = $found['orders']['order'][0];
        $items = isset($order['lineitems']['lineitem']) ? (array) $order['lineitems']['lineitem'] : [];
        foreach ($items as $item) {
            if (isset($item['status']) && $item['status'] === 'Pending') {
                return isset($item['product']) ? (string) $item['product'] : (string) $item['type'];
            }
        }

        return '';
    }
}
