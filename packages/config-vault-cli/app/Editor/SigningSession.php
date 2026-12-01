<?php

declare(strict_types=1);

namespace App\Editor;

use App\Keys\SigningKeyResolver;
use App\Keys\VaultLock;
use Illuminate\Container\Container;
use KDuma\ConfigVault\Signing\Manifest;
use KDuma\ConfigVault\Signing\ManifestHint;
use KDuma\ConfigVault\Signing\ManifestSigner;
use KDuma\ConfigVault\Signing\ManifestVerifier;
use KDuma\ConfigVault\Signing\SignatureMode;
use KDuma\ConfigVault\Signing\SignaturePolicy;
use KDuma\ConfigVault\Signing\SignatureStatus;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * The signing state and the sign action shared by the editors (web and TUI), without any UI.
 *
 * With a local trust anchor (VAULT_SIGNING_PUBLIC_KEYS) the states are verified cryptographically. Without one they are
 * "unverified": only the hash recorded in the .sig is compared (anyone can write that), so nothing is ever called "signed".
 *
 * open() records which environments were good when the editor started. Later, "session" attention means this session made
 * the environment not good (its save), "preexisting" means it was not good at open (review `git diff vault/` first).
 * sign() is bound to what the user saw: the caller passes the manifest hash per environment (from states()), and a
 * different current hash aborts with VaultException::manifestChanged (a 409 for the web editor). It holds the vault lock,
 * refuses environments with `check` problems unless forced, and always forgets the key afterwards.
 */
final class SigningSession
{
    /** @var array<string, bool> environment => good at open (or since signed by this session) */
    private array $baseline = [];

    public function __construct(
        private readonly Vault $vault,
        private readonly ?TrustedKeys $trusted,
        private readonly ?SigningKeyResolver $keys,
        private readonly ?SignaturePolicy $policy = null,
    ) {}

    /** The local anchor (null when unset or unusable) and the key source come from the container, as the CLI commands get them. */
    public static function fromContainer(Vault $vault): self
    {
        $app = Container::getInstance();

        $policy = $app->make(SignaturePolicy::class);

        try {
            $trusted = $policy->trusted();
            $trusted = $trusted->isEmpty() ? null : $trusted;
        } catch (VaultException) {
            $trusted = null;
        }

        return new self($vault, $trusted, $app->make(SigningKeyResolver::class), $policy);
    }

    /** True when states are verified against a local anchor; false when they are hash-only ("unverified"). */
    public function verified(): bool
    {
        return $this->trusted !== null;
    }

    /**
     * Whether this vault uses signing at all: a .sig, a signing key file, a local anchor, a key source, or a warn/enforce
     * mode (an invalid mode counts). The editors show their signing UI (banner, offer, quit prompt) only then. Cheap: no manifest builds.
     */
    public function inUse(): bool
    {
        if ($this->verified() || $this->canSign()) {
            return true;
        }

        $directory = $this->vault->directory();

        if (is_file($directory.'/signing.key') || is_file($directory.'/signing.key.age') || (glob($directory.'/*.sig') ?: []) !== []) {
            return true;
        }

        try {
            return $this->policy !== null && $this->policy->mode() !== SignatureMode::Off;
        } catch (VaultException) {
            return true;
        }
    }

    public function canSign(): bool
    {
        return $this->keys !== null && $this->keys->available();
    }

    /** The signing key as a key the background unlock can run (a PIN or a touch); null when there is no key source. */
    public function unlockTarget(): SigningKeyTarget
    {
        return new SigningKeyTarget($this->keys ?? throw new VaultException('Vault: '.$this->cannotSignReason()));
    }

    /** Drops the unlocked signing key (sign() does it by itself; this is for shutdown and an abandoned unlock). */
    public function forgetKey(): void
    {
        $this->keys?->forget();
    }

    /** One line saying how to get a signing key, null when signing is possible. */
    public function cannotSignReason(): ?string
    {
        if ($this->canSign()) {
            return null;
        }

        if (! $this->inUse()) {
            return 'Signing is not set up for this vault: create a signing key with `config-vault keys signing.key` (see README)';
        }

        return 'No signing key: set VAULT_SIGNING_KEY / VAULT_SIGNING_KEY_COMMAND, or create one with `config-vault keys signing.key`';
    }

    /** Records which environments are good now: the baseline for sessionStale. Call once when the editor starts. */
    public function open(): void
    {
        $this->baseline = [];

        foreach ($this->vault->environments() as $env) {
            $this->baseline[$env] = $this->evaluate($env)['good'];
        }
    }

