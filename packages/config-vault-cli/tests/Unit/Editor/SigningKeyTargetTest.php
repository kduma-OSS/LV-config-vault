<?php

declare(strict_types=1);

use App\Editor\KeyUnlock;
use App\Editor\SigningKeyTarget;
use App\Keys\SigningKeyResolver;
use KDuma\ConfigVault\Signing\SigningKey;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-signing-target-'.bin2hex(random_bytes(4));
    $this->dir = $this->root.'/vault';
    mkdir($this->dir, 0777, true);
    $this->key = SigningKey::generate();
    $this->target = fn (array $env): SigningKeyTarget => new SigningKeyTarget(new SigningKeyResolver($this->dir, null, fn (string $k): ?string => $env[$k] ?? null, 10));
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
    rmdir($this->root);
});

it('names the signing key and delegates to the resolver', function (): void {
    $target = ($this->target)(['VAULT_SIGNING_KEY' => $this->key->seed()]);

    expect($target->label())->toBe('signing.key')
        ->and($target->displayName())->toBe('the signing key')
        ->and($target->mayPrompt())->toBeFalse()
        ->and($target->needsUnlock())->toBeFalse();
});

it('unlocks the signing key through a key command in a KeyUnlock job', function (): void {
    $target = ($this->target)(['VAULT_SIGNING_KEY_COMMAND' => 'printf %s '.escapeshellarg($this->key->seed())]);

    expect($target->promptsThrough())->toBe('command')
        ->and($target->needsUnlock())->toBeTrue();

    $unlock = new KeyUnlock;
    $job = $unlock->begin($target);

    expect($job)->not->toBeNull()
        ->and($job['env'])->toBe('signing.key');

    $deadline = microtime(true) + 10;
    while ($unlock->running() && microtime(true) < $deadline) {
        usleep(20_000);
        $unlock->pump();
    }

    expect($target->isResolved())->toBeTrue();

    $target->forget();

    expect($target->isResolved())->toBeFalse();
});
