<?php

declare(strict_types=1);

namespace App\Editor;

/** One validated change of a layer file (built by ChangeSet, which owns all the rules). */
final readonly class Change
{
    public const string DISABLE = 'disable';

    public const string ENABLE = 'enable';

    public const string REMOVE_DISABLED = 'remove-disabled';

    public const string CONVERT_COMMENTED = 'convert-commented';

    public const string SET = 'set';

    public const string REMOVE = 'remove';

    public const string COMMENT = 'comment';

    public const string ADD_SECTION = 'add-section';

    public const string REMOVE_SECTION = 'remove-section';

    /** Internal (never parsed from a request): the placeholder "# KEY=" of a new key in default.env. */
    public const string PLACEHOLDER = 'placeholder';

    /** Internal: the default definition goes, the key stays (it is defined in another layer): it becomes a placeholder in place. */
    public const string RESTORE_PLACEHOLDER = 'restore-placeholder';

    /** Internal: the key is defined nowhere any more: its placeholder in default.env goes. */
    public const string DROP_PLACEHOLDER = 'drop-placeholder';

    public const string LITERAL = 'literal';

    public const string EXPRESSION = 'expression';

    public const string SECRET = 'secret';

    /**
     * @param  string  $op  one of the operation constants (self::SET, self::REMOVE, self::COMMENT, self::ADD_SECTION, self::REMOVE_SECTION)
     * @param  string  $name  variable name, or the section name for the section operations
     * @param  string  $file  base name of the layer file the change goes to
     * @param  ?string  $env  null for default.env
     * @param  string  $mode  self::LITERAL|EXPRESSION|SECRET (set only)
     * @param  ?string  $comment  normalised comment text, null removes the comment (comment only)
     */
    public function __construct(
        public string $op,
        public string $column,
        public string $file,
        public string $path,
        public ?string $env,
        public string $name,
        #[\SensitiveParameter] public string $value = '',
        public string $mode = self::LITERAL,
        public ?string $section = null,
        public ?string $after = null,
        public ?string $before = null,
        public ?string $comment = null,
    ) {}
}
