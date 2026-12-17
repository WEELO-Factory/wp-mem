// WordPress stores Private as a post status. Set it for the publish check
// only, so creating, autosaving and cancelling still leave a normal draft.
(function (wp) {
    const { createElement: el, useLayoutEffect, useRef } = wp.element;
    const { __ } = wp.i18n;
    const { useSelect, useDispatch } = wp.data;
    const { PluginPostStatusInfo } = wp.editor?.PluginPostStatusInfo ? wp.editor : wp.editPost;
    const key = '_wp_mem_explicit_public';

    function Visibility() {
        const { id, saved, status, meta, checking, saving, checksEnabled } = useSelect((select) => {
            const post = select('core/editor');
            const sidebar = post.isPublishSidebarOpened ? post : select('core/edit-post');
            return {
                id: post.getCurrentPostId(),
                saved: post.getCurrentPostAttribute('status'),
                status: post.getEditedPostAttribute('status'),
                meta: post.getEditedPostAttribute('meta'),
                checking: sidebar.isPublishSidebarOpened(),
                checksEnabled: sidebar.isPublishSidebarEnabled?.(),
                saving: post.isSavingPost(),
            };
        }, []);
        const { editPost } = useDispatch('core/editor');
        const panel = useRef(null);
        const first = ['auto-draft', 'draft', 'pending'].includes(saved);

        useLayoutEffect(() => {
            if (saving) return;
            if (!first || panel.current?.id !== id) panel.current = null;
            if (!first) return;
            const options = { undoIgnore: true };
            if (!checking) {
                // A cancelled check must not turn Save draft into Publish.
                const original = panel.current;
                panel.current = null;
                if (!original) return;
                const reset = {};
                if (status === 'private' && original.status !== 'private') reset.status = original.status;
                if (original.visible !== !!meta?.[key]) reset.meta = { ...meta, [key]: original.visible };
                if (Object.keys(reset).length) editPost(reset, options);
                return;
            }
            if (!panel.current) {
                panel.current = { id, status, visible: !!meta?.[key] };
                if (!meta?.[key] && status !== 'private') editPost({ status: 'private' }, options);
                return;
            }
            // Core's Public radio changes Private back to Draft. Remember this
            // explicit choice for the server without publishing the draft yet.
            if (status !== 'draft' && status !== 'private') return;
            const visible = status === 'draft';
            if (visible !== !!meta?.[key]) {
                const changes = { meta: { ...meta, [key]: visible } };
                if (visible) changes.status = saved;
                editPost(changes, options);
            }
        }, [id, saved, first, status, meta, checking, saving, editPost]);

        // If a user skips the pre-publish checks, offer the choice next to Status.
        if (!first || checking || checksEnabled) return null;
        return el(
            PluginPostStatusInfo,
            null,
            el(wp.components.CheckboxControl, {
                __nextHasNoMarginBottom: true,
                label: __('Make public on first publish', 'wp-mem'),
                help: __('Leave unchecked to publish privately.', 'wp-mem'),
                checked: !!meta?.[key],
                onChange: (value) => editPost({ meta: { ...meta, [key]: value } }),
            })
        );
    }

    wp.plugins.registerPlugin('wp-mem-visibility', { render: Visibility });
})(window.wp);
