<?php

namespace Wslet\Whmcs;

use WHMCS\Database\Capsule;

final class Settings
{
    const MODULE = 'wslet';
    const NAME = 'Wslet';
    const VERSION = '1.1.0';
    const API_URL = 'https://wslet.com/api/v1';

    const LIVE = 'live';
    const TEST = 'test';

    private $values;

    private function __construct(array $values)
    {
        $this->values = $values;
    }

    /** The saved settings, or null while the gateway is not activated. */
    public static function load()
    {
        if (!self::isActive()) {
            return null;
        }

        return new self((array) getGatewayVariables(self::MODULE));
    }

    public static function fromParams(array $params): self
    {
        return new self($params);
    }

    public static function isActive(): bool
    {
        return Capsule::table('tblpaymentgateways')->where('gateway', self::MODULE)->exists();
    }

    /** The mode new payments are created in. */
    public function mode(): string
    {
        return $this->testMode() ? self::TEST : self::LIVE;
    }

    public function testMode(): bool
    {
        return in_array($this->text('testMode'), ['on', '1', 'yes'], true);
    }

    /** Off until the merchant turns it on. */
    public function acceptsOrders(): bool
    {
        return in_array($this->text('acceptOrders'), ['on', '1', 'yes'], true);
    }

    /** The API key of a mode, or an empty string when it is missing or belongs to the other mode. */
    public function apiKey(string $mode): string
    {
        $key = $this->text($mode === self::TEST ? 'testApiKey' : 'liveApiKey');

        return strpos($key, 'wslet_sk_' . $mode . '_') === 0 ? $key : '';
    }

    public function webhookSecret(string $mode): string
    {
        $secret = $this->text($mode === self::TEST ? 'testWebhookSecret' : 'liveWebhookSecret');

        return strpos($secret, 'whsec_') === 0 ? $secret : '';
    }

    public function storeCurrency(): string
    {
        $code = strtoupper($this->text('storeCurrency'));

        return $code === '' ? 'EGP' : $code;
    }

    /** In test mode only the listed clients can use the gateway. */
    public function allowsClient(int $clientId): bool
    {
        if (!$this->testMode()) {
            return true;
        }
        $allowed = preg_split('/\D+/', $this->text('testClients'), -1, PREG_SPLIT_NO_EMPTY);

        return in_array($clientId, array_map('intval', $allowed), true);
    }

    /**
     * The API address. An optional local.php next to this folder can point
     * the module at a staging server; it is never part of a release.
     */
    public static function apiUrl(): string
    {
        $file = dirname(__DIR__) . '/local.php';
        if (!is_file($file)) {
            return self::API_URL;
        }

        $local = include $file;
        $url = is_array($local) && isset($local['api_url']) ? rtrim(trim((string) $local['api_url']), '/') : '';
        $parts = parse_url($url);
        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || strtolower($parts['scheme']) !== 'https'
            || isset($parts['user'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw new Problem(Problem::UNAVAILABLE, 'api_url in modules/gateways/wslet/local.php must be a full https:// address.');
        }

        return $url;
    }

    public static function systemUrl(): string
    {
        $url = Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');

        return rtrim(trim((string) $url), '/') . '/';
    }

    public static function callbackUrl(): string
    {
        return self::systemUrl() . 'modules/gateways/callback/wslet.php';
    }

    public static function fileUrl(string $file): string
    {
        return self::systemUrl() . 'modules/gateways/wslet/' . $file;
    }

    public static function invoiceUrl(int $invoiceId, string $query = ''): string
    {
        return self::systemUrl() . 'viewinvoice.php?id=' . $invoiceId . ($query === '' ? '' : '&' . $query);
    }

    private function text(string $name): string
    {
        return isset($this->values[$name]) ? trim((string) $this->values[$name]) : '';
    }
}
