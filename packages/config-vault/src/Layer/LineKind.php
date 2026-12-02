<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

enum LineKind
{
    case Blank;
    case Section;
    case Subsection;
    case Comment;
    case Heading;
    case Separator;
    case Entry;
    case Disabled;
    case Placeholder;
    case Other;
}
