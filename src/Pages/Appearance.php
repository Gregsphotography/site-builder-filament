<?php

declare(strict_types=1);

namespace SiteBuilder\Filament\Pages;

use Filament\Facades\Filament;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use SiteBuilder\Core\Appearance\AppearanceCatalog;
use SiteBuilder\Core\Appearance\AppearanceManager;
use SiteBuilder\Core\Appearance\SiteAppearance;
use SiteBuilder\Core\Appearance\SiteAppearanceRevision;
use SiteBuilder\Core\Content\CanonicalJson;
use SiteBuilder\Core\Exceptions\WriteConflict;
use SiteBuilder\Core\Models\Page as ContentPage;
use SiteBuilder\Core\Rendering\LocaleCatalog;
use SiteBuilder\Core\SiteParts\SitePart;
use SiteBuilder\Core\SiteParts\SitePartCatalog;
use SiteBuilder\Core\SiteParts\SitePartCommands;
use SiteBuilder\Core\SiteParts\SitePartPayload;
use SiteBuilder\Filament\Resources\Pages\PageResource;
use SiteBuilder\Filament\Resources\SiteParts\SitePartResource;
use SiteBuilder\Filament\Support\OptionalComponents;

final class Appearance extends Page
{
    protected static ?string $navigationLabel = 'Appearance';

    protected string $view = 'site-builder-filament::pages.appearance';

    public array $data = [];

    #[Locked]
    public int $writeVersion = 0;

    #[Locked]
    public array $baseline = [];

    #[Locked]
    public array $review = [];

    public array $regionApprovals = [];

    public string $previewPage = '';

    public string $previewTemplate = '';

    public string $previewLocale = '';

    #[Locked]
    public string $previewUrl = '';

    public static function canAccess(): bool
    {
        $actor = Filament::getCurrentPanel() === null ? null : Filament::auth()->user();

        return $actor !== null && Gate::forUser($actor)->allows('viewAny', SiteAppearance::class);
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->previewLocale = app(LocaleCatalog::class)->default();
        if (app(AppearanceManager::class)->available()) {
            $this->loadDraft();
        }
    }

    public function getTitle(): string
    {
        return 'Appearance';
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        $fontOptions = app(AppearanceCatalog::class)->get($this->data['style'] ?? $this->baseline['style'])->fontOptions();
        $number = fn (string $key, string $label, int $min, int $max, string $suffix): TextInput => TextInput::make('settings.'.$key)->label($label)->integer()->minValue($min)->maxValue($max)->suffix($suffix)->placeholder('Style default');

        return $schema->components([
            Hidden::make('version'), Hidden::make('style'), Hidden::make('preset'),
            Section::make('Brand basics')->description('Leave a setting empty to use the selected style’s default.')->schema([
                ColorPicker::make('settings.accent')->label('Accent colour')->hex(),
                ColorPicker::make('settings.surface')->label('Background colour')->hex(),
                ColorPicker::make('settings.text')->label('Text colour')->hex(),
                ColorPicker::make('settings.accent_text')->label('Text on accent')->hex(),
                Select::make('settings.font_body')->label('Body font')->options($fontOptions)->placeholder('Style default'),
                Select::make('settings.font_heading')->label('Heading font')->options($fontOptions)->placeholder('Style default'),
            ])->columns(2),
            Section::make('Advanced design')->description('Fine-tune the shared design. Page and section overrides stay in place.')->collapsible()->collapsed()->schema([
                $number('body_size', 'Body text size', 14, 22, 'px'), $number('heading_scale', 'Heading scale', 80, 140, '%'),
                $number('line_height', 'Line height', 120, 200, '%'), $number('content_width', 'Content width', 640, 1600, 'px'),
                $number('section_space', 'Section spacing', 16, 128, 'px'), $number('radius', 'Corner radius', 0, 48, 'px'),
                $number('border_width', 'Button border width', 0, 4, 'px'), $number('button_space', 'Button vertical padding', 8, 32, 'px'),
            ])->columns(2),
            Section::make('Shared header and footer')->description('Choose editable resources or create a starter. Existing content is kept when you change styles.')->schema([
                Select::make('header_id')->live()->label('Header')->options(fn (): array => $this->partOptions('header'))->placeholder('Use each page’s own header'),
                Select::make('footer_id')->live()->label('Footer')->options(fn (): array => $this->partOptions('footer'))->placeholder('Use each page’s own footer'),
            ])->columns(2),
        ])->statePath('data');
    }

