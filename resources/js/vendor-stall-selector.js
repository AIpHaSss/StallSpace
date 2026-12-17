export class VendorStallSelector {
    constructor(stalls, selectedIds = [], committedIds = []) {
        this.stalls = Array.isArray(stalls) ? stalls : [];
        this.committedIds = new Set(
            committedIds.map((stallId) => String(stallId)).filter(Boolean)
        );
        this.selectedIds = new Set();

        selectedIds.map((stallId) => String(stallId)).filter(Boolean).forEach((stallId) => {
            if (this.wouldExceedCommitmentLimit(stallId)) return;
            this.selectedIds.add(stallId);
        });
    }

    setAvailableStalls(stalls) {
        this.stalls = Array.isArray(stalls) ? stalls : [];
        const availableIds = new Set(
            this.stalls.map((stall) => String(stall.stall_id))
        );

        this.selectedIds = new Set(
            [...this.selectedIds].filter((stallId) => availableIds.has(stallId))
        );

        return this.stalls;
    }

    getStall(stallId) {
        return this.stalls.find(
            (stall) => String(stall.stall_id) === String(stallId)
        );
    }

    isAvailable(stallId) {
        return Boolean(this.getStall(stallId));
    }

    add(stallId) {
        const normalizedId = String(stallId);

        if (
            !this.isAvailable(normalizedId)
            || this.selectedIds.has(normalizedId)
            || this.wouldExceedCommitmentLimit(normalizedId)
        ) {
            return false;
        }

        this.selectedIds.add(normalizedId);
        return true;
    }

    canAdd(stallId) {
        const normalizedId = String(stallId);

        return this.isAvailable(normalizedId)
            && !this.selectedIds.has(normalizedId)
            && !this.wouldExceedCommitmentLimit(normalizedId);
    }

    getAdditionalSelectedCount() {
        return [...this.selectedIds].filter(
            (stallId) => !this.committedIds.has(stallId)
        ).length;
    }

    getCommitmentCount() {
        return new Set([...this.committedIds, ...this.selectedIds]).size;
    }

    remove(stallId) {
        return this.selectedIds.delete(String(stallId));
    }

    toggle(stallId) {
        const normalizedId = String(stallId);

        if (this.isSelected(normalizedId)) {
            return this.remove(normalizedId);
        }

        return this.add(normalizedId);
    }

    isSelected(stallId) {
        return this.selectedIds.has(String(stallId));
    }

    getSelectedIds() {
        return Array.from(this.selectedIds);
    }

    getSelectedCount() {
        return this.selectedIds.size;
    }

    wouldExceedCommitmentLimit(stallId) {
        return new Set([
            ...this.committedIds,
            ...this.selectedIds,
            String(stallId),
        ]).size > 2;
    }
}

const vendorMapStallSelector = '[id^="GF-BLOCK-"][id*="-STALL-"]';

export function bindVendorStallMap(map, onActivate) {
    if (
        !map
        || typeof map.addEventListener !== 'function'
        || typeof map.contains !== 'function'
        || typeof onActivate !== 'function'
    ) {
        return () => {};
    }

    const findStallElement = (event) => {
        const target = event.target;
        const element = target?.closest?.(vendorMapStallSelector)
            || target?.parentElement?.closest?.(vendorMapStallSelector);

        return element && map.contains(element) ? element : null;
    };

    const handleClick = (event) => {
        const element = findStallElement(event);

        if (element) {
            onActivate(element, event);
        }
    };

    const handleKeydown = (event) => {
        if (event.key !== 'Enter' && event.key !== ' ') {
            return;
        }

        const element = findStallElement(event);

        if (!element) {
            return;
        }

        event.preventDefault();
        onActivate(element, event);
    };

    map.addEventListener('click', handleClick);
    map.addEventListener('keydown', handleKeydown);

    return () => {
        map.removeEventListener('click', handleClick);
        map.removeEventListener('keydown', handleKeydown);
    };
}
