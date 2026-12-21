<?php

namespace App\Data;

/** A landlord's Africa's Talking credentials. A null API key on an update means "keep the stored one". */
final readonly class ConnectSmsData
{
    public function __construct(
        /** Null = Rentflow's default account (super admins). */
        public ?int $accountId,
        public string $username,
        public ?string $apiKey = null,
        public ?string $senderId = null,
    ) {}
}
