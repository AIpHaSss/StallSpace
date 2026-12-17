import assert from 'node:assert/strict';
import test from 'node:test';
import {
    bindVendorStallMap,
    VendorStallSelector,
} from '../../resources/js/vendor-stall-selector.js';

function makeStalls(count) {
    return Array.from({ length: count }, (_, index) => ({
        stall_id: index + 1,
        stall_number: `A-${String(index + 1).padStart(2, '0')}`,
    }));
}

test('confirms only available unique stalls and enforces the two-stall limit', () => {
    const selector = new VendorStallSelector(makeStalls(3));

    assert.equal(selector.isAvailable(1), true);
    assert.equal(selector.add(1), true);
    assert.equal(selector.add(1), false);
    assert.equal(selector.add(2), true);
    assert.equal(selector.add(3), false);
    assert.equal(selector.add(99), false);
    assert.deepEqual(selector.getSelectedIds(), ['1', '2']);
    assert.equal(selector.getSelectedCount(), 2);
});

test('removing a confirmed stall updates selected IDs and allows another selection', () => {
    const selector = new VendorStallSelector(makeStalls(3), ['1', '2']);

    assert.equal(selector.remove(1), true);
    assert.deepEqual(selector.getSelectedIds(), ['2']);
    assert.equal(selector.add(3), true);
    assert.deepEqual(selector.getSelectedIds(), ['2', '3']);
});

test('availability refresh removes stale selections while retaining eligible ones', () => {
    const stalls = makeStalls(3);
    const selector = new VendorStallSelector(stalls, ['1', '3']);

    selector.setAvailableStalls(stalls.slice(0, 2));

    assert.deepEqual(selector.getSelectedIds(), ['1']);
    assert.equal(selector.isAvailable(1), true);
    assert.equal(selector.isAvailable(3), false);
    assert.equal(selector.add(3), false);
});

test('starts with no available stalls or selected IDs', () => {
    const selector = new VendorStallSelector([]);

    assert.deepEqual(selector.stalls, []);
    assert.deepEqual(selector.getSelectedIds(), []);
    assert.equal(selector.getSelectedCount(), 0);
    assert.equal(selector.add(1), false);
});

test('allows already committed stalls but prevents adding a third distinct stall', () => {
    const selector = new VendorStallSelector(makeStalls(3), [], ['1', '2']);

    assert.equal(selector.canAdd(1), true);
    assert.equal(selector.add(1), true);
    assert.equal(selector.getAdditionalSelectedCount(), 0);
    assert.equal(selector.getCommitmentCount(), 2);
    assert.equal(selector.canAdd(3), false);
    assert.equal(selector.add(3), false);
});

test('counts existing commitments and new selections as distinct stall IDs', () => {
    const selector = new VendorStallSelector(makeStalls(3), [], ['1']);

    assert.equal(selector.add(1), true);
    assert.equal(selector.add(2), true);
    assert.equal(selector.add(3), false);
    assert.equal(selector.getAdditionalSelectedCount(), 1);
    assert.equal(selector.getCommitmentCount(), 2);
});

test('toggles a selected stall off and refuses unavailable or over-limit additions', () => {
    const selector = new VendorStallSelector(makeStalls(3), [], ['1']);

    assert.equal(selector.toggle(1), true);
    assert.deepEqual(selector.getSelectedIds(), ['1']);
    assert.equal(selector.toggle(1), true);
    assert.deepEqual(selector.getSelectedIds(), []);
    assert.equal(selector.toggle(2), true);
    assert.equal(selector.toggle(3), false);
    assert.equal(selector.toggle(99), false);
    assert.deepEqual(selector.getSelectedIds(), ['2']);
});

test('delegates clicks and keyboard activation to stall elements added after binding', () => {
    const listeners = new Map();
    let stallIsInMap = false;
    let activations = 0;
    const stallElement = {
        dataset: { stallId: '1' },
        closest: (selector) => selector.includes('GF-BLOCK-') ? stallElement : null,
    };
    const target = {
        closest: () => stallElement,
    };
    const map = {
        addEventListener: (type, listener) => listeners.set(type, listener),
        removeEventListener: (type) => listeners.delete(type),
        contains: (element) => element === stallElement && stallIsInMap,
    };
    const selector = new VendorStallSelector(makeStalls(1));

    const unbind = bindVendorStallMap(map, (element) => {
        assert.equal(element, stallElement);
        activations++;
        selector.toggle(element.dataset.stallId);
    });

    stallIsInMap = true;
    listeners.get('click')({ target });
    assert.deepEqual(selector.getSelectedIds(), ['1']);

    let defaultPrevented = false;
    listeners.get('keydown')({
        target,
        key: 'Enter',
        preventDefault: () => { defaultPrevented = true; },
    });
    assert.deepEqual(selector.getSelectedIds(), []);

    listeners.get('keydown')({
        target,
        key: ' ',
        preventDefault: () => { defaultPrevented = true; },
    });

    assert.equal(activations, 3);
    assert.equal(defaultPrevented, true);
    assert.deepEqual(selector.getSelectedIds(), ['1']);

    unbind();
    assert.equal(listeners.size, 0);
});
