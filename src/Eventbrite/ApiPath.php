<?php

declare(strict_types=1);

namespace App\Eventbrite;

/**
 * A webhook only tells us "this object changed" and gives an api_url.
 * We never call that URL as-is: we check the host, match the path against an allow-list,
 * and keep only the object type and IDs. The request is then rebuilt against our own,
 * fixed Eventbrite base URI. Anything else is refused before any outbound request.
 */
final readonly class ApiPath
{
    private const array ALLOWED_HOSTS = ['www.eventbriteapi.com'];

    private function __construct(
        public ApiObject $object,
        public string $eventId,
        public ?string $objectId,
    ) {
    }

    public static function fromUntrustedUrl(string $url): ?self
    {
        $parts = parse_url($url);
        if (false === $parts || 'https' !== ($parts['scheme'] ?? null)
            || !\in_array(strtolower($parts['host'] ?? ''), self::ALLOWED_HOSTS, true)
            || isset($parts['user']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        $path = $parts['path'] ?? '';

        return match (1) {
            preg_match('#^/v3/events/(\d{1,20})/?$#D', $path, $m) => new self(ApiObject::Event, $m[1], null),
            preg_match('#^/v3/events/(\d{1,20})/attendees/(\d{1,20})/?$#D', $path, $m) => new self(ApiObject::Attendee, $m[1], $m[2]),
            preg_match('#^/v3/orders/(\d{1,20})/?$#D', $path, $m) => new self(ApiObject::Order, '', $m[1]),
            default => null,
        };
    }

    /** The path we call ourselves, relative to the configured Eventbrite base URI. */
    public function requestPath(): string
    {
        return match ($this->object) {
            ApiObject::Event => \sprintf('/v3/events/%s/', $this->eventId),
            ApiObject::Attendee => \sprintf('/v3/events/%s/attendees/%s/', $this->eventId, $this->objectId),
            ApiObject::Order => \sprintf('/v3/orders/%s/?expand=attendees', $this->objectId),
        };
    }
}
