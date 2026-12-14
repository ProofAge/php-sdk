<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Exceptions;

/** HTTP 402: a payment method is required. getErrorData() carries the trial and quota fields of the body. */
class PaymentRequiredException extends ProofAgeException {}
