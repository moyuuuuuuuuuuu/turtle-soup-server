<?php

declare(strict_types=1);

namespace App\Common\Contracts;

use App\Common\DTO\ProjectMailMessage;

interface ProjectMailGatewayInterface
{
    public function send(ProjectMailMessage $message, string $idempotencyKey): void;
}
