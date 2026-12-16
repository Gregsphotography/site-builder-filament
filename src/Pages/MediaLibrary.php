<?php

declare(strict_types=1);

namespace SiteBuilder\Filament\Pages;

use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use SiteBuilder\Core\Exceptions\WriteConflict;
use SiteBuilder\Core\Installation\SetupAuthorization;
use SiteBuilder\Core\Models\Page as ContentPage;
use SiteBuilder\Core\Rendering\LocaleCatalog;
use SiteBuilder\Filament\Support\OptionalComponents;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Explicitly enabled local-library screen. Host media adapters continue to take priority. */
final class MediaLibrary extends Page
{
    protected static ?string $navigationLabel = 'Media library';

    protected static ?string $title = 'Media library';

    protected string $view = 'site-builder-filament::pages.media-library';

    #[Locked]
    public ?string $selectedAsset = null;

    #[Locked]
    public int $assetVersion = 0;

    #[Locked]
    public bool $uploadOptimizationAvailable = false;

    #[Locked]
    public ?int $defaultsVersion = null;

    public array $data = [];

    public array $defaults = [];

    public static function canAccess(): bool
    {
        $actor = Filament::getCurrentPanel() === null ? null : Filament::auth()->user();

        return $actor !== null && (app(SetupAuthorization::class)->media($actor, 'view') ?? Gate::forUser($actor)->allows('viewAny', ContentPage::class))
            && in_array(self::class, Filament::getCurrentPanel()->getPages(), true)
            && app(OptionalComponents::class)->media()?->available() === true;
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->fillUpload();
        if ($this->canConfigureDefaults()) {
            $defaults = app(OptionalComponents::class)->media()->uploadDefaults();
            if ($defaults !== null) {
                $this->defaultsVersion = $defaults['write_version'];
                $this->defaultsForm->fill($defaults);
            }
        }
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        $locales = app(LocaleCatalog::class)->all();

        return $schema->components([
            Select::make('kind')->label('Media type')->options(['image' => 'Image', 'video' => 'Video (MP4 or WebM)', 'track' => 'Captions (WebVTT)'])->default('image')->required()->live()
                ->afterStateUpdated(function (): void {
                    $this->data['upload'] = [];
                })
                ->visible(fn (): bool => $this->selectedAsset === null),
            FileUpload::make('upload')->key(fn (): string => 'upload-'.($this->data['kind'] ?? 'image'))->label('File')->acceptedFileTypes(fn (): array => match ($this->data['kind'] ?? 'image') {
                'video' => ['video/mp4', 'video/webm'], 'track' => ['text/vtt', 'text/plain', 'application/octet-stream'], default => ['image/jpeg', 'image/png', 'image/apng', 'image/webp', 'image/gif', 'image/avif', 'image/avif-sequence'],
            })->maxSize(fn (): int => (int) config('site-builder-components.media.'.match ($this->data['kind'] ?? 'image') {
                'video' => 'video_max_kilobytes', 'track' => 'track_max_kilobytes', default => 'max_kilobytes'
            }, match ($this->data['kind'] ?? 'image') {
                'video' => 102400, 'track' => 1024, default => 10240
            }))
                ->helperText(fn (): string => 'Maximum on this server: '.number_format((app(OptionalComponents::class)->media()->uploadReadiness($this->data['kind'] ?? 'image')['effective_kilobytes']) / 1024, 1).' MiB. Videos must already be browser-ready.')
                ->storeFiles(false)->required(fn (): bool => $this->selectedAsset === null)->visible(fn (): bool => $this->selectedAsset === null),
            TextInput::make('name')->maxLength(255)->visible(fn (): bool => $this->selectedAsset === null),
            Toggle::make('optimize')->label('Optimise for the web')->live()
                ->helperText('Creates smaller WebP versions for the site. Animated images are used as uploaded.')
                ->visible(fn (): bool => $this->selectedAsset === null && ($this->data['kind'] ?? 'image') === 'image' && $this->uploadOptimizationAvailable),
            Toggle::make('keep_original')->label('Keep original file')
                ->helperText('Media managers can download the original from the library.')
                ->visible(fn (Get $get): bool => $this->selectedAsset === null && ($this->data['kind'] ?? 'image') === 'image' && $this->uploadOptimizationAvailable && $get('optimize') === true),
            Select::make('locale')->label('Alternative text language')->options(array_combine($locales, $locales))->required()
                ->live()->afterStateUpdated(fn (): mixed => $this->fillAssetAlt())->visible(fn (): bool => ($this->data['kind'] ?? 'image') === 'image'),
            TextInput::make('alt')->label('Alternative text')->maxLength(1000)->helperText('Describe the image in this language. Decorative use can be selected separately on a page.')->visible(fn (): bool => ($this->data['kind'] ?? 'image') === 'image'),
        ])->statePath('data')->disabled(fn (): bool => ! $this->canManage());
    }

