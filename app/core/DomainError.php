<?php
declare(strict_types=1);

/** A business-rule violation whose message is safe to show to the user. */
class DomainError extends RuntimeException {}
