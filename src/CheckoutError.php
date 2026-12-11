<?php

declare(strict_types=1);

namespace VexPay\OpenCart;

/** A checkout that can't start; the message is safe to show the buyer. */
final class CheckoutError extends \RuntimeException
{
}
