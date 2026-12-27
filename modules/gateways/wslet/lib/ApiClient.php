<?php

namespace Wslet\Whmcs;

final class ApiClient
{
    const API_VERSION = '2026-12-01';
    const CONNECT_TIMEOUT = 5;
    const TIMEOUT = 15;

    private $url;
    private $key;

    public function __construct(string $url, string $key)
    {
        $this->url = $url;
        $this->key = $key;
    }

    public function convert(string $amount, string $from, string $to): ApiResponse
    {
        return $this->get('/rates/convert', ['from' => $from, 'to' => $to, 'amount' => $amount]);
    }

    /** The body is sent byte for byte, so a repeat is the same request. */
    public function createPayment(string $body, string $idempotencyKey): ApiResponse
    {
        return $this->send('POST', '/payments', $body, $idempotencyKey);
    }

    public function payment(string $id): ApiResponse
    {
        return $this->get('/payments/' . rawurlencode($id), []);
    }

    public function cancelPayment(string $id): ApiResponse
    {
        return $this->send('POST', '/payments/' . rawurlencode($id) . '/cancel', '{}', 'whmcs-cancel-' . $id);
    }

    private function get(string $path, array $query): ApiResponse
    {
        return $this->send('GET', $path . ($query === [] ? '' : '?' . http_build_query($query)));
    }

    private function send(string $method, string $path, string $body = '', string $idempotencyKey = ''): ApiResponse
    {
        $headers = [
            'Authorization: Bearer ' . $this->key,
            'Accept: application/json',
            'Wslet-Version: ' . self::API_VERSION,
        ];

        $options = [
            CURLOPT_URL => $this->url . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_USERAGENT => 'Wslet-Whmcs/' . Settings::VERSION,
        ];

        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        $options[CURLOPT_HTTPHEADER] = $headers;

        $curl = curl_init();
        curl_setopt_array($curl, $options);
        $answer = curl_exec($curl);
        $error = $answer === false ? curl_error($curl) : '';
        $status = $answer === false ? 0 : (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $decoded = is_string($answer) ? json_decode($answer, true) : null;

        return new ApiResponse($status, is_array($decoded) ? $decoded : null, $error);
    }
}
