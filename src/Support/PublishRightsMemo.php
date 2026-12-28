<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Support\Permissions\PermissionTeamContext;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Where somebody may publish, asked once in a request: a screen asks it again for every widget and every row. Bound as a
 * scoped instance, so a process that handles several requests or jobs starts each of them with no answers.
 *
 * Only what a person may do is kept here. Which pages are published can change at any moment and is read every time.
 */
final class PublishRightsMemo
{
    /** @var array<string, bool> */
    private array $answers = [];

    /** @param  Closure(): bool  $ask */
    public function remember(Authenticatable $actor, string $question, Closure $ask): bool
    {
        $id = $actor->getAuthIdentifier();

        if (! is_int($id) && ! is_string($id)) {
            return $ask();
        }

        // Roles are read for the site that is open, so another open site is another question.
        return $this->answers[implode('|', [$actor::class, $id, PermissionTeamContext::activeTeamId(), $question])] ??= $ask();
    }
}
