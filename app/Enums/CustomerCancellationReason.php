<?php

declare(strict_types=1);

namespace App\Enums;

enum CustomerCancellationReason: string
{
    case ChangeSelection = 'change_selection';
    case ChangeDelivery = 'change_delivery';
    case RegisteredByMistake = 'registered_by_mistake';
    case NoLongerNeeded = 'no_longer_needed';
    case Other = 'other';
}
