<?php

declare(strict_types=1);

namespace Lyxvo\Validation;

/**
 * Marks a class as validated request input. Lyxvo fills it from the request
 * (JSON or form body plus query string), checks its rules and passes it to
 * the controller; invalid input answers 422 with the errors per field.
 *
 *     final class CreateOrder implements Input
 *     {
 *         public function __construct(
 *             #[Length(min: 1, max: 100)] public string $item,
 *             #[Range(min: 1, max: 99)] public int $qty = 1,
 *             #[Email] public ?string $email = null,
 *         ) {}
 *     }
 *
 *     #[Post('/orders')]
 *     public function create(CreateOrder $input): Response
 */
interface Input
{
}
