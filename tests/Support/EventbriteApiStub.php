<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A fake Eventbrite API for tests. One response per URL path (query string ignored unless
 * registered with one), replaced by the next on() call; every request made by the app is recorded, so tests can assert
 * both "what was called" and "nothing was called".
 */
final class EventbriteApiStub
{
    /** @var array<string, array{body: array<string, mixed>, status: int}> */
    private array $routes = [];

    /** @var list<array{method: string, url: string, authorization: ?string}> */
    public array $requests = [];

    /** @param array<string, mixed> $body */
    public function on(string $pathAndQuery, array $body, int $status = 200): self
    {
        $this->routes[$pathAndQuery] = ['body' => $body, 'status' => $status];

        return $this;
    }

    /** @param array<string, mixed> $options */
    public function __invoke(string $method, string $url, array $options): ResponseInterface
    {
        $authorization = null;
        foreach ($options['headers'] ?? [] as $header) {
            if (str_starts_with(strtolower((string) $header), 'authorization:')) {
                $authorization = trim(substr((string) $header, \strlen('authorization:')));
            }
        }
        $this->requests[] = ['method' => $method, 'url' => $url, 'authorization' => $authorization];

        $parts = parse_url($url);
        $path = $parts['path'] ?? '';
        $key = isset($parts['query']) && isset($this->routes[$path.'?'.$parts['query']]) ? $path.'?'.$parts['query'] : $path;

        $next = $this->routes[$key] ?? ['body' => ['error' => 'NOT_FOUND'], 'status' => 404];

        return new MockResponse(json_encode($next['body'], \JSON_THROW_ON_ERROR), ['http_code' => $next['status']]);
    }
}
