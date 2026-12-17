<?php

declare(strict_types=1);

namespace SiteBuilder\Filament\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use SiteBuilder\Core\Appearance\AppearanceExchange;
use SiteBuilder\Core\Appearance\AppearanceManager;
use SiteBuilder\Core\Appearance\SiteAppearanceRevision;
use SiteBuilder\Core\Content\Document;
use SiteBuilder\Core\Content\JsonObject;
use SiteBuilder\Core\Content\Node;
use SiteBuilder\Core\Exchange\Exchange;
use SiteBuilder\Core\Exchange\ExchangeSchema;
use SiteBuilder\Core\Exchange\Snapshot;
use SiteBuilder\Core\Persistence\PageCommands;
use SiteBuilder\Core\Persistence\PageLocks;
use SiteBuilder\Core\SiteParts\ContentDependencies;
use SiteBuilder\Core\SiteParts\SitePart;
use SiteBuilder\Core\SiteParts\SitePartCommands;
use SiteBuilder\Core\SiteParts\SitePartExchange;
use SiteBuilder\Core\SiteParts\SitePartLocks;
use SiteBuilder\Core\SiteParts\SitePartPayload;
use SiteBuilder\Filament\Pages\Appearance;
use SiteBuilder\Filament\Resources\Pages\CreatePage;
use SiteBuilder\Filament\Resources\SiteParts\SitePartEditor;
use SiteBuilder\Filament\Tests\Fixtures\EditorUiTestCase;

