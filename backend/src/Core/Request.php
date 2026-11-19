<?php
declare(strict_types=1);

final class ApiRequest
{
    private ?array $decodedBody = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly ?array $session = null,
        private readonly array $headers = [],
        private readonly array $cookies = [],
        private readonly array $query = [],
        private readonly string $rawBody = '',
        private readonly ?string $clientAddress = null,
    ) {
    }

    public static function fromGlobals(?array $session = null): self
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

        $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$name] = $value;
            }
        }

        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $session,
            $headers,
            $_COOKIE,
            $_GET,
            file_get_contents('php://input') ?: '',
            $_SERVER['REMOTE_ADDR'] ?? null,
        );
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        if ($this->decodedBody !== null) {
            return $this->decodedBody;
        }
        $raw = $this->rawBody;
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        if (strlen($raw) > 1_048_576) {
            ApiResponse::error('PAYLOAD_TOO_LARGE', 'Request body must not exceed 1 MB.', 413);
        }
        try {
            $jsonObject = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            ApiResponse::error('INVALID_JSON', 'Request body must contain valid JSON.', 400);
        }
        if (!$jsonObject instanceof stdClass || !is_array($data)) {
            ApiResponse::error('INVALID_JSON', 'Request body must be a JSON object.', 400);
        }
        return $this->decodedBody = $data;
    }

    public function header(string $name, mixed $default = null): mixed
    {
        foreach ($this->headers as $header => $value) {
            if (strcasecmp($header, $name) === 0) {
                return $value;
            }
        }
        return $default;
    }

    public function cookie(string $name, mixed $default = null): mixed
    {
        return $this->cookies[$name] ?? $default;
    }

    public function query(string $name, mixed $default = null): mixed
    {
        return $this->query[$name] ?? $default;
    }

    public function integerQuery(string $name): ?int
    {
        $value = $this->query($name);
        if ($value === null || $value === '') {
            return null;
        }
        $validated = is_string($value) || is_int($value)
            ? filter_var($value, FILTER_VALIDATE_INT)
            : false;
        if ($validated === false || $validated < 1) {
            ApiResponse::error('VALIDATION_FAILED', 'Query parameter is invalid.', 422, [
                'fields' => [$name => 'Must be a positive integer.'],
            ]);
        }
        return $validated;
    }

    public function origin(): string
    {
        return (string) $this->header('Origin', '');
    }

    public function clientAddress(): ?string
    {
        return filter_var($this->clientAddress, FILTER_VALIDATE_IP) ? $this->clientAddress : null;
    }

    public function withSession(?array $session): self
    {
        return new self(
            $this->method,
            $this->path,
            $session,
            $this->headers,
            $this->cookies,
            $this->query,
            $this->rawBody,
            $this->clientAddress,
        );
    }
}
