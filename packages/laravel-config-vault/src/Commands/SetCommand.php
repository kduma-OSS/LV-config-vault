<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\ConfigVault\Layer\CommentText;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

class SetCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:set {env : Environment name} {key : Variable name (A-Z, 0-9, _)} {value? : Value (prefer stdin or the prompt, an argument lands in shell history)} {--variant= : Server variant layer} {--plain : Store the value unencrypted (as a literal, no ${VAR} references)} {--create : With --plain, allow creating a new environment} {--allow-empty : Accept an empty value} {--comment= : Comment on the variable (public text, never put secrets in it; empty removes the comment, omitted keeps it)}';

    #[\Override]
    protected $description = 'Set a value in the config vault (encrypted with the public key unless --plain)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument(mustExist: false);
        $name = (string) $this->argument('key');
        $plain = (bool) $this->option('plain');
        $writer = $this->writer();
        $comment = $this->option('comment');
        $comment = is_string($comment) ? $comment : null;

        if ($comment !== null) {
            CommentText::prepare($comment); // fail before asking for the value (the message never contains the text)
        }

        $writer->prepare($env, $name, $plain, $this->variantOption(), (bool) $this->option('create')); // fail before asking for the value

        $value = $this->readValue($name, $plain);

        if ($value === '' && ! $this->option('allow-empty')) {
            $this->components->error('Empty value rejected (nothing was read from the argument, stdin or the prompt). Pass --allow-empty to store an empty value.');

            return self::FAILURE;
        }

        $before = $this->signatureHints([$env]);
        $result = $writer->set($env, $name, $value, $plain, $this->variantOption(), (bool) $this->option('create'), comment: $comment);

        $this->components->info(sprintf('%s %s in %s.', $name, $plain ? 'set (plain)' : 'set (encrypted)', basename($result->path)));

        if ($comment !== null) {
            $this->components->info(CommentText::prepare($comment) === null ? 'Comment removed.' : 'Comment set.');
        }

        foreach ($result->overlaps as $overlap) {
            $this->components->twoColumnDetail($overlap['kind'] === 'overrides' ? 'Overrides the value from' : 'Shadowed by the value in', $overlap['file']);
        }

        $this->noteStaleSignatures([$env], $before);

        return self::SUCCESS;
    }

    private function readValue(string $name, bool $plain): string
    {
        $argument = $this->argument('value');

        if (is_string($argument)) {
            if (! $plain) {
                $this->components->warn('The value was passed as an argument and may end up in your shell history; prefer stdin or the prompt.');
            }

            return $argument;
        }

        $stdin = $this->stdin();

        if ($stdin !== null) {
            $input = (string) stream_get_contents($stdin);

            return preg_replace('/\r?\n\z/', '', $input, 1) ?? $input;
        }

        $label = 'Value for '.$name;

        return $plain ? text($label) : password($label);
    }

    /**
     * The stream to read the value from, or null when stdin is a terminal (then the prompt is used).
     *
     * @return resource|null
     */
    protected function stdin()
    {
        return defined('STDIN') && ! stream_isatty(STDIN) ? STDIN : null;
    }
}
