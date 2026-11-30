<?php

declare(strict_types=1);

namespace App\Commands;

use App\Keys\InitMode;
use App\Keys\RecipientsEditor;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

class AccessCommand extends AuthoringCommand
{
    use ReportsKeys;

    #[\Override]
    protected $signature = 'access {action : list, add, remove, init or sync} {env : Environment name} {args?* : add: <name> <recipient>; remove: <name>; init: <name=recipient>...} {--force : Re-wrap without asking for confirmation}';

    #[\Override]
    protected $description = 'Manage the named age recipients that can read the private key of an environment (vault/{env}.recipients.json)';

    #[\Override]
    protected function perform(): int
    {
        $action = (string) $this->argument('action');
        $env = $this->envArgument(mustExist: false);

        if (! Vault::isValidName($env)) {
            throw VaultException::invalidName('environment', $env);
        }

        $args = array_map(strval(...), (array) $this->argument('args'));

        return match ($action) {
            'list' => $this->expect($args, 0, 'list <env>') ?? $this->list($env),
            'add' => $this->expect($args, 2, 'add <env> <name> <recipient>') ?? $this->add($env, $args[0], $args[1]),
            'remove' => $this->expect($args, 1, 'remove <env> <name>') ?? $this->remove($env, $args[0]),
            'init' => $this->init($env, $args),
            'sync' => $this->expect($args, 0, 'sync <env>') ?? $this->sync($env),
            default => $this->refuse(sprintf('Unknown action "%s"; use list, add, remove, init or sync.', $action)),
        };
    }

    /** @param  list<string>  $args */
    private function expect(array $args, int $count, string $usage): ?int
    {
        return count($args) === $count ? null : $this->refuse('Usage: config-vault access '.$usage);
    }

    private function refuse(string $message): int
    {
        $this->components->error($message);

        return self::FAILURE;
    }

    private function list(string $env): int
    {
        $access = $this->access();
        $recipients = $access->current($env);
        $width = max(array_map(strlen(...), array_map(strval(...), array_keys($recipients->all()))));

        foreach ($recipients->all() as $name => $recipient) {
            $this->line(OutputSafe::message(str_pad((string) $name, $width).'  '.$recipient));
        }

        if (($problem = $access->problem($env)) !== null) {
            $this->components->warn(OutputSafe::message($problem));
        }

        return self::SUCCESS;
    }

    private function add(string $env, string $name, string $recipient): int
    {
        $current = $this->access()->current($env);

        return $this->rewrap($env, RecipientsEditor::with($current, $name, $recipient), sprintf('Added "%s".', $name), $current->fileSha256(), fromManifest: true, problem: $this->manifestProblem($env));
    }

    private function remove(string $env, string $name): int
    {
        $current = $this->access()->current($env);
        $new = RecipientsEditor::without($current, $name);

        if ($new->count() === 1) {
            $this->components->warn('Only one recipient is left: if that identity (token) is lost, nobody can read the private key. Keep a backup recipient.');
        }

        $result = $this->rewrap($env, $new, sprintf('Removed "%s".', $name), $current->fileSha256(), fromManifest: true, problem: $this->manifestProblem($env));

        if ($result === self::SUCCESS) {
            $this->warnNoRevocation();
        }

        return $result;
    }

    private function sync(string $env): int
    {
        $current = $this->access()->current($env);

        return $this->rewrap($env, $current, 'Synchronised the envelope with the manifest.', $current->fileSha256(), fromManifest: true, problem: $this->manifestProblem($env), problemOverridable: true);
    }

    /** @param  list<string>  $pairs  name=recipient */
    private function init(string $env, array $pairs): int
    {
        if ($pairs === []) {
            return $this->refuse('Usage: config-vault access init <env> <name=recipient>...');
        }

        $map = [];

        foreach ($pairs as $pair) {
            if (! str_contains($pair, '=')) {
                return $this->refuse(sprintf('"%s" is not <name>=<recipient>.', OutputSafe::message($pair)));
            }

            [$name, $recipient] = explode('=', $pair, 2);

            if (array_key_exists($name, $map)) {
                throw new VaultException(sprintf('Vault: a recipient named "%s" is given twice.', $name));
            }

            $map[$name] = $recipient;
        }

        $recipients = Recipients::fromMap($map);
        $access = $this->access();
        $mode = $access->initMode($env);

        if (! $this->confirmRecipients($env, $recipients, (bool) $this->option('force'))) {
            return self::FAILURE;
        }

        if ($mode === InitMode::Rewrap) {
            $plainKey = is_file($this->vault()->directory().'/'.$env.'.decrypt.key');
            $result = $this->rewrap($env, $recipients, sprintf('"%s" is now managed through vault/%s.recipients.json.', $env, $env), null, confirmed: true);

            if ($result === self::SUCCESS && $plainKey) {
                $this->warnPlainKeyRemains($env);
            }

            return $result;
        }

        $result = $this->keyManager()->generate($env, false, false, [], null, $recipients) ?? throw new VaultException('Vault: the key pair was not generated.');

        $this->components->info(sprintf('Generated key pair for "%s" written to %s.', $env, $this->vault()->directory()));
        $this->printKeyInstructions($env, $result->pair, true, false, false, 0);
        $this->line(sprintf('vault/%s.recipients.json lists the %d recipient(s) the key is wrapped for; commit it together with vault/%s.decrypt.key.age and vault/%s.public.key.', $env, $recipients->count(), $env, $env));

        return self::SUCCESS;
    }

    /** Confirms (unless done), re-wraps the current key for the set and writes the envelope, then the manifest. */
    private function rewrap(string $env, Recipients $new, string $done, ?string $plannedFileSha256, bool $confirmed = false, bool $fromManifest = false, ?string $problem = null, bool $problemOverridable = false): int
    {
        if (! $confirmed && ! $this->confirmRecipients($env, $new, (bool) $this->option('force'), $fromManifest, true, $problem, $problemOverridable)) {
            return self::FAILURE;
        }

        $this->noteKeyResolution($env);
        $this->access()->apply($env, $new, $plannedFileSha256, $problem);

        $this->components->info(sprintf('%s The private key of "%s" is wrapped for %d recipient(s) in vault/%s.decrypt.key.age; vault/%s.recipients.json is updated (commit both). The key pair, the secrets and the servers\' VAULT_DECRYPTION_KEY are unchanged.', $done, $env, $new->count(), $env, $env));

        return self::SUCCESS;
    }
}
