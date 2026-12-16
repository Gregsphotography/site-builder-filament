const componentMime = 'application/x-site-builder-component';
const clamp = (value, minimum, maximum) => Math.max(minimum, Math.min(maximum, value));

// Only physical document slots supplied by the editor are candidates. Rendered
// descendants of global parts never create additional editable destinations.
export function placementTargets(slots, rectangles, viewport) {
  const targets = [];
  const overlaps = rect => rect.right > viewport.left && rect.left < viewport.right && rect.bottom > viewport.top && rect.top < viewport.bottom;
  for (const slot of slots) {
    const parent = slot.parentId === null ? viewport : rectangles.get(slot.parentId);
    if (!parent || !overlaps(parent)) continue;
    const children = slot.children.map(child => ({ ...child, rect: rectangles.get(child.id) })).filter(child => child.rect);
    const horizontal = children.length > 1 && Math.abs(children[1].rect.left - children[0].rect.left) > Math.abs(children[1].rect.top - children[0].rect.top);
    const add = (kind, anchor, rect, end, label) => {
      if (!overlaps(rect)) return;
      const left = clamp(rect.left, viewport.left + 8, viewport.right - 32);
      const right = clamp(rect.right, left + 24, viewport.right - 8);
      const top = clamp(rect.top, viewport.top + 12, viewport.bottom - 12);
      const bottom = clamp(rect.bottom, top, viewport.bottom - 12);
      const vertical = horizontal && children.length > 0;
      targets.push({ key: JSON.stringify([slot.parentId, kind, anchor]), parentId: slot.parentId, kind, anchor, label,
        x: vertical ? clamp(end ? rect.right : rect.left, viewport.left + 12, viewport.right - 12) : left,
        y: vertical ? top : clamp(end ? rect.bottom : rect.top, viewport.top + 12, viewport.bottom - 12),
        width: vertical ? 0 : right - left, height: vertical ? Math.max(24, bottom - top) : 0, vertical });
    };
    children.forEach(child => add('before', child.id, child.rect, false, `Before ${child.label}${slot.parentId === null ? '' : ` in ${slot.label}`}`));
    const last = children.at(-1);
    if (last) add('end', null, last.rect, true, slot.parentId === null ? 'At the end of the page' : `At the end of ${slot.label}`);
    else {
      const empty = { ...parent, top: parent.top + Math.min(80, (parent.bottom - parent.top) / 2) };
      add('end', null, empty, false, slot.parentId === null ? 'Add the first component to the page' : `Inside ${slot.label}`);
    }
  }
  return targets;
}

export function nearestPlacement(targets, point) {
  let nearest = null, distance = Infinity;
  for (const target of targets) {
    const x = clamp(point.x, target.x, target.x + target.width);
    const y = clamp(point.y, target.y, target.y + target.height);
    const next = Math.hypot(point.x - x, point.y - y);
    if (next < distance || (next === distance && target.parentId !== null)) { nearest = target; distance = next; }
  }
  return nearest;
}

