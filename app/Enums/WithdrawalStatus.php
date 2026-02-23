<?php

namespace App\Enums;

enum WithdrawalStatus: string
{
    case CREATED = 'CREATED';
    case BROADCASTED = 'BROADCASTED';
    case CONFIRMED = 'CONFIRMED';
    case FAILED = 'FAILED';
}
