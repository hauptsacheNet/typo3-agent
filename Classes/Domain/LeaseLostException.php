<?php

declare(strict_types=1);

namespace Hn\Agent\Domain;

/**
 * Thrown when a run reaches its end but no longer holds the task: agent:run
 * reclaimed it and another run claimed it. The database refused this run's
 * result and final status, so its caller must not report the task as done.
 */
final class LeaseLostException extends \RuntimeException {}
