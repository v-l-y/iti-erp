<?php
declare(strict_types=1);

/** One signed-in user talking to the test API over HTTP, with its own session cookie and CSRF token. */
final class ApiClient
{
    private string $cookie = '';
    private string $csrf = '';

    public function __construct(private readonly string $baseUrl, private readonly string $origin, public readonly string $name)
    {
    }

    public static function signIn(string $baseUrl, string $origin, string $username, string $password): self
    {
        $client = new self($baseUrl, $origin, $username);
        $response = $client->send('POST', '/api/auth/login', ['identifier' => $username, 'password' => $password], false);
        if ($response['status'] !== 200 || $client->cookie === '') {
            throw new RuntimeException("Sign-in failed for {$username}: HTTP {$response['status']} " . json_encode($response['body']));
        }
        $csrf = $client->get('/api/auth/csrf');
        $client->csrf = (string) ($csrf['body']['csrf_token'] ?? '');
        if ($client->csrf === '') throw new RuntimeException("No CSRF token for {$username}.");
        return $client;
    }

    /** @return array{status: int, body: mixed} */
    public function get(string $path): array
    {
        return $this->send('GET', $path, null, false);
    }

    /** @return array{status: int, body: mixed} */
    public function post(string $path, array $body = []): array
    {
        return $this->send('POST', $path, $body, true);
    }

    /** A signed-in POST carrying the given CSRF token instead of the session's own (for CSRF tests). */
    public function postWithToken(string $path, array $body, string $token): array
    {
        $own = $this->csrf;
        $this->csrf = $token;
        try { return $this->send('POST', $path, $body, $token !== ''); } finally { $this->csrf = $own; }
    }

    /** A prepared curl handle for a POST, so a test can send several requests at the same moment. */
    public function postHandle(string $path, array $body): CurlHandle
    {
        return $this->handle('POST', $path, $body, true);
    }

    /** @return array{status: int, body: mixed} */
    public static function decode(CurlHandle $handle, string $raw): array
    {
        $headerSize = curl_getinfo($handle, CURLINFO_HEADER_SIZE);
        $body = substr($raw, $headerSize);
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => json_decode($body, true) ?? $body];
    }

    /** @return array{status: int, body: mixed} */
    private function send(string $method, string $path, ?array $body, bool $withCsrf): array
    {
        $handle = $this->handle($method, $path, $body, $withCsrf);
        $raw = curl_exec($handle);
        if ($raw === false) throw new RuntimeException("Request {$method} {$path} failed: " . curl_error($handle));
        $headerSize = curl_getinfo($handle, CURLINFO_HEADER_SIZE);
        if (preg_match('/^Set-Cookie:\s*(iti_session=[^;]*)/mi', substr($raw, 0, $headerSize), $m) === 1) {
            $this->cookie = $m[1];
        }
        return self::decode($handle, $raw);
    }

    private function handle(string $method, string $path, ?array $body, bool $withCsrf): CurlHandle
    {
        $handle = curl_init($this->baseUrl . $path);
        $headers = ['Origin: ' . $this->origin, 'Accept: application/json'];
        if ($this->cookie !== '') $headers[] = 'Cookie: ' . $this->cookie;
        if ($withCsrf) $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        if ($body !== null) $headers[] = 'Content-Type: application/json';
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
        ]);
        // An empty body is sent as {} (the API takes JSON objects; PHP would encode [] as a list).
        if ($body !== null) curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body === [] ? new stdClass() : $body, JSON_THROW_ON_ERROR));
        return $handle;
    }
}
