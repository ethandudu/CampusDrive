<?php

namespace CampusDrive\Infrastructure\Queue;

enum JobType: string
{
    /** Scan a quarantined upload with ClamAV, then promote or discard it. Payload: {"key": "<object key>"} */
    case Scan = 'scan';

    /** Delete an object after its database row is gone. Payload: {"area": "files|quarantine", "key": "..."} */
    case DeleteObject = 'delete_object';

    /**
     * Email a link to choose a new password, if the address has an account. Payload: {"email": "..."}, erased once
     * the job is over (DatabaseJobQueue).
     */
    case PasswordReset = 'password_reset';

    /** Periodic housekeeping (orphaned quarantine objects, finished jobs). */
    case Cleanup = 'cleanup';
}
