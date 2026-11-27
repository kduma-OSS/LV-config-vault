<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** Sets a key: an existing one is replaced in place (the position is ignored), a new one is inserted at the position. */
final readonly class SetValue implements LayerEdit
{
    public function __construct(
        public string $key,
        #[\SensitiveParameter] public string $value,
        public ValueMode $mode = ValueMode::Literal,
        public ?Position $position = null,
    ) {}
}
