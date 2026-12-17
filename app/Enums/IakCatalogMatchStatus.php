<?php

namespace App\Enums;

enum IakCatalogMatchStatus: string
{
    case VERIFIED_MATCH = 'VERIFIED_MATCH';
    case POSSIBLE_MATCH = 'POSSIBLE_MATCH';
    case AMBIGUOUS = 'AMBIGUOUS';
    case NO_MATCH = 'NO_MATCH';
    case NOT_VERIFIED = 'NOT_VERIFIED';
}
