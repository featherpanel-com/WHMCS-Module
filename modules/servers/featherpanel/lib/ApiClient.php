<?php

/*
 * FeatherPanel provisioning module for WHMCS.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * Licensed under the MIT License. See LICENSE in the module root.
 */

namespace FeatherPanel\Whmcs;

/**
 * Error returned by the FeatherPanel API (or a transport failure, status 0).
 */
class ApiException extends \RuntimeException
{
    /** @var int */
    public $status;
    /** @var string|null */
    public $errorCode;
    /** @var array<string, mixed> */
    public $data;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(string $message, int $status = 0, ?string $errorCode = null, array $data = [])
    {
        parent::__construct($message, $status);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->data = $data;
    }
}

/**
 * Minimal JSON client for the FeatherPanel admin API (Bearer API key).
 *
 * The transport is injectable so the module can be tested without a panel:
 * callable(string $method, string $url, array $headers, ?string $body): array{status:int, body:string}
 */
class ApiClient
{
    /** @var string */
    private $baseUrl;
    /** @var string */
    private $apiKey;
    /** @var callable */
    private $transport;
    /** @var callable|null */
    private $logger;
    /** @var int */
    private $timeout;

    public function __construct(string $baseUrl, string $apiKey, ?callable $transport = null, ?callable $logger = null, int $timeout = 30)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey = $apiKey;
        $this->timeout = $timeout;
        $this->transport = $transport ?? [$this, 'curlTransport'];
        $this->logger = $logger;
    }

    /**
     * Build the panel URL from WHMCS server fields.
     *
     * @param array<string, mixed> $params WHMCS module params
     */
    public static function baseUrlFromParams(array $params): string
    {
        $host = trim((string) ($params['serverhostname'] ?? ''));
        if ($host === '') {
            $host = trim((string) ($params['serverip'] ?? ''));
        }
        if ($host === '') {
            throw new ApiException('The WHMCS server has no hostname or IP for the FeatherPanel URL.');
        }
        if (preg_match('#^https?://#i', $host)) {
            return rtrim($host, '/');
        }
        $secure = !empty($params['serversecure']) && $params['serversecure'] !== 'off';
        $scheme = $secure ? 'https' : 'http';
        $port = (int) ($params['serverport'] ?? 0);
        $defaultPort = $secure ? 443 : 80;
        $hostPart = $host;
        if (strpos($host, ':') !== false && strpos($host, '[') !== 0 && substr_count($host, ':') > 1) {
            $hostPart = '[' . $host . ']'; // bare IPv6
        }

        return $scheme . '://' . $hostPart . ($port > 0 && $port !== $defaultPort ? ':' . $port : '');
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /** @return array<string, mixed> */
    public function get(string $path, array $query = []): array
    {
        if ($query !== []) {
            $path .= (strpos($path, '?') === false ? '?' : '&') . http_build_query($query);
        }

        return $this->request('GET', $path);
    }

    /** @return array<string, mixed> */
    public function put(string $path, array $body = []): array
    {
        return $this->request('PUT', $path, $body);
    }

    /** @return array<string, mixed> */
    public function post(string $path, array $body = []): array
    {
        return $this->request('POST', $path, $body);
    }

    /** @return array<string, mixed> */
    public function patch(string $path, array $body = []): array
    {
        return $this->request('PATCH', $path, $body);
    }

    /** @return array<string, mixed> */
    public function delete(string $path): array
    {
        return $this->request('DELETE', $path);
    }

    /**
     * Send a request and return the `data` member of a successful response.
     *
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, ?array $body = null): array
    {
        $url = $this->baseUrl . '/' . ltrim($path, '/');
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
            'User-Agent: FeatherPanel-WHMCS/' . Module::VERSION,
        ];
        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        }

        $result = call_user_func($this->transport, $method, $url, $headers, $payload);
        $status = (int) ($result['status'] ?? 0);
        $raw = (string) ($result['body'] ?? '');
        $decoded = json_decode($raw, true);

        if ($this->logger !== null) {
            call_user_func($this->logger, $method . ' ' . $path, $body, $status . ' ' . $raw);
        }

        if ($status === 0) {
            throw new ApiException('Could not reach FeatherPanel at ' . $this->baseUrl . ': ' . ($result['error'] ?? 'connection failed'));
        }

        if (!is_array($decoded)) {
            throw new ApiException('FeatherPanel answered HTTP ' . $status . ' without JSON (check the server hostname).', $status);
        }

        $success = ($decoded['success'] ?? false) === true && $status >= 200 && $status < 300;
        if (!$success) {
            $message = (string) ($decoded['error_message'] ?? $decoded['message'] ?? ('HTTP ' . $status));
            $data = isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : [];
            throw new ApiException($message, $status, isset($decoded['error_code']) ? (string) $decoded['error_code'] : null, $data);
        }

        return isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : [];
    }

    /**
     * @param list<string> $headers
     *
     * @return array{status:int, body:string, error?:string}
     */
    public function curlTransport(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        if ($response === false) {
            return ['status' => 0, 'body' => '', 'error' => $error];
        }

        return ['status' => $status, 'body' => (string) $response];
    }
}
