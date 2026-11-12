<?php

namespace App\Sms;

interface SmsGateway
{
    /**
     * Send one message to an E.164 number (+2547…).
     *
     * @return array{status: 'SENT'|'LOGGED'|'FAILED', provider_message_id?: string|null, error?: string|null}
     */
    public function send(string $phone, string $message): array;

    /** The SMS credit left in KES, or null when the provider cannot say (or none is configured). */
    public function balance(): ?string;
}
