<?php
declare(strict_types=1);
namespace App\Services;

final class GraphException extends \RuntimeException
{
    public const RETRY = 'retry';         // Meta did not accept it; safe to send again later
    public const PERMANENT = 'permanent';
    public const UNKNOWN = 'unknown';     // request went out but no answer came back; a resend could duplicate

    public function __construct(string $message, public int $metaCode, public string $kind, public int $http = 0) { parent::__construct($message); }
}
