<div class="sb-panel sb-components" x-show="panel === 'components'" x-cloak>
    <h2>Add components</h2>
    <p class="sb-help">Drag a component onto the page preview. The marked positions show where it will go. You can also select a component, then tap a marker or choose a position.</p>
    <label class="sb-component-search">Search components
        <input type="search" x-model="componentSearch" placeholder="Search by name or category">
    </label>
    <section class="sb-component-placement" x-show="canvasComponent" x-cloak aria-label="Place selected component">
        <h3 x-text="canvasComponent?.label"></h3>
        <p role="status" x-text="canvasMessage"></p>
        <label for="sb-component-position">Choose a position</label>
        <select id="sb-component-position" x-model="canvasPosition" :disabled="busy || canvasComponent?.preparing">
            <option value="">Select a position…</option>
            <template x-for="(position, index) in canvasPositions()" :key="JSON.stringify([position.parentId, position.kind, position.anchor])">
                <option :value="String(index)" x-text="position.label"></option>
            </template>
        </select>
        <button type="button" class="sb-primary" @click="insertCanvasComponent(canvasPositions()[Number(canvasPosition)])" :disabled="busy || canvasComponent?.preparing || canvasPosition === ''">Add at this position</button>
        <button type="button" @click="cancelCanvasPlacement()">Cancel placement</button>
    </section>
    <div class="sb-component-list" role="group" aria-label="Installed components">
        @foreach ($componentForms as $type => $componentForm)
            <button type="button" class="sb-component-card" data-component-type="{{ $type }}" data-search="{{ mb_strtolower($componentForm->label().' '.$componentForm->category()) }}"
                wire:key="canvas-component-{{ $type }}" x-show="componentMatches($el.dataset)"
                :draggable="!busy && !$wire.readOnly && !queue.blocked"
                @dragstart="startCanvasDrag($event, @js($type), @js($componentForm->label()))"
                @click="chooseCanvasComponent(@js($type), @js($componentForm->label()))"
                :disabled="$wire.readOnly || queue.blocked || (busy && canvasComponent?.type !== @js($type))"
                :aria-pressed="canvasComponent?.type === @js($type)">
                <span class="sb-component-grip" aria-hidden="true">⠿</span>
                <span><strong>{{ $componentForm->label() }}</strong><small>{{ $componentForm->category() }}</small></span>
                <span class="sb-component-add" aria-hidden="true">+</span>
            </button>
        @endforeach
    </div>
</div>
