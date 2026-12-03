<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/**
 * The committed vault/config.json: which name prefixes are public in a JS bundle and which names a public entry
 * may reference. Parsing never throws; what is wrong is reported in $problems, names only (values are never
 * echoed: they could be secrets or unsafe bytes). With problems, $prefixes falls back to the defaults and
 * $references holds only the valid names.
 *
 *     {"public": {"prefixes": ["VITE_", "PUSHER_"], "references": ["APP_NAME"]}}
 *
 * An unknown key inside "public" is a problem that also fails the public export ($exportProblems). An unknown
 * top-level key is only a $problems entry, so an older reader keeps working when a new section appears.
 */
final readonly class VaultConfig
{
    /** A public prefix: what a name starts with, as the build tools match it. */
    public const string PREFIX_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.]*\z/';

    /** Keys safe to echo in a problem. */
    private const string KEY_PATTERN = '/^[A-Za-z0-9_.-]{1,64}\z/';

    /**
     * @param  list<string>  $prefixes  effective public prefixes
     * @param  list<string>  $references  names a public entry may reference without being exported
     * @param  list<string>  $problems  everything wrong with the file (shown by vault:check)
     * @param  list<string>  $exportProblems  the subset that makes the public export fail (fail closed)
     */
    public function __construct(
        public array $prefixes,
        public array $references,
        public array $problems = [],
        public array $exportProblems = [],
    ) {}

    public static function defaults(): self
    {
        return new self(Vault::PUBLIC_PREFIXES, []);
    }

    public static function read(string $path): self
    {
        if (! is_file($path)) {
            return self::defaults();
        }

        $content = @file_get_contents($path);

        return $content === false ? self::unreadable() : self::parse($content);
    }

    public static function unreadable(): self
    {
        return self::failed(sprintf('Vault: %s cannot be read.', Vault::CONFIG_FILE));
    }

    /** Parses the content of a config.json (the file itself is read by the caller, see {@see Vault::config()}). */
    public static function parse(string $content): self
    {
        try {
            $data = json_decode($content, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::failed(sprintf('Vault: %s is not valid JSON.', Vault::CONFIG_FILE));
        }

        if (! $data instanceof \stdClass) {
            return self::failed(sprintf('Vault: %s must be a JSON object.', Vault::CONFIG_FILE));
        }

        $problems = [];
        $exportProblems = [];
        $prefixes = Vault::PUBLIC_PREFIXES;
        $references = [];

        foreach (get_object_vars($data) as $key => $value) {
            if ($key !== 'public') {
                $problems[] = sprintf('Vault: %s has an unknown key%s.', Vault::CONFIG_FILE, self::keyLabel((string) $key));

                continue;
            }

            if (! $value instanceof \stdClass) {
                $exportProblems[] = sprintf('Vault: %s: "public" must be an object.', Vault::CONFIG_FILE);

                continue;
            }

            foreach (get_object_vars($value) as $name => $setting) {
                if ($name === 'prefixes') {
                    $parsed = self::parsePrefixes($setting, $exportProblems);
                    $prefixes = $parsed ?? $prefixes;
                } elseif ($name === 'references') {
                    $references = self::parseReferences($setting, $exportProblems);
                } else {
                    $exportProblems[] = sprintf('Vault: %s has an unknown key in "public"%s.', Vault::CONFIG_FILE, self::keyLabel((string) $name));
                }
            }
        }

        return new self($prefixes, $references, [...$problems, ...$exportProblems], $exportProblems);
    }

    private static function failed(string $problem): self
    {
        return new self(Vault::PUBLIC_PREFIXES, [], [$problem], [$problem]);
    }

    private static function keyLabel(string $key): string
    {
        return preg_match(self::KEY_PATTERN, $key) === 1 ? sprintf(': %s', $key) : '';
    }

    /**
     * @param  list<string>  $problems
     * @return list<string>|null null when invalid (the defaults stay)
     */
    private static function parsePrefixes(mixed $setting, array &$problems): ?array
    {
        if (! is_array($setting) || $setting === []) {
            $problems[] = sprintf('Vault: %s: public.prefixes must be a non-empty array of prefixes.', Vault::CONFIG_FILE);

            return null;
        }

        $valid = true;
        $prefixes = [];

        foreach ($setting as $index => $prefix) {
            if (! is_string($prefix) || preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
                $problems[] = sprintf('Vault: %s: public.prefixes[%d] is not a valid prefix (letters, digits, "_" and ".", not starting with a digit).', Vault::CONFIG_FILE, $index);
                $valid = false;
            } elseif (isset($prefixes[$prefix])) {
                $problems[] = sprintf('Vault: %s: public.prefixes[%d] is a duplicate.', Vault::CONFIG_FILE, $index);
                $valid = false;
            } else {
                $prefixes[$prefix] = true;
            }
        }

        return $valid ? array_map(strval(...), array_keys($prefixes)) : null;
    }

    /**
     * @param  list<string>  $problems
     * @return list<string> the valid names
     */
    private static function parseReferences(mixed $setting, array &$problems): array
    {
        if (! is_array($setting)) {
            $problems[] = sprintf('Vault: %s: public.references must be an array of names.', Vault::CONFIG_FILE);

            return [];
        }

        $names = [];

        foreach ($setting as $index => $name) {
            if (! is_string($name)) {
                $problems[] = sprintf('Vault: %s: public.references[%d] must be a string.', Vault::CONFIG_FILE, $index);
            } elseif (($problem = PublicReferences::allowProblem($name)) === null) {
                $names[$name] = true;
            } elseif (Vault::isValidVariableName($name)) {
                $problems[] = sprintf('Vault: %s: public.references[%d]: %s: %s', Vault::CONFIG_FILE, $index, $name, $problem);
            } else {
                // never the entry itself: it could carry a value or unsafe bytes
                $problems[] = sprintf('Vault: %s: public.references[%d]: %s', Vault::CONFIG_FILE, $index, $problem);
            }
        }

        return array_map(strval(...), array_keys($names));
    }
}
