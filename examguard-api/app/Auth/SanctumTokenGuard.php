<?php

namespace App\Auth;

use Illuminate\Auth\RequestGuard;
use Illuminate\Http\Request;

class SanctumTokenGuard extends RequestGuard
{
    protected ?Request $resolvedRequest = null;

    public function user()
    {
        if (! is_null($this->user) && $this->resolvedRequest === $this->request) {
            return $this->user;
        }

        // Preserve user explicitly injected via actingAs() when no bearer token overrides it.
        if (! is_null($this->user) && $this->resolvedRequest === null && ! $this->request->bearerToken()) {
            return $this->user;
        }

        $this->resolvedRequest = $this->request;

        return $this->user = call_user_func(
            $this->callback, $this->request, $this->getProvider()
        );
    }

    public function setRequest(Request $request)
    {
        $this->request = $request;

        if ($this->resolvedRequest !== null && $this->resolvedRequest !== $request) {
            $this->user = null;
        }

        return $this;
    }
}
