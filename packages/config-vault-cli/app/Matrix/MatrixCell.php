<?php

declare(strict_types=1);

namespace App\Matrix;

/** A value of one name in one layer. Holds a value only when it is plain; never any plaintext of an encrypted value. */
final readonly class MatrixCell
{
    /**
     * @param  ?string  $value  plain values only (also inherited from a plain one)
     * @param  bool  $expression  the plain value references other variables with ${VAR}
     * @param  ?string  $kid  key id of the ciphertext
     * @param  ?string  $fingerprint  of the value (plain) or of the ciphertext (see KeyPair::fingerprint())
     * @param  ?string  $inheritedFrom  id of the column the effective value comes from
     * @param  bool  $binary  the plain value is not valid UTF-8: $value is null (it cannot go into JSON), the fingerprint is kept; edit the file by hand
     * @param  array<string, mixed>|null  $disabled
     * @param  ?string  $comment  comment of the layer the value comes from (lines above the entry and inline, joined by "\n"); public text, never a secret
     */
    public function __construct(
        public CellState $state,
        public ?string $value = null,
        public bool $expression = false,
        public ?string $kid = null,
        public ?string $fingerprint = null,
        public ?string $inheritedFrom = null,
        public bool $binary = false,
        public ?string $comment = null,
        public ?array $disabled = null,
        public bool $commentedCandidate = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'state' => $this->state->value,
            'value' => $this->value,
            'expression' => $this->expression,
            'kid' => $this->kid,
            'fingerprint' => $this->fingerprint,
            'inheritedFrom' => $this->inheritedFrom,
            'binary' => $this->binary,
            'disabled' => $this->disabled,
            'commentedCandidate' => $this->commentedCandidate,
            'comment' => $this->comment,
        ];
    }
}