    #[Unexposed]
    public function defaultsForm(Schema $schema): Schema
    {
        return $schema->components([
            Toggle::make('optimize')->label('Optimise new uploads for the web'),
            Toggle::make('keep_original')->label('Keep original files when optimising'),
        ])->statePath('defaults');
    }

    public function saveDefaults(): void
    {
        abort_unless(self::canAccess() && $this->canConfigureDefaults() && $this->defaultsVersion !== null, 403);
        $data = $this->defaultsForm->getState();
        try {
            $this->defaultsVersion = app(OptionalComponents::class)->media()->updateUploadDefaults(
                $data['optimize'], $data['keep_original'], $this->defaultsVersion,
            );
        } catch (WriteConflict) {
            throw ValidationException::withMessages(['defaults.optimize' => 'Another administrator changed the upload defaults. Reload the page to see the current settings.']);
        }
        if ($this->selectedAsset === null && empty($this->data['upload']) && $this->uploadOptimizationAvailable) {
            $this->data['optimize'] = $data['optimize'];
            $this->data['keep_original'] = $data['keep_original'];
        }
        Notification::make()->title('Upload defaults saved')->success()->send();
    }

    public function save(): void
    {
        $this->authorizeManage();
        $data = $this->form->getState();
        if (($data['kind'] ?? 'image') === 'image' && ! app(LocaleCatalog::class)->has($data['locale'] ?? '')) {
            throw ValidationException::withMessages(['data.locale' => 'Choose a configured language.']);
        }
        $media = app(OptionalComponents::class)->media();
        $asUploaded = false;
        if ($this->selectedAsset !== null) {
            try {
                $media->updateAlt($this->selectedAsset, [$data['locale'] => $data['alt'] ?? ''], $this->assetVersion);
            } catch (WriteConflict) {
                throw ValidationException::withMessages(['data.alt' => 'This image was changed by another editor. Your text is retained. Copy it, then click Edit alternative text on the image to reload before retrying.']);
            }
        } else {
            if (! ($data['upload'] ?? null) instanceof UploadedFile) {
                throw ValidationException::withMessages(['data.upload' => 'Choose a file to upload.']);
            }
            $kind = $data['kind'] ?? 'image';
            $name = ($data['name'] ?? null) ?: null;
            $optimize = $kind === 'image' && $this->uploadOptimizationAvailable && ($data['optimize'] ?? false);
            try {
                $asset = match ($kind) {
                    'image' => $media->store($data['upload'], [$data['locale'] => $data['alt'] ?? ''], $name,
                        optimize: $optimize, keepOriginal: $data['keep_original'] ?? true),
                    'video' => $media->storeVideo($data['upload'], $name),
                    'track' => $media->storeTrack($data['upload'], $name),
                    default => throw ValidationException::withMessages(['kind' => 'Choose an available media type.']),
                };
            } catch (ValidationException $exception) {
                $errors = [];
                foreach ($exception->errors() as $field => $messages) {
                    $errors['data.'.($field === 'file' ? 'upload' : $field)] = $messages;
                }
                throw ValidationException::withMessages($errors);
            } catch (Throwable $exception) {
                report($exception);
                throw ValidationException::withMessages(['data.upload' => 'The file could not be saved. Retry or check the storage configuration.']);
            }
            $asUploaded = $optimize && $asset->variant_widths === null;
        }
        $this->selectedAsset = null;
        $this->assetVersion = 0;
        $this->fillUpload();
        $notification = Notification::make()->title('Media saved')->success();
        if ($asUploaded) {
            $notification->title('Image saved as uploaded')->body('This image format or animation was preserved.');
        }
        $notification->send();
    }

