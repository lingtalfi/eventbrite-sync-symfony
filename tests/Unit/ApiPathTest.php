<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Eventbrite\ApiObject;
use App\Eventbrite\ApiPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiPathTest extends TestCase
{
    /** @return iterable<array{string, ApiObject, string}> */
    public static function allowed(): iterable
    {
        yield ['https://www.eventbriteapi.com/v3/events/555/', ApiObject::Event, '/v3/events/555/'];
        yield ['https://www.eventbriteapi.com/v3/events/555/attendees/777/', ApiObject::Attendee, '/v3/events/555/attendees/777/'];
        yield ['https://WWW.EVENTBRITEAPI.COM/v3/orders/9001', ApiObject::Order, '/v3/orders/9001/?expand=attendees'];
    }

    #[DataProvider('allowed')]
    public function testAllowedUrlsAreRebuiltFromTheirIds(string $url, ApiObject $object, string $requestPath): void
    {
        $path = ApiPath::fromUntrustedUrl($url);

        self::assertNotNull($path);
        self::assertSame($object, $path->object);
        self::assertSame($requestPath, $path->requestPath());
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'other host' => ['https://evil.example/v3/events/555/'];
        yield 'look-alike host' => ['https://www.eventbriteapi.com.evil.example/v3/events/555/'];
        yield 'plain http' => ['http://www.eventbriteapi.com/v3/events/555/'];
        yield 'credentials' => ['https://user:pass@www.eventbriteapi.com/v3/events/555/'];
        yield 'custom port' => ['https://www.eventbriteapi.com:8443/v3/events/555/'];
        yield 'query string' => ['https://www.eventbriteapi.com/v3/events/555/?token=x'];
        yield 'path traversal' => ['https://www.eventbriteapi.com/v3/events/555/../../users/me/'];
        yield 'other endpoint' => ['https://www.eventbriteapi.com/v3/users/me/'];
        yield 'non-numeric id' => ['https://www.eventbriteapi.com/v3/events/abc/'];
        yield 'trailing newline' => ["https://www.eventbriteapi.com/v3/events/555/\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('refused')]
    public function testEverythingElseIsRefused(string $url): void
    {
        self::assertNull(ApiPath::fromUntrustedUrl($url));
    }
}
