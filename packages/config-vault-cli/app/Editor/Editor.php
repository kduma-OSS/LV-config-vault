<?php

declare(strict_types=1);

namespace App\Editor;

use App\Editor\Http\Request;
use App\Editor\Http\Response;
use App\Editor\Http\Server;
use App\Editor\Security\Guard;
use App\Keys\KeyTarget;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;

final class Editor
{
    /**
     * Serves the editor for $vault until it is quit, idle or interrupted. Returns the exit code (0).
     *
     * @param  callable(string): void  $say  receives the start URL and the final line, nothing else is ever output
     * @param  ?KeyResolver  $keys  required when $options->reveal is on; forgotten after the key TTL and on exit
     * @param  ?SigningSession  $signing  turns signing on (state in the matrix, POST /api/sign); its key is forgotten after each sign, {@see EditorOptions::$signingKeySeconds} after an unlock nobody signed with, and on exit
     *
     * @throws \InvalidArgumentException when reveal is on without a key resolver
     */
    public static function run(Vault $vault, EditorOptions $options, callable $say, ?KeyResolver $keys = null, ?SigningSession $signing = null): int
    {
        if ($options->reveal && $keys === null) {
            throw new \InvalidArgumentException('Reveal needs a key resolver.');
        }

        $reveal = $options->reveal ? $keys : null;
        $ttl = new KeyTtl;
        $signingDeadline = new KeyTtl; // its own clock: a signing unlock must not extend (or be extended by) the reveal TTL
        // the one KeyUnlock of the session (one job slot for every key): the construction point to extend when another action needs a key
        $unlock = $reveal === null && $signing === null ? null : new KeyUnlock(self::unlockCallback($ttl, $signingDeadline));

        return self::serve(
            $options,
            static fn (Server $server): \Closure => (new EditorApi(
                $vault,
                onQuit: static fn () => $server->stopAfterResponse(),
                keys: $reveal,
                onReveal: $ttl->touch(...),
                idleSeconds: $options->idleSeconds,
                unlock: $unlock,
                signing: $signing,
            ))->handle(...),
            $say,
            $unlock === null ? null : static fn () => self::housekeeping($unlock, $ttl, $options->keyTtlSeconds, $reveal, $signingDeadline, $options->signingKeySeconds, $signing),
            $unlock === null ? null : static function () use ($reveal, $signing, $unlock): void {
                $unlock->shutdown();
                $reveal?->forget();
                $signing?->forgetKey();
            },
        );
    }

    /** What happens when a key was unlocked: the signing key starts its own short deadline, every other key resets the reveal TTL. @return \Closure(UnlockTarget): void */
    public static function unlockCallback(KeyTtl $ttl, KeyTtl $signingDeadline): \Closure
    {
        return static function (UnlockTarget $target) use ($ttl, $signingDeadline): void {
            $target instanceof SigningKeyTarget ? $signingDeadline->touch() : $ttl->touch();
        };
    }

    /**
     * What the server does between requests: finishes a key job, forgets the reveal key after its TTL and the signing key after its
     * own (short) deadline when nobody signed with it. Each key has its own clock, paused only while that very key is being unlocked:
     * a long env-key unlock does not keep the signing seed in memory past its deadline, nor the other way round.
     */
    public static function housekeeping(KeyUnlock $unlock, KeyTtl $ttl, int $keyTtlSeconds, ?KeyResolver $reveal, KeyTtl $signingDeadline, int $signingKeySeconds, ?SigningSession $signing): void
    {
        $unlock->pump();

        $unlocking = $unlock->runningLabel();

        if ($unlocking === KeyTarget::SIGNING || $unlocking === null) {
            // not while an env key is being unlocked (its clock is paused)
            if ($ttl->expired($keyTtlSeconds)) {
                $reveal?->forget();
            }
        }

        if ($unlocking !== KeyTarget::SIGNING && $signingDeadline->expired($signingKeySeconds)) {
            $signing?->forgetKey(); // an unlocked signing key nobody signed with
        }
    }

    /**
     * The wiring without the application, so the HTTP layer can be exercised with a stand-in.
     *
     * @param  \Closure(Server): (\Closure(Request, string): Response)  $app
     * @param  callable(string): void  $say
     * @param  ?\Closure(): void  $onTick
     * @param  ?\Closure(): void  $onStop
     */
    public static function serve(EditorOptions $options, \Closure $app, callable $say, ?\Closure $onTick = null, ?\Closure $onStop = null): int
    {
        $server = new Server($options);
        $port = $server->listen();
        $token = Guard::randomToken();
        $guard = new Guard($port, $token, $app($server));

        $say(sprintf('Vault editor: http://127.0.0.1:%d/?token=%s', $port, $token));
        $say(sprintf('Press Ctrl+C to stop (stops by itself after %s without requests).', self::duration($options->idleSeconds)));

        $reason = $server->serve($guard, $onTick, $onStop);

        $say(sprintf('Vault editor stopped (%s).', $reason));

        return 0;
    }

    private static function duration(int $seconds): string
    {
        if ($seconds % 60 === 0) {
            $minutes = intdiv($seconds, 60);

            return $minutes.($minutes === 1 ? ' minute' : ' minutes');
        }

        return $seconds.($seconds === 1 ? ' second' : ' seconds');
    }
}
