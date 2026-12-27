// macOS only. Install one immutable release and keep credentials and state outside it.
import { createHash } from 'node:crypto';
import { execFileSync, spawnSync } from 'node:child_process';
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, renameSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { dirname, join } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

if (process.platform !== 'darwin') throw Error('A macOS login session is required');
process.umask(0o077);
const label = 'com.p3ob7o.blue-finch';
const domain = 'gui/' + process.getuid();
const root = join(homedir(), 'Library', 'Application Support', 'Blue Finch');
const agents = join(homedir(), 'Library', 'LaunchAgents');
const releases = join(root, 'releases');
const bin = join(homedir(), 'bin');
const plist = join(agents, label + '.plist');
const command = join(bin, 'blue-finch');
const node = process.execPath;
const run = (file, args, options = {}) => execFileSync(file, args, { encoding: 'utf8', ...options });
const xml = s => s.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
const shell = s => "'" + s.replaceAll("'", "'\\''") + "'";
const file = name => join(import.meta.dirname, name);
const gh = run('/usr/bin/which', ['gh']).trim();
const searchPath = [dirname(node), dirname(gh), '/usr/bin', '/bin', '/usr/sbin', '/sbin'].join(':');

for (const path of [agents, bin, releases]) mkdirSync(path, { mode: 0o700, recursive: true });
const log = join(root, 'service.log');
writeFileSync(log, '', { flag: 'a', mode: 0o600 });
chmodSync(log, 0o600);
if (existsSync(command) && !readFileSync(command, 'utf8').includes('# ' + label)) throw Error('Existing unrelated launcher');
if (existsSync(plist) && !readFileSync(plist, 'utf8').includes(xml(releases + '/'))) throw Error('Existing unrelated LaunchAgent');
if (existsSync(join(root, 'observer.sqlite'))) {
    const status = JSON.parse(run(node, [file('cli.ts'), 'status']));
    if (status.enabled || status.recent.some(row => row.state === 'active')) throw Error('Pause and finish active visits first');
}

const files = readdirSync(import.meta.dirname).sort().filter(name =>
    (name.endsWith('.ts') && !name.endsWith('.test.ts')) || ['package.json', 'package-lock.json'].includes(name));
const hash = createHash('sha256');
const sources = files.map(name => {
    const content = readFileSync(file(name));
    hash.update(name).update(content);
    return { name, content };
});
const version = hash.digest('hex').slice(0, 16);
const directory = join(releases, version);
if (!existsSync(directory)) {
    const stage = mkdtempSync(join(releases, '.stage-'));
    for (const { name, content } of sources) writeFileSync(join(stage, name), content, { mode: 0o600 });
    run('npm', ['ci', '--ignore-scripts', '--omit=dev', '--no-audit', '--no-fund'], { cwd: stage, stdio: 'inherit' });
    run(node, [join(stage, 'cli.ts'), 'status']);
    renameSync(stage, directory);
}
const entry = join(directory, 'cli.ts');
const wrapper = '#!/bin/sh\n# ' + label + '\nexport PATH=' + shell(searchPath) + '\nexec ' + shell(node) + ' ' + shell(entry) + ' "$@"\n';
const spec = [
    '<?xml version="1.0" encoding="UTF-8"?>',
    '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">',
    '<plist version="1.0"><dict>',
    '<key>Label</key><string>' + label + '</string>',
    '<key>ProgramArguments</key><array><string>' + xml(node) + '</string><string>' + xml(entry) + '</string><string>serve</string></array>',
    '<key>WorkingDirectory</key><string>' + xml(directory) + '</string>',
    '<key>EnvironmentVariables</key><dict><key>PATH</key><string>' + xml(searchPath) + '</string></dict>',
    '<key>StandardErrorPath</key><string>' + xml(log) + '</string>',
    '<key>KeepAlive</key><true/><key>RunAtLoad</key><true/><key>ThrottleInterval</key><integer>30</integer>',
    '</dict></plist>',
].join('\n');
writeFileSync(plist + '.new', spec, { mode: 0o600 });
run('/usr/bin/plutil', ['-lint', plist + '.new']);
writeFileSync(command + '.new', wrapper, { mode: 0o700 });
const target = domain + '/' + label;
const loaded = () => spawnSync('/bin/launchctl', ['print', target], { stdio: 'ignore' }).status === 0;
if (loaded()) {
    if (!existsSync(plist)) throw Error('Unexpected job already loaded');
    run('/bin/launchctl', ['bootout', target]);
    // bootout may return before launchd releases the old label.
    for (let n = 0; n < 40 && loaded(); n++) await delay(250);
    if (loaded()) throw Error('Previous job has not stopped');
}
renameSync(plist + '.new', plist);
renameSync(command + '.new', command);
for (let n = 0; n < 5; n++) {
    const result = spawnSync('/bin/launchctl', ['bootstrap', domain, plist], { encoding: 'utf8' });
    if (!result.status || loaded()) break;
    if (result.status !== 5 || n === 4) throw Error('Could not load LaunchAgent: ' + result.stderr);
    await delay(500 * (n + 1));
}
if (!loaded()) throw Error('Agent missing after bootstrap');
console.log('Installed paused release', version, 'using', command);
