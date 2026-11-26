<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

trait ReadsVariant
{
    protected function variantOption(): ?string
    {
        $variant = $this->option('variant');

        return is_string($variant) && $variant !== '' ? $variant : null;
    }
}
