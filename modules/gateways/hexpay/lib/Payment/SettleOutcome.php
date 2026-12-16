<?php

namespace HexPay\Whmcs\Payment;

enum SettleOutcome: string
{
    /** Invoice credited now. */
    case Settled = 'settled';
    /** Already credited earlier (repeated webhook, race with the client return). */
    case Duplicate = 'duplicate';
    /** Not credited; the admin was notified. */
    case ManualReview = 'manual_review';
    /** Not settled yet (temporary failure, concurrent settlement, not completed): try again later. */
    case Retry = 'retry';
}
