'use strict';
const byId = id => document.getElementById(id);
function el(tag, text, cls) {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    if (cls) node.className = cls;
    return node;
}
function link(text, href) {
    const a = el('a', text);
    a.href = href;
    a.target = '_blank';
    a.rel = 'noopener noreferrer';
    return a;
}
const niceToHave = Object.groupBy(data.rows.filter(row => row.group === 'Nice-to-have'), row => row.list);
const scopes = {
    All: data.rows,
    Launch: data.rows.filter(row => row.launch),
    'Must-have': data.rows.filter(row => row.group === 'Must-have'),
    Admin: data.rows.filter(row => row.group === 'Settings & admin'),
    ...niceToHave,
};
const stageColors = {
    'Verified': ['mint', '#1c9776'], 'Needs QA': ['indigo', '#6379e2'], 'Open': ['gold', '#dda337'],
    'Gap': ['red', '#d35552'], 'Untracked': ['slate', '#b9c3d4'],
};
const coreColors = { Yes: ['mint', '#1c9776'], Partial: ['gold', '#dda337'], No: ['slate', '#b9c3d4'] };
const filters = { stage: '', core: '' };
const size = 7;
let scope = 'All', page = 0;
const search = byId('search'), area = byId('area');
byId('stamp').textContent = 'v' + data.version + ' · ' + data.date;
byId('latest').href = data.repo + '/blob/parity/README.md';

