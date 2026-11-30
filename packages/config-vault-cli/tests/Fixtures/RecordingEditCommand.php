<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Commands\EditCommand;

/** With VAULT_TEST_OPEN_LOG set, the browser is not started; what the opener would get is recorded instead. */
final class RecordingEditCommand extends EditCommand
{
    #[\Override]
    protected function startOpener(string $file): void
    {
        file_put_contents((string) getenv('VAULT_TEST_OPEN_LOG'), json_encode([
            'argument' => $file,
            'file_mode' => fileperms($file) & 0777,
            'directory_mode' => fileperms(dirname($file)) & 0777,
            'contents' => file_get_contents($file),
        ], JSON_THROW_ON_ERROR));
    }
}
