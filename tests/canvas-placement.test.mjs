import test from 'node:test';
import assert from 'node:assert/strict';
import { canvasPlacement, placementTargets, nearestPlacement } from '../resources/js/canvas-placement.js';
import editor from '../resources/js/site-builder.js';
import { WriteQueue } from '../resources/js/write-queue.js';

const viewport = { left: 0, top: 0, right: 600, bottom: 500 };
const rect = (left, top, right, bottom) => ({ left, top, right, bottom });
const slots = [
  { parentId: null, label: 'Page', children: [{ id: 'container', label: 'Container' }, { id: 'last', label: 'Text' }] },
  { parentId: 'container', label: 'Container', children: [{ id: 'child', label: 'Text' }] },
];

test('canvas markers describe exact root and nested anchors without inventing mounted destinations', () => {
  const rectangles = new Map([['container', rect(20, 50, 580, 300)], ['child', rect(40, 80, 560, 260)], ['last', rect(20, 320, 580, 480)], ['mounted-source', rect(80, 100, 200, 200)]]);
  const targets = placementTargets(slots, rectangles, viewport);
  assert.deepEqual(targets.map(({ parentId, kind, anchor }) => [parentId, kind, anchor]), [
    [null, 'before', 'container'], [null, 'before', 'last'], [null, 'end', null], ['container', 'before', 'child'], ['container', 'end', null],
  ]);
  assert.equal(nearestPlacement(targets, { x: 250, y: 78 }).parentId, 'container');
  assert.equal(nearestPlacement(targets, { x: 250, y: 325 }).anchor, 'last');
});

test('empty pages and empty containers expose real end slots and horizontal columns use vertical markers', () => {
  const empty = placementTargets([{ parentId: null, label: 'Page', children: [] }, { parentId: 'empty', label: 'Container', children: [] }], new Map([['empty', rect(20, 100, 580, 220)]]), viewport);
  assert.equal(empty.length, 2);
  assert.deepEqual(empty.map(target => target.kind), ['end', 'end']);
  const columns = placementTargets([{ parentId: 'columns', label: 'Columns', children: [{ id: 'a', label: 'Column' }, { id: 'b', label: 'Column' }] }], new Map([['columns', rect(20, 100, 580, 300)], ['a', rect(30, 110, 270, 290)], ['b', rect(300, 110, 570, 290)]]), viewport);
  assert.equal(columns.every(target => target.vertical && target.width === 0), true);
  assert.equal(nearestPlacement(columns, { x: 302, y: 200 }).anchor, 'b');
});

test('scrolling retains visible edge positions for tall sections and hides offscreen containers', () => {
  const targets = placementTargets([{ parentId: null, label: 'Page', children: [{ id: 'tall', label: 'Hero' }] }, { parentId: 'offscreen', label: 'Hidden below', children: [] }], new Map([['tall', rect(20, -200, 580, 900)], ['offscreen', rect(20, 700, 580, 900)]]), viewport);
  assert.deepEqual(targets.map(target => target.y), [12, 488]);
  assert.equal(targets.every(target => target.parentId === null), true);
});

function fixture(t) {
  const oldRaf = globalThis.requestAnimationFrame, oldCancel = globalThis.cancelAnimationFrame;
  const frames = [];
  globalThis.requestAnimationFrame = callback => { frames.push(callback); return frames.length; };
  globalThis.cancelAnimationFrame = () => {};
  t.after(() => { globalThis.requestAnimationFrame = oldRaf; globalThis.cancelAnimationFrame = oldCancel; });
  const state = canvasPlacement({ pageId: 7, session: 'tab' });
  state.$wire = { readOnly: false, writeVersion: 3, channel: 'current', locale: 'en' };
  state.queue = { blocked: false };
  state.$refs = { previewSurface: { getBoundingClientRect: () => ({ left: 0, top: 0 }) } };
  state.busy = false;
  state.panel = 'components';
  const calls = [];
  state.run = async (...args) => {
    calls.push(args);
    return args[0] === 'prepareCanvasComponent' ? { ok: true, version: 3, canvasPlacement: { type: args[1], slots } } : { ok: true };
  };
  state.refreshCanvasTargets = () => { state.canvasTargets = placementTargets(slots, new Map([['container', rect(20, 50, 580, 300)], ['child', rect(40, 80, 560, 260)], ['last', rect(20, 320, 580, 480)]]), viewport); };
  state.scrollCanvas = () => {};
  return { state, calls, frames };
}

