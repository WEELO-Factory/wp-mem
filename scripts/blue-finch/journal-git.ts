import { execFileSync } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import { existsSync, lstatSync, readFileSync, realpathSync, renameSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import type { DatabaseSync } from 'node:sqlite';
import { branch, journalData } from './journal.ts';
import { documents } from './journal-view.ts';

function git(root: string, ...args: string[]) {
    const { HOME, PATH } = process.env;
    return execFileSync('git', ['-C', root, ...args], { encoding: 'utf8', timeout: 15000,
        stdio: ['ignore', 'pipe', 'pipe'], env: { HOME, PATH, GIT_TERMINAL_PROMPT: '0' } }).trim();
}

// Only these generated files in a purpose-specific linked checkout can be
// committed. Never switch branches, stage adjacent work or contact a remote.
export function writeJournal(db: DatabaseSync, root: string, logins: string[]) {
    const data = journalData(db, logins);
    const files = documents(data);
    const names = Object.keys(files);
    if (resolve(root) !== realpathSync(root) || !lstatSync(join(root, '.git')).isFile() ||
        git(root, 'rev-parse', '--show-toplevel') !== root ||
        realpathSync(git(root, 'rev-parse', '--path-format=absolute', '--git-common-dir')) !== join(dirname(root), '.git') ||
        git(root, 'symbolic-ref', '--short', 'HEAD') !== branch) throw Error('Wrong journal worktree');
    const changed: string[] = [];
    for (const name of names) {
        const path = join(root, name);
        const info = lstatSync(path, { throwIfNoEntry: false });
        if (info && !info.isFile()) throw Error('Unexpected journal path');
        if (info && readFileSync(path, 'utf8') === files[name]) continue;
        if (git(root, 'status', '--porcelain', '--', name)) throw Error('Journal contains a local edit');
        changed.push(name);
    }
    for (const name of changed) {
        const tmp = join(root, '.export-' + randomUUID());
        writeFileSync(tmp, files[name], { mode: 0o600, flag: 'wx' });
        renameSync(tmp, join(root, name));
    }
    if (git(root, 'status', '--porcelain', '--', ...names)) {
        const last = data.visits.at(-1);
        const subject = last ? last.person + ' · ' + last.vienna + ' · ' + data.visits.length + ' visits' : 'Initialize journal';
        git(root, 'add', '--', ...names);
        git(root, 'commit', '--only', '-m', 'Blue Finch · ' + subject, '--', ...names);
    }
    return { commit: git(root, 'rev-parse', '--short', 'HEAD'), visits: data.visits.length };
}

export function publisher(db: DatabaseSync, home: string, logins: () => string[]) {
    const config = join(home, 'journal-root');
    db.exec('CREATE TABLE IF NOT EXISTS journal_export(id INTEGER PRIMARY KEY, digest TEXT, exported INTEGER, failed INTEGER DEFAULT 0);' +
        'INSERT OR IGNORE INTO journal_export(id) VALUES(1);');
    let previous = '';
    return (force = false) => {
        if (!existsSync(config)) {
            if (force) throw Error('No journal checkout configured');
            return;
        }
        try {
            // Do not race a live visit or publish half of an observer transaction.
            if (db.prepare("SELECT 1 FROM shifts WHERE state='active'").get()) return;
            const root = readFileSync(config, 'utf8').trim();
            const counts = db.prepare('SELECT (SELECT count(*) FROM pilot) periods,' +
                '(SELECT count(*) FROM shifts) visits,(SELECT count(*) FROM shifts WHERE state=\'checked\') checked,' +
                '(SELECT sum(reviewed) FROM visits) reviewed,(SELECT count(*) FROM observations) findings,' +
                "(SELECT group_concat(stage||coalesce(number,0)) FROM jobs) jobs").get();
            const digest = createHash('sha256').update(JSON.stringify([root, counts])).digest('hex');
            if (!force && previous === digest) return;
            const result = writeJournal(db, root, logins());
            db.prepare('UPDATE journal_export SET digest=?,exported=?,failed=0 WHERE id=1').run(digest, Date.now());
            previous = digest;
            return result;
        } catch {
            db.exec('UPDATE journal_export SET failed=1 WHERE id=1');
            if (force) throw Error('Journal export failed');
            // No private content in the service log. The next tick will retry.
            previous = '';
        }
    };
}