    public function editAsset(string $id): void
    {
        $this->authorizeManage('update');
        $asset = app(OptionalComponents::class)->media()->entries()->firstWhere('id', $id) ?? abort(404);
        $this->selectedAsset = (string) $asset->id;
        $this->assetVersion = (int) $asset->write_version;
        $locale = app(LocaleCatalog::class)->default();
        $this->form->fill(['locale' => $locale, 'alt' => $asset->alt[$locale] ?? '']);
    }

    public function newUpload(): void
    {
        $this->authorizeManage('upload');
        $this->selectedAsset = null;
        $this->assetVersion = 0;
        $this->fillUpload();
    }

    public function downloadOriginal(string $id): StreamedResponse
    {
        $this->authorizeManage('update');

        return app(OptionalComponents::class)->media()->downloadOriginal($id) ?? abort(404);
    }

    #[Unexposed]
    public function assets(): array
    {
        abort_unless(self::canAccess(), 403);

        $media = app(OptionalComponents::class)->media();
        $locale = app(LocaleCatalog::class)->default();

        return $media->entries('all')->map(fn ($asset): array => [
            'id' => (string) $asset->id, 'name' => $asset->name, 'url' => $media->thumbnailUrl($asset),
            'width' => $asset->width, 'height' => $asset->height, 'alt' => $asset->alt[$locale] ?? '',
            'mime' => $asset->mime, 'kind' => str_starts_with($asset->mime, 'image/') ? 'image' : (str_starts_with($asset->mime, 'video/') ? 'video' : 'track'),
            'original_retained' => $asset->original !== null,
        ])->all();
    }

    #[Unexposed]
    public function canConfigureDefaults(): bool
    {
        $actor = Filament::getCurrentPanel() === null ? null : Filament::auth()->user();

        return $actor !== null && Gate::forUser($actor)->allows('manageSiteBuilderMediaDefaults');
    }

    #[Unexposed]
    public function canManage(): bool
    {
        return $this->canMedia($this->selectedAsset === null ? 'upload' : 'update');
    }

    #[Unexposed]
    public function canMedia(string $ability): bool
    {
        $actor = Filament::getCurrentPanel() === null ? null : Filament::auth()->user();

        return $actor !== null && (app(SetupAuthorization::class)->media($actor, $ability) ?? Gate::forUser($actor)->allows('create', ContentPage::class));
    }

    private function authorizeManage(?string $ability = null): void
    {
        abort_unless(self::canAccess(), 403);
        abort_unless($this->canMedia($ability ?? ($this->selectedAsset === null ? 'upload' : 'update')), 403);
    }

    private function fillUpload(): void
    {
        $media = app(OptionalComponents::class)->media();
        $this->uploadOptimizationAvailable = $media->optimizationAvailable();
        $defaults = $this->uploadOptimizationAvailable ? $media->uploadDefaults() : null;
        $this->form->fill([
            'kind' => 'image', 'locale' => app(LocaleCatalog::class)->default(),
            'optimize' => $defaults['optimize'] ?? false,
            'keep_original' => $defaults['keep_original'] ?? true,
        ]);
    }

    private function fillAssetAlt(): void
    {
        if ($this->selectedAsset === null) {
            return;
        }
        $this->authorizeManage();
        $asset = app(OptionalComponents::class)->media()->entries()->firstWhere('id', $this->selectedAsset) ?? abort(404);
        $locale = $this->data['locale'] ?? '';
        $this->data['alt'] = app(LocaleCatalog::class)->has($locale) ? ($asset->alt[$locale] ?? '') : '';
    }
}
