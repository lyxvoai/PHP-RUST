<?php

declare(strict_types=1);

namespace Lyxvo\Auth;

/** A freshly created API token. `$plain` is shown once and never stored. */
final readonly class NewToken implements \JsonSerializable
{
    /** @param list<string> $abilities */
    public function __construct(
        public int $id,
        #[\SensitiveParameter] public string $plain,
        public string $name,
        public array $abilities,
        public ?\DateTimeImmutable $expiresAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'token' => $this->plain,
            'name' => $this->name,
            'abilities' => $this->abilities,
            'expires_at' => $this->expiresAt?->format(\DateTimeInterface::ATOM),
        ];
    }
}
