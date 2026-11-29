<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\HandleCors as FrameworkHandleCors;
use Illuminate\Http\Request;

class HandleCors extends FrameworkHandleCors
{
    protected function hasMatchingPath(Request $request): bool
    {
        // Widget routes are embedded on other sites and set their own CORS.
        // The global policy rejects those origins before WidgetCors can run,
        // so the browser preflight fails with no Access-Control-Allow-Origin.
        if ($request->is('api/v1/widget') || $request->is('api/v1/widget/*')
            || $request->is('api/widget') || $request->is('api/widget/*')) {
            return false;
        }

        return parent::hasMatchingPath($request);
    }
}
