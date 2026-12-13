export class VendorStallSelector {
    constructor(stalls, selectedIds = []) {
        this.stalls = Array.isArray(stalls) ? stalls : [];
        this.selectedIds = new Set(
            selectedIds.map((stallId) => String(stallId)).filter(Boolean)
        );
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
            || this.selectedIds.size >= 2
        ) {
            return false;
        }

        this.selectedIds.add(normalizedId);
        return true;
    }

    remove(stallId) {
        return this.selectedIds.delete(String(stallId));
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
}
