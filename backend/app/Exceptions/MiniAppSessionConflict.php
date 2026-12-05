<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class MiniAppSessionConflict extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('Trình duyệt đang dùng một tài khoản Zalo khác. Hãy đăng xuất và mở lại dịch vụ.');
    }

    public function render(Request $request): ?Response
    {
        if ($request->expectsJson()) {
            return null;
        }

        return response()->view('miniapp-session-conflict', [], $this->getStatusCode());
    }
}
