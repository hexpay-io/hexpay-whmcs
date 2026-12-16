<?php

namespace HexPay\Whmcs\Payment;

enum CreateOutcome
{
    case Created;
    case Reused;
    /** The open payment is already completed; send the client through the return flow. */
    case Completed;
    /** Invoice does not belong to the client or does not exist. */
    case Forbidden;
    /** Invoice is not Unpaid, not on this gateway, or has nothing to pay. */
    case NotPayable;
    /** Anything else: the client sees "temporarily unavailable", the admin gets a Gateway Log entry. */
    case Unavailable;
}
