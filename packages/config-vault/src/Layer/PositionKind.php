<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

enum PositionKind
{
    case End;
    case Start;
    case InSection;
    case After;
    case StartOfGroup;
    case AfterHeading;
}
