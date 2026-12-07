<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

/**
 * A test application cannot be deleted; the message is shown to the
 * administrator as the reason.
 */
class TestDataBlockedException extends \DomainException {
}
