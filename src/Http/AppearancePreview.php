<?php

declare(strict_types=1);

namespace SiteBuilder\Filament\Http;

use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use SiteBuilder\Core\Appearance\AppearanceManager;
use SiteBuilder\Core\Appearance\AppearanceRuntime;
use SiteBuilder\Core\Content\Document;
use SiteBuilder\Core\Models\Page;
use SiteBuilder\Core\Rendering\LocaleCatalog;
use SiteBuilder\Core\Rendering\PageResponse;
use SiteBuilder\Filament\Pages\Appearance;
use SiteBuilder\Filament\Support\OptionalComponents;

final class AppearancePreview
{
    public function __invoke(Request $request, AppearanceManager $manager, PageResponse $response): Response
    {
        abort_unless(Appearance::canAccess(), 403);
        $data = $request->validate(['version' => ['required', 'integer', 'min:0'], 'locale' => ['required', 'string', 'max:12'], 'page' => ['nullable', 'integer', 'min:1'], 'template' => ['nullable', 'string', 'max:100']]);
        abort_unless(app(LocaleCatalog::class)->has($data['locale']), 404);
        abort_if(isset($data['page'], $data['template']), 422);
        $actor = Filament::auth()->user() ?? abort(403);
        $saved = $manager->draft($actor);
        abort_unless((int) $data['version'] === $saved['version'], 409, 'The appearance draft changed. Refresh the preview.');
        if (isset($data['page'])) {
            $page = Page::query()->findOrFail($data['page']);
            Gate::forUser($actor)->authorize('preview', $page);
            $page = clone $page;
            $page->draft_content = $page->published_content ?? $page->draft_content ?? new Document;
        } else {
            $components = app(OptionalComponents::class);
            $options = $components->templateOptions($data['locale']);
            $template = $data['template'] ?? array_key_first($options);
            abort_if($template !== null && ! array_key_exists($template, $options), 404);
            $document = $template === null ? new Document : ($components->template($template, $data['locale']) ?? new Document);
            $layout = app(AppearanceRuntime::class)->previewLayout($saved['data']);
            $page = new Page;
            $page->forceFill(['title' => 'Style preview', 'layout' => $layout, 'draft_content' => $document]);
        }

        return $manager->withDraftAppearance($actor, $saved['data'], fn (array $appearance): Response => $response->previewAppearance($page, $data['locale'], $appearance));
    }
}