export function canvasPlacement(config) {
  let epoch = 0, animation = null, pointer = null, opener = null, touch = null, resizeObserver = null, watchedWindow = null, scrollListener = null;
  return {
    componentSearch: '', canvasComponent: null, canvasTargets: [], canvasHoverKey: null, canvasMessage: '', canvasPosition: '',
    componentMatches(data) {
      return !this.componentSearch.trim() || data.search.includes(this.componentSearch.trim().toLocaleLowerCase());
    },
    startCanvasDrag(event, type, label) {
      if (this.busy || this.$wire.readOnly || this.queue.blocked) { event.preventDefault(); return; }
      event.dataTransfer.setData(componentMime, type);
      event.dataTransfer.setData('text/plain', label);
      event.dataTransfer.effectAllowed = 'copy';
      this.chooseCanvasComponent(type, label, 'drag');
    },
    async chooseCanvasComponent(type, label, mode = 'click') {
      if (this.busy || this.$wire.readOnly || this.queue.blocked) return;
      this.cancelCanvasPlacement(false);
      opener = typeof document === 'undefined' ? null : document.activeElement;
      const attempt = ++epoch;
      this.canvasComponent = { type, label, mode, preparing: true, slots: [], version: null, pendingDrop: null, startedAt: Date.now() };
      this.canvasMessage = `Checking positions for ${label}…`;
      const response = await this.run('prepareCanvasComponent', type);
      if (attempt !== epoch || !this.canvasComponent) return;
      if (!response?.ok || response.canvasPlacement?.type !== type) { this.cancelCanvasPlacement(false); return; }
      this.canvasComponent.slots = response.canvasPlacement.slots;
      this.canvasComponent.version = response.version;
      this.canvasComponent.preparing = false;
      this.canvasMessage = `Place ${label}: drop on a marked position, or choose a position below. Escape cancels.`;
      this.watchCanvasGeometry();
      this.refreshCanvasTargets();
      const tick = () => {
        if (!this.canvasComponent || attempt !== epoch) return;
        if (!this.canvasTargets.length && Date.now() - this.canvasComponent.startedAt < 10000) this.refreshCanvasTargets();
        if (pointer && this.canvasComponent?.mode === 'drag') this.scrollCanvas(pointer);
        if (this.canvasComponent?.pendingDrop && Date.now() - this.canvasComponent.startedAt >= 10000) {
          this.canvasComponent.pendingDrop = null;
          this.canvasMessage = 'The preview is still updating. Choose a position below, or select a marker when it is ready.';
        }
        if (this.canvasComponent?.pendingDrop && this.canvasTargets.length) {
          const point = this.canvasComponent.pendingDrop;
          this.canvasComponent.pendingDrop = null;
          this.placeCanvasAt(point);
        }
        if (this.canvasComponent && attempt === epoch && (this.canvasComponent.mode === 'drag' || this.canvasComponent.pendingDrop || !this.canvasTargets.length && Date.now() - this.canvasComponent.startedAt < 10000)) animation = requestAnimationFrame(tick);
        else animation = null;
      };
      animation = requestAnimationFrame(tick);
    },
    clearCanvasGeometry() {
      resizeObserver?.disconnect();
      try { watchedWindow?.removeEventListener?.('scroll', scrollListener); } catch { /* A replaced frame may now have another origin. */ }
      resizeObserver = null; watchedWindow = null; scrollListener = null;
    },
    watchCanvasGeometry() {
      this.clearCanvasGeometry();
      if (!this.canvasComponent || typeof ResizeObserver === 'undefined') return;
      resizeObserver = new ResizeObserver(() => this.refreshCanvasTargets());
      const frame = this.$refs.preview, surface = this.$refs.previewSurface;
      if (surface) resizeObserver.observe(surface);
      if (frame) resizeObserver.observe(frame);
      try {
        if (frame?.contentDocument?.body) resizeObserver.observe(frame.contentDocument.body);
        watchedWindow = frame?.contentWindow;
        scrollListener = () => this.refreshCanvasTargets();
        watchedWindow?.addEventListener?.('scroll', scrollListener, { passive: true });
      } catch { /* Explicit positions remain available for inaccessible previews. */ }
    },
    refreshCanvasTargets() {
      const component = this.canvasComponent;
      if (!component || component.preparing) return;
      if (this.$wire.readOnly || this.queue.blocked || component.version !== this.$wire.writeVersion) { this.cancelCanvasPlacement(false); return; }
      const frame = this.$refs.preview, surface = this.$refs.previewSurface;
      if (!frame || !surface) {
        this.canvasTargets = [];
        this.canvasMessage = 'The preview is unavailable. Choose a position from the list.';
        return;
      }
      try {
        const preview = frame.contentDocument;
        const context = JSON.parse(preview?.getElementById('site-builder-preview-context')?.textContent || 'null');
        if (!context || context.pageId !== config.pageId || context.session !== config.session || context.channel !== this.$wire.channel || context.locale !== this.$wire.locale) {
          this.canvasTargets = [];
          return;
        }
        const bounds = frame.getBoundingClientRect(), host = surface.getBoundingClientRect();
        const viewport = { left: Math.max(0, bounds.left - host.left + frame.clientLeft), top: Math.max(0, bounds.top - host.top + frame.clientTop), right: Math.min(host.width, bounds.left - host.left + frame.clientLeft + frame.clientWidth), bottom: Math.min(host.height, bounds.top - host.top + frame.clientTop + frame.clientHeight) };
        const rectangles = new Map();
        preview.querySelectorAll('[data-site-builder-node]').forEach(element => {
          const rect = element.getBoundingClientRect();
          if (!rect.width || !rect.height) return;
          const id = element.dataset.siteBuilderNode, previous = rectangles.get(id);
          const next = { left: rect.left + bounds.left - host.left + frame.clientLeft, top: rect.top + bounds.top - host.top + frame.clientTop, right: rect.right + bounds.left - host.left + frame.clientLeft, bottom: rect.bottom + bounds.top - host.top + frame.clientTop };
          rectangles.set(id, previous ? { left: Math.min(previous.left, next.left), top: Math.min(previous.top, next.top), right: Math.max(previous.right, next.right), bottom: Math.max(previous.bottom, next.bottom) } : next);
        });
        const targets = placementTargets(component.slots, rectangles, viewport);
        if (JSON.stringify(targets) !== JSON.stringify(this.canvasTargets)) this.canvasTargets = targets;
        if (pointer) this.canvasHoverKey = nearestPlacement(this.canvasTargets, pointer)?.key ?? null;
      } catch {
        this.canvasTargets = [];
        this.canvasMessage = 'Choose a position below. This preview does not expose its page positions.';
      }
    },
    canvasPoint(event) {
      const rect = this.$refs.previewSurface.getBoundingClientRect();
      return { x: event.clientX - rect.left, y: event.clientY - rect.top };
    },
    dragOverCanvas(event) {
      if (!this.canvasComponent || this.canvasComponent.mode !== 'drag') return;
      event.preventDefault();
      pointer = this.canvasPoint(event);
      this.refreshCanvasTargets();
      this.canvasHoverKey = nearestPlacement(this.canvasTargets, pointer)?.key ?? null;
      event.dataTransfer.dropEffect = this.canvasHoverKey || this.canvasComponent?.preparing ? 'copy' : 'none';
    },
    dropCanvas(event) {
      const component = this.canvasComponent;
      if (!component || component.mode !== 'drag' || event.dataTransfer.getData(componentMime) !== component.type) return;
      event.preventDefault();
      const point = this.canvasPoint(event);
      pointer = null;
      if (component.preparing || !this.canvasTargets.length) {
        component.pendingDrop = point;
        component.mode = 'click';
        this.canvasMessage = 'Checking the preview position…';
      } else this.placeCanvasAt(point);
    },
    endCanvasDrag() {
      if (this.canvasComponent?.mode === 'drag') this.cancelCanvasPlacement(false);
    },
    leaveCanvas() { pointer = null; this.canvasHoverKey = null; },
    placeCanvasAt(point) {
      this.refreshCanvasTargets();
      const target = nearestPlacement(this.canvasTargets, point);
      if (target) this.insertCanvasComponent(target);
    },
    async insertCanvasComponent(target) {
      const component = this.canvasComponent;
      if (!target || !component || component.preparing || this.busy || this.$wire.readOnly || this.queue.blocked || component.version !== this.$wire.writeVersion) return;
      if (!component.slots.some(slot => slot.parentId === target.parentId && (target.kind === 'end' && target.anchor === null || target.kind === 'before' && slot.children.some(child => child.id === target.anchor)))) return;
      const type = component.type;
      this.cancelCanvasPlacement(false);
      const response = await this.run('addTreeSection', type, target.parentId, target.kind, target.anchor);
      if (response?.ok) { this.panel = 'sections'; this.announcement = `${component.label} added. Edit its settings in the Sections panel.`; }
    },
    canvasPositions() {
      return (this.canvasComponent?.slots || []).flatMap(slot => [
        ...slot.children.map(child => ({ parentId: slot.parentId, kind: 'before', anchor: child.id, label: `Before ${child.label}${slot.parentId === null ? '' : ` in ${slot.label}`}` })),
        { parentId: slot.parentId, kind: 'end', anchor: null, label: slot.parentId === null ? 'At the end of the page' : `Inside ${slot.label}, at the end` },
      ]);
    },
    scrollCanvas(point) {
      const frame = this.$refs.preview, surface = this.$refs.previewSurface;
      if (!frame || !surface) return false;
      const rect = frame.getBoundingClientRect(), host = surface.getBoundingClientRect();
      const top = Math.max(0, rect.top - host.top), bottom = Math.min(host.height, rect.bottom - host.top);
      const speed = point.y < top + 48 ? -12 : point.y > bottom - 48 ? 12 : 0;
      if (speed && point.x >= rect.left - host.left && point.x <= rect.right - host.left) return this.scrollPlacementBy(0, speed);
      return false;
    },
    scrollPlacementBy(x, y) {
      try {
        const preview = this.$refs.preview?.contentWindow;
        if (!preview) return false;
        const beforeX = preview.scrollX, beforeY = preview.scrollY;
        preview.scrollBy({ left: x, top: y, behavior: 'instant' });
        const changed = beforeX !== preview.scrollX || beforeY !== preview.scrollY;
        if (changed) this.refreshCanvasTargets();
        return changed;
      } catch { return false; }
    },
    scrollPlacementPreview(event) {
      if (event.ctrlKey || !this.$refs.preview) return;
      event.preventDefault();
      const unit = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? this.$refs.preview.clientHeight : 1;
      this.scrollPlacementBy(event.deltaX * unit, event.deltaY * unit);
    },
    startPlacementTouch(event) { touch = event.touches.length === 1 ? { x: event.touches[0].clientX, y: event.touches[0].clientY } : null; },
    movePlacementTouch(event) {
      if (!touch || event.touches.length !== 1) return;
      const point = event.touches[0];
      event.preventDefault();
      this.scrollPlacementBy(touch.x - point.clientX, touch.y - point.clientY);
      touch = { x: point.clientX, y: point.clientY };
    },
    canvasTargetStyle(target) {
      return { left: `${target.x}px`, top: `${target.y}px`, width: `${target.width}px`, height: `${target.height}px` };
    },
    cancelCanvasPlacement(restoreFocus = true) {
      epoch++;
      if (animation !== null && typeof cancelAnimationFrame !== 'undefined') cancelAnimationFrame(animation);
      this.clearCanvasGeometry();
      animation = null; pointer = null; touch = null;
      this.canvasComponent = null; this.canvasTargets = []; this.canvasHoverKey = null; this.canvasMessage = ''; this.canvasPosition = '';
      if (restoreFocus && opener?.isConnected) opener.focus({ preventScroll: true });
    },
  };
}
