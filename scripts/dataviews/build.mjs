import { build, transform } from 'esbuild';
import { readFile, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

process.chdir(fileURLToPath(new URL('.', import.meta.url)));
const base = '../../assets/admin/dataviews';
// Use the host's React instance and WP stores. DataViews and Views do not have
// standalone script handles in WordPress 7.2.
const globals = {
    react: 'React',
    'react-dom': 'ReactDOM',
    'react/jsx-runtime': 'ReactJSXRuntime',
    ...Object.fromEntries(
        [
            'a11y',
            'components',
            'compose',
            'data',
            'date',
            'deprecated',
            'element',
            'i18n',
            'keycodes',
            'preferences',
            'warning',
        ].map((pkg) => ['@wordpress/' + pkg, 'wp.' + pkg])
    ),
};
// The workspace also runs on releases before the react-jsx-runtime handle.
for (const workspace of [false, true]) {
    const host = { ...globals };
    if (workspace) {
        delete host['react/jsx-runtime'];
        host['@wordpress/primitives'] = 'wp.primitives';
    }
    await build({
        nodePaths: [resolve('node_modules')],
        entryPoints: [workspace ? '../../src/admin/workspace.jsx' : 'workspace.jsx'],
        bundle: true,
        format: 'iife',
        globalName: workspace ? 'wpMemWorkspace' : 'wpMemDataViews',
        outfile: workspace ? '../../assets/admin/workspace.js' : base + '.js',
        jsx: 'automatic',
        target: 'es2020',
        minify: true,
        legalComments: 'eof',
        define: { 'process.env.NODE_ENV': '"production"' },
        plugins: [
            {
                name: 'wordpress-globals',
                setup(builder) {
                    // The package barrel also eagerly initializes core-data and media
                    // workers. Only the public useView hook is used by this screen.
                    builder.onResolve({ filter: /^@wordpress\/views$/ }, () => ({
                        path: resolve('node_modules/@wordpress/views/build-module/use-view.mjs'),
                    }));
                    builder.onResolve({ filter: /^(react|@wordpress\/)/ }, ({ path }) =>
                        host[path] ? { path, namespace: 'host' } : undefined
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'host' }, ({ path }) => ({
                        contents: 'module.exports = window.' + host[path],
                    }));
                },
            },
        ],
    });
}
for (const suffix of ['', '-rtl']) {
    const css = await readFile('./node_modules/@wordpress/dataviews/build-style/style' + suffix + '.css', 'utf8');
    const { code } = await transform(css, { loader: 'css', minify: true });
    await writeFile(base + suffix + '.css', code);
}
// Shared helper bundles for classic scripts (window.wpMemHelpers) and ES script modules.
await build({
    entryPoints: ['../../src/admin/helpers.mjs'],
    bundle: true,
    format: 'iife',
    globalName: 'wpMemHelpers',
    outfile: '../../assets/admin/helpers.js',
    target: 'es2020',
    minify: true,
    legalComments: 'eof',
});
await build({
    entryPoints: ['../../src/admin/helpers.mjs'],
    bundle: true,
    format: 'esm',
    outfile: '../../assets/admin/helpers.mjs',
    target: 'es2020',
    minify: true,
    legalComments: 'eof',
});
