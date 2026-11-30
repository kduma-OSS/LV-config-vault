<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/** One identity `age-plugin-yubikey --identity` printed: where it lives on the token and its recipient. */
final readonly class YubikeyIdentity
{
    public function __construct(
        public int $serial,
        public int $slot,
        #[\SensitiveParameter] public string $identity,
        public ?string $recipient = null,
        public ?string $name = null,
        public ?string $created = null,
        public ?string $pinPolicy = null,
        public ?string $touchPolicy = null,
        public ?string $legacyRecipient = null,
    ) {}

    /** The name it gets in identities.txt. */
    public function label(): string
    {
        return sprintf('yubikey-%d-slot%d', $this->serial, $this->slot);
    }
}
