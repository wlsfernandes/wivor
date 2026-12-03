<?php

namespace App\Services;

/** What the send job does after Amazon SES or the mailer throws. */
enum CrmSendFailure: string
{
    /** Temporary problem: back to pending with backoff, until the attempts run out. */
    case Retry = 'retry';
    /** SES refused this message: failed, no retry. */
    case Reject = 'reject';
    /** Account or credential problem that affects every email: pause all CRM sending. */
    case PauseSending = 'pause_sending';
    /** The request may have reached SES: failed, no retry, because a duplicate is worse than a miss. */
    case Ambiguous = 'ambiguous';
    /** Anything else: failed and logged as an error. */
    case Unexpected = 'unexpected';
}
