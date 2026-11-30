<?php

namespace App\Events;

use App\Models\DesignProject;
use App\Models\DesignProjectGrant;
use Illuminate\Foundation\Events\Dispatchable;

/** A workspace member was given access to one design (EA-3 E-05): they are told, in the app and by email. */
class DesignAccessGranted
{
    use Dispatchable;

    public function __construct(
        public readonly DesignProjectGrant $grant,
        public readonly DesignProject $project,
        public readonly int $grantedBy,
    ) {}
}
