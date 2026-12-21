// Core's direct block uploads skip the upload form. Pause before sending bytes.
(function (wp, privacy) {
    'use strict';
    const { createElement: el, createRoot } = wp.element;
    const { Button, Flex, Modal } = wp.components;
    const { __ } = wp.i18n;
    let pending;

    function confirmUpload() {
        // Files dropped together can produce several concurrent POST requests.
        if (pending) return pending;
        pending = new Promise((resolve) => {
            const container = document.body.appendChild(document.createElement('div'));
            const root = createRoot(container);
            function finish(accepted) {
                root.unmount();
                container.remove();
                pending = undefined;
                resolve(accepted);
            }
            const cancel = () => finish(false);
            root.render(el(Modal, { title: __('File privacy', 'wp-mem'), onRequestClose: cancel },
                el('p', { role: 'alert' }, privacy.warning),
                el(Flex, { justify: 'flex-end' },
                    el(Button, { variant: 'tertiary', onClick: cancel }, __('Cancel', 'wp-mem')),
                    el(Button, { variant: 'primary', onClick: () => finish(true) }, __('Upload', 'wp-mem'))
                )
            ));
        });
        return pending;
    }

    wp.apiFetch.use(async (options, next) => {
        if (options.method === 'POST' && /^\/?wp\/v2\/media\/?(?:\?|$)/.test(options.path)
            && options.body?.has?.('file') && !(await confirmUpload())) {
            throw new DOMException(__('Upload cancelled.', 'wp-mem'), 'AbortError');
        }
        return next(options);
    });
})(window.wp, window.wpMemMediaPrivacy);
