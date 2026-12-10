<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class DiscourseApiAccessDenied extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct(502, $message);
    }
}