test('a locally selected component inserts once through the acknowledged add command with an exact destination', async t => {
  const { state, calls, frames } = fixture(t);
  await state.chooseCanvasComponent('standard.image', 'Image');
  frames.shift()();
  const target = state.canvasTargets.find(target => target.parentId === 'container' && target.kind === 'before');
  await state.insertCanvasComponent(target);
  await state.insertCanvasComponent(target);
  assert.deepEqual(calls, [['prepareCanvasComponent', 'standard.image'], ['addTreeSection', 'standard.image', 'container', 'before', 'child']]);
  assert.equal(state.panel, 'sections');
  assert.equal(state.canvasComponent, null);
});

test('external drops and stale or revoked placement cannot write', async t => {
  const { state, calls, frames } = fixture(t);
  await state.chooseCanvasComponent('standard.image', 'Image', 'drag');
  frames.shift()();
  state.dropCanvas({ dataTransfer: { getData: () => 'untrusted.type' }, preventDefault: () => assert.fail('foreign drag must not be accepted') });
  const target = state.canvasTargets[0];
  state.$wire.writeVersion = 4;
  await state.insertCanvasComponent(target);
  state.$wire.writeVersion = 3; state.$wire.readOnly = true;
  await state.insertCanvasComponent(target);
  state.$wire.readOnly = false; state.queue.blocked = true;
  await state.insertCanvasComponent(target);
  assert.equal(calls.length, 1);
});

test('dragging over a stale placement cancels the gesture before offering a drop', () => {
  const state = canvasPlacement({});
  state.canvasComponent = { mode: 'drag', version: 3, slots };
  state.$wire = { readOnly: false, writeVersion: 4 };
  state.queue = { blocked: false };
  state.$refs = { previewSurface: { getBoundingClientRect: () => viewport } };
  const dataTransfer = {};
  state.dragOverCanvas({ clientX: 100, clientY: 180, dataTransfer, preventDefault() {} });
  assert.equal(dataTransfer.dropEffect, 'none');
  assert.equal(state.canvasComponent, null);
});

test('without preview access, scrolling is safe and the explicit positions remain usable', () => {
  const state = canvasPlacement({});
  state.canvasComponent = { mode: 'drag', version: 3, slots };
  state.$wire = { readOnly: false, writeVersion: 3 };
  state.queue = { blocked: false };
  state.$refs = { previewSurface: { getBoundingClientRect: () => viewport } };
  const positions = state.canvasPositions();
  state.canvasTargets = [{ key: 'old' }];
  state.dragOverCanvas({ clientX: 100, clientY: 10, dataTransfer: {}, preventDefault() {} });
  assert.equal(state.scrollCanvas({ x: 100, y: 10 }), false);
  state.scrollPlacementPreview({ deltaMode: 2, preventDefault: () => assert.fail('leave native scrolling available') });
  assert.deepEqual(state.canvasTargets, []);
  assert.match(state.canvasMessage, /Choose a position from the list/);
  assert.deepEqual(state.canvasPositions(), positions);
});

test('cancelled preparation ignores late responses and a drop during preparation is retained for its own gesture', async t => {
  const { state, calls, frames } = fixture(t);
  let accept;
  const run = state.run;
  state.run = (...args) => args[0] === 'prepareCanvasComponent' ? new Promise(resolve => { accept = resolve; }) : run(...args);
  const first = state.chooseCanvasComponent('standard.image', 'Image', 'drag');
  state.endCanvasDrag();
  accept({ ok: true, version: 3, canvasPlacement: { type: 'standard.image', slots } });
  await first;
  assert.equal(state.canvasComponent, null);
  assert.equal(frames.length, 0);
  const second = state.chooseCanvasComponent('standard.image', 'Image', 'drag');
  let prevented = false;
  state.dropCanvas({ clientX: 200, clientY: 80, dataTransfer: { getData: () => 'standard.image' }, preventDefault: () => { prevented = true; } });
  state.endCanvasDrag();
  accept({ ok: true, version: 3, canvasPlacement: { type: 'standard.image', slots } });
  await second;
  frames.shift()();
  await Promise.resolve();
  assert.equal(prevented, true);
  assert.deepEqual(calls, [['addTreeSection', 'standard.image', 'container', 'before', 'child']]);
});

