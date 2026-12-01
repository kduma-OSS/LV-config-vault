<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

final readonly class VerificationResult
{
    /**
     * @param  ?string  $signedBy  key id of the trusted key whose signature verified (Valid only)
     * @param  string  $message  human-readable, starts with "Vault: ", never contains values or key material
     */
    public function __construct(
        public string $env,
        public SignatureStatus $status,
        public ?string $signedBy,
        public string $message,
    ) {}

    public function valid(): bool
    {
        return $this->status === SignatureStatus::Valid;
    }
}
