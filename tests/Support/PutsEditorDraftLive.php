<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Support;

use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\LayoutBuilder\Actions\EditorDrafts\PublishEditorDraftAction;
use Illuminate\Foundation\Auth\User;

/** What was saved in the visual editor is a draft. This puts it live, as Publish does. */
final class PutsEditorDraftLive
{
    public static function of(Page $page, ?User $actor = null): void
    {
        $page = $page->fresh();
        $actor ??= auth()->user();
        $draft = $page instanceof Page ? PageDraft::of($page) : null;

        if ($page instanceof Page && $draft instanceof PageDraft && $actor instanceof User) {
            PublishEditorDraftAction::run($page, $actor, $draft->revision, makesVisible: false);
        }
    }
}
