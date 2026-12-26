<?php

declare(strict_types=1);

namespace App\Core;

use JsonException;

/** An HTTP request. It reads and parses input, but knows nothing about what the data means. */
final class Request
{
    /** Far above any valid body, and small enough to parse safely. */
    public const MAX_BODY_BYTES = 65536;

    /** @var array<string, string> Header names are lower-case. */
    private readonly array $headers;

    /** @var array<string, mixed>|null Parsed body, filled on first use. */
    private ?array $json = null;

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers
     * @param array<string, string> $params Route parameters
     * @param array<string, mixed>  $attributes Facts added by middleware, e.g. who is calling
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $query = [],
        array $headers = [],
        private readonly string $rawBody = '',
        private readonly array $params = [],
        private readonly array $attributes = [],
        public readonly string $ip = '',
    ) {
        $this->headers = array_change_key_case($headers);
    }

    public static function fromGlobals(): self
    {
        $path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];

        // Strip the folder the app is served from, e.g. /human-resource-management-system/public
        $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
        if (str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }

        // /index.php/api/health and /api/health are the same route.
        $path = preg_replace('#^/index\.php(?=/|$)#', '', $path);

        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            '/' . trim($path, '/'),
            $_GET,
            function_exists('getallheaders') ? getallheaders() : [],
            // One byte over the limit is enough to know the body is too large.
            (string) file_get_contents('php://input', length: self::MAX_BODY_BYTES + 1),
            // The connecting address. Headers such as X-Forwarded-For are chosen by the
            // client, so they are ignored until a trusted proxy is configured.
            ip: (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        );
    }

    /** A query string value. It is an array for input such as ?id[]=1, so check the type. */
    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function allQuery(): array
    {
        return $this->query;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /** The media type without parameters, e.g. "application/json". */
    public function contentType(): string
    {
        return strtolower(trim(explode(';', $this->header('Content-Type', ''))[0]));
    }

    public function param(string $name, ?string $default = null): ?string
    {
        return $this->params[$name] ?? $default;
    }

    /** A route parameter as a record id, or null unless it is a positive whole number. */
    public function idParam(string $name): ?int
    {
        $value = $this->param($name, '');

        return ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** @return array<string, string> */
    public function params(): array
    {
        return $this->params;
    }

    /** @param array<string, string> $params */
    public function withParams(array $params): self
    {
        return new self($this->method, $this->path, $this->query, $this->headers, $this->rawBody, $params, $this->attributes, $this->ip);
    }

    public function attribute(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }

    public function withAttribute(string $name, mixed $value): self
    {
        $attributes = [$name => $value] + $this->attributes;

        return new self($this->method, $this->path, $this->query, $this->headers, $this->rawBody, $this->params, $attributes, $this->ip);
    }

    /**
     * The JSON object sent in the body, or [] when there is no body.
     *
     * @return array<string, mixed>
     * @throws HttpException 413 if the body is too large, 415 if the body is not declared as JSON, 400 if it is not a valid JSON object
     */
    public function json(): array
    {
        return $this->json ??= $this->parseJson();
    }

    /** One field of the JSON body. */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->json()[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    private function parseJson(): array
    {
        if (strlen($this->rawBody) > self::MAX_BODY_BYTES) {
            throw new HttpException(413, 'Request body is too large.');
        }

        $body = trim($this->rawBody);

        if ($body === '') {
            return [];
        }

        $type = $this->contentType();
        if ($type !== 'application/json' && !str_ends_with($type, '+json')) {
            throw new HttpException(415, 'Content-Type must be application/json.');
        }

        try {
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpException(400, 'Malformed JSON body.');
        }

        // Decoding to arrays loses the difference between {} and [], so check the text.
        if ($body[0] !== '{') {
            throw new HttpException(400, 'JSON body must be an object.');
        }

        return $data;
    }
}
