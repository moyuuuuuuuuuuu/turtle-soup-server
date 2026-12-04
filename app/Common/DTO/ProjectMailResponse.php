<?php

declare(strict_types=1);

namespace App\Common\DTO;

final readonly class ProjectMailResponse
{
    public function __construct(public int $status, public string $body)
    {
    }
}
