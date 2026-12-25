// Hierarchy facet: what ticking a box does to the rest of its branch, and
// which branches stay open when the facet is re-rendered.

const ROW = '.hof-hierarchy-row';

/** The checkbox belonging to this row, not to one nested inside it. */
const ownBox = (row) => row.querySelector('input[type="checkbox"]');

/**
 * A parent matches everything filed below it, so within one branch the latest
 * choice wins: ticking a child unticks the parents above it, and ticking a
 * parent unticks what is below. Otherwise the parent would keep matching it
 * all, and narrowing down to a child would look like it did nothing.
 */
export function settleBranch(input) {
    const row = input.closest(ROW);
    if (!row || !input.checked) return;

    // :scope, or a row that is a child itself would find its own box.
    row.querySelectorAll(':scope .hof-hierarchy-children input:checked').forEach((box) => {
        box.checked = false;
    });
    for (let up = row.parentElement?.closest(ROW); up; up = up.parentElement?.closest(ROW)) {
        ownBox(up).checked = false;
    }
}

/** Run `swap`, which replaces the facet's markup, without closing any branch. */
export function keepBranchesOpen(facet, swap) {
    const branches = () => [...facet.querySelectorAll('.hof-hierarchy-has-children')]
        .map((row) => ({ value: ownBox(row)?.value, details: row.querySelector('details') }));

    const open = new Set(branches().filter((b) => b.details.open).map((b) => b.value));
    swap();
    branches().forEach((b) => {
        if (open.has(b.value)) b.details.open = true;
    });
}
