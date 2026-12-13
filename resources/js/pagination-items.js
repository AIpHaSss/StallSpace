export function getCompactPageItems(currentPage, totalPages) {
    const pageCountValue = Number(totalPages);
    const pageCount = Number.isFinite(pageCountValue)
        ? Math.max(1, Math.trunc(pageCountValue))
        : 1;
    const currentValue = Number(currentPage);
    const current = Math.min(
        Math.max(
            Number.isFinite(currentValue) ? Math.trunc(currentValue) : 1,
            1
        ),
        pageCount
    );
    const pages = new Set([1, pageCount]);

    for (let page = Math.max(1, current - 1); page <= Math.min(pageCount, current + 1); page++) {
        pages.add(page);
    }

    const pageNumbers = [...pages].sort((first, second) => first - second);
    const items = [];

    pageNumbers.forEach((page, index) => {
        const previousPage = pageNumbers[index - 1];
        const gap = previousPage === undefined ? 0 : page - previousPage;

        if (gap === 2) {
            items.push(previousPage + 1);
        } else if (gap > 2) {
            items.push('ellipsis');
        }

        items.push(page);
    });

    return items;
}
