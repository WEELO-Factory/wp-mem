function resolveBlock(block, assets, capabilities) {
    if (block.type === 'image') {
        const asset = assets?.[block.mediaId];
        if (!asset) {
            return {
                id: block.id,
                type: 'image',
                display: 'unavailable',
                url: null,
                alt: null,
                controls: false,
                downloadable: false,
            };
        }
        return {
            id: block.id,
            type: 'image',
            display: 'inline-image',
            url: asset.url,
            alt: asset.alt ?? '',
            controls: false,
            downloadable: false,
        };
    }

    if (block.type === 'gallery') {
        const mediaIds = Array.isArray(block.mediaIds) ? block.mediaIds : [];
        const items = mediaIds
            .map((mediaId) => assets?.[mediaId])
            .filter(Boolean)
            .map((asset) => ({
                url: asset.url,
                alt: asset.alt ?? '',
            }));

        if (items.length === 0) {
            return {
                id: block.id,
                type: 'gallery',
                display: 'unavailable',
                items: [],
                controls: false,
                downloadable: false,
            };
        }

        return {
            id: block.id,
            type: 'gallery',
            display: 'image-grid',
            items,
            controls: false,
            downloadable: false,
        };
    }

    if (block.type === 'file') {
        const asset = assets?.[block.mediaId];
        if (!asset) {
            return {
                id: block.id,
                type: 'file',
                display: 'unavailable',
                url: null,
                filename: null,
                controls: false,
                downloadable: false,
            };
        }

        const isPdf = asset.mimeType === 'application/pdf';
        const display = isPdf && capabilities?.inlinePdf ? 'inline-pdf' : 'download-link';

        return {
            id: block.id,
            type: 'file',
            display,
            url: asset.url,
            filename: asset.filename ?? null,
            controls: false,
            downloadable: true,
        };
    }

    if (block.type === 'audio' || block.type === 'video') {
        const asset = assets?.[block.mediaId];
        if (!asset) {
            return {
                id: block.id,
                type: block.type,
                display: 'unavailable',
                url: null,
                filename: null,
                controls: false,
                downloadable: false,
            };
        }

        return {
            id: block.id,
            type: block.type,
            display: block.type === 'audio' ? 'audio-player' : 'video-player',
            url: asset.url,
            filename: asset.filename ?? null,
            controls: true,
            downloadable: false,
        };
    }

    return {
        id: block.id,
        type: block.type,
        display: 'text',
        text: block.text ?? '',
    };
}

export function resolveInlineMedia({ blocks = [], assets = /** @type {any} */ ({}), capabilities = {} } = /** @type {any} */ ({})) {
    return blocks.map((block) => resolveBlock(block, assets, capabilities));
}
