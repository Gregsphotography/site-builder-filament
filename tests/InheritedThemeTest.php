<?php

declare(strict_types=1);

namespace SiteBuilder\Filament\Tests;

use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use SiteBuilder\Core\Appearance\AppearanceManager;
use SiteBuilder\Filament\Resources\Pages\PageEditor;
use SiteBuilder\Filament\Tests\Fixtures\EditorUiTestCase;

class InheritedThemeTest extends EditorUiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->installOptional('history-migrations');
        $this->installOptional('site-parts-migrations');
        $this->installOptional('appearance-migrations');
    }

    private function publishMinimalTheme(): void
    {
        $manager = app(AppearanceManager::class);
        $actor = auth()->user();
        $draft = $manager->defaults();
        $draft['preset'] = 'minimal';
        $version = $manager->saveDraft($actor, $draft, 0)['version'];
        $manager->publish($actor, $version, $manager->review($actor, $version)['fingerprint']);
    }

    public function test_following_pages_show_the_site_theme_and_can_still_publish_section_overrides(): void
    {
        $page = $this->page('inherited-design');
        $this->publishMinimalTheme();

        $editor = Livewire::test(PageEditor::class, ['record' => $page->id])
            ->assertSee('Site theme · Minimal')->assertSee('Keep separate')
            ->assertDontSee('Review theme change')
            ->set('designThemeChoice', 'standard.base@1:editorial')->call('prepareDesignTheme')
            ->assertSet('state', 'invalid')->assertHasErrors('designTheme')
            ->assertSet('designThemeReview', [])->assertSet('writeVersion', 0);
        $editor->call('discardDesignThemeChoice')->set('designData.align', 'center')
            ->call('saveDesign')->assertSet('state', 'saved')
            ->call('publish')->assertSet('state', 'saved');
        $this->get('/inherited-design')->assertOk()->assertSee('data-site-builder-theme="minimal"', false)->assertSee('sb-d-align-center');
    }

    public function test_site_publication_invalidates_an_open_theme_review_until_the_page_is_excluded(): void
    {
        $page = $this->page('changing-theme');
        $editor = Livewire::test(PageEditor::class, ['record' => $page->id])
            ->set('designThemeChoice', 'standard.base@1:editorial')->call('prepareDesignTheme')
            ->assertSet('designThemeReview.report.compatible', true)->set('designThemeConfirmed', true);
        $this->publishMinimalTheme();
        $editor->call('applyDesignTheme')->assertSet('state', 'invalid')->assertHasErrors('designTheme')
            ->assertSee('Site theme · Minimal')->assertDontSee('Apply reviewed theme to draft')
            ->assertSee('Discard pending theme choice')->assertSet('writeVersion', 0);
        $this->assertNull($page->fresh()->draft_content->extensions->get('site-builder.render'));

        $manager = app(AppearanceManager::class);
        $actor = auth()->user();
        $version = $manager->stagePageFollowing($actor, $page->id, false, $manager->draft($actor)['version']);
        $editor->call('discardDesignThemeChoice')->assertSee('Site theme · Minimal')->assertDontSee('Review theme change');
        $manager->publish($actor, $version, $manager->review($actor, $version)['fingerprint']);
        $editor->call('heartbeat')->assertSee('Review theme change')->assertDontSee('Site theme · Minimal')
            ->set('designThemeChoice', 'standard.base@1:editorial')->call('prepareDesignTheme')
            ->set('designThemeConfirmed', true)->call('applyDesignTheme')->assertSet('state', 'saved')
            ->call('publish')->assertSet('state', 'saved');
        $this->get('/changing-theme')->assertOk()->assertSee('data-site-builder-theme="editorial"', false);
    }

    public function test_a_missing_inherited_revision_keeps_the_editor_accessible_without_a_misleading_theme_picker(): void
    {
        $page = $this->page('missing-theme');
        $this->publishMinimalTheme();
        DB::table('site_builder_appearance_pages')->where('page_id', $page->id)->update(['revision_id' => null]);

        Livewire::test(PageEditor::class, ['record' => $page->id])->assertOk()
            ->assertSee('Unavailable site appearance')->assertDontSee('Review theme change');
    }
}
