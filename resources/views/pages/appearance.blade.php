<x-filament-panels::page>
    @if (!app(\SiteBuilder\Core\Appearance\AppearanceManager::class)->available())
        <div class="sb-appearance-notice">
            <h2>Set up site appearance</h2>
            <p>Install the standard component pack and ask your site developer to run <code>php artisan site-builder:appearance-install</code>, then run the published migrations and register an appearance policy.</p>
        </div>
    @else
        @if($errors->any())<div class="sb-appearance-notice" role="alert"><strong>Check your changes</strong>@foreach($errors->all() as $message)<p>{{ $message }}</p>@endforeach</div>@endif
        <div class="sb-appearance-intro">
            <div><p class="sb-appearance-eyebrow">YOUR WEBSITE, TOGETHER</p><h2>Give your site a consistent look</h2><p>Choose a style, make it yours and preview it before publishing across your site.</p></div>
            <div class="sb-appearance-actions"><x-filament::button color="gray" wire:click="saveDraft">Save draft &amp; preview</x-filament::button>@can('publish', \SiteBuilder\Core\Appearance\SiteAppearance::class)<x-filament::button wire:click="reviewSite">Review site changes</x-filament::button>@endcan</div>
        </div>
        <div class="sb-appearance-layout">
            <div class="sb-appearance-main">
                <section class="sb-appearance-section">
                    <div class="sb-appearance-heading"><div><h3>Choose a style</h3><p>Every page can share the same look. Your content stays yours.</p></div></div>
                    <div class="sb-appearance-styles" role="group" aria-label="Site styles">
                        @foreach($this->presets() as $key => $label)
                            <button type="button" wire:click="choosePreset(@js($key))" @class(['sb-appearance-card', 'is-selected' => ($data['preset'] ?? '') === $key]) aria-pressed="{{ ($data['preset'] ?? '') === $key ? 'true' : 'false' }}">
                                <span class="sb-style-art sb-style-art--{{ $key }}" aria-hidden="true"><span class="sb-style-art-top"><i></i><i></i><i></i></span><span class="sb-style-art-body"><b>Aa</b><i></i><i></i><em></em></span></span>
                                <span class="sb-style-label"><strong>{{ $label }}</strong><span>{{ ($data['preset'] ?? '') === $key ? 'Selected' : 'Choose style' }}</span></span>
                            </button>
                        @endforeach
                    </div>
                </section>
                <form wire:submit="saveDraft" class="sb-appearance-form">{{ $this->form }}<div class="sb-appearance-actions"><x-filament::button type="submit" color="gray">Save draft &amp; preview</x-filament::button><x-filament::button type="button" color="gray" wire:click="resetSettings">Reset design settings</x-filament::button></div></form>
                <section class="sb-appearance-section">
                    <div class="sb-appearance-heading"><div><h3>Header and footer</h3><p>Edit your site name, logo and navigation once, then publish them with your site appearance.</p></div></div>
                    <div class="sb-region-actions">
                        @foreach(['header' => 'Header', 'footer' => 'Footer'] as $slot => $label)
                            <div><strong>{{ $label }}</strong><p>{{ $this->editUrl($slot) ? 'An editable shared '.$slot.' is selected.' : 'Your existing '.$slot.' stays in place until you choose one.' }}</p>
                                @if($this->editUrl($slot))
                                    <button type="button" wire:click="editRegion(@js($slot))">Edit {{ strtolower($label) }} →</button>
                                @else
                                    <x-filament::button size="sm" color="gray" wire:click="createStarter('{{ $slot }}')">Create {{ strtolower($label) }}</x-filament::button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </section>
                <section class="sb-appearance-section">
                    <div class="sb-appearance-heading"><div><h3>Start with a page</h3><p>Preview an editable starting point in your chosen style.</p></div><a href="{{ $this->createPageUrl() }}">Create page →</a></div>
                    <div class="sb-template-list">@foreach($this->templates() as $key => $label)<button type="button" wire:click="selectTemplate(@js($key))" @class(['is-selected' => $previewTemplate === $key])>{{ $label }}</button>@endforeach</div>
                </section>
                @if($this->revisions())<details class="sb-appearance-section"><summary>Previous site appearances</summary><p>Restoring creates a draft. Review and publish it to apply it to the site.</p>@foreach($this->revisions() as $revision)<div class="sb-appearance-history"><span>Version {{ $revision->sequence }} · {{ $revision->published_at->format('Y-m-d H:i') }} · {{ ucfirst($revision->payload['preset']) }}</span><button type="button" wire:click="restoreStyle(@js($revision->id))">Restore to draft</button></div>@endforeach</details>@endif
            </div>
            <aside class="sb-appearance-preview" aria-label="Site appearance preview" x-data="{ width: window.innerWidth < 640 ? 'mobile' : 'desktop', scale: 1, observer: null, get pixels() { return { desktop: 1200, tablet: 820, mobile: 390 }[this.width] }, update() { this.scale = Math.min(1, this.$refs.window.clientWidth / this.pixels) }, init() { this.$nextTick(() => { this.update(); this.observer = new ResizeObserver(() => this.update()); this.observer.observe(this.$refs.window); this.$watch('width', () => this.update()) }) }, destroy() { this.observer?.disconnect() } }">
                <div class="sb-preview-head"><div><strong>Live preview</strong><p>Private preview of your saved draft · <a href="{{ $previewUrl }}" target="_blank" rel="noopener noreferrer">Open full preview ↗</a></p></div><label>Language <select wire:model.live="previewLocale">@foreach(app(\SiteBuilder\Core\Rendering\LocaleCatalog::class)->all() as $locale)<option value="{{ $locale }}">{{ strtoupper($locale) }}</option>@endforeach</select></label></div>
                <label class="sb-preview-page">Preview page <select wire:model.live="previewPage"><option value="">Example page</option>@foreach($this->previewPages() as $id => $title)<option value="{{ $id }}">{{ $title }}</option>@endforeach</select></label>
                <div class="sb-preview-widths" role="group" aria-label="Preview device width">@foreach(['desktop' => 'Desktop', 'tablet' => 'Tablet', 'mobile' => 'Mobile'] as $device => $label)<button type="button" @click="width = @js($device)" :aria-pressed="width === @js($device)">{{ $label }}</button>@endforeach</div>
                <div class="sb-preview-viewport" x-ref="window">@if($previewUrl)<iframe src="{{ $previewUrl }}" title="Private site appearance preview" referrerpolicy="no-referrer" :style="`width:${pixels}px;height:${Math.ceil(600 / scale)}px;transform:scale(${scale});transform-origin:top left`"></iframe>@endif</div>
            </aside>
        </div>
        @if($review)
            <section class="sb-appearance-review" aria-labelledby="sb-appearance-review-title">
                <h3 id="sb-appearance-review-title">Review site changes</h3><p>Publishing updates the site style and selected shared header and footer. Unpublished page content stays private.</p>
                @if($review['protected'])<p>Additional pages have separate access restrictions.</p>@endif
                @if($review['blocked'])
                    <p role="alert">Resolve the page exceptions before publishing. The current site appearance is still live.</p>
                @endif
                <ul>
                    @forelse($review['pages'] as $page)
                        <li wire:key="appearance-review-{{ $page['id'] }}">
                            <strong>{{ $page['title'] }}</strong>
                            <div>
                                <span>{{ $page['reason'] ?? match ($page['assignment']) {
                                    'keep-header' => 'Will follow the site style and keep its own header',
                                    'keep-footer' => 'Will follow the site style and keep its own footer',
                                    default => 'Will follow the site style',
                                } }}</span>
                                @if($page['canUpdate'] && $page['canReplaceRegion'])
                                    <fieldset class="sb-region-choices">
                                        <legend>Choose what to replace. Select nothing to leave this page unchanged.</legend>
                                        @foreach($page['conflicts'] as $slot)
                                            <label><input type="checkbox" wire:model="regionApprovals.{{ $page['id'] }}" value="{{ $slot }}"> Use shared {{ $slot }}</label>
                                        @endforeach
                                    </fieldset>
                                @endif
                            </div>
                            @if($page['canUpdate'])
                                <div class="sb-appearance-actions">
                                    @if($page['assignment'] !== 'follow')
                                        <button type="button" wire:click="stagePage({{ (int) $page['id'] }}, true)">Review both regions</button>
                                    @endif
                                    <button type="button" wire:click="stagePage({{ (int) $page['id'] }}, {{ $page['excluded'] ? 'true' : 'false' }})">{{ $page['excluded'] ? 'Follow site style' : 'Keep separate' }}</button>
                                </div>
                            @endif
                        </li>
                    @empty
                        <li>No visible pages yet. New compatible pages will follow this style.</li>
                    @endforelse
                </ul>
                <x-filament::button wire:click="publishSite" :disabled="$review['blocked']">Publish site appearance</x-filament::button>
            </section>
        @endif
    @endif
</x-filament-panels::page>
