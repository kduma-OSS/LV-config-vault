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
 * "Changed in this session" means "changed by a save of this editor": trackSave() wraps the editor's write and notes which
 * environments went from good to not good because of it. Attention "session" is exactly those; every other environment that
 * is not good ("preexisting": a pull, an edit elsewhere, never signed) needs the explicit review confirmation before it is
 * signed. Without a local anchor (unverified) the only evidence is the hash recorded in the .sig, which anyone can write, so
 * every sign needs the confirmation. Signing with a key that the anchor does not contain is allowed but warned about, and
 * does not make the environment "session" again (it would be offered forever).
 *
 * sign() is bound to what the user saw: the caller passes the manifest hash per environment, and a different current hash
 * (compared under the vault lock, before the signer is called) aborts with {@see SignConflict}. It refuses environments with
 * `check` problems unless forced, and always forgets the key afterwards.
 */
final class SigningSession
{
    /** @var array<string, ?string> environments that a save of this editor made not good => the manifest hash right after that save ("session" only while the environment still has it; until it is signed) */
    private array $savedStale = [];

    /** @var array<string, array{kid: string, sha256: ?string}> environments signed here with a key that the anchor does not contain */
    private array $untrusted = [];

    public function __construct(
        private readonly Vault $vault,
        private readonly ?TrustedKeys $trusted,
        private readonly ?SigningKeyResolver $keys,
        private readonly ?SignaturePolicy $policy = null,
        /** @var ?\Closure(string): void called after each environment is signed, still under the lock (a seam for tests: a change that lands half way through a sign) */
        private readonly ?\Closure $afterSigned = null,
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

    /**
     * Runs the editor's write and notes which environments it made not good (good before, not good after; also an environment it
     * created), together with their manifest hash after the save. Only these count as "changed in this session", and only while
     * their manifest still has that hash. A write that throws notes nothing.
     *
     * Only the environments of the files the write touched are looked at, and their state is read under the vault lock, right
     * before and right after the write, through the {@see SaveWatch} that $save receives (pass it to {@see SavePlan::save()}): a
     * change by another process to another environment is never taken for the editor's. A $save that ignores the watch gets the
     * old behaviour (every environment, read outside any lock).
     *
     * An environment that was already "session" (saved here, not signed since, still with the hash of that save) stays so after a
     * further save, with the hash of the new one.
     *
     * @template T
     *
     * @param  \Closure(SaveWatch): T  $save  (a closure without parameters is accepted too: see above)
     * @return T
     */
    public function trackSave(\Closure $save): mixed
    {
        if ((new \ReflectionFunction($save))->getNumberOfParameters() === 0) {
            // a caller that cannot hand the watch to the write: the whole vault, outside the lock
            $before = $this->snapshot();
            $result = $save(new SaveWatch(static fn (array $files) => null, static fn (array $files) => null));
            $this->record($before, $this->snapshot());

            return $result;
        }

        $before = [];
        $after = [];
        $watch = new SaveWatch(
            function (array $files) use (&$before): void {
                $before = $this->snapshot($this->environmentsOf($files));
            },
            function (array $files) use (&$after): void {
                $after = $this->snapshot($this->environmentsOf($files));
            },
        );
        $result = $save($watch); // a save that throws (a SaveConflict, a failure half way) records nothing: what is on disk is then not known to be the editor's
        $this->record($before, $after);

        return $result;
    }

    /**
     * @param  array<string, array{good: bool, untrusted: bool, sha256: ?string}>  $before
     * @param  array<string, array{good: bool, untrusted: bool, sha256: ?string}>  $after
     */
    private function record(array $before, array $after): void
    {
        foreach ($after as $env => $now) {
            $env = (string) $env;
            $was = $before[$env] ?? null;
            // it was good, or signed here by an untrusted key (nothing left to review), or already this session's change (the hash of the last save), and is neither good nor untrusted now
            $settled = $was === null || $was['good'] || $was['untrusted'] || (array_key_exists($env, $this->savedStale) && $this->savedStale[$env] === $was['sha256']);

            if ($settled && ! $now['good'] && ! $now['untrusted']) {
                // bound to the content right after the save: a later change by anyone else makes it a pre-existing one again
                $this->savedStale[$env] = $now['sha256'];
            }
        }
    }

    /**
     * The environments whose manifest a write of these files can change: {env}.env and {env}.{variant}.env their own, default.env,
     * config.json (and anything unknown) all of them.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    private function environmentsOf(array $files): array
    {
        $known = $this->vault->environments();
        $envs = [];

        foreach ($files as $file) {
            if (preg_match('/\A([A-Za-z0-9_-]+)(?:\.[A-Za-z0-9_-]+)?\.env\z/', $file, $m) === 1 && $m[1] !== 'default') {
                $envs[] = $m[1];
            } else {
                return $known;
            }
        }

        return array_values(array_unique($envs));
    }

    /**
     * status is valid|missing|stale|untrusted|invalid when verified(), in_step|out_of_step|missing|unreadable when not.
     *
     * Keys are environment names; PHP turns a numeric one (42) into an int key, so callers that iterate cast it back to a string.
     *
     * @param  ?array<string, string>  $hashes  the manifest hashes the caller showed with its grid ({@see self::manifestHashes()}): reported as `sha256` instead of the current ones (an environment missing there gets null), so a later sign compares against what was shown
     * @param  ?Vault  $vault  evaluate this vault instead of the live one: pass the {@see Vault::frozen()} copy the grid was built from, so the states belong to the same bytes
     * @return array<int|string, array{status: string, good: bool, sessionStale: bool, sha256: ?string, signedBy: ?string, message: string}>
     */
    public function states(?array $hashes = null, ?Vault $vault = null): array
    {
        $vault ??= $this->vault;
        $states = [];

        foreach ($vault->environments() as $env) {
            $state = $this->evaluate($env, $vault);
            $state['sessionStale'] = ! $state['good'] && array_key_exists($env, $this->savedStale) && $this->savedStale[$env] === $state['sha256'] && ! $this->untrustedNow($env, $state['sha256']);

            if ($hashes !== null) {
                $state['sha256'] = $hashes[$env] ?? null;
            }

            $states[$env] = $state;
        }

        return $states;
    }

    /**
     * @param  ?Vault  $vault  hash this vault instead of the live one (a {@see Vault::frozen()} copy: the grid and the hashes then come from the same bytes)
     * @return array<string, string> environment => manifest hash right now (environments whose manifest cannot be built are left out); cheaper than states()
     */
    public function manifestHashes(?Vault $vault = null): array
    {
        $vault ??= $this->vault;
        $hashes = [];

        foreach ($vault->environments() as $env) {
            if (($sha256 = $this->currentSha256($env, $vault)) !== null) {
                $hashes[$env] = $sha256;
            }
        }

        return $hashes;
    }

    /** @return array<string, string> environment => key id, for the environments signed here with a key the anchor lacks (and not changed since) */
    public function untrustedKeys(): array
    {
        $keys = [];

        foreach ($this->states() as $env => $state) {
            $env = (string) $env; // an environment named 42 is an int key

            if (! $state['good'] && $this->untrustedNow($env, $state['sha256'])) {
                $keys[$env] = $this->untrusted[$env]['kid'];
            }
        }

        return $keys;
    }

    /**
     * @return array{session: list<string>, preexisting: list<string>, untrusted: list<string>} environments that are not good: saved by this editor / already so (or changed behind the editor's back) / signed here by a key the anchor lacks
     */
    public function attention(): array
    {
        $attention = ['session' => [], 'preexisting' => [], 'untrusted' => []];

        foreach ($this->states() as $env => $state) {
            $env = (string) $env; // an environment named 42 is an int key

            if ($state['good']) {
                continue;
            }

            $bucket = $this->untrustedNow($env, $state['sha256']) ? 'untrusted' : ($state['sessionStale'] ? 'session' : 'preexisting');
            $attention[$bucket][] = $env;
        }

        return $attention;
    }

    /** One line per environment that was signed here by a key that VAULT_SIGNING_PUBLIC_KEYS does not contain (and has not changed since). @return list<string> */
    public function warnings(): array
    {
        $warnings = [];

        foreach ($this->states() as $env => $state) {
            $env = (string) $env;

            if (! $state['good'] && $this->untrustedNow($env, $state['sha256'])) {
                $warnings[] = sprintf('%s: %s', $env, self::untrustedWarning($this->untrusted[$env]['kid']));
            }
        }

        return $warnings;
    }

    /** The environments among $envs that must be confirmed after a review of `git diff vault/`: all of them without an anchor, else the not-good ones the editor did not save. @param  list<string>  $envs @return list<string> */
    public function reviewRequired(array $envs): array
    {
        if (! $this->verified()) {
            return array_values($envs);
        }

        $attention = $this->attention();

        return array_values(array_intersect($envs, [...$attention['preexisting'], ...$attention['untrusted']]));
    }

    /** @param  list<string>  $envs @throws VaultException when a review is required and not confirmed */
    public function assertReviewed(array $envs, bool $confirmed): void
    {
        $required = $this->reviewRequired($envs);

        if ($required === [] || $confirmed) {
            return;
        }

        throw new VaultException($this->verified()
            ? sprintf('Vault: %s was not validly signed before you saved in this editor (or changed behind its back); review `git diff vault/` and confirm to sign it anyway.', implode(', ', $required))
            : sprintf('Vault: VAULT_SIGNING_PUBLIC_KEYS is not set here, so nothing proves that %s is what you meant to deploy (unverified); review `git diff vault/` and confirm to sign it anyway.', implode(', ', $required)));
    }

    public static function untrustedWarning(string $kid): string
    {
        return sprintf('The signing key %s is not in VAULT_SIGNING_PUBLIC_KEYS here; verify will not accept it. Add its public key (`config-vault keys signing.key --public`).', $kid);
    }

    /**
     * @param  list<string>  $envs
     * @param  array<string, string>  $expected  environment => the manifest hash the user reviewed (the sha256 of states())
     * @param  bool  $confirmReview  the user confirmed the review that {@see self::assertReviewed()} asks for
     * @return array{signed: list<array{env: string, kid: string, changed: bool, dropped: int}>, kid: ?string, warning: ?string} warning: the key is not in the anchor
     *
     * @throws VaultException no key, an unknown environment, a missing expected hash, a review that was not confirmed, or `check` problems (unless $force)
     * @throws SignConflict an environment changed since the reviewed hash was taken (nothing was signed; or, when the signer finds the change after the comparison under the lock, only the environments in {@see SignConflict::$signed})
     */
    public function sign(array $envs, array $expected, bool $force = false, bool $confirmReview = false): array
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

            $this->assertReviewed($envs, $confirmReview);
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

                // Compare what is on disk now with what the user reviewed, before anything is signed
                $changed = [];

                foreach ($envs as $env) {
                    if (($this->currentSha256($env) ?? '') !== $expected[$env]) {
                        $changed[] = $env;
                    }
                }

                if ($changed !== []) {
                    throw new SignConflict($changed);
                }

                $signer = new ManifestSigner($this->vault);
                $signed = [];
                $untrusted = $this->trusted !== null && ! in_array($key->publicKey(), $this->trusted->keys(), true); // the full public key: the 8-character key id can collide

                foreach ($envs as $env) {
                    try {
                        $signed[] = $signer->sign($env, $key, $expected[$env]);
                    } catch (VaultException $e) {
                        // it changed after the comparison (not under our lock: a git pull); the earlier ones are signed, and the message says so
                        throw $e->getMessage() === VaultException::manifestChanged($env)->getMessage() ? new SignConflict([$env], array_column($signed, 'env')) : $e;
                    }

                    unset($this->savedStale[$env]);

                    if ($this->afterSigned !== null) {
                        ($this->afterSigned)($env);
                    }

                    if ($untrusted) {
                        $this->untrusted[$env] = ['kid' => $key->keyId(), 'sha256' => $expected[$env]];
                    } else {
                        unset($this->untrusted[$env]);
                    }
                }
            } finally {
                $lock->release();
            }

