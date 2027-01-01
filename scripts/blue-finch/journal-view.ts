import { type Journal, type JournalFinding, type JournalVisit, repo } from './journal.ts';
import { team } from './models.ts';

const esc = (s: string) => s.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;').replaceAll("'", '&#39;');
const md = (s: string) => esc(s).replace(/[\\*_#\[\]\x60|!~]/g, '\\$&');
function status(f: JournalFinding) {
    if (f.disposition === 'private') return 'Local only';
    if (f.disposition === 'regression-review') return 'Closed issue to review';
    if (f.disposition === 'repeat' || f.stage === 'duplicate') return 'Repeat';
    if (f.stage === 'backlog') return 'Filed · Backlog verified';
    if (f.stage === 'public-review') return 'Local only · awaiting approval to publish';
    if (f.stage === 'closed') return 'Closed before placement';
    if (f.number) return 'Filed · placement pending';
    return f.stage === 'creating' ? 'Checking GitHub receipt' : 'Queued for GitHub';
}
function result(v: JournalVisit) {
    if (v.note) return v.note;
    if (v.state === 'login') return 'The account needs a sign-in check.';
    if (v.state === 'uncertain') return 'A save needs verification before the next visit.';
    if (v.state === 'checked') return 'The operator checked this interruption and released the account.';
    const stop = v.steps.find(s => s.startsWith('Automation stopped'));
    return stop ?? (v.state === 'interrupted' ? 'Interrupted before an end-of-visit note was recorded.' : 'No closing note recorded.');
}
const review = (v: JournalVisit) => !v.steps.length ? 'No evidence to review' :
    v.reviewed ? 'Reviewed · no finding' : 'Awaiting review';
function assignmentLog({ work, objective, requestedOutcome }: JournalVisit) {
    if (!work) return [];
    const step = objective ? ['Objective · '+objective+(requestedOutcome ? ' · Actor reported '+requestedOutcome : '')] : [];
    if (!work.available && !work.tasks.length) return [...step,'Work review unavailable'];
    const discovery = { unseen:'unseen', missed:'shortcut tried, opening unconfirmed',
        found:'opened independently', assisted:'opened after shortcut' };
    const response = (t: typeof work.tasks[number]) => {
        if (t.evidenceUpdated) return 'updated Evidence verified';
        if (t.privateResponse) return 'private note only · ' + t.privateResponse;
        if (!t.needsResponse) return t.response;
        if (t.status !== 'changed' && t.status !== 'Done') return 'awaiting response';
    };
    return [
        ...step,
        ...(!work.available ? ['Work review interrupted'] : []),
        work.tasks.length + ' assigned at start · ' + work.waiting + ' unanswered threads at start' +
            (work.mailChecked ? ' · Email opened' : '') +
            (work.replies ? ' · '+work.replies+(work.replies === 1 ? ' reply verified' : ' replies verified') : ''),
        ...work.tasks.map(t => [t.ref, discovery[t.discovery], response(t), t.completed ? 'completion verified' :
            t.status === 'Done' ? 'completion unverified' : 'status ' + t.status].filter(Boolean).join(' · ')),
        ...work.delegated.map(d => d.from + ' delegated to ' + team[d.to].name + ' · ' + d.task),
    ];
}
const stats = (data: Journal) => [
    data.visits.length + ' visits',
    data.visits.reduce((n, v) => n + v.steps.length, 0) + ' recorded steps',
    new Set(data.visits.flatMap(v => v.findings.filter(f => f.disposition === 'queued' && f.number && f.stage !== 'duplicate')
        .map(f => f.number))).size + ' issues filed',
].join(' · ');

function markdown(data: Journal) {
    const lines = [
        '# Blue Finch Workshops', stats(data),
        '[Search the journal](Journal.html) · [Visit records](visits.jsonl) · [GitHub issues](' + repo + '/labels/blue-finch)',
        'Local operator journal. Times are in Vienna, followed by the team member’s local time. Each note is the person’s own account. A filing status records what happened at the time. Open the issue for current triage.',
        'Open Journal.html in a browser to search all visits, trace handoffs and expand numbered steps. Sensitive findings, credentials, screenshots and typed input are excluded. The service updates these three files automatically.',
    ];
    for (const p of data.periods) lines.push('**' + (p.id === 1 ? 'Initial trial' : p.id === 2 ? 'Seven-day pilot' : '90 days at 10×') + '** · ' + p.started + ' – ' + p.ends);
    let date = '';
    for (const v of [...data.visits].reverse()) {
        if (v.vienna.slice(0, 10) !== date) {
            date = v.vienna.slice(0, 10);
            lines.push('## ' + date);
        }
        lines.push('### ' + v.vienna.slice(11) + ' · ' + v.person + ' · ' + v.state,
            v.local + ' ' + v.zone + ' · ' + v.scheduled + ' · ' + v.steps.length + ' steps · ' + v.write,
            ...(v.companyLocal ? ['Company time · ' + v.companyLocal + ' ' + v.zone + (v.incoming ? ' · ' + v.incoming : '')] : []),
            '**Goal** — ' + md(v.goal), '**Outcome** — ' + md(result(v)));
        lines.push(...assignmentLog(v).map(md));
        if (v.opened.length) lines.push('**Revisited** — ' + v.opened.map(x => md(x.title)).join(' · '));
        for (const f of v.findings) {
            const link = f.url ? '[#' + f.number + '](' + f.url + ') ' : '';
            lines.push('**' + status(f) + '** · ' + link + md(f.title) + (f.observed ? '\n\n' + md(f.observed) : ''));
        }
        if (!v.findings.length) lines.push(review(v));
        lines.push('[Visit details](Journal.html#' + v.id + ') · `' + v.id + '`');
    }
    return lines.join('\n\n') + '\n';
}

function card(v: JournalVisit) {
    const reports = v.findings.map(f => {
        const link = f.url ? '<a rel="noreferrer" href="' + f.url + '">#' + f.number + ' ' + esc(f.title) + '</a>' : esc(f.title);
        const refs = (f.citations ?? []).map(r => '<a href="#' + esc(r.visit) + '-s' + r.step + '">Step ' + r.step + '</a>').join(' · ');
        return `<section><small>${status(f)}</small><b>${link}</b>
            ${f.observed ? '<p>' + esc(f.observed) + '</p>' : ''}
            ${f.impact ? '<p>' + esc(f.impact) + '</p>' : ''}
            ${refs ? '<div class="refs">' + refs + '</div>' : ''}
            ${f.received ? '<small>Issue receipt ' + f.received + (f.placed ? ' · Backlog ' + f.placed : '') + '</small>' : ''}
        </section>`;
    });
    const tags = [v.scheduled === 'Scheduled' ? 'scheduled' : 'manual', v.state, v.opened.length ? 'return' : '',
        v.findings.some(f => f.number) ? 'issue' : 'noissue', v.findings.some(f => f.disposition === 'private') ? 'local' : '',
        v.steps.length && !v.reviewed ? 'waiting' : ''];
    if (v.work?.tasks.length || v.work?.delegated.length) tags.push('assignments');
    if (v.work?.tasks.some(t => ['missed','assisted'].includes(t.discovery))) tags.push('assistance');
    const safeId = esc(v.id);
    return `<article id="${safeId}" data-actor="${esc(v.actor)}" data-day="${v.vienna.slice(0, 10)}" data-tags="${tags.join(' ')}">
    <div class="by"><b>${esc(v.person)}</b><span>${esc(v.role)}</span><strong>${esc(v.state)}</strong></div>
    <small>${v.vienna} Vienna · ${v.local} ${v.zone} · ${v.scheduled}</small>${v.companyLocal ?
        '<small>Company time · ' + v.companyLocal + ' ' + v.zone + (v.incoming ? ' · ' + v.incoming : '') + '</small>' : ''}
    <p class="goal">${esc(v.goal)}</p>
    <p>${esc(result(v))}</p>${assignmentLog(v).map(line => '\n    <small>' + esc(line) + '</small>').join('')}
    <small>${v.write}${v.checked ? ' · Checked ' + v.checked : ''}</small>
    ${v.opened.length ? '<p class="links">Opened earlier work · ' + v.opened.map(x =>
        '<a href="#' + esc(x.source) + '">' + esc(x.title) + '</a>').join(' · ') + '</p>' : ''}
    ${reports.join('') || '<small>' + review(v) + '</small>'}
    <details><summary>${v.steps.length} recorded steps</summary>
    <small>${safeId} · ${v.model} · ${esc(v.build ?? 'No build captured')}<br>
    ${v.started} – ${v.finished ?? 'ongoing'} ${v.reviewedAt ? ' · Review ' + v.reviewedAt : ''}</small>
    <ol>${v.steps.map((s, i) => '<li id="' + safeId + '-s' + (i + 1) + '">' + esc(s) + '</li>').join('\n')}</ol></details>
    </article>`;
}
const css = `
:root{color-scheme:light dark;--paper:#f7f8f5;--ink:#172e37;--sub:#506571;--rule:#d3dedd;--link:#115fa1;--wash:#eaf1f6;--tag:#daebe4;--accent:#175744}
@media(prefers-color-scheme:dark){:root{--paper:#121d24;--ink:#ebf3f5;--sub:#aec0cc;--rule:#334750;--link:#93ceff;--wash:#1a303d;--tag:#153d35;--accent:#93e5c4}}
*{box-sizing:border-box}body{margin:0;background:var(--paper);color:var(--ink);font:16px/1.53 -apple-system,system-ui,sans-serif}
main{width:min(100%,850px);padding:36px 22px 65px;margin:auto}h1{font:600 clamp(30px,5vw,47px)/1.12 Georgia,serif;letter-spacing:-.03em;margin:9px 0}
header>small{font-weight:650;letter-spacing:.13em;text-transform:uppercase}header p{margin:8px 0 22px}
small,.by span,.links,.refs,aside{display:block;color:var(--sub);font-size:13px;font-variant-numeric:tabular-nums;margin:5px 0}a{color:var(--link);text-underline-offset:3px}
form{display:flex;flex-wrap:wrap;gap:7px;margin:12px 0}input,select,button{padding:10px 11px;background:var(--paper);color:var(--ink);border:1px solid var(--rule);border-radius:8px;min-width:0;font:inherit;font-size:14px}
input{flex:1 1 200px}button,select,summary{cursor:pointer}button{font-weight:550}aside{display:flex;justify-content:space-between}
article{border-top:1px solid var(--rule);padding:23px 0;overflow-wrap:anywhere;scroll-margin-top:12px}
.by{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.by b{font-size:19px}.by strong{margin-left:auto;background:var(--tag);color:var(--accent);border-radius:5px;padding:4px 8px;font-size:12px;text-transform:capitalize}
[data-tags~="interrupted"] strong,[data-tags~="uncertain"] strong,[data-tags~="login"] strong{background:#ffdfba;color:#753200}
article p{margin:12px 0}.goal{font-weight:600}section{margin:14px 0;background:var(--wash);padding:10px 17px;border-radius:10px;font-size:15px}
details{margin-top:12px;font-size:14px}summary{font-weight:550;color:var(--link)}li{padding:4px;scroll-margin-top:20px}li:nth-child(even){font-weight:550}
li:target,article:target{outline:2px solid var(--link);outline-offset:3px}li:target{background:var(--wash)}
@media(max-width:600px){main{padding:20px 14px}input{flex-basis:100%}select{flex:1 0 35%}.by span{display:none}}
@media print{form,button{display:none}article{break-inside:avoid}}
`;
const script = `
const $=id=>document.getElementById(id);
const cards=[...document.querySelectorAll('article')];
const terms=cards.map(c=>c.textContent.toLowerCase());
function filter(){
    const words=$('search').value.toLowerCase().trim().split(/\\s+/);
    let matches=0;
    cards.forEach((card,i)=>{
        const d=card.dataset;
        card.hidden=!words.every(w=>terms[i].includes(w))||!!($('actor').value&&d.actor!==$('actor').value)||
            !!($('day').value&&d.day!==$('day').value)||!!($('kind').value&&!d.tags.split(' ').includes($('kind').value));
        if(!card.hidden)matches++;
    });
    $('count').textContent=matches+' of '+cards.length+' visits';
}
function jump(){
    const target=$(location.hash.slice(1)); if(!target)return;
    $('filters').reset(); filter();
    const detail=target.closest('details'); if(detail)detail.open=true;
    target.scrollIntoView();
}
$('filters').oninput=filter;
$('filters').onsubmit=e=>e.preventDefault();
$('filters').onreset=()=>setTimeout(filter,0);
$('order').onclick=()=>{const list=$('entries');[...list.children].reverse().forEach(c=>list.append(c));$('order').textContent=$('order').textContent==='Oldest first'?'Newest first':'Oldest first'};
window.addEventListener('hashchange',jump);filter();jump();
`;
function html(data: Journal) {
    const newest = [...data.visits].reverse();
    const dates = [...new Set(newest.map(v => v.vienna.slice(0, 10)))];
    return `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
    <meta name="referrer" content="no-referrer"><title>Blue Finch · Team journal</title><style>${css}</style></head>
    <body><main><header><small>Blue Finch Workshops · Private journal</small><h1>Team activity</h1>
    <p>${stats(data)}</p></header>
    <form id="filters"><input aria-label="Search visits" id="search" type="search" placeholder="Search work, steps or #issue">
    <select aria-label="Team member" id="actor"><option value="">All people</option>${Object.entries(team)
        .filter(([id]) => data.visits.some(v => v.actor === id))
        .map(([id, p]) => '<option value="' + id + '">' + esc(p.name.split(' ')[0]) + '</option>').join('')}</select>
    <select aria-label="Date in Vienna" id="day"><option value="">All dates</option>${dates.map(d=>'<option>'+d+'</option>').join('')}</select>
    <select aria-label="Visit type" id="kind"><option value="">All activity</option>${Object.entries({
        issue: 'GitHub issues', noissue: 'No GitHub issue', return: 'Revisited work', local: 'Private flags',
        assignments: 'Assignments and handoffs', assistance: 'Task shortcuts',
        waiting: 'Pending review', scheduled: 'Scheduled', manual: 'Manual follow-ups',
        completed: 'Completed', progressed: 'Progress made', deferred: 'Deferred', blocked: 'Blocked', interrupted: 'Interrupted',
        uncertain: 'Check write', login: 'Check login', checked: 'Checked',
    }).map(([k, name])=>'<option value="'+k+'">'+name+'</option>').join('')}</select>
    <button type="reset">Clear</button></form>
    <aside><span aria-live="polite" id="count"></span><button type="button" id="order">Oldest first</button></aside>
    <small>Notes reflect each person’s account. Issue placement is recorded at filing. Reload for new visits.</small>
    <div id="entries">${newest.map(card).join('\n')}</div>
    </main><script>${script}</script></body></html>\n`;
}

export function documents(data: Journal): Record<string, string> {
    return { 'README.md': markdown(data), 'Journal.html': html(data),
        'visits.jsonl': data.visits.map(v => JSON.stringify(v) + '\n').join('') };
}