    /**
     * status is valid|missing|stale|untrusted|invalid when verified(), in_step|out_of_step|missing|unreadable when not.
     *
     * @return array<string, array{status: string, good: bool, sessionStale: bool, sha256: ?string, signedBy: ?string, message: string}>
     */
    public function states(): array
    {
        $states = [];

        foreach ($this->vault->environments() as $env) {
            $state = $this->evaluate($env);
            $state['sessionStale'] = ($this->baseline[$env] ?? false) && ! $state['good'];
            $states[$env] = $state;
        }

        return $states;
    }

    /**
     * @return array{session: list<string>, preexisting: list<string>} environments that are not good: made so by this session / already so at open
     */
    public function attention(): array
    {
        $attention = ['session' => [], 'preexisting' => []];

        foreach ($this->states() as $env => $state) {
            if ($state['good']) {
                continue;
            }

            $attention[$state['sessionStale'] ? 'session' : 'preexisting'][] = $env;
        }

        return $attention;
    }

    /**
     * @param  list<string>  $envs
     * @param  array<string, string>  $expected  environment => the manifest hash the user reviewed (the sha256 of states())
     * @return array{signed: list<array{env: string, kid: string, changed: bool, dropped: int}>, kid: ?string}
     *
     * @throws VaultException no key, an unknown environment, a missing expected hash, `check` problems (unless $force), or manifestChanged
     */
    public function sign(array $envs, array $expected, bool $force = false): array
    {
        try {
            $known = $this->vault->environments();

            foreach ($envs as $env) {
                if (! in_array($env, $known, true)) {
                    throw new VaultException(sprintf('Vault: unknown environment "%s".', $env));
                }

                if (! isset($expected[$env])) {
                    throw new VaultException(sprintf('Vault: no reviewed manifest hash for environment "%s"; reload and review it first.', $env));
                }
            }

            $key = $this->keys?->resolve() ?? throw new VaultException('Vault: '.$this->cannotSignReason());
            $lock = VaultLock::acquire($this->vault->directory());

            try {
                if (! $force) {
                    $problems = [];

                    foreach ($envs as $env) {
                        array_push($problems, ...$this->vault->check($env));
                    }

                    if ($problems !== []) {
                        throw new VaultException("Vault: refusing to sign while check reports problems; nothing was signed.\n".implode("\n", array_unique($problems)));
                    }
                }

                $signer = new ManifestSigner($this->vault);
                $signed = [];

                foreach ($envs as $env) {
                    $signed[] = $signer->sign($env, $key, $expected[$env]);
                    $this->baseline[$env] = true;
                }
            } finally {
                $lock->release();
            }

            return ['signed' => $signed, 'kid' => $signed[0]['kid'] ?? $key->keyId()];
        } finally {
            $this->keys?->forget();
        }
    }

    /** @param  list<string>  $envs */
    public function commitHint(array $envs): string
    {
        return 'Commit '.implode(', ', array_map(static fn (string $env): string => 'vault/'.$env.'.sig', $envs));
    }

    /** @return array{status: string, good: bool, sessionStale: bool, sha256: ?string, signedBy: ?string, message: string} */
    private function evaluate(string $env): array
    {
        $verifier = new ManifestVerifier($this->vault);

        try {
            $sha256 = Manifest::sha256(Manifest::build($this->vault, $env));
        } catch (VaultException) {
            $sha256 = null;
        }

        if ($this->trusted !== null) {
            $result = $verifier->verify($env, $this->trusted);
            $status = $result->status;

            return [
                'status' => $status->value,
                'good' => $status === SignatureStatus::Valid,
                'sessionStale' => false,
                'sha256' => $sha256,
                'signedBy' => $result->signedBy,
                'message' => match ($status) {
                    SignatureStatus::Valid => 'signed by '.$result->signedBy,
                    SignatureStatus::Missing => 'not signed',
                    SignatureStatus::Stale => 'changed since it was signed',
                    SignatureStatus::Untrusted => 'signed by a key that is not trusted',
                    SignatureStatus::Invalid => 'signature invalid',
                },
            ];
        }

        $hint = $verifier->hint($env);

        return [
            'status' => match ($hint) {
                ManifestHint::InStep => 'in_step',
                ManifestHint::OutOfStep => 'out_of_step',
                ManifestHint::Missing => 'missing',
                ManifestHint::Unreadable => 'unreadable',
            },
            'good' => $hint === ManifestHint::InStep,
            'sessionStale' => false,
            'sha256' => $sha256,
            'signedBy' => null,
            'message' => match ($hint) {
                ManifestHint::InStep => 'in step (unverified)',
                ManifestHint::OutOfStep => 'out of step (unverified)',
                ManifestHint::Missing => 'no signature',
                ManifestHint::Unreadable => 'signature unreadable',
            },
        ];
    }
}