    public function choosePreset(string $preset): void
    {
        $this->editable();
        $style = app(AppearanceCatalog::class)->get($this->data['style'] ?? '');
        abort_unless(array_key_exists($preset, $style->presets()), 422);
        $this->data['preset'] = $preset;
        $this->saveDraft();
    }

    public function saveDraft(): bool
    {
        $this->editable();
        try {
            $saved = app(AppearanceManager::class)->saveDraft($this->actor(), $this->currentDraft(), $this->writeVersion);
        } catch (WriteConflict) {
            $this->addError('data', 'Another editor changed this appearance. Your input is retained; copy it before reloading the page.');

            return false;
        }
        $this->accept($saved);
        $this->review = [];
        $this->resetErrorBag();
        Notification::make()->title('Appearance draft saved')->success()->send();

        return true;
    }

    public function resetSettings(): void
    {
        $this->editable();
        $this->data['settings'] = [];
        $this->saveDraft();
    }

    public function createStarter(string $kind): void
    {
        $this->editable();
        abort_unless(in_array($kind, ['header', 'footer'], true), 422);
        $actor = $this->actor();
        if (! $this->saveDraft()) {
            return;
        }
        $part = DB::transaction(function () use ($actor, $kind) {
            $style = app(AppearanceCatalog::class)->get($this->baseline['style']);
            $document = $style->starter($kind, app(LocaleCatalog::class)->default());
            $result = app(SitePartCommands::class)->create($actor, $kind, ['name' => 'Site '.ucfirst($kind)], SitePartPayload::document($kind, $document));
            $draft = $this->baseline;
            $draft[$kind.'_id'] = $result->part->id;
            $draft[$kind.'_ref'] = null;
            $this->accept(app(AppearanceManager::class)->saveDraft($actor, $draft, $this->writeVersion));

            return $result->part;
        }, 3);
        $this->redirect(SitePartResource::getUrl('edit', ['record' => $part->id]));
    }

    public function editRegion(string $kind): void
    {
        $this->editable();
        abort_unless(in_array($kind, ['header', 'footer'], true), 422);
        if ($this->editUrl($kind) === null) {
            throw ValidationException::withMessages(['data.'.$kind.'_id' => 'Choose a shared '.$kind.' first.']);
        }
        if (! $this->saveDraft()) {
            return;
        }
        $id = $this->baseline[$kind.'_id'] ?? null;
        abort_unless(is_string($id), 404);
        $draft = $this->baseline;
        $draft[$kind.'_ref'] = null;
        $this->accept(app(AppearanceManager::class)->saveDraft($this->actor(), $draft, $this->writeVersion));
        $this->redirect(SitePartResource::getUrl('edit', ['record' => $id]));
    }

    public function reviewSite(): void
    {
        if (! $this->saveDraft()) {
            return;
        }
        $this->review = app(AppearanceManager::class)->review($this->actor(), $this->writeVersion);
        $this->regionApprovals = [];
        foreach ($this->review['pages'] as $page) {
            if ($page['canUpdate'] && $page['canReplaceRegion']) {
                $this->regionApprovals[$page['id']] = [];
            }
        }
    }

    public function publishSite(): void
    {
        $this->editable();
        abort_if($this->review === [], 422);
        if (! app(CanonicalJson::class)->equals(app(AppearanceManager::class)->validateDraft($this->currentDraft()), $this->baseline)) {
            throw ValidationException::withMessages(['data' => 'Save and review your current appearance changes before publishing.']);
        }
        try {
            app(AppearanceManager::class)->publish($this->actor(), $this->writeVersion, $this->review['fingerprint'], $this->regionApprovals);
        } catch (WriteConflict) {
            $this->addError('data', 'The appearance or a shared resource changed. Your input is retained; reload and review the site again.');

            return;
        }
        $this->review = [];
        $this->loadDraft();
        Notification::make()->title('Site appearance published')->success()->send();
    }

    public function restoreStyle(string $revision): void
    {
        $this->editable();
        $saved = app(AppearanceManager::class)->restore($this->actor(), $revision, $this->writeVersion);
        $this->accept($saved);
        $this->review = [];
        Notification::make()->title('Previous appearance restored to draft')->body('Review and publish it when ready.')->success()->send();
    }

