<?php

declare(strict_types=1);

namespace App\Common\DTO;

final readonly class ProjectMailMessage
{
    public function __construct(
        public string $to,
        public string $subject,
        public string $text = '',
        public string $html = '',
    ) {
    }
}
