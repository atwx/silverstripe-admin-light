import { defineConfig, transformWithEsbuild } from 'vite';
import vue from '@vitejs/plugin-vue';

// Library build: the shell and each field module are separate ES modules.
// Shared libraries stay external and are resolved by the import map, so
// modules of other packages can be built (or written) independently.
// Library mode does not minify ES output; these are final browser modules.
const minifyEs = {
  name: 'minify-es',
  renderChunk: {
    order: 'post',
    handler: (code, chunk) => transformWithEsbuild(code, chunk.fileName, { minify: true, format: 'esm', legalComments: 'none' }),
  },
};

export default defineConfig({
  plugins: [vue(), minifyEs],
  define: { 'process.env.NODE_ENV': '"production"' },
  build: {
    outDir: 'client/dist',
    emptyOutDir: false,
    sourcemap: false,
    lib: {
      entry: {
        'admin-light': 'client/src/main.js',
        'fields/tree-dropdown': 'client/src/fields/tree-dropdown.js',
        'fields/html-editor': 'client/src/fields/html-editor.js',
        'fields/elemental-area': 'client/src/fields/elemental-area.js',
        'fields/relation-list': 'client/src/fields/relation-list.js',
        'fields/grid-table': 'client/src/fields/grid-table.js',
        'fields/image-field': 'client/src/fields/image-field.js',
        'fields/link-field': 'client/src/fields/link-field.js',
        'fields/searchable-dropdown': 'client/src/fields/searchable-dropdown.js',
        'fields/data-table': 'client/src/fields/data-table.js',
      },
      formats: ['es'],
      cssFileName: 'admin-light',
    },
    rollupOptions: {
      external: ['vue', 'wunderbaum', 'admin-light'],
    },
  },
});
