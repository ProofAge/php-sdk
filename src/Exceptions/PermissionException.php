<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Exceptions;

/** HTTP 403: the key may not do this (a suspended workspace, a verification of another workspace). */
class PermissionException extends ProofAgeException {}
