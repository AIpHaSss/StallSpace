import assert from 'node:assert/strict';
import test from 'node:test';
import { VendorStallSelector } from '../../resources/js/vendor-stall-selector.js';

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
