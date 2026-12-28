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

const queryArgs = (description, queryVars, expected) =>
    phpCasesFor('entry')(564, 'wp_mem_entry_shared_query_args', description, queryVars, expected);

queryArgs(
    'Post-name pretty permalink query vars resolve to singular post lookup.',
    { name: 'secret-launch-post', page: '' },
    { name: 'secret-launch-post' }
);
queryArgs(
    'Day-and-name pretty permalink query vars preserve date scoping.',
    { year: '2026', monthnum: '12', day: '28', name: 'secret-launch-post', page: '' },
    { year: 2026, monthnum: 12, day: 28, name: 'secret-launch-post' }
);
queryArgs(
    'Numeric pretty permalink query vars resolve by post ID.',
    { p: '42', page: '' },
    { p: 42 }
);
queryArgs(
    'Category and postname permalink query vars preserve category scoping.',
    { category_name: 'engineering/backend', name: 'secret-launch-post', page: '' },
    { category_name: 'engineering/backend', name: 'secret-launch-post' }
);
queryArgs(
    'Timestamp permalink allows zero-padded midnight hour, minute, and second.',
    { year: '2026', monthnum: '01', day: '02', hour: '00', minute: '00', second: '00', name: 'midnight-note' },
    { year: 2026, monthnum: 1, day: 2, hour: 0, minute: 0, second: 0, name: 'midnight-note' }
);
queryArgs(
    'Hierarchical pagename query vars trim outer slashes.',
    { pagename: '/team/handbook/', page: '' },
    { pagename: 'team/handbook' }
);
queryArgs(
    'Singular nextpage number above 1 is carried forward for page-count verification.',
    { name: 'multi-part-post', page: '/2' },
    { name: 'multi-part-post', page: 2 }
);
queryArgs(
    'Comment pagination query var is allowed on pretty post permalinks.',
    { name: 'secret-launch-post', cpage: '2' },
    { name: 'secret-launch-post' }
);
queryArgs(
    'Comment pagination query var is allowed on pretty page permalinks.',
    { pagename: 'team/handbook', cpage: '2' },
    { pagename: 'team/handbook' }
);
queryArgs(
    'Comment pagination query var is allowed alongside explicit post ID.',
    { p: '42', cpage: '2' },
    { p: 42 }
);
queryArgs('Non-numeric comment pagination query var is rejected.', { name: 'secret-launch-post', cpage: 'abc' }, null);
queryArgs('Empty parsed query vars are rejected.', {}, null);
queryArgs('Unmatched 404 error query vars are rejected.', { error: '404' }, null);
queryArgs('Archive-only date query vars without singular identity are rejected.', { year: '2026', monthnum: '12' }, null);
queryArgs('Category archive query vars without singular identity are rejected.', { category_name: 'engineering' }, null);
queryArgs('Attachment query vars are rejected.', { attachment: 'photo', name: 'photo' }, null);
queryArgs('Search, feed, and preview queries are rejected.', { name: 'secret-post', s: 'secret' }, null);
queryArgs('Archive pagination above page 1 is rejected.', { name: 'secret-post', paged: '2' }, null);
queryArgs('Non-document custom post types are rejected.', { name: 'record-slug', post_type: 'wp_mem_record' }, null);
queryArgs('Conflicting post and page identity vars are rejected.', { p: '10', page_id: '20' }, null);
queryArgs('Conflicting name and pagename identity vars are rejected.', { name: 'overlap', pagename: 'overlap' }, null);
queryArgs('Mismatched post_type and identity var are rejected.', { pagename: 'handbook', post_type: 'post' }, null);
queryArgs('Post-only date scoping vars on a pagename request are rejected.', { pagename: 'handbook', year: '2026' }, null);
queryArgs('Out-of-range calendar fields are rejected.', { year: '2026', monthnum: '13', day: '01', name: 'bad-date' }, null);
queryArgs('Slashes in post name or empty segments in pagename are rejected.', { name: 'bad/slug' }, null);
queryArgs('Unexpected extra query vars are rejected.', { name: 'secret-post', cat: '3' }, null);
