/** Formulir modal (<x-modal>): setelah terbuka, fokus ke isian pertama di dalam dialog yang tampil. */
export function focusDialog(root) {
    requestAnimationFrame(() => {
        const dialog = [...root.querySelectorAll('[role=dialog]')].find((el) => el.offsetParent !== null);
        dialog?.querySelector('input:not([type=hidden]):not([disabled]), textarea, select')?.focus({ preventScroll: true });
    });
}
