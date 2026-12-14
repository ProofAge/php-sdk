<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Exceptions;

/** HTTP 400: the request was malformed. getErrorCode() is the API's code, when the body has one. */
class BadRequestException extends ProofAgeException {}
