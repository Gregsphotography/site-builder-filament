<?php

declare(strict_types=1);

namespace SiteBuilder\Filament\Tests;

use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use SiteBuilder\Components\Examples\StandardExamples;
use SiteBuilder\Components\Media\MediaAsset;
use SiteBuilder\Components\Media\MediaLibrary;
use SiteBuilder\Core\Rendering\DocumentRenderer;
use SiteBuilder\Core\Rendering\RenderContext;
use SiteBuilder\Core\SiteParts\SitePartCommands;
use SiteBuilder\Core\SiteParts\SitePartPayload;
use SiteBuilder\Filament\Pages\MediaLibrary as MediaLibraryPage;
use SiteBuilder\Filament\Resources\Pages\PageEditor;
use SiteBuilder\Filament\Resources\SiteParts\SitePartEditor;
use SiteBuilder\Filament\Tests\Fixtures\EditorUiTestCase;

class MediaLibraryUiTest extends EditorUiTestCase
{
    private ?string $storage = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', [
            '--path' => realpath(dirname((new \ReflectionClass(\SiteBuilder\Components\ComponentsServiceProvider::class))->getFileName(), 2).'/database/migrations'), '--realpath' => true, '--force' => true,
        ])->assertExitCode(0);
        Filament::getCurrentPanel()->pages([MediaLibraryPage::class]);
        $this->storage = sys_get_temp_dir().'/site-builder-media-ui-'.Str::uuid();
        $this->app->useStoragePath($this->storage);
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        if ($this->storage !== null) {
            File::deleteDirectory($this->storage);
        }
        parent::tearDown();
    }

    public function test_admin_defaults_persist_and_reject_stale_edits(): void
    {
        $admin = Livewire::test(MediaLibraryPage::class)->assertSee('Upload defaults')
            ->assertSet('defaults.optimize', true)->assertSet('defaults.keep_original', true);
        $stale = Livewire::test(MediaLibraryPage::class)->assertSet('defaultsVersion', 0);
        $admin->set('defaults.optimize', false)->set('defaults.keep_original', false)
            ->call('saveDefaults')->assertHasNoErrors()->assertSet('defaultsVersion', 1);
        $this->assertSame(['optimize' => false, 'keep_original' => false, 'write_version' => 1], app(MediaLibrary::class)->uploadDefaults());
        $stale->set('defaults.keep_original', true)->call('saveDefaults')->assertHasErrors(['defaults.optimize']);
        $this->assertFalse(app(MediaLibrary::class)->uploadDefaults()['keep_original']);
        Livewire::test(MediaLibraryPage::class)->assertSet('defaults.optimize', false)->assertSet('defaults.keep_original', false);
    }

    public function test_replacing_sample_images_removes_the_example_sources_and_dimensions_from_the_saved_draft(): void
    {
        $library = app(MediaLibrary::class);
        foreach (['standard.hero', 'standard.image', 'standard.image-text'] as $type) {
            $optimize = $type === 'standard.hero' && $library->optimizationAvailable();
            $asset = $library->store(UploadedFile::fake()->image('portrait.jpg', 400, 800), optimize: $optimize);
            $page = $this->page(Str::slug($type), app(StandardExamples::class)->document($type, 'en'));
            Livewire::test(PageEditor::class, ['record' => $page->id])
                ->set('formData.image', $asset->path)->call('saveSelected')->assertHasNoErrors()->assertSet('state', 'saved');

            $document = $page->fresh()->draft_content;
            $props = $document->nodes[0]->props;
            $this->assertSame($asset->path, $props->get('image'));
            $this->assertSame([], $props->get('sources'));
            $this->assertNull($props->get('width'));
            $this->assertNull($props->get('height'));
            $html = (string) app(DocumentRenderer::class)->render($document, new RenderContext('en'))->html;
            $this->assertStringContainsString('src="'.Storage::disk('public')->url($asset->path).'"', $html);
            $this->assertStringNotContainsString('/vendor/site-builder-components/examples/', $html);
            if ($optimize) {
                $this->assertStringContainsString('width="400" height="800"', $html);
                $this->assertStringContainsString('-320.webp 320w', $html);
            }
        }
    }

    public function test_replacing_a_sample_preserves_custom_dimensions_and_responsive_sources(): void
    {
        $library = app(MediaLibrary::class);
        $asset = $library->store(UploadedFile::fake()->image('portrait.jpg', 400, 800));
        $small = $library->store(UploadedFile::fake()->image('small.jpg', 200, 400));
        $page = $this->page('custom-image', app(StandardExamples::class)->document('standard.image', 'en'));
        $editor = Livewire::test(PageEditor::class, ['record' => $page->id]);
        $key = array_key_first($editor->get('formData.sources'));
        $editor->set('formData.width', 400)->set('formData.height', 800)
            ->set('formData.sources.'.$key.'.image', $small->path)->set('formData.sources.'.$key.'.width', 200)
            ->set('formData.image', $asset->path)->call('saveSelected')->assertHasNoErrors()->assertSet('state', 'saved');
        $props = $page->fresh()->draft_content->nodes[0]->props;
        $this->assertSame(400, $props->get('width'));
        $this->assertSame(800, $props->get('height'));
        $this->assertCount(1, $props->get('sources'));
        $this->assertSame($small->path, $props->get('sources')[0]->image);
        $this->assertSame(200, $props->get('sources')[0]->width);
    }

    public function test_replacing_a_gallery_image_resets_only_the_selected_examples_dimensions(): void
    {
        $asset = app(MediaLibrary::class)->store(UploadedFile::fake()->image('portrait.jpg', 400, 800));
        $page = $this->page('gallery-example', app(StandardExamples::class)->document('standard.gallery', 'en'));
        $editor = Livewire::test(PageEditor::class, ['record' => $page->id]);
        $key = array_key_first($editor->get('formData.items'));
        $editor->set('formData.items.'.$key.'.image', $asset->path)->call('saveSelected')->assertHasNoErrors()->assertSet('state', 'saved');
        $items = $page->fresh()->draft_content->nodes[0]->translations->get('en')->items;
        $this->assertSame($asset->path, $items[0]->image);
        $this->assertNull($items[0]->width);
        $this->assertNull($items[0]->height);
        $this->assertSame(1200, $items[1]->width);
        $this->assertSame(800, $items[1]->height);
    }

    public function test_the_first_edit_in_a_shared_section_also_resets_sample_image_metadata(): void
    {
        $this->installOptional('history-migrations');
        $this->installOptional('site-parts-migrations');
        $asset = app(MediaLibrary::class)->store(UploadedFile::fake()->image('portrait.jpg', 400, 800));
        $document = app(StandardExamples::class)->document('standard.image', 'en');
        $part = app(SitePartCommands::class)->create(auth()->user(), 'section', ['name' => 'Shared image'], SitePartPayload::document('section', $document))->part;
        Livewire::test(SitePartEditor::class, ['record' => $part->id])->set('formData.image', $asset->path)
            ->call('saveSelected')->assertHasNoErrors()->assertSet('state', 'saved');
        $props = $part->fresh()->draft_payload->document->nodes[0]->props;
        $this->assertSame($asset->path, $props->get('image'));
        $this->assertSame([], $props->get('sources'));
        $this->assertNull($props->get('width'));
        $this->assertNull($props->get('height'));
    }

    public function test_caption_uploads_bypass_image_optimization_and_reset_to_image_defaults(): void
    {
        $this->permissions['manageSiteBuilderMediaDefaults'] = false;
        $library = app(MediaLibrary::class);
        $file = UploadedFile::fake()->createWithContent('captions.vtt', "WEBVTT\n\n00:00.000 --> 00:01.000\nA silent sample\n");
        Livewire::test(MediaLibraryPage::class)->set('data.kind', 'track')
            ->assertDontSee('Optimise for the web')->assertDontSee('Keep original file')
            ->set('data.upload', $file)->call('save')->assertHasNoErrors()
            ->assertSee('Open WebVTT captions')->assertSet('data.kind', 'image')
            ->assertSet('data.optimize', $library->optimizationAvailable());
        $this->assertSame('text/vtt', MediaAsset::query()->sole()->mime);
    }

    public function test_editor_can_override_defaults_and_download_a_retained_file_with_media_permissions(): void
    {
        $library = app(MediaLibrary::class);
        if (! $library->optimizationAvailable()) {
            $this->markTestSkipped('Imagick with WebP support is needed to test optimised uploads.');
        }
        $this->permissions['manageSiteBuilderMediaDefaults'] = false;
        $editor = Livewire::test(MediaLibraryPage::class)->assertDontSee('Upload defaults')
            ->assertSet('data.optimize', true)->assertSet('data.keep_original', true);
        $editor->call('saveDefaults')->assertForbidden();

        $editor = Livewire::test(MediaLibraryPage::class)->set('data.optimize', false)->assertDontSee('Keep original file');
        $editor->set('data.upload', UploadedFile::fake()->image('direct.png', 900, 600))->call('save')->assertHasNoErrors()
            ->assertSet('data.optimize', true)->assertSet('data.keep_original', true);
        $this->assertSame('image/png', MediaAsset::query()->where('name', 'direct')->firstOrFail()->mime);

        $editor->set('data.keep_original', false)->set('data.upload', UploadedFile::fake()->image('discard.png', 900, 600))
            ->call('save')->assertHasNoErrors();
        $discard = MediaAsset::query()->where('name', 'discard')->firstOrFail();
        $this->assertSame('image/webp', $discard->mime);
        $this->assertNull($discard->original);

        $editor->set('data.upload', UploadedFile::fake()->image('retain.png', 900, 600))->call('save')->assertHasNoErrors();
        $retained = MediaAsset::query()->where('name', 'retain')->firstOrFail();
        $editor->assertSee('Download original')->call('downloadOriginal', $retained->id)->assertFileDownloaded('retain.png');

        $this->permissions['create'] = false;
        Livewire::test(MediaLibraryPage::class)->assertDontSee('Download original')->call('downloadOriginal', $retained->id)->assertForbidden();
    }
}