function metric(name, value, total) {
    const node = el('div', undefined, 'metric');
    const number = el('b', value);
    if (total) number.append(el('small', '/ ' + total));
    else number.textContent = '—';
    node.append(el('span', name), number);
    return node;
}
function chart(rows, title, field, colors) {
    const block = el('section', undefined, 'chart');
    const bar = el('div', undefined, 'bar');
    bar.setAttribute('aria-hidden', 'true');
    const legend = el('div', undefined, 'legend');
    const graph = el('div');
    for (const [label, [, color]] of Object.entries(colors)) {
        const count = rows.filter(row => row[field] === label).length;
        if (count) {
            const segment = el('i');
            segment.style.flex = count;
            segment.style.setProperty('--swatch', color);
            bar.append(segment);
        }
        const button = el('button', label);
        button.append(el('b', count));
        button.style.setProperty('--swatch', color);
        button.disabled = !count;
        button.setAttribute('aria-pressed', filters[field] === label);
        button.title = 'Filter features by ' + title + ' · ' + label;
        button.onclick = () => {
            filters[field] = filters[field] === label ? '' : label;
            for (const b of legend.children) b.setAttribute('aria-pressed', b === button && filters[field] !== '');
            list(0);
        };
        legend.append(button);
    }
    graph.append(bar, legend);
    block.append(el('div', title, 'chart-title'), graph);
    return block;
}
function selectScope(name) {
    scope = name;
    const rows = scopes[name];
    filters.stage = filters.core = search.value = '';
    for (const button of document.querySelectorAll('.scopes button')) {
        button.setAttribute('aria-pressed', button.dataset.scope === scope);
    }
    const tickets = [...new Map(rows.flatMap(r => r.issues.map(i => [i.number, i]))).values()];
    const sum = fn => tickets.reduce((n, issue) => n + fn(issue), 0);
    const passed = sum(i => i.tests.passed);
    byId('metrics').replaceChildren(
        metric('Verified', rows.filter(r => r.stage === 'Verified').length, rows.length),
        metric('Tracked', rows.filter(r => r.issues.length).length, rows.length),
        metric('Tests passed', passed, passed + sum(i => i.tests.failed + i.tests.skipped)),
        metric('QA checks', sum(i => i.checked), sum(i => i.total))
    );
    byId('charts').replaceChildren(chart(rows, 'wp-mem', 'stage', stageColors), chart(rows, 'WordPress ' + data.wordpress, 'core', coreColors));
    const note = name === 'Launch' ? 'Launch includes must-haves and launch settings. '
        : 'Expand a feature to see what WordPress provides. ';
    byId('note').replaceChildren(note + 'Verification in wp-mem requires completed issues, tests, QA checks and sign-off. ',
        link('How to update', data.repo + '/blob/main/DEVELOPMENT.md#update-parity'));
    area.replaceChildren(new Option('All areas', ''));
    for (const title of new Set(rows.map(r => r.area))) area.add(new Option(title, title));
    list(0);
}
function details(row) {
    const panel = el('div', undefined, 'detail');
    panel.id = 'feature-' + row.id;
    panel.hidden = true;
    panel.append(el('div', [row.list, row.area, row.launch ? 'Launch' : ''].filter(Boolean).join(' · '), 'context'));
    panel.append(el('p', row.reason));
    const explanation = el('p');
    explanation.append(el('strong', 'WordPress ' + data.wordpress + ' · ' + row.core + '. '), row.baseline);
    panel.append(explanation);
    for (const issue of row.issues) {
        const info = el('p');
        const result = [issue.open ? 'Open' : issue.completed ? 'Completed' : 'Closed',
            issue.tests.passed + ' passed', issue.tests.failed ? issue.tests.failed + ' failed' : '',
            issue.tests.skipped ? issue.tests.skipped + ' skipped' : '',
            issue.total ? issue.checked + '/' + issue.total + ' QA checks' : 'No checklist',
            issue.gap ? 'Reported gap' : issue.signed ? 'Signed off' : 'No sign-off'];
        info.append(link('Issue #' + issue.number, data.repo + '/issues/' + issue.number), ' · ' + result.filter(Boolean).join(' · '));
        panel.append(info);
    }
    const links = el('div', undefined, 'detail-links');
    links.append(link('Notion ' + row.id + ' ↗', row.notion), link('Core reference ↗', row.docs));
    if (row.create) links.append(link('Create issue ↗', row.create));
    panel.append(links);
    return panel;
}
function record(row) {
    const article = el('article');
    const button = el('button', undefined, 'record');
    const name = el('span', undefined, 'name');
    name.append(el('span', row.id, 'id'), el('span', row.name));
    const status = el('span', row.stage, 'status');
    const [tone, color] = stageColors[row.stage];
    status.style.setProperty('--tone', 'var(--' + tone + ')');
    status.style.setProperty('--swatch', color);
    const total = row.issues.reduce((n, i) => n + i.tests.passed + i.tests.failed + i.tests.skipped, 0);
    const passed = row.issues.reduce((n, i) => n + i.tests.passed, 0);
    const tests = total ? passed + '/' + total : '—';
    const panel = details(row);
    button.append(name, status, el('span', row.core, 'core'), el('span', tests, 'count'), el('span', '❯', 'arrow'));
    button.setAttribute('aria-label', row.id + ' ' + row.name + ', ' + row.stage + ', core ' + row.core + ', tests ' + tests);
    button.setAttribute('aria-expanded', 'false');
    button.setAttribute('aria-controls', panel.id);
    button.onclick = () => {
        panel.hidden = !panel.hidden;
        button.setAttribute('aria-expanded', !panel.hidden);
    };
    article.append(button, panel);
    return article;
}
function list(next) {
    const q = search.value.trim().toLowerCase();
    const filtered = scopes[scope].filter(r => (!filters.stage || filters.stage === r.stage)
        && (!filters.core || filters.core === r.core) && (!area.value || area.value === r.area)
        && (q.startsWith('#') ? r.issues.some(i => '#' + i.number === q)
            : [r.id, r.name, r.area, r.group, r.list].some(v => v.toLowerCase().includes(q))));
    const pages = Math.ceil(filtered.length / size);
    page = Math.max(0, Math.min(next, pages - 1));
    const start = page * size;
    byId('rows').replaceChildren(...filtered.slice(start, start + size).map(record));
    if (!pages) byId('rows').append(el('div', 'No matching features. Reset filters to try again.', 'empty'));
    byId('result').textContent = pages ? (start + 1) + '–' + Math.min(filtered.length, start + size) + ' of ' + filtered.length + ' features' : 'No results';
    byId('page').textContent = pages ? (page + 1) + ' / ' + pages : '';
    byId('prev').disabled = page === 0;
    byId('next').disabled = page + 1 >= pages;
}
const navigation = document.querySelector('.scopes');
const niceLists = el('div', undefined, 'nice-lists');
for (const [label, rows] of Object.entries(scopes)) {
    const button = el('button', label);
    button.dataset.scope = label;
    button.append(el('small', rows.length));
    button.onclick = () => selectScope(label);
    const parent = Object.hasOwn(niceToHave, label) ? niceLists : navigation;
    parent.append(button);
}
navigation.append(niceLists);
search.oninput = area.onchange = () => list(0);
byId('prev').onclick = () => list(page - 1);
byId('next').onclick = () => list(page + 1);
byId('reset').onclick = () => selectScope('All');
selectScope('All');
