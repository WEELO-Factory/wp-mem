// Parts of the WordPress entity definitions that require JavaScript.
export default {
    wp_mem_database: { isDisabled: () => true },
    'wp-mem-open': {
        isEligible: (item) => Boolean(item.wp_mem_record_url),
        callback: ([item]) => {
            const url = new URL(item.wp_mem_record_url, location.href);
            if (url.origin === location.origin) location.assign(url.href);
        },
    },
};
