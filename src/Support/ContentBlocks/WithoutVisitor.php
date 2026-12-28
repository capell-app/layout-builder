<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentBlocks;

use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Session\Session as SessionStore;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request as CurrentRequest;
use Illuminate\Support\Facades\Session;
use LogicException;

/**
 * Runs work as if nobody in particular asked for it: no account, no session and no cookies. A copy that everybody gets
 * may be made while an editor or a buyer is asking, and a block such as a basket shows what is theirs.
 *
 * @internal
 */
final class WithoutVisitor
{
    /**
     * @template TResult
     *
     * @param  string  $address  the page that the work is about, which a block may link to
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    public static function run(string $address, Closure $work): mixed
    {
        $request = resolve('request');
        $auth = resolve(AuthManager::class);
        $sessions = resolve(SessionManager::class);
        $driver = config('session.driver');
        $store = app()->resolved('session.store') ? resolve('session.store') : null;

        $nobody = clone $auth;
        $nobody->forgetGuards();
        $nobody->resolveUsersUsing(static fn (?string $guard = null): mixed => $nobody->guard($guard)->user());

        try {
            config(['session.driver' => 'array']);
            $empty = new SessionManager(app());
            Session::swap($empty);
            $nothing = $empty->driver();
            throw_unless($nothing instanceof SessionStore, LogicException::class, 'The empty session cannot be used.');
            app()->instance('session.store', $nothing);
            Auth::swap($nobody);

            $plain = Request::create($address);
            $plain->setLaravelSession($nothing);
            CurrentRequest::swap($plain);

            return $work();
        } finally {
            config(['session.driver' => $driver]);
            Session::swap($sessions);
            $store === null ? app()->forgetInstance('session.store') : app()->instance('session.store', $store);
            Auth::swap($auth);
            CurrentRequest::swap($request);
        }
    }
}
