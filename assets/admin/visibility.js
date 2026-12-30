// The editor owns the publication date and lifecycle. The audience is saved
// with the post and only takes effect when WordPress publishes it.
{
    const wp = window.wp;
    const { createElement: el, useLayoutEffect, useRef } = wp.element;
    const { __ } = wp.i18n;
    const { useSelect, useDispatch } = wp.data;
    const { PluginPostStatusInfo, PluginPrePublishPanel } = wp.editor?.PluginPostStatusInfo ? wp.editor : wp.editPost;
    const key = '_wp_mem_explicit_public';
    const audienceKey = '_wp_mem_audience';
    const options = [
        { value: 'private', label: __('Private', 'wp-mem') },
        { value: 'internal', label: __('Internal', 'wp-mem') },
        { value: 'public', label: __('Public', 'wp-mem') },
    ];
    const help = {
        private: __('You, editors, administrators and people with shared access can read this.', 'wp-mem'),
        internal: __('All site members, including Subscribers. Page-only guests still need an invitation.', 'wp-mem'),
        public: __('Anyone on the web, subject to site privacy settings.', 'wp-mem'),
    };

    const Visibility = function Visibility() {
        const { id, saved, status, meta, checking, saving, scheduled, protectedPost } = useSelect((select) => {
            const post = select('core/editor');
            const sidebar = post.isPublishSidebarOpened ? post : select('core/edit-post');
            return {
                id: post.getCurrentPostId(),
                saved: post.getCurrentPostAttribute('status'),
                status: post.getEditedPostAttribute('status'),
                meta: post.getEditedPostAttribute('meta'),
                checking: sidebar.isPublishSidebarOpened(),
                saving: post.isSavingPost(),
                scheduled: post.isEditedPostBeingScheduled?.() || false,
                protectedPost: !!post.getEditedPostAttribute('password'),
            };
        }, []);
        const { editPost } = useDispatch('core/editor');
        const panel = useRef(null);
        const first = ['auto-draft', 'draft', 'pending'].includes(saved);
        const audience = meta?.[audienceKey] ||
            (status === 'publish' || (status !== 'private' && meta?.[key]) ? 'public' : 'private');
        const choose = (value) => {
            const changes = { meta: { ...meta, [audienceKey]: value, [key]: value === 'public' } };
            if (checking && first) {
                changes.status = scheduled || value === 'public' ? saved : 'private';
            } else if (['private', 'publish'].includes(status)) {
                changes.status = value === 'public' ? 'publish' : 'private';
            }
            editPost(changes);
        };

        // WordPress represents Internal as private on the public website.
        // Keep its native pre-publish radio in sync, and undo only temporary
        // changes when the user cancels the checks and returns to a draft.
        useLayoutEffect(() => {
            if (saving) return;
            if (!first || panel.current?.id !== id) panel.current = null;
            if (!first) return;
            const options = { undoIgnore: true };
            if (!checking) {
                const original = panel.current;
                panel.current = null;
                if (!original) return;
                const reset = {};
                if (status === 'private' && original.status !== 'private') reset.status = original.status;
                const restore = { ...meta };
                for (const field of [key, audienceKey]) {
                    if (original.meta?.[field] === meta?.[field]) continue;
                    if (original.meta?.[field] === undefined) delete restore[field];
                    else restore[field] = original.meta[field];
                    reset.meta = restore;
                }
                if (Object.keys(reset).length) editPost(reset, options);
                return;
            }
            if (!panel.current || panel.current.scheduled !== scheduled) {
                panel.current ??= { id, status, meta };
                panel.current.scheduled = scheduled;
                // A temporary private status overrides Gutenberg's Schedule button.
                const next = scheduled || audience === 'public' ? saved : 'private';
                if (status !== next && !protectedPost) editPost({ status: next }, options);
                return;
            }
            if (protectedPost) return;
            if (scheduled) {
                if (status === 'private') {
                    editPost({ status: saved, meta: { ...meta, [key]: false, [audienceKey]: 'private' } }, options);
                }
                return;
            }
            if (status !== 'draft' && status !== 'private') return;
            const visible = status === 'draft';
            if (visible !== (audience === 'public')) {
                const changes = { meta: { ...meta, [key]: visible, [audienceKey]: visible ? 'public' : 'private' } };
                if (visible) changes.status = saved;
                editPost(changes, options);
            }
        }, [id, saved, first, status, meta, audience, checking, saving, scheduled, protectedPost, editPost]);

        if (protectedPost) return null;
        let description = help[audience];
        if (checking && scheduled && audience !== 'public') {
            description = __('WordPress shows Public while scheduling. This setting limits access when the date arrives.', 'wp-mem') + ' ' + description;
        } else if (audience === 'internal' && (checking || saved === 'private')) {
            description = __('WordPress keeps this private on the web.', 'wp-mem') + ' ' + description;
        }
        const control = el(wp.components.SelectControl, {
            label: checking ? __('Visibility at publication', 'wp-mem') : __('Visibility', 'wp-mem'),
            options,
            value: audience,
            help: description,
            onChange: choose,
            __nextHasNoMarginBottom: true,
            __next40pxDefaultSize: true,
        });
        if (checking && PluginPrePublishPanel) {
            return el(PluginPrePublishPanel, { initialOpen: true, icon: null }, control);
        }
        return el(PluginPostStatusInfo, null, control);
    };

    wp.plugins.registerPlugin('wp-mem-visibility', { render: Visibility });
}
