import { phpCasesFor } from './support/admin-php.mjs';

const check = phpCasesFor('switch');

check(
    79,
    'wp_mem_mode_change',
    "A signed switch to native admin stores the choice for the current site and user only.",
    {
        "method": "POST",
        "canRead": true,
        "nonceValid": true,
        "siteId": 2,
        "userId": 7,
        "target": "native"
    },
    {
        "siteId": 2,
        "userId": 7,
        "mode": "native",
        "destination": "dashboard"
    },
);

check(
    79,
    'wp_mem_mode_change',
    "Switching back to the workspace ignores an external redirect target.",
    {
        "method": "POST",
        "canRead": true,
        "nonceValid": true,
        "siteId": 2,
        "userId": 7,
        "target": "workspace",
        "redirect": "https://other.invalid/"
    },
    {
        "siteId": 2,
        "userId": 7,
        "mode": "workspace",
        "destination": "workspace"
    },
);

check(
    79,
    'wp_mem_mode_change',
    "An invalid nonce cannot change the user’s mode.",
    {
        "method": "POST",
        "canRead": true,
        "nonceValid": false,
        "siteId": 2,
        "userId": 7,
        "target": "native"
    },
    null,
);

check(
    79,
    'wp_mem_mode_change',
    "A request without read access cannot update preferences.",
    {
        "method": "POST",
        "canRead": false,
        "nonceValid": true,
        "siteId": 2,
        "userId": 7,
        "target": "native"
    },
    null,
);

check(
    79,
    'wp_mem_mode_change',
    "A signed request for an unknown mode leaves preferences unchanged.",
    {
        "method": "POST",
        "canRead": true,
        "nonceValid": true,
        "siteId": 2,
        "userId": 7,
        "target": "other"
    },
    null,
);
