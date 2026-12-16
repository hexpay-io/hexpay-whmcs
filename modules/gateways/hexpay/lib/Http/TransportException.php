<?php

namespace HexPay\Whmcs\Http;

use RuntimeException;

/** Network failure: no HTTP response was received (DNS, TLS, timeout, ...). */
final class TransportException extends RuntimeException
{
}
