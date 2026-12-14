/*
 * Free-form dashboard editing: drag widgets by their handle and resize them from the edges,
 * on a 12-column grid. Loaded only while editing; viewing uses a plain CSS grid
 * (.dash-grid in app.css) with the same rows, so both look the same.
 *
 * Row height and gap must match .dash-grid: cellHeight = row (72px) + gap (16px), and each
 * item is inset by half the gap (margin 8).
 */
export default () => ({
    grid: null,

    async init() {
        const [{ GridStack }] = await Promise.all([import('gridstack'), import('gridstack/dist/gridstack.min.css')]);

        this.grid = GridStack.init(
            {
                column: 12,
                cellHeight: 88,
                margin: 8,
                float: false,
                animate: true,
                minRow: 1,
                handle: '[data-grid-handle]',
                resizable: { handles: 'e,se,s,sw,w' },
                // Narrow screens stack the widgets; arrange them on a wider one.
                columnOpts: { breakpoints: [{ w: 767, c: 1 }] },
            },
            this.$el,
        );

        this.grid.on('change', () => this.save());
    },

    save() {
        // Only the 12-column layout is stored; the one-column view is derived from it.
        if (!this.grid || this.grid.getColumn() !== 12) {
            return;
        }

        const items = this.grid.save(false).map((n) => ({ id: Number(n.id), x: n.x ?? 0, y: n.y ?? 0, w: n.w ?? 1, h: n.h ?? 1 }));

        this.$wire.saveLayout(items);
    },

    destroy() {
        this.grid?.destroy(false);
        this.grid = null;
    },
});
