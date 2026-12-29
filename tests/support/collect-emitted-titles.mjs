import { register } from 'node:module';
import { pathToFileURL } from 'node:url';

register(new URL('./collect-emitted-titles-hooks.mjs', import.meta.url));

globalThis.__wpMemEmittedTitles = [];

for (const file of process.argv.slice(2)) {
    await import(pathToFileURL(file).href);
}

process.stdout.write(JSON.stringify(globalThis.__wpMemEmittedTitles));