test('canvas geometry tracks real preview resizing, ignores stale channels and retains explicit positions for inaccessible frames', t => {
  const oldObserver = globalThis.ResizeObserver;
  let resized, disconnected = 0;
  const observed = [];
  globalThis.ResizeObserver = class {
    constructor(callback) { resized = callback; }
    observe(element) { observed.push(element); }
    disconnect() { disconnected++; }
  };
  t.after(() => { globalThis.ResizeObserver = oldObserver; });
  const state = canvasPlacement({ pageId: 7, session: 'tab' });
  state.$wire = { writeVersion: 3, locale: 'en', channel: 'current', readOnly: false };
  state.queue = { blocked: false };
  state.canvasComponent = { slots, version: 3, preparing: false };
  let context = { pageId: 7, session: 'tab', locale: 'en', channel: 'old' };
  const node = { dataset: { siteBuilderNode: 'container' }, getBoundingClientRect: () => ({ ...rect(20, 50, 580, 300), width: 560, height: 250 }) };
  const preview = { getElementById: () => ({ textContent: JSON.stringify(context) }), querySelectorAll: () => [node] };
  state.$refs = {
    previewSurface: { getBoundingClientRect: () => ({ left: 0, top: 0, width: 600, height: 500 }) },
    preview: { contentDocument: preview, contentWindow: { addEventListener() {}, removeEventListener() { throw new Error('Replaced frame has another origin'); } }, clientLeft: 0, clientTop: 0, clientWidth: 600, clientHeight: 500, getBoundingClientRect: () => ({ left: 0, top: 0 }) },
  };
  state.refreshCanvasTargets();
  assert.deepEqual(state.canvasTargets, []);
  context.channel = 'current';
  state.refreshCanvasTargets();
  assert.ok(state.canvasTargets.length > 0);
  state.watchCanvasGeometry();
  assert.deepEqual(observed, [state.$refs.previewSurface, state.$refs.preview]);
  state.$refs.preview.clientWidth = 390;
  resized();
  assert.equal(state.canvasTargets.every(target => target.x + target.width < 390), true, 'markers follow the new iframe width after its layout settles');
  const positions = state.canvasPositions();
  Object.defineProperty(state.$refs.preview, 'contentDocument', { get() { throw new Error('Cross-origin frame'); } });
  state.refreshCanvasTargets();
  assert.deepEqual(state.canvasTargets, []);
  assert.deepEqual(state.canvasPositions(), positions);
  assert.match(state.canvasMessage, /Choose a position below/);
  state.cancelCanvasPlacement(false);
  assert.equal(disconnected, 1);
});

test('wheel and touch scroll the preview during placement without treating a scroll as insertion', t => {
  const { state, calls } = fixture(t);
  const scrolling = [];
  const preview = { scrollX: 0, scrollY: 0, scrollBy(options) { scrolling.push(options); this.scrollX += options.left; this.scrollY += options.top; } };
  state.$refs.preview = { contentWindow: preview, clientHeight: 500 };
  let prevented = 0;
  const wheel = { deltaX: 0, deltaY: 3, deltaMode: 1, ctrlKey: false, preventDefault: () => prevented++ };
  state.scrollPlacementPreview(wheel);
  assert.deepEqual(scrolling[0], { left: 0, top: 48, behavior: 'instant' });
  state.scrollPlacementPreview({ ...wheel, ctrlKey: true });
  assert.equal(scrolling.length, 1, 'browser zoom remains native');
  state.startPlacementTouch({ touches: [{ clientX: 200, clientY: 300 }] });
  state.movePlacementTouch({ touches: [{ clientX: 200, clientY: 180 }], preventDefault: () => prevented++ });
  assert.deepEqual(scrolling[1], { left: 0, top: 120, behavior: 'instant' });
  assert.equal(prevented, 2);
  assert.deepEqual(calls, []);
});

test('acknowledged lease renewal retains click placement while an unconfirmed renewal cancels it', async () => {
  const state = editor({});
  state.$wire = { formData: {}, formBaseline: {}, readOnly: false, previewUrl: '' };
  state.$refs = {};
  state.$nextTick = callback => callback();
  state.canvasComponent = { type: 'standard.text', mode: 'click', slots, version: 3 };
  state.queue = new WriteQueue(async (_action, requestId) => ({ ok: true, requestId, version: 3 }), 3);
  const response = await state.run('heartbeat');
  assert.equal(response.ok, true);
  assert.equal(state.canvasComponent.type, 'standard.text');
  state.queue = new WriteQueue(async () => ({ ok: true, requestId: 999, version: 3 }), 3);
  await state.run('heartbeat');
  assert.equal(state.queue.blocked, true);
  assert.equal(state.canvasComponent, null);
});
