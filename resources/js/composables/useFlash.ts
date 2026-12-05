import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

export function useFlash() {
    const page = usePage();

    const flash = computed(
        () =>
            (page.props.flash ?? {}) as {
                success: string | null;
                error: string | null;
                info: string | null;
                message: string | null;
                /**
                 * URL to POST to undo what `success` reports, e.g. the restore
                 * route after a move to Trash. Not a message of its own.
                 */
                restore: string | null;
            },
    );

    const hasFlash = computed(
        () =>
            !!(
                flash.value?.success ||
                flash.value?.error ||
                flash.value?.info ||
                flash.value?.message
            ),
    );

    return { flash, hasFlash };
}
