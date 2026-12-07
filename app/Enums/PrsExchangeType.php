<?php

declare(strict_types=1);

namespace App\Enums;

enum PrsExchangeType: string
{
    case Reversible = 'reversible';
    case Irreversible = 'irreversible';
}
