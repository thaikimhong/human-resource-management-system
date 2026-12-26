<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Success bodies are {"data": ...}. Error bodies are {"error": {"message": ...}},
 * with "fields": {name: problem} added when particular fields are at fault.
 */
final class JsonResponse
{
    /** @param array<string, string> $headers */
    private function __construct(
        public readonly array $body,
        public readonly int $status,
        public readonly array $headers = [],
    ) {
    }

    /** @param array<string, string> $headers */
    public static function success(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self(['data' => $data], $status, $headers);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $fields
     */
    public static function error(string $message, int $status, array $headers = [], array $fields = []): self
    {
        $error = ['message' => $message] + ($fields === [] ? [] : ['fields' => $fields]);

        return new self(['error' => $error], $status, $headers);
    }

    /** A copy with one more header, for middleware that decorates a response. */
    public function withHeader(string $name, string $value): self
    {
        return new self($this->body, $this->status, [...$this->headers, $name => $value]);
    }

    public function send(): void
    {
        // Encode before sending headers, so an encoding failure can still become a 500.
        $json = json_encode($this->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        http_response_code($this->status);
        header_remove('X-Powered-By');
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        // Responses hold personal and salary data, so nothing may keep a copy.
        header('Cache-Control: no-store');

        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }

        // 204 No Content must not have a body.
        if ($this->status !== 204) {
            echo $json;
        }
    }
}
