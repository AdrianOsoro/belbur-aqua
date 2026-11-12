<?php

namespace App\Sms;

interface SmsGateway
{
    /**
     * Send one message to an E.164 number (+2547…).
     *
     * - SENT: the provider accepted it.
     * - LOGGED: recorded only, no provider configured.
     * - FAILED: definitely not sent and retrying will not help (invalid number, no credit, bad credentials).
     * - RETRY: definitely not sent, but a temporary problem (could not connect, provider busy); safe to try again.
     * - UNCONFIRMED: no clear answer, so the message may have gone out; must not be re-sent automatically.
     *
     * @return array{status: 'SENT'|'LOGGED'|'FAILED'|'RETRY'|'UNCONFIRMED', provider_message_id?: string|null, error?: string|null}
     */
    public function send(string $phone, string $message): array;

    /** The SMS credit left in KES, or null when the provider cannot say (or none is configured). */
    public function balance(): ?string;
}
