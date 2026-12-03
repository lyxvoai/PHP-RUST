<?php

declare(strict_types=1);

namespace Lyxvo\Validation;

use Lyxvo\Http\HttpException;

/** Invalid input: answers 422 with the messages per field. */
final class ValidationException extends HttpException
{
    /** @param array<string, list<string>> $errors field => messages */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(422, 'The given data is invalid.', details: ['fields' => $errors]);
    }
}
