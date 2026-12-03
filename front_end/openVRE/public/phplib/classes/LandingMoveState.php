<?php

namespace OpenVRE;


/**
 * State of an Airlock landing move. The data move is done when the move is
 * COMPLETED and its landing artifact set is READY_FOR_SUBMISSION.
 */
enum LandingMoveState: string
{
    case Planned = "PLANNED";
    case Completed = "COMPLETED";
    case Expired = "EXPIRED";
    case Cancelled = "CANCELLED";
    case Failed = "FAILED";


    public function isFinalFailure(): bool
    {
        return in_array($this, array(self::Expired, self::Cancelled, self::Failed), true);
    }
}
