<?php

declare(strict_types=1);

namespace QaImpact\Dashboard;

final readonly class Response
{
    /** Pages load nothing from elsewhere and run no script. */
    public const string CSP = "default-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'";

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public string $body,
        public string $contentType = 'text/html; charset=utf-8',
        public array $headers = [],
    ) {}

    /**
     * @return array<string, string>
     */
    public function allHeaders(): array
    {
        return $this->headers + [
            'Content-Type' => $this->contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => self::CSP,
            // same-origin, not no-referrer: with no-referrer, a browser sends "Origin: null" with the
            // test case form, and the dashboard cannot tell it from a form on another site.
            'Referrer-Policy' => 'same-origin',
            'Cache-Control' => 'no-store',
        ];
    }
}
