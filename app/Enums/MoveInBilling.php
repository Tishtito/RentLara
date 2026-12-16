<?php

namespace App\Enums;

/** How a new tenant's first rent (on the move-in bill) is charged; chosen at each move-in. */
enum MoveInBilling: string
{
    /** Rent for the days from move-in up to the next billing day (rent × days ÷ 30). */
    case Prorated = 'prorated';

    /** A full month's rent for the same days; the next monthly bill is still on the next billing day. */
    case FullMonth = 'full_month';
}
