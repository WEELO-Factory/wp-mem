import { phpCasesFor } from './support/admin-php.mjs';

const route = (description, request, surface) =>
    phpCasesFor('entry')(78, 'wp_mem_home_route', description, request, surface);

const home = { method: 'GET', home: true };
const reader = { loggedIn: true, canRead: true };
route('A reader opens the workspace on the site homepage.', { ...home, ...reader }, 'workspace');
route(
    'A signed-in reader still gets the workspace on a public homepage.',
    { ...home, ...reader, publicHome: true },
    'workspace'
);
route('Anonymous homepage visits lead to WordPress login.', home, 'login');
route(
    'Logged-out visitors see a selected public homepage through the theme.',
    { ...home, publicHome: true },
    'native'
);
route(
    'An invitation needs login even on a public homepage.',
    { ...home, publicHome: true, invitation: true },
    'login'
);
route('Public permalinks keep the theme for visitors.', { document: true }, 'native');
route('Signed-in readers open individual documents in wp-mem.', { ...reader, document: true }, 'workspace');
route('Logged-in accounts without read access cannot open the workspace.', { ...home, loggedIn: true }, 'native');
route('An explicit wp-admin link always opens core.', { ...reader, screen: 'dashboard' }, 'native');
route('A homepage POST passes through without a redirect.', { ...home, ...reader, method: 'POST' }, 'native');
route('A HEAD request receives the same login redirect as GET.', { ...home, method: 'HEAD' }, 'login');
