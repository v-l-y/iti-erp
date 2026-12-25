<?php
declare(strict_types=1);

final class ApiRequest
{
    private const MAX_BODY_BYTES = 2_097_152;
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
        private readonly bool $bodyTooLarge = false,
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

        [$rawBody, $bodyTooLarge] = self::readRequestBody();

        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $session,
            $headers,
            $_COOKIE,
            $_GET,
            $rawBody,
            $_SERVER['REMOTE_ADDR'] ?? null,
            $bodyTooLarge,
        );
    }

    /**
     * Reads at most one byte over the limit, so an oversized request never loads fully into memory.
     *
     * @return array{0: string, 1: bool}
     */
    private static function readRequestBody(): array
    {
        $declared = $_SERVER['CONTENT_LENGTH'] ?? null;
        if (is_numeric($declared) && (int) $declared > self::MAX_BODY_BYTES) {
            return ['', true];
        }
        $stream = fopen('php://input', 'rb');
        if ($stream === false) {
            return ['', false];
        }
        $raw = '';
        $tooLarge = false;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $raw .= $chunk;
                if (strlen($raw) > self::MAX_BODY_BYTES) {
                    $tooLarge = true;
                    break;
                }
            }
        } finally {
            fclose($stream);
        }
        return $tooLarge ? ['', true] : [$raw, false];
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        if ($this->decodedBody !== null) {
            return $this->decodedBody;
        }
        if ($this->bodyTooLarge || strlen($this->rawBody) > self::MAX_BODY_BYTES) {
            ApiResponse::error('PAYLOAD_TOO_LARGE', 'Request body must not exceed 2 MB.', 413);
        }
        $raw = $this->rawBody;
        if (trim($raw) === '') {
            return [];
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
        $value = $this->query[$name] ?? $default;
        if (is_array($value)) {
            ApiResponse::error('VALIDATION_FAILED', 'Query parameter is invalid.', 422, ['fields' => [$name => 'Must be a single value, not a list.']]);
        }
        return $value;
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
            $this->bodyTooLarge,
        );
    }
}
