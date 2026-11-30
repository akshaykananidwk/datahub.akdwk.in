<?php
declare(strict_types=1);

namespace App\Core;

class HttpException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $extra = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function validation(array $errors, string $message = 'Validation failed'): self
    {
        return new self(422, 'validation_failed', $message, ['fields' => $errors]);
    }
}
