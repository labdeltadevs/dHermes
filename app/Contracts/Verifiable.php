<?php

namespace App\Contracts;

interface Verifiable
{
    /**
     * @return array<string, scalar|null|list<array<string, scalar>>>
     */
    public function verificationPayload(): array;

    public function verificationLabel(): string;
}
