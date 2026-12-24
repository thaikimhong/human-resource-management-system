<?php

declare(strict_types=1);

namespace App\Core;

/** Success bodies are {"data": ...}; error bodies are {"error": {"message": ...}}. */
final class JsonResponse
{
    /** @param array<string, string> $headers */
    private function __construct(
        private readonly array $body,
        private readonly int $status,
        private readonly array $headers = [],
    ) {
    }

    public static function success(mixed $data, int $status = 200): self
    {
        return new self(['data' => $data], $status);
    }

    /** @param array<string, string> $headers */
    public static function error(string $message, int $status, array $headers = []): self
    {
        return new self(['error' => ['message' => $message]], $status, $headers);
    }

    public function send(): void
    {
        // Encode before sending headers, so an encoding failure can still become a 500.
        $json = json_encode($this->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        http_response_code($this->status);
        header_remove('X-Powered-By');
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');

        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }

        echo $json;
    }
}
