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

    /**
     * The console itself could not cope with this document. Without its own words
     * it was something on the way, or nothing, and the console has not seen it.
     */
    public function failedOnIt(): bool
    {
        return $this->status >= 500 && $this->said !== null;
    }

    /**
     * Whether the next document would fare the same: no network, not the
     * console, one minute's worth sent, or the school switched off.
     */
    public function holdsTheRest(): bool
    {
        return $this->status === null || $this->status < 400 || $this->status === 429 || $this->switchedOff();
    }

    /**
     * The key is right, and the console does not take anything from this school
     * for now. Older consoles say it with 401, as they do for a wrong key.
     */
    public function switchedOff(): bool
    {
        return ($this->said['error'] ?? null) === 'institution_inactive';
    }

    /** The console's own sentence, if it gave one. */
    public function sentence(): ?string
    {
        $sentence = $this->said['message'] ?? null;

        return is_string($sentence) && trim($sentence) !== '' ? mb_substr(trim($sentence), 0, 300) : null;
    }

    /** For a school that is switched off: what the console says, and what becomes of the reports. */
    public function whyNothingIsTaken(): string
    {
        // The words of today's console, so that they can be put in French here.
        $usual = "This school is switched off on the console. Ask the console's administrator to switch it on.";
        $sentence = $this->sentence() ?? $usual;

        return ($sentence === $usual ? __($usual) : $sentence)
            .' '.__('What this school has to send stays here and goes by itself once it is switched on, so nothing is lost.');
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
