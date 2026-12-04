<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

/** Status recorded after a follow-up call. */
enum CallStatus: string
{
    use HasValues;

    case Interested = 'Interested';
    case NotInterested = 'Not Interested';
    case NotAnswered = 'Not Answered';
    case Callback = 'Callback';
    case Closed = 'Closed';

    /** Outcomes that end the calling: no next follow-up is scheduled. */
    public function endsFollowups(): bool
    {
        return $this === self::Closed || $this === self::NotInterested;
    }
}
