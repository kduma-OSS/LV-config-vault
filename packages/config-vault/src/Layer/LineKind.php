<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

enum LineKind
{
    case Blank;
    case Section;
    case Comment;
    case Entry;
    case Disabled;
    case Other;
}
