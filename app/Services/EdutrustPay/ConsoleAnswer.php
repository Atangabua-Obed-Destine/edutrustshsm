<?php

namespace App\Services\EdutrustPay;

/**
 * What answered at the console's address, and whether it was the console.
 *
 * The console answers in JSON, always. The sign-in page of a hotel or a shared
 * hotspot also says "200", for anything that is asked: taken for a yes, a month
 * would count as received that no console has ever seen.
 */
final class ConsoleAnswer
{
    /** @var ?array<mixed> */
    private readonly ?array $said;

    public function __construct(private readonly ?int $status, private readonly string $body)
    {
        $decoded = json_decode($body, true);
        $this->said = is_array($decoded) ? $decoded : null;
    }

    /** The console holds what was sent: just now, or since a first try whose answer was lost. */
    public function received(string $kind): bool
    {
        return in_array($this->status, [200, 202], true)
            && in_array($this->said['status'] ?? null, $kind === 'heartbeat' ? ['ok'] : ['accepted', 'duplicate'], true);
    }

    /**
     * A no from the console itself, for this document. A web page that says no
     * comes from something on the way, except for "too large", which stays true
     * however often it is sent.
     */
    public function refused(): bool
    {
        return $this->status >= 400 && $this->status < 500
            && ! in_array($this->status, [408, 429], true)
            && ($this->said !== null || $this->status === 413);
    }

    /** Whether the next document would fare the same: no network, not the console, or one minute's worth sent. */
    public function holdsTheRest(): bool
    {
        return $this->status === null || $this->status < 400 || $this->status === 429;
    }

    /** Something said yes, and it was not the console. */
    public function isSomethingElse(): bool
    {
        return $this->status !== null && $this->status < 400;
    }

    public static function notTheConsole(): string
    {
        return __('Another page answered in place of the EdutrustPay console. On a shared network or a hotspot, open a web page and sign in there first, then send again. Otherwise check this branch’s Console address.');
    }
}
