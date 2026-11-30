<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/** One identity of the user's identities.txt: the secret line (AGE-SECRET-KEY-1... / AGE-PLUGIN-...) and its optional "# name:" / "# recipient:" comments. */
final readonly class AgeIdentity
{
    public function __construct(
        #[\SensitiveParameter] public string $identity,
        public ?string $name = null,
        public ?string $recipient = null,
    ) {}
}