    public function stagePage(int $pageId, bool $follow): void
    {
        $this->editable();
        if (! $this->saveDraft()) {
            return;
        }
        $this->writeVersion = app(AppearanceManager::class)->stagePageFollowing($this->actor(), $pageId, $follow, $this->writeVersion);
        $this->review = [];
        $this->refreshPreview();
    }

    public function selectTemplate(string $template): void
    {
        $options = app(OptionalComponents::class)->templateOptions($this->previewLocale);
        abort_unless(array_key_exists($template, $options), 422);
        $this->previewTemplate = $template;
        $this->previewPage = '';
        $this->refreshPreview();
    }

    public function updatedPreviewPage(): void
    {
        $this->previewTemplate = '';
        $this->refreshPreview();
    }

    public function updatedPreviewLocale(): void
    {
        abort_unless(app(LocaleCatalog::class)->has($this->previewLocale), 422);
        $this->refreshPreview();
    }

    #[Unexposed]
    public function presets(): array
    {
        return app(AppearanceCatalog::class)->get($this->baseline['style'])->presets();
    }

    #[Unexposed]
    public function templates(): array
    {
        return app(OptionalComponents::class)->templateOptions($this->previewLocale);
    }

    #[Unexposed]
    public function previewPages(): array
    {
        $actor = $this->actor();

        return ContentPage::query()->orderBy('title')->get()->filter(fn ($page) => Gate::forUser($actor)->allows('preview', $page))->pluck('title', 'id')->all();
    }

    #[Unexposed]
    public function revisions(): array
    {
        return Gate::forUser($this->actor())->allows('restore', SiteAppearance::class)
            ? SiteAppearanceRevision::query()->orderByDesc('sequence')->limit(20)->get()->all() : [];
    }

    #[Unexposed]
    public function editUrl(string $slot): ?string
    {
        $id = $this->data[$slot.'_id'] ?? null;

        return ! is_string($id) || $id === '' ? null : SitePartResource::getUrl('edit', ['record' => $id]);
    }

    #[Unexposed]
    public function createPageUrl(): string
    {
        return PageResource::getUrl('create', $this->previewTemplate === '' ? [] : ['template' => $this->previewTemplate]);
    }

    private function partOptions(string $kind): array
    {
        if (! app(SitePartCatalog::class)->available() || ! Gate::forUser($this->actor())->allows('viewAny', SitePart::class)) {
            return [];
        }

        return app(SitePartCatalog::class)->searchPage($this->actor(), kind: $kind, limit: 100)['entries']
            ->filter(fn ($part) => Gate::forUser($this->actor())->allows('use', $part) && Gate::forUser($this->actor())->allows('preview', $part))->pluck('name', 'id')->all();
    }

    private function currentDraft(): array
    {
        $values = $this->form->getState();
        $draft = ['version' => 1, 'style' => $values['style'], 'preset' => $values['preset'], 'settings' => $values['settings'] ?? [],
            'header_id' => ($values['header_id'] ?? null) ?: null, 'footer_id' => ($values['footer_id'] ?? null) ?: null];
        foreach (['header', 'footer'] as $slot) {
            $draft[$slot.'_ref'] = ($draft[$slot.'_id'] === ($this->baseline[$slot.'_id'] ?? null)) ? ($this->baseline[$slot.'_ref'] ?? null) : null;
        }

        return $draft;
    }

    private function loadDraft(): void
    {
        $this->accept(app(AppearanceManager::class)->draft($this->actor()));
    }

    private function accept(array $saved): void
    {
        $this->baseline = $saved['data'];
        $this->writeVersion = $saved['version'];
        $this->form->fill($this->baseline);
        $this->refreshPreview();
    }

    private function refreshPreview(): void
    {
        $parameters = ['version' => $this->writeVersion, 'locale' => $this->previewLocale];
        if ($this->previewPage !== '') {
            $parameters['page'] = $this->previewPage;
        }
        if ($this->previewTemplate !== '') {
            $parameters['template'] = $this->previewTemplate;
        }
        $this->previewUrl = URL::temporarySignedRoute(Filament::getCurrentPanel()->generateRouteName('site-builder.appearance-preview'), now()->addMinutes(30), $parameters);
    }

    private function editable(): void
    {
        abort_unless(self::canAccess() && app(AppearanceManager::class)->available(), 403);
        Gate::forUser($this->actor())->authorize('update', SiteAppearance::class);
    }

    private function actor(): Authenticatable
    {
        return Filament::auth()->user() ?? abort(403);
    }
}
