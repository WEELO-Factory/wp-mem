import { phpCasesFor } from './support/admin-php.mjs';

const check = phpCasesFor('entry');

check(
    78,
    'wp_mem_home_route',
    "An ordinary dashboard visit by a reader opens the workspace.",
    {
        "screen": "dashboard",
        "method": "GET",
        "canRead": true,
        "mode": "workspace"
    },
    "workspace",
);

check(
    78,
    'wp_mem_home_route',
    "An explicit recovery link opens native admin even when the workspace is preferred.",
    {
        "screen": "dashboard",
        "method": "GET",
        "canRead": true,
        "mode": "workspace",
        "bypass": true
    },
    "native",
);

check(
    78,
    'wp_mem_home_route',
    "Opening Plugins by its direct URL leaves WordPress in control.",
    {
        "screen": "plugins",
        "method": "GET",
        "canRead": true,
        "mode": "workspace"
    },
    "native",
);

check(
    78,
    'wp_mem_home_route',
    "A dashboard POST passes through without a redirect.",
    {
        "screen": "dashboard",
        "method": "POST",
        "canRead": true,
        "mode": "workspace"
    },
    "native",
);

check(
    78,
    'wp_mem_home_route',
    "Network dashboards never redirect into a single site’s workspace.",
    {
        "screen": "dashboard",
        "method": "GET",
        "canRead": true,
        "network": true
    },
    "native",
);
