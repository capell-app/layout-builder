<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Support\ContentBlocks\WithoutVisitor;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Request as CurrentRequest;

/** @return array<string, mixed> what a block can learn of the person who is asking */
function whoIsAsking(): array
{
    return [
        'account' => Auth::user()?->getAuthIdentifier(),
        'account of the guard' => auth('web')->id(),
        'account of the request' => request()->user()?->getAuthIdentifier(),
        'account of a permission' => Gate::allows('is-somebody'),
        'session' => session('basket'),
        'session of the request' => request()->session()->get('basket'),
        'session store' => resolve('session.store')->get('basket'),
        'cookie' => request()->cookie('basket'),
        'typed' => request()->input('email'),
        'address' => request()->url(),
        'link' => url('/here'),
    ];
}

it('hides from a block who is asking, and brings them back afterwards', function (bool $fails): void {
    Gate::define('is-somebody', static fn (User $user): bool => $user->getAuthIdentifier() === 7);
    session()->put('basket', 'theirs');
    $request = Request::create('https://editor.test/admin?email=buyer@example.com', cookies: ['basket' => 'theirs']);
    $request->setLaravelSession(resolve('session.store'));
    CurrentRequest::swap($request);
    Auth::setUser((new class extends User
    {
        public function hasRole(): bool
        {
            return false;
        }
    })->forceFill(['id' => 7]));
    $before = whoIsAsking();
    $inside = [];

    $work = static function () use (&$inside, $fails): bool {
        $inside = whoIsAsking();
        session()->put('basket', 'left behind');
        throw_if($fails, RuntimeException::class, 'The block failed.');

        return true;
    };

    $draw = static fn (): mixed => WithoutVisitor::run('https://example.com/visit', $work);
    $fails ? expect($draw)->toThrow(RuntimeException::class) : $draw();

    expect($before)->toMatchArray(['account' => 7, 'account of a permission' => true, 'session' => 'theirs', 'cookie' => 'theirs'])
        ->and($inside)->toBe([
            'account' => null,
            'account of the guard' => null,
            'account of the request' => null,
            'account of a permission' => false,
            'session' => null,
            'session of the request' => null,
            'session store' => null,
            'cookie' => null,
            'typed' => null,
            'address' => 'https://example.com/visit',
            'link' => 'https://example.com/here',
        ])
        ->and(whoIsAsking())->toBe($before);
})->with(['the block is drawn' => false, 'the block fails' => true]);
