<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use RuntimeException;

/** A website template package or manifest that cannot be accepted. The code is stable and machine readable. */
final class SiteTemplateException extends RuntimeException
{
    public function __construct(private readonly string $errorCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
    }

    public function code(): string
    {
        return $this->errorCode;
    }
}
