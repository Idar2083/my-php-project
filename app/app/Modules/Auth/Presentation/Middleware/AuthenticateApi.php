<?php

declare(strict_types=1);

namespace App\Modules\Auth\Presentation\Middleware;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;

final class AuthenticateApi extends Authenticate
{
    public function handle($request, \Closure $next, ...$guards)
    {
        return parent::handle($request, $next, $request->hasSession() ? 'web' : 'api');
    }

    protected function redirectTo(Request $request): ?string
    {
        return null;
    }
}