class AppearanceWorkflowTest extends EditorUiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->installOptional('history-migrations');
        $this->installOptional('site-parts-migrations');
        $this->installOptional('appearance-migrations');
    }

    public function test_site_publication_changes_multiple_live_pages_without_publishing_content_drafts(): void
    {
        $pages = [];
        foreach (range(1, 22) as $index) {
            $page = $this->page('appearance-'.$index);
            $page->forceFill(['status' => 'published', 'published_content' => $page->draft_content])->save();
            $page->forceFill(['draft_content' => new Document([new Node('existing', 'standard.text', translations: new JsonObject(['en' => (object) ['heading' => 'Unpublished draft']]))])])->save();
            $pages[] = $page;
        }
        $manager = app(AppearanceManager::class);
        $actor = auth()->user();
        $draft = $manager->defaults();
        $draft['preset'] = 'editorial';
        $draft['settings'] = ['accent' => '#783b2b', 'radius' => 4];
        $saved = $manager->saveDraft($actor, $draft, 0);
        $report = $manager->review($actor, $saved['version']);
        $this->assertCount(22, $report['pages']);
        $this->assertCount(0, array_filter($report['pages'], fn ($page) => $page['reason'] !== null));
        $manager->publish($actor, $saved['version'], $report['fingerprint']);
        $this->assertSame(22, DB::table('site_builder_appearance_pages')->where('mode', 'follow')->count());
        $this->get('/appearance-1')->assertOk()->assertSee('data-site-builder-theme="editorial"', false)->assertSee('Existing page content')->assertDontSee('Unpublished draft')->assertSee('--sb-radius:4px', false);
        $this->assertSame('Unpublished draft', $pages[0]->fresh()->draft_content->nodes[0]->translations->get('en')->heading);
        $this->assertSame(1, SiteAppearanceRevision::query()->count());
        $new = app(PageCommands::class)->create($actor, ['title' => 'New page', 'layout' => 'components.business'], ['en' => 'appearance-new'], new Document)->page;
        $this->assertSame('follow', DB::table('site_builder_appearance_pages')->where('page_id', $new->id)->value('mode'));
    }

    public function test_appearance_screen_previews_and_publishes_a_style_without_a_sample_page(): void
    {
        $screen = Livewire::test(Appearance::class)->assertOk()->assertSee('Choose a style')->assertSee('Start with a page');
        $this->get($screen->get('previewUrl'))->assertOk()->assertSee('Style preview');
        $screen->call('choosePreset', 'editorial')->assertHasNoErrors()->assertSet('data.preset', 'editorial');
        $this->get($screen->get('previewUrl'))->assertOk()->assertSee('data-site-builder-theme="editorial"', false);
        $screen->call('selectTemplate', 'standard.about');
        $this->get($screen->get('previewUrl'))->assertOk()->assertSee('A team with a shared purpose');
        $screen->call('reviewSite')->assertHasNoErrors()->assertSee('Review site changes')->call('publishSite')->assertHasNoErrors();
        $this->assertSame('editorial', SiteAppearanceRevision::query()->sole()->payload['preset']);
    }

    public function test_site_publication_includes_selected_header_draft_and_rejects_stale_review(): void
    {
        $page = $this->page('appearance-header');
        $page->forceFill(['status' => 'published', 'published_content' => $page->draft_content])->save();
        $actor = auth()->user();
        $document = new Document([new Node('shared-heading', 'standard.text', translations: new JsonObject(['en' => (object) ['heading' => 'Our shared header']]))]);
        $part = app(SitePartCommands::class)->create($actor, 'header', ['name' => 'Header'], SitePartPayload::document('header', $document))->part;
        $manager = app(AppearanceManager::class);
        $draft = $manager->defaults();
        $draft['header_id'] = $part->id;
        $saved = $manager->saveDraft($actor, $draft, 0);
        $report = $manager->review($actor, $saved['version']);
        $page->forceFill(['write_version' => 1])->save();
        try {
            $manager->publish($actor, $saved['version'], $report['fingerprint']);
            $this->fail('Stale review must not publish.');
        } catch (ValidationException) {
            $this->assertSame(0, SiteAppearanceRevision::query()->count());
        }
        $report = $manager->review($actor, $saved['version']);
        $manager->publish($actor, $saved['version'], $report['fingerprint']);
        $this->get('/appearance-header')->assertOk()->assertSee('Our shared header');
        $this->assertNotNull($part->fresh()->current_revision_id);
    }

    public function test_restore_recovers_exact_shared_header_and_exceptions_wait_for_publication(): void
    {
        $page = $this->page('appearance-restore');
        $page->forceFill(['status' => 'published', 'published_content' => $page->draft_content])->save();
        $actor = auth()->user();
        $document = fn (string $heading): Document => new Document([new Node('shared-heading', 'standard.text', translations: new JsonObject(['en' => (object) ['heading' => $heading]]))]);
        $parts = app(SitePartCommands::class);
        $part = $parts->create($actor, 'header', ['name' => 'Header'], SitePartPayload::document('header', $document('Original header')))->part;
        $manager = app(AppearanceManager::class);
        $draft = $manager->defaults();
        $draft['header_id'] = $part->id;
        $saved = $manager->saveDraft($actor, $draft, 0);
        $first = $manager->publish($actor, $saved['version'], $manager->review($actor, $saved['version'])['fingerprint']);
        $lease = app(SitePartLocks::class)->acquire($actor, $part->id);
        $parts->saveDraft($actor, $part->id, $lease->token, $lease->writeVersion, SitePartPayload::document('header', $document('New header')));
        app(SitePartLocks::class)->release($actor, $part->id, $lease->token);
        $saved = $manager->draft($actor);
        $manager->publish($actor, $saved['version'], $manager->review($actor, $saved['version'])['fingerprint']);
        $this->get('/appearance-restore')->assertOk()->assertSee('New header')->assertDontSee('Original header');
        $saved = $manager->draft($actor);
        $restored = $manager->restore($actor, $first->id, $saved['version']);
        $manager->publish($actor, $restored['version'], $manager->review($actor, $restored['version'])['fingerprint']);
        $this->get('/appearance-restore')->assertOk()->assertSee('Original header')->assertDontSee('New header');
        $this->assertSame('New header', $part->fresh()->draft_payload->document->nodes[0]->translations->get('en')->heading);
        try {
            app(ContentDependencies::class)->assertUnusedRevision($first->payload['header']['revisionId']);
            $this->fail('A header used by appearance history must remain protected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $saved = $manager->draft($actor);
        $version = $manager->stagePageFollowing($actor, $page->id, false, $saved['version']);
        $this->get('/appearance-restore')->assertSee('Original header');
        $manager->publish($actor, $version, $manager->review($actor, $version)['fingerprint']);
        $this->get('/appearance-restore')->assertOk()->assertDontSee('Original header');
    }

    public function test_custom_layout_is_reported_and_injection_or_low_contrast_is_refused(): void
    {
        $page = $this->page('appearance-custom');
        $page->forceFill(['layout' => 'custom.wrapper'])->save();
        $manager = app(AppearanceManager::class);
        $actor = auth()->user();
        $draft = $manager->defaults();
        $draft['settings'] = ['accent' => '#000000;display:none'];
        try {
            $manager->saveDraft($actor, $draft, 0);
            $this->fail('CSS input must be rejected.');
        } catch (ValidationException) {
            $this->assertSame(0, SiteAppearanceRevision::query()->count());
        }
        $draft['settings'] = ['text' => '#ffffff', 'surface' => '#ffffff'];
        try {
            $manager->saveDraft($actor, $draft, 0);
            $this->fail('Unreadable colours must be rejected.');
        } catch (ValidationException) {
            $this->assertSame(0, SiteAppearanceRevision::query()->count());
        }
        $draft['settings'] = [];
        $saved = $manager->saveDraft($actor, $draft, 0);
        $review = $manager->review($actor, $saved['version']);
        $this->assertStringContainsString('layout', $review['pages'][0]['reason']);
        $manager->publish($actor, $saved['version'], $review['fingerprint']);
        $this->assertSame(0, DB::table('site_builder_appearance_pages')->count());
    }

    public function test_editor_can_create_a_non_fictional_shared_header_starter(): void
    {
        $screen = Livewire::test(Appearance::class);
        $html = html_entity_decode($screen->html(), ENT_QUOTES | ENT_HTML5);
        foreach (['header', 'footer'] as $slot) {
            $this->assertStringContainsString("wire:click=\"createStarter('$slot')\"", $html);
        }
        $screen->call('createStarter', 'header')->assertHasNoErrors();
        $part = SitePart::query()->sole();
        $this->assertSame('header', $part->kind);
        $this->assertSame('standard.brand', $part->draft_payload->document->nodes[0]->children[0]->type);
        $this->assertSame([], $part->draft_payload->document->nodes[0]->children[1]->translations->get('en')->items);
        $this->assertSame($part->id, app(AppearanceManager::class)->draft(auth()->user())['data']['header_id']);
    }

    public function test_shared_header_can_be_edited_previewed_and_published_from_appearance(): void
    {
        $page = $this->page('appearance-header-editor');
        $page->forceFill(['status' => 'published', 'published_content' => $page->draft_content])->save();
        Livewire::test(Appearance::class)->call('createStarter', 'header')->assertHasNoErrors();
        $part = SitePart::query()->sole();
        $brand = $part->draft_payload->document->nodes[0]->children[0];
        $editor = Livewire::test(SitePartEditor::class, ['record' => $part->id])
            ->assertSee('return to Appearance')
            ->call('selectNode', $brand->id)
            ->set('formData.name', 'Our shared brand')
            ->call('saveSelected')
            ->assertSet('state', 'saved');
        app(SitePartLocks::class)->release(auth()->user(), $part->id, $editor->get('leaseToken'));

        $screen = Livewire::test(Appearance::class);
        $this->get($screen->get('previewUrl'))->assertOk()->assertSee('Our shared brand');
        $screen->call('reviewSite')->assertHasNoErrors()->call('publishSite')->assertHasNoErrors();
        $this->get('/appearance-header-editor')->assertOk()->assertSee('Our shared brand');
    }

    public function test_chosen_template_is_preselected_when_creating_a_page(): void
    {
        Livewire::withQueryParams(['template' => 'standard.about'])
            ->test(CreatePage::class)
            ->assertSet('data.template', 'standard.about');
    }

    public function test_unpublished_shared_header_keeps_existing_pins_but_cannot_be_attached_again(): void
    {
        $page = $this->page('appearance-unpublished-header');
        $page->forceFill(['status' => 'published', 'published_content' => $page->draft_content])->save();
        $actor = auth()->user();
        $document = new Document([new Node('shared-heading', 'standard.text', translations: new JsonObject(['en' => (object) ['heading' => 'Still visible']]))]);
        $commands = app(SitePartCommands::class);
        $part = $commands->create($actor, 'header', ['name' => 'Header'], SitePartPayload::document('header', $document))->part;
        $manager = app(AppearanceManager::class);
        $draft = $manager->defaults();
        $draft['header_id'] = $part->id;
        $saved = $manager->saveDraft($actor, $draft, 0);
        $revision = $manager->publish($actor, $saved['version'], $manager->review($actor, $saved['version'])['fingerprint']);
        $lease = app(SitePartLocks::class)->acquire($actor, $part->id);
        $commands->unpublish($actor, $part->id, $lease->token, $lease->writeVersion);
        app(SitePartLocks::class)->release($actor, $part->id, $lease->token);
        $this->get('/appearance-unpublished-header')->assertOk()->assertSee('Still visible');

        $this->expectException(ValidationException::class);
        $manager->restore($actor, $revision->id, $manager->draft($actor)['version']);
    }

    public function test_page_specific_header_is_preserved_until_the_editor_accepts_replacing_it(): void
    {
        $actor = auth()->user();
        $document = fn (string $heading): Document => new Document([new Node('heading', 'standard.text', translations: new JsonObject(['en' => (object) ['heading' => $heading]]))]);
        $parts = app(SitePartCommands::class);
        $created = $parts->create($actor, 'header', ['name' => 'Header'], SitePartPayload::document('header', $document('Page-specific version')));
        $lease = app(SitePartLocks::class)->acquire($actor, $created->part->id);
        $published = $parts->publish($actor, $created->part->id, $lease->token, $lease->writeVersion, $created->draftDigest);
        app(SitePartLocks::class)->release($actor, $created->part->id, $lease->token);
        $reference = $published->part->revisions()->findOrFail($published->part->current_revision_id)->reference();
        $pageDocument = new Document($document('Page body')->nodes, new JsonObject(['site-builder.render' => (object) ['version' => 1, 'composition' => (object) ['version' => 1, 'header' => $reference->jsonSerialize()]]]));
        $page = $this->page('appearance-own-header', $pageDocument);
        $page->forceFill(['status' => 'published', 'published_content' => $pageDocument])->save();

        $manager = app(AppearanceManager::class);
        $saved = $manager->saveDraft($actor, $manager->defaults(), 0);
        $review = $manager->review($actor, $saved['version']);
        $this->assertNull($review['pages'][0]['reason']);
        $manager->publish($actor, $saved['version'], $review['fingerprint']);
        $this->get('/appearance-own-header')->assertOk()->assertSee('Page-specific version');

        $lease = app(SitePartLocks::class)->acquire($actor, $created->part->id);
        $parts->saveDraft($actor, $created->part->id, $lease->token, $lease->writeVersion, SitePartPayload::document('header', $document('Shared version')));
        app(SitePartLocks::class)->release($actor, $created->part->id, $lease->token);
        $saved = $manager->draft($actor);
        $saved['data']['header_id'] = $created->part->id;
        $saved = $manager->saveDraft($actor, $saved['data'], $saved['version']);
        $review = $manager->review($actor, $saved['version']);
        $this->assertSame('A page-specific header needs review.', $review['pages'][0]['reason']);
        $this->assertTrue($review['pages'][0]['canReplaceRegion']);
        Livewire::test(Appearance::class)->call('reviewSite')->assertSee('Use shared header');
        $manager->publish($actor, $saved['version'], $review['fingerprint']);
        $this->get('/appearance-own-header')->assertOk()->assertSee('Page-specific version')->assertDontSee('Shared version');

        $saved = $manager->draft($actor);
        $version = $manager->stagePageFollowing($actor, $page->id, true, $saved['version']);
        $review = $manager->review($actor, $version);
        $this->assertSame(['header'], $review['pages'][0]['conflicts']);
        $manager->publish($actor, $version, $review['fingerprint'], [$page->id => ['header']]);
        $this->get('/appearance-own-header')->assertOk()->assertSee('Shared version')->assertDontSee('Page-specific version');

        $lease = app(SitePartLocks::class)->acquire($actor, $created->part->id);
        $parts->saveDraft($actor, $created->part->id, $lease->token, $lease->writeVersion, SitePartPayload::document('header', $document('Updated shared version')));
        app(SitePartLocks::class)->release($actor, $created->part->id, $lease->token);
        $saved = $manager->draft($actor);
        $review = $manager->review($actor, $saved['version']);
        $this->assertNull($review['pages'][0]['reason']);
        $manager->publish($actor, $saved['version'], $review['fingerprint']);
        $this->get('/appearance-own-header')->assertOk()->assertSee('Updated shared version');
    }

    private function pageWithTwoRegionConflicts(): array
    {
        $actor = auth()->user();
        $parts = app(SitePartCommands::class);
        $locks = app(SitePartLocks::class);
        $manager = app(AppearanceManager::class);
        $draft = $manager->defaults();
        $document = fn (string $heading): Document => new Document([new Node('heading', 'standard.text', translations: new JsonObject(['en' => (object) ['heading' => $heading]]))]);
        $pins = [];
        foreach (['header', 'footer'] as $slot) {
            $local = $parts->create($actor, $slot, ['name' => 'Local '.$slot], SitePartPayload::document($slot, $document('Local '.$slot)));
            $lease = $locks->acquire($actor, $local->part->id);
            $published = $parts->publish($actor, $local->part->id, $lease->token, $lease->writeVersion, $local->draftDigest);
            $locks->release($actor, $local->part->id, $lease->token);
            $pins[$slot] = $published->part->revisions()->sole()->reference()->jsonSerialize();
            $draft[$slot.'_id'] = $parts->create($actor, $slot, ['name' => 'Shared '.$slot], SitePartPayload::document($slot, $document('Shared '.$slot)))->part->id;
        }
        $body = new Document($document('Page body')->nodes, new JsonObject(['site-builder.render' => (object) ['version' => 1, 'composition' => (object) ['version' => 1, ...$pins]]]));
        $pages = app(PageCommands::class);
        $created = $pages->create($actor, ['title' => 'Regions', 'layout' => 'components.business'], ['en' => 'regions'], $body);
        $id = $created->page->id;
        $lease = app(PageLocks::class)->acquire($actor, $id);
        $pages->publish($actor, $id, $lease->token, $lease->writeVersion, $created->draftDigest);
        app(PageLocks::class)->release($actor, $id, $lease->token);
        $manager->saveDraft($actor, $draft, 0);

        return [$id, $pins];
    }

    public function test_accepting_only_the_header_preserves_the_page_footer_across_site_publications(): void
    {
        [$id] = $this->pageWithTwoRegionConflicts();
        $screen = Livewire::test(Appearance::class)->call('reviewSite')->assertHasNoErrors()
            ->assertSee('Use shared header')->assertSee('Use shared footer')
            ->set('regionApprovals.'.$id, ['header'])->call('publishSite')->assertHasNoErrors();
        $this->get('/regions')->assertOk()->assertSee('Shared header')->assertSee('Local footer')
            ->assertDontSee('Local header')->assertDontSee('Shared footer');
        $screen->set('previewPage', (string) $id);
        $this->get($screen->get('previewUrl'))->assertOk()->assertSee('Shared header')->assertSee('Local footer')->assertDontSee('Shared footer');

        $screen->call('choosePreset', 'editorial')->call('reviewSite')->assertSee('keep its own footer')
            ->call('publishSite')->assertHasNoErrors();
        $this->get('/regions')->assertOk()->assertSee('data-site-builder-theme="editorial"', false)
            ->assertSee('Shared header')->assertSee('Local footer')->assertDontSee('Shared footer');

        $screen->call('reviewSite')->call('stagePage', $id, true)->call('reviewSite')
            ->assertSet('review.pages.0.conflicts', ['footer'])
            ->set('regionApprovals.'.$id, ['footer'])->call('publishSite')->assertHasNoErrors();
        $this->get('/regions')->assertOk()->assertSee('Shared header')->assertSee('Shared footer');
    }

    public function test_a_withdrawn_original_region_cannot_be_made_live_by_keeping_a_page_separate(): void
    {
        [$id, $pins] = $this->pageWithTwoRegionConflicts();
        $actor = auth()->user();
        $screen = Livewire::test(Appearance::class)->call('reviewSite')->set('regionApprovals.'.$id, ['footer'])
            ->call('publishSite')->assertHasNoErrors()->call('reviewSite')->call('stagePage', $id, false)
            ->call('reviewSite')->assertSet('review.blocked', false);
        $pin = $pins['footer'];
        $lease = app(SitePartLocks::class)->acquire($actor, $pin->resourceId);
        app(SitePartCommands::class)->withdraw($actor, $pin->resourceId, $lease->token, $lease->writeVersion, $pin->revisionId, 'Outdated footer');
        app(SitePartLocks::class)->release($actor, $pin->resourceId, $lease->token);

        $screen->call('publishSite')->assertHasErrors('appearance')
            ->call('reviewSite')->assertSet('review.blocked', true)->assertSee('Cannot keep separate')
            ->call('publishSite')->assertHasErrors('appearance');
        $this->assertSame(1, SiteAppearanceRevision::query()->count());
        $this->get('/regions')->assertOk()->assertSee('Local header')->assertSee('Shared footer');

        $screen->call('stagePage', $id, true)->call('reviewSite')->assertSet('review.blocked', false)
            ->call('publishSite')->assertHasNoErrors();
        $this->get('/regions')->assertOk()->assertSee('Local header')->assertSee('Shared footer');
    }

    public function test_region_approval_requires_current_page_update_permission(): void
    {
        [$id] = $this->pageWithTwoRegionConflicts();
        $screen = Livewire::test(Appearance::class)->call('reviewSite')->set('regionApprovals.'.$id, ['header']);
        $this->permissions['update:'.$id] = false;
        $screen->call('publishSite')->assertForbidden();
        $this->assertSame(0, SiteAppearanceRevision::query()->count());
        $this->get('/regions')->assertOk()->assertSee('Local header')->assertSee('Local footer');
    }

    public function test_clearing_the_header_removes_the_edit_action_without_saving_a_stale_click(): void
    {
        $this->pageWithTwoRegionConflicts();
        $manager = app(AppearanceManager::class);
        $saved = $manager->draft(auth()->user());
        Livewire::test(Appearance::class)->assertSee('Edit header')
            ->set('data.header_id', null)->assertDontSee('Edit header')->assertSee('Create header')
            ->call('editRegion', 'header')->assertHasErrors('data.header_id');
        $this->assertSame($saved['version'], $manager->draft(auth()->user())['version']);
    }

    public function test_complete_appearance_graph_exports_and_restores_into_an_empty_database(): void
    {
        $actor = auth()->user();
        $page = $this->page('appearance-backup');
        $page->forceFill(['status' => 'published', 'published_content' => $page->draft_content])->save();
        $document = new Document([new Node('shared-heading', 'standard.text', translations: new JsonObject(['en' => (object) ['heading' => 'Backed up header']]))]);
        $part = app(SitePartCommands::class)->create($actor, 'header', ['name' => 'Header'], SitePartPayload::document('header', $document))->part;
        $manager = app(AppearanceManager::class);
        $draft = $manager->defaults();
        $draft['header_id'] = $part->id;
        $saved = $manager->saveDraft($actor, $draft, 0);
        $manager->publish($actor, $saved['version'], $manager->review($actor, $saved['version'])['fingerprint']);
        $schema = app(ExchangeSchema::class);
        SitePartExchange::register($schema);
        AppearanceExchange::register($schema);
        $exchange = app(Exchange::class);
        $snapshot = $exchange->export(DB::connection(), 'appearance-backup');
        $this->assertCount(1, $snapshot->tables()['appearance_revisions']);
        config(['database.connections.appearance_target' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        $target = DB::connection('appearance_target');
        try {
            foreach (['migrations', 'history-migrations', 'site-parts-migrations', 'appearance-migrations'] as $folder) {
                $this->artisan('migrate', ['--database' => 'appearance_target', '--path' => realpath(dirname((new \ReflectionClass(\SiteBuilder\Core\SiteBuilderServiceProvider::class))->getFileName(), 2).'/database/'.$folder), '--realpath' => true, '--force' => true])->assertExitCode(0);
            }
            $broken = $snapshot->tables();
            $broken['site_part_revisions'] = [];
            $bad = new Snapshot($snapshot->source(), $broken);
            $this->assertFalse($exchange->import($bad, $target, true)['cutover_eligible']);
            $report = $exchange->import(Snapshot::decode($snapshot->encode()), $target);
            $this->assertSame('imported', $report['status'], json_encode($report['diagnostics']));
            $this->assertSame(1, $target->table('site_builder_appearance_revisions')->count());
            $this->assertSame(1, $target->table('site_builder_appearance_pages')->where('mode', 'follow')->count());
            $this->assertGreaterThan(0, $target->table('site_builder_content_dependencies')->where('owner_kind', 'appearance-revision')->count());
        } finally {
            $target->getSchemaBuilder()->dropAllTables();
            DB::purge('appearance_target');
        }
    }

    public function test_site_publication_requires_its_own_permission_and_retains_unsaved_form_changes(): void
    {
        $screen = Livewire::test(Appearance::class)->call('reviewSite')->assertHasNoErrors();
        $screen->set('data.settings.radius', 20)->call('publishSite')->assertHasErrors();
        $this->assertSame(0, SiteAppearanceRevision::query()->count());
        $this->permissions['publish'] = false;
        $screen->call('reviewSite')->assertForbidden();
        $this->assertSame(0, SiteAppearanceRevision::query()->count());
    }

    public function test_a_missing_assigned_revision_is_reported_instead_of_silently_falling_back(): void
    {
        $page = $this->page('appearance-missing-revision');
        $page->forceFill(['status' => 'published', 'published_content' => $page->draft_content])->save();
        $manager = app(AppearanceManager::class);
        $actor = auth()->user();
        $saved = $manager->saveDraft($actor, $manager->defaults(), 0);
        $manager->publish($actor, $saved['version'], $manager->review($actor, $saved['version'])['fingerprint']);
        DB::table('site_builder_appearance_pages')->where('page_id', $page->id)->update(['revision_id' => null]);

        $this->get('/appearance-missing-revision')->assertStatus(503)->assertSee('assigned site appearance is unavailable');
    }
}
