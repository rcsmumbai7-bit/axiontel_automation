<?php
declare(strict_types=1);
namespace App\Services;

/** Not an error: put the job back without using up a retry. */
final class DeferException extends \RuntimeException
{
    public function __construct(string $why, public int $seconds) { parent::__construct($why); }
}
