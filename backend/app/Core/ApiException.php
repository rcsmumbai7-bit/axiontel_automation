<?php
declare(strict_types=1);
namespace App\Core;

final class ApiException extends \RuntimeException
{
    public function __construct(public int $status, string $message, public ?array $errors = null) { parent::__construct($message); }
}
