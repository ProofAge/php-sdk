<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Exceptions;

/** HTTP 409: the request conflicts with the state of the resource, or an Idempotency-Key is in use. */
class ConflictException extends ProofAgeException {}