            return ['signed' => $signed, 'kid' => $signed[0]['kid'] ?? $key->keyId(), 'warning' => $untrusted ? self::untrustedWarning($key->keyId()) : null];
        } finally {
            $this->keys?->forget();
        }
    }

    /** @param  list<string>  $envs */
    public function commitHint(array $envs): string
    {
        return 'Commit '.implode(', ', array_map(static fn (string $env): string => 'vault/'.$env.'.sig', $envs));
    }

    /**
     * @param  ?list<string>  $only  null: every environment
     * @return array<string, array{good: bool, untrusted: bool, sha256: ?string}>
     */
    private function snapshot(?array $only = null): array
    {
        $snapshot = [];

        foreach ($only === null ? $this->vault->environments() : array_values(array_intersect($this->vault->environments(), $only)) as $env) {
            $state = $this->evaluate($env);
            $snapshot[$env] = ['good' => $state['good'], 'untrusted' => ! $state['good'] && $this->untrustedNow($env, $state['sha256']), 'sha256' => $state['sha256']];
        }

        return $snapshot;
    }

    private function currentSha256(string $env, ?Vault $vault = null): ?string
    {
        try {
            return Manifest::sha256(Manifest::build($vault ?? $this->vault, $env));
        } catch (VaultException) {
            return null;
        }
    }

    /** Signed here by a key the anchor lacks, and not changed since. */
    private function untrustedNow(string $env, ?string $sha256): bool
    {
        return isset($this->untrusted[$env]) && $this->untrusted[$env]['sha256'] === $sha256;
    }

    /** @return array{status: string, good: bool, sessionStale: bool, sha256: ?string, signedBy: ?string, message: string} */
    private function evaluate(string $env, ?Vault $vault = null): array
    {
        $vault ??= $this->vault;
        $verifier = new ManifestVerifier($vault);

        try {
            $sha256 = Manifest::sha256(Manifest::build($vault, $env));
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
