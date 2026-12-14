<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Exceptions;

/** HTTP 500 to 599: ProofAge or a gateway in front of it failed. */
class ServerException extends ProofAgeException {}
