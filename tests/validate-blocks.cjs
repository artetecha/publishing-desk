// Usage: node tests/validate-blocks.cjs tests/output/*.html  (npm i @wordpress/blocks @wordpress/block-library global-jsdom jsdom)
require('global-jsdom/register');
const fs = require('node:fs');
globalThis.matchMedia ??= () => ({ matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {} });
globalThis.IntersectionObserver ??= class { observe() {} disconnect() {} };
globalThis.ResizeObserver ??= class { observe() {} disconnect() {} };
const { parse, validateBlock } = require('@wordpress/blocks');
const { registerCoreBlocks } = require('@wordpress/block-library');
registerCoreBlocks();
let bad = 0;
const walk = (blocks, depth = 0) => {
  for (const b of blocks) {
    const ok = true, log = []; // parse() has already run the validator and set isValid.
    console.log(`${'  '.repeat(depth)}${ok && b.isValid ? 'ok ' : 'BAD'} ${b.name}`);
    if (!(ok && b.isValid)) { bad++; for (const l of (b.validationIssues || log || [])) console.log('    ', l.args ? l.args.slice(0,3).map(a => String(a).slice(0,300)).join(' | ') : JSON.stringify(l).slice(0,300)); }
    walk(b.innerBlocks, depth + 1);
  }
};
for (const file of process.argv.slice(2)) { console.log(`# ${file}`); walk(parse(fs.readFileSync(file, 'utf8'))); }
console.log(bad ? `${bad} invalid block(s)` : 'All blocks valid');
process.exit(bad ? 1 : 0);
