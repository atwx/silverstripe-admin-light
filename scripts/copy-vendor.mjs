// Copies the shared browser builds referenced by the import map into client/dist/vendor.
import { copyFileSync, mkdirSync } from 'node:fs';

mkdirSync('client/dist/vendor', { recursive: true });
for (const [from, to] of [
  ['node_modules/vue/dist/vue.esm-browser.prod.js', 'vue.esm-browser.prod.js'],
  ['node_modules/wunderbaum/dist/wunderbaum.esm.min.js', 'wunderbaum.esm.min.js'],
  ['node_modules/wunderbaum/dist/wunderbaum.esm.min.js.map', 'wunderbaum.esm.min.js.map'],
  ['node_modules/vue/LICENSE', 'VUE-LICENSE.txt'],
  ['node_modules/wunderbaum/LICENSE', 'WUNDERBAUM-LICENSE.txt'],
]) {
  copyFileSync(from, `client/dist/vendor/${to}`);
}
