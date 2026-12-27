<?php

namespace Wslet\Whmcs;

use WHMCS\Database\Capsule;

/** Everything the module reads from or writes to WHMCS billing. */
final class Billing
{
    /**
     * The invoice as WHMCS holds it now, or null when it does not exist.
     *
     * @return array|null id, number, client_id, status, gateway, balance, currency
     */
    public static function invoice(int $invoiceId)
    {
        $row = Capsule::table('tblinvoices')
            ->join('tblclients', 'tblclients.id', '=', 'tblinvoices.userid')
            ->join('tblcurrencies', 'tblcurrencies.id', '=', 'tblclients.currency')
            ->where('tblinvoices.id', $invoiceId)
            ->first([
                'tblinvoices.id',
                'tblinvoices.invoicenum',
                'tblinvoices.userid',
                'tblinvoices.status',
                'tblinvoices.paymentmethod',
                'tblcurrencies.code',
            ]);
        if ($row === null) {
            return null;
        }

        $details = localAPI('GetInvoice', ['invoiceid' => $invoiceId]);
        if (!is_array($details)
            || !isset($details['result'], $details['balance'])
            || $details['result'] !== 'success'
            || preg_match('/\A-?\d+(\.\d+)?\z/', (string) $details['balance']) !== 1) {
            throw new \RuntimeException('WHMCS did not return the balance of invoice ' . $invoiceId . '.');
        }

        return [
            'id' => (int) $row->id,
            'number' => (string) $row->invoicenum !== '' ? (string) $row->invoicenum : (string) $row->id,
            'client_id' => (int) $row->userid,
            'status' => (string) $row->status,
            'gateway' => (string) $row->paymentmethod,
            'balance' => number_format((float) $details['balance'], 2, '.', ''),
            'currency' => strtoupper(trim((string) $row->code)),
        ];
    }

    public static function invoiceOwner(int $invoiceId): int
    {
        return (int) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('userid');
    }

    /** The client that is signed in now, 0 when nobody is. */
    public static function currentClientId(): int
    {
        $client = (new \WHMCS\Authentication\CurrentUser())->client();

        return $client === null ? 0 : (int) $client->id;
    }

    public static function hasTransaction(string $transactionId): bool
    {
        return Capsule::table('tblaccounts')->where('transid', $transactionId)->exists();
    }

    /** WHMCS reads an amount of 0 as "the whole balance", so an empty amount never gets through. */
    public static function addPayment(int $invoiceId, string $transactionId, string $amount): void
    {
        if (!is_numeric($amount) || (float) $amount <= 0) {
            throw new \InvalidArgumentException('Refused to record a payment without an amount.');
        }

        addInvoicePayment($invoiceId, $transactionId, $amount, 0, Settings::MODULE);
    }

    public static function log(string $result, array $details): void
    {
        logTransaction(Settings::NAME,$details, $result);
    }

    /** For the cases a person has to look at: Gateway Log, Activity Log and an email to the admins. */
    public static function alert(string $result, array $details, string $message, int $clientId = 0): void
    {
        self::log($result, $details + ['What to do' => $message]);
        try {
            logActivity('Wslet: ' . $message, $clientId);
            localAPI('SendAdminEmail', [
                'customsubject' => 'Wslet: ' . $result,
                'custommessage' => nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')),
                'type' => 'account',
            ]);
        } catch (\Throwable $e) {
            self::log('Alert email not sent', ['Reason' => $e->getMessage()]);
        }
    }
}
